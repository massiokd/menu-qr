<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require_once '../config/invoice.php';
require 'email_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    die("Non autorisé");
}

$payment_id = (int)($_GET['id'] ?? 0);
$pdo = getDB();

// Transaction + verrou : un double clic ne peut plus prolonger l'abonnement deux fois.
// Les paiements par carte (Chargily) ne se valident jamais à la main : seul le webhook le fait.
$pdo->beginTransaction();
$stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND statut = 'en_attente' AND COALESCE(payment_method, '') <> 'chargily' FOR UPDATE");
$stmt->execute([$payment_id]);
$payment = $stmt->fetch();

if ($payment) {
    $resto_id = (int)$payment['restaurant_id'];

    $stmtRestoFlags = $pdo->prepare("SELECT expires_at, is_early_adopter FROM restaurants WHERE id = ?");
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
        'monthly'  => $settings['price_monthly'] ?? 900,
        '3_months' => $settings['price_3_months'] ?? 2400,
        'yearly'   => $settings['price_yearly'] ?? 8400,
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

    $requestDate = !empty($payment['created_at']) ? new DateTime($payment['created_at']) : new DateTime();
    $baseDate = clone $requestDate;

    if (!empty($current_expiry) && strtotime($current_expiry) > $baseDate->getTimestamp()) {
        $baseDate = new DateTime($current_expiry);
    }

    $period_start = $baseDate->format('Y-m-d H:i:s');
    $expires_at = null;
    if ($plan === 'monthly') {
        $baseDate->modify('+1 month');
        $expires_at = $baseDate->format('Y-m-d H:i:s');
    } elseif ($plan === '3_months') {
        $baseDate->modify('+3 months');
        $expires_at = $baseDate->format('Y-m-d H:i:s');
    } elseif ($plan === 'yearly') {
        $baseDate->modify('+1 year');
        $expires_at = $baseDate->format('Y-m-d H:i:s');
    }

    $stmtUpdate = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
    $stmtUpdate->execute([$plan, $expires_at, $resto_id]);

    $datePart = !empty($payment['created_at']) ? date('Ymd', strtotime($payment['created_at'])) : date('Ymd');
    $cleanRef = !empty($payment['reference'])
        ? $payment['reference']
        : ('FNT-' . $datePart . '-' . str_pad((string)$payment_id, 5, '0', STR_PAD_LEFT));

    $note_admin = "Votre paiement a été vérifié et validé avec succès. Merci !";
    $stmtPay = $pdo->prepare("UPDATE payments SET statut = 'valide', reference = ?, admin_note = ? WHERE id = ?");
    $stmtPay->execute([$cleanRef, $note_admin, $payment_id]);

        // Facture : émise dans la même transaction, mais sans jamais empêcher l'activation de l'abonnement
            $invoice_number = null;
            try {
                $pdo->exec('SAVEPOINT invoice_sp');
                $invoice_number = invoice_issue($pdo, $payment_id, $resto_id, $plan, $period_start, $expires_at, (float)$payment['montant'], 'ccp_baridimob');
                $pdo->exec('RELEASE SAVEPOINT invoice_sp');
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT invoice_sp');
                error_log('Facture non émise (paiement #' . $payment_id . ') : ' . $e->getMessage());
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
        $sig = hash_hmac('sha256', (string)$payment_id, $secretSign);
        $receiptUrl = "https://menu.fennetech.com/receipt.php?id=" . $payment_id . "&sig=" . $sig;

        sendPaymentConfirmedEmail(
            $info['email'],
            $info['resto_nom'],
            $plan_affichage,
            $expiry_date_fr,
            $payment['montant'] ?? null,
            $cleanRef,
            date('d/m/Y'),
            $receiptUrl,
            $invoice_number
        );
    }
}

header('Location: ../super_admin.php');
exit;