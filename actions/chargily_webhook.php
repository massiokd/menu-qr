<?php
require '../config/db.php';
require 'email_helper.php';

$secretKey = getenv('CHARGILY_SECRET_KEY') ?: '';

$rawPayload = file_get_contents('php://input');
$signature  = $_SERVER['HTTP_SIGNATURE'] ?? '';

if (empty($rawPayload) || empty($signature) || empty($secretKey)) {
    http_response_code(400);
    exit('Requête invalide');
}

$computedSignature = hash_hmac('sha256', $rawPayload, $secretKey);
if (!hash_equals($computedSignature, $signature)) {
    http_response_code(403);
    exit('Signature invalide');
}

$event = json_decode($rawPayload, true);
$eventType = $event['type'] ?? '';
$checkout  = $event['data'] ?? [];

if ($eventType === 'checkout.paid' && !empty($checkout['id'])) {
    $pdo = getDB();
    $checkoutId = $checkout['id'];

    $stmt = $pdo->prepare("SELECT * FROM payments WHERE chargily_checkout_id = ? LIMIT 1");
    $stmt->execute([$checkoutId]);
    $payment = $stmt->fetch();

    if ($payment && $payment['statut'] === 'en_attente') {
        $resto_id   = (int)$payment['restaurant_id'];
        $plan       = $payment['plan'];
        $payment_id = (int)$payment['id'];

        $stmtResto = $pdo->prepare("SELECT expires_at FROM restaurants WHERE id = ?");
        $stmtResto->execute([$resto_id]);
        $current_expiry = $stmtResto->fetchColumn();

        $baseDate = new DateTime();
        if (!empty($current_expiry) && strtotime($current_expiry) > $baseDate->getTimestamp()) {
            $baseDate = new DateTime($current_expiry);
        }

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

        // Référence interne propre (ex: FNT-20261203-00024)
        $datePart = !empty($payment['created_at']) ? date('Ymd', strtotime($payment['created_at'])) : date('Ymd');
        $cleanRef = !empty($payment['reference'])
            ? $payment['reference']
            : ('FNT-' . $datePart . '-' . str_pad((string)$payment_id, 5, '0', STR_PAD_LEFT));

        $note = "Paiement électronique CIB/Edahabia validé automatiquement (Chargily ID: " . $checkoutId . ").";
        $stmtPay = $pdo->prepare("UPDATE payments SET statut = 'valide', reference = ?, admin_note = ? WHERE id = ?");
        $stmtPay->execute([$cleanRef, $note, $payment_id]);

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
                $receiptUrl
            );
        }
    }
} elseif ($eventType === 'checkout.failed' && !empty($checkout['id'])) {
    $pdo = getDB();
    $stmt = $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = 'Paiement CIB/Edahabia échoué ou annulé.' WHERE chargily_checkout_id = ? AND statut = 'en_attente'");
    $stmt->execute([$checkout['id']]);
}

http_response_code(200);
echo json_encode(['status' => 'ok']);