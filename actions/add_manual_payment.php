<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require 'email_helper.php';
require_once '../config/invoice.php';
require_once '../config/subscription.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../super_admin.php?tab=payments');
    exit;
}

$pdo = getDB();
$resto_id = (int)($_POST['resto_id'] ?? 0);
$plan = $_POST['plan'] ?? 'monthly';
$montant_saisi = round((float)($_POST['montant'] ?? 0), 2); // montant réellement encaissé (saisi par l'admin)
$payment_method = (string)($_POST['payment_method'] ?? 'especes');
$motif_ecart = mb_substr(trim((string)($_POST['motif_ecart'] ?? '')), 0, 500);
$reference_libre = mb_substr(trim((string)($_POST['reference_libre'] ?? '')), 0, 100);
$form_token = trim((string)($_POST['form_token'] ?? ''));

$allowed_plans = ['monthly', '3_months', 'yearly', 'lifetime'];
if (!in_array($payment_method, ['especes', 'cheque', 'ccp_baridimob'], true)) $payment_method = 'especes';
if ($resto_id <= 0 || !in_array($plan, $allowed_plans, true) || $montant_saisi <= 0 || $form_token === '') {
    header('Location: ../super_admin.php?tab=payments&error=invalid_input');
    exit;
}

// Anti-double-soumission : un jeton par ouverture du modal, traité une seule fois.
if (!isset($_SESSION['manual_payment_tokens']) || !is_array($_SESSION['manual_payment_tokens'])) {
    $_SESSION['manual_payment_tokens'] = [];
}
foreach ($_SESSION['manual_payment_tokens'] as $tk => $entry) {
    if (time() - (int)($entry['t'] ?? 0) > 3600) unset($_SESSION['manual_payment_tokens'][$tk]);
}
if (isset($_SESSION['manual_payment_tokens'][$form_token])) {
    $pid = (int)$_SESSION['manual_payment_tokens'][$form_token]['pid'];
    header('Location: ../super_admin.php?tab=payments&success=manual_payment&pid=' . $pid);
    exit;
}

// Date réelle d'encaissement (défaut : aujourd'hui, jamais dans le futur)
$paid_date = trim((string)($_POST['payment_date'] ?? ''));
$paidDateObj = DateTime::createFromFormat('!Y-m-d', $paid_date); // '!' = minuit pour l'heure (sinon l'heure actuelle, qui passait le contrôle anti-futur)
if (!$paidDateObj || $paidDateObj->format('Y-m-d') !== $paid_date) {
    $paidDateObj = new DateTime('today');
}
if ($paidDateObj > new DateTime('today')) {
    header('Location: ../super_admin.php?tab=payments&error=invalid_input');
    exit;
}
$paid_at = $paidDateObj->format('Y-m-d') . ' ' . date('H:i:s');

$method_labels = ['especes' => 'espèces', 'cheque' => 'chèque', 'ccp_baridimob' => 'CCP/BaridiMob'];

// Réserve du jeton AVANT traitement : un double-envoi simultané portant le
// même jeton verra la réservation (pid=0) au lieu de repasser le contrôle.
// La réservation est levée si le traitement échoue avant le commit.
$_SESSION['manual_payment_tokens'][$form_token] = ['pid' => 0, 't' => time()];

