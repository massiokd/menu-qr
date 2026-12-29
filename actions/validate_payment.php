<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require_once '../config/invoice.php';
require_once '../config/subscription.php';
require 'email_helper.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    die("Méthode non autorisée.");
}

$payment_id = (int)($_POST['id'] ?? 0);
$pdo = getDB();

// Transaction + verrou : un double clic ne peut plus prolonger l'abonnement deux fois.
// Les paiements par carte (Chargily) ne se valident jamais à la main : seul le webhook le fait.
$pdo->beginTransaction();
$stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND statut = 'en_attente' AND COALESCE(payment_method, '') <> 'chargily' FOR UPDATE");
$stmt->execute([$payment_id]);
$payment = $stmt->fetch();

if ($payment) {
    $resto_id = (int)$payment['restaurant_id'];

    // FOR UPDATE : même verrou que le webhook et delete_payment.php, sinon le calcul
    // de période peut écraser une suppression concurrente avec une lecture périmée.
    $stmtRestoFlags = $pdo->prepare("SELECT plan, expires_at, is_early_adopter FROM restaurants WHERE id = ? FOR UPDATE");
    $stmtRestoFlags->execute([$resto_id]);
    $restoRow = $stmtRestoFlags->fetch();
    $current_expiry = $restoRow['expires_at'] ?? null;
    $hasEarlyDiscount = !empty($restoRow['is_early_adopter']);

    $stmtSettings = $pdo->query("SELECT key, value FROM app_settings");
    $settings = [];
    while ($row = $stmtSettings->fetch()) {
        $settings[$row['key']] = (float)$row['value'];
    }

    $prix = [
        'monthly'  => $settings['price_monthly'] ?? 1200,
        '3_months' => $settings['price_3_months'] ?? 3000,
        'yearly'   => $settings['price_yearly'] ?? 10000,
        'lifetime' => $settings['price_lifetime'] ?? 14900,
    ];

    $discounts = [
        'monthly'  => 0.25,
        '3_months' => 0.20,
        'yearly'   => 0.16,
    ];

    $plan = $payment['plan'];
    if (!isset($prix[$plan])) {
        die("Erreur critique : Plan invalide.");
    }

    $expectedAmount = (float)round($prix[$plan]);
    if ($hasEarlyDiscount && isset($discounts[$plan])) {
        $expectedAmount = (float)round($prix[$plan] * (1 - $discounts[$plan]));
    }

    if ((float)$payment['montant'] != $expectedAmount && (float)$payment['montant'] != (float)round($prix[$plan])) {
        die("Erreur critique : Le montant du paiement ne correspond pas au plan sélectionné. Paiement bloqué.");
    }

    // Calcul unique des dates (identique au paiement par carte) : la période commence aujourd'hui,
    // ou le lendemain de la fin de l'abonnement en cours si les achats s'additionnent.
    // Compte déjà à vie : ne jamais dégrader la formule (même garde que le webhook Chargily).
    $alreadyLifetime = (($restoRow['plan'] ?? '') === 'lifetime');
    $period = $alreadyLifetime ? null : sub_period($current_expiry, $plan);
    $period_start = $period ? $period['start'] : null;
    $expires_at = $period ? $period['end'] : null; // plan « à vie » : pas de date de fin

    if (!$alreadyLifetime) {
        $stmtUpdate = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
        $stmtUpdate->execute([$plan, $expires_at, $resto_id]);
    }

    $datePart = !empty($payment['created_at']) ? date('Ymd', strtotime($payment['created_at'])) : date('Ymd');
    $cleanRef = !empty($payment['reference'])
        ? $payment['reference']
        : ('FNT-' . $datePart . '-' . str_pad((string)$payment_id, 5, '0', STR_PAD_LEFT));

    $note_admin = $alreadyLifetime
        ? "Paiement vérifié sur un compte déjà à vie : aucun changement de formule. Merci !"
        : "Votre paiement a été vérifié et validé avec succès. Merci !";
    $stmtPay = $pdo->prepare("UPDATE payments SET statut = 'valide', reference = ?, admin_note = ? WHERE id = ?");
    $stmtPay->execute([$cleanRef, $note_admin, $payment_id]);

        // Bon de paiement (reçu simple, sans moyen de paiement) : émis dans la même transaction,
        // mais sans jamais empêcher l'activation de l'abonnement. La facture, elle, est créée manuellement par le super-admin.
            $bon_number = null;
            try {
                $pdo->exec('SAVEPOINT invoice_sp');
                $bon_number = invoice_issue($pdo, $payment_id, $resto_id, $plan, $period_start, $expires_at, (float)$payment['montant'], 'ccp_baridimob', 'bon', ['simple_lines' => true]);
                $pdo->exec('RELEASE SAVEPOINT invoice_sp');
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT invoice_sp');
                error_log('Bon non émis (paiement #' . $payment_id . ') : ' . $e->getMessage());
            }
    $pdo->commit();

    $stmtInfo = $pdo->prepare("SELECT u.email, r.nom as resto_nom, r.expires_at, r.plan FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.restaurant_id = ? AND u.role = 'gerant'");
    $stmtInfo->execute([$resto_id]);
    $info = $stmtInfo->fetch();

    if ($info) {
        $expiry_date_fr = ($info['plan'] === 'lifetime' || empty($info['expires_at'])) ? 'À vie' : date('d/m/Y', strtotime($info['expires_at']));
        $plan_noms = ['trial' => 'Essai gratuit', 'monthly' => 'Mensuel', '3_months' => '3 Mois', 'yearly' => 'Annuel', 'lifetime' => 'À vie'];
        $plan_affichage = $plan_noms[$info['plan']] ?? $info['plan'];

        $secretSign = getenv('RECEIPT_SIGN_SECRET');
if (!$secretSign) {
    http_response_code(500);
    exit('Erreur de configuration de sécurité.');
}
        $receiptUrl = invoice_receipt_url('bon', $payment_id, $secretSign);

        sendPaymentConfirmedEmail(
            $info['email'],
            $info['resto_nom'],
            $plan_affichage,
            $expiry_date_fr,
            $payment['montant'] ?? null,
            $cleanRef,
            date('d/m/Y'),
            $receiptUrl,
            $bon_number
        );
    }
}

header('Location: ../super_admin.php');
exit;