$pdo->beginTransaction();
try {
    // Ligne restaurant verrouillée : prix, expiration et formule lus de façon cohérente
    $stmtResto = $pdo->prepare("SELECT id, nom, plan, expires_at, is_early_adopter FROM restaurants WHERE id = ? FOR UPDATE");
    $stmtResto->execute([$resto_id]);
    $resto = $stmtResto->fetch();
    if (!$resto) {
        $pdo->rollBack();
        unset($_SESSION['manual_payment_tokens'][$form_token]);
        header('Location: ../super_admin.php?tab=payments&error=invalid_input');
        exit;
    }

    // Tarif attendu : catalogue (app_settings) moins remise « premiers clients » le cas échéant
    $catalogue = sub_catalogue_prices($pdo);
    $pricing = sub_plan_pricing($catalogue[$plan], $plan, !empty($resto['is_early_adopter']));
    $expected = round((float)$pricing['payable'], 2);

    // Montant différent du tarif : motif obligatoire (tracé dans la note du paiement)
    if (abs($montant_saisi - $expected) > 0.01 && $motif_ecart === '') {
        $pdo->rollBack();
        unset($_SESSION['manual_payment_tokens'][$form_token]);
        header('Location: ../super_admin.php?tab=payments&error=montant_ecart_sans_motif');
        exit;
    }

    $alreadyLifetime = (($resto['plan'] ?? '') === 'lifetime');
    $period = $alreadyLifetime ? null : sub_period($resto['expires_at'] ?? null, $plan);
    if (!$alreadyLifetime && $plan !== 'lifetime' && !$period) {
        throw new Exception('Période illisible pour le plan ' . $plan);
    }
    $period_start = $period['start'] ?? null;
    $expires_at = $period['end'] ?? null; // lifetime (nouveau ou déjà à vie) : pas de fin

    $reference_unique = 'MAN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
    $admin_note = "Encaissé par " . ($method_labels[$payment_method] ?? 'espèces') . " par l'admin (ID: " . $_SESSION['user_id'] . ")";
    if (abs($montant_saisi - $expected) > 0.01) {
        $admin_note .= " — Montant différent du tarif attendu (" . number_format($expected, 0, ',', ' ') . " DZD) : " . $motif_ecart;
    }
    if ($reference_libre !== '') {
        $admin_note .= " — Réf. client : " . $reference_libre;
    }
    if ($alreadyLifetime) {
        $admin_note .= " — Établissement déjà à vie : aucun changement de formule.";
    }

    $stmt = $pdo->prepare("INSERT INTO payments (restaurant_id, plan, montant, statut, reference, admin_note, payment_method, created_at) VALUES (?, ?, ?, 'valide', ?, ?, ?, ?) RETURNING id");
    $stmt->execute([$resto_id, $plan, (int)round($montant_saisi), $reference_unique, $admin_note, $payment_method, $paid_at]);
    $payment_id = (int)$stmt->fetchColumn();

    // Un paiement manuel remplace les demandes en attente du même établissement :
    // elles sont closes pour empêcher une validation ultérieure en double.
    $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = ? WHERE restaurant_id = ? AND statut = 'en_attente' AND COALESCE(payment_method, '') <> 'chargily' AND id <> ?")
        ->execute(["Remplacé par un encaissement manuel (paiement #" . $payment_id . ", réf " . $reference_unique . ").", $resto_id, $payment_id]);

    // Bon de paiement OBLIGATOIRE pour un encaissement manuel : s'il ne peut pas être émis,
    // toute la transaction est annulée (pas d'argent sans justificatif). Contrairement aux
    // flux automatiques (webhook/CCP) qui ne bloquent jamais l'activation.
    $bon_number = invoice_issue($pdo, $payment_id, $resto_id, $plan, $period_start, $expires_at, (float)round($montant_saisi, 2), $payment_method, 'bon', ['simple_lines' => true, 'paid_at' => $paid_at]);

    if (!$alreadyLifetime) {
        $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?")
            ->execute([$plan, $expires_at, $resto_id]);
    }

    $pdo->commit();
    $_SESSION['manual_payment_tokens'][$form_token] = ['pid' => $payment_id, 't' => time()];
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    unset($_SESSION['manual_payment_tokens'][$form_token]);
    error_log("Erreur paiement manuel : " . $e->getMessage());
    header('Location: ../super_admin.php?tab=payments&error=manual_payment_failed');
    exit;
}

// E-mail de confirmation avec le bon (en dehors de la transaction, comme les autres flux)
$stmtUser = $pdo->prepare("SELECT u.email, r.nom as resto_nom FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.restaurant_id = ? AND u.role = 'gerant' ORDER BY u.id LIMIT 1");
$stmtUser->execute([$resto_id]);
$user = $stmtUser->fetch();
if ($user) {
    $expiry_fr = ($plan === 'lifetime' || $alreadyLifetime || empty($expires_at)) ? 'À vie' : date('d/m/Y', strtotime($expires_at));
    $plans_fr = ['monthly' => 'Mensuel', '3_months' => '3 Mois', 'yearly' => 'Annuel', 'lifetime' => 'À vie'];
    $secretSign = getenv('RECEIPT_SIGN_SECRET') ?: '';
    $receiptUrl = $secretSign !== '' ? invoice_receipt_url('bon', $payment_id, $secretSign) : '';
    sendPaymentConfirmedEmail($user['email'], $user['resto_nom'], $plans_fr[$plan] ?? $plan, $expiry_fr, (int)round($montant_saisi), $reference_unique, date('d/m/Y', strtotime($paid_at)), $receiptUrl, $bon_number);
}

header('Location: ../super_admin.php?tab=payments&success=manual_payment&pid=' . $payment_id);
exit;
