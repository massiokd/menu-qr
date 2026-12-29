<?php
// actions/send_bon_email.php — renvoi manuel d'un bon (reçu de paiement) par e-mail au client,
// depuis la section Bons du super-admin. Fonctionne aussi pour les bons libres (sans paiement).
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require 'email_helper.php';
require_once '../config/invoice.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../super_admin.php?tab=bons');
    exit;
}

$invoice_id = (int)($_POST['invoice_id'] ?? 0);
$pdo = getDB();

$stmt = $pdo->prepare("SELECT i.*, p.reference AS pay_reference FROM invoices i LEFT JOIN payments p ON p.id = i.payment_id WHERE i.id = ? AND i.doc_type = 'bon'");
$stmt->execute([$invoice_id]);
$inv = $stmt->fetch();
if (!$inv) {
    header('Location: ../super_admin.php?tab=bons&bon_error=1');
    exit;
}

$buyer = json_decode((string)$inv['buyer'], true) ?: [];
$lines = json_decode((string)$inv['lines'], true) ?: [];
$email = trim((string)($buyer['email'] ?? ''));
$resto_nom = (string)($buyer['shop'] ?? $buyer['name'] ?? '');

if ($email === '' || $resto_nom === '') {
    if (!empty($inv['restaurant_id'])) {
        $stmtInfo = $pdo->prepare("SELECT u.email, r.nom AS resto_nom FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.restaurant_id = ? AND u.role = 'gerant' ORDER BY u.id LIMIT 1");
        $stmtInfo->execute([(int)$inv['restaurant_id']]);
        $info = $stmtInfo->fetch();
        if ($info) {
            if ($email === '') $email = (string)$info['email'];
            if ($resto_nom === '') $resto_nom = (string)$info['resto_nom'];
        }
    }
}
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    header('Location: ../super_admin.php?tab=bons&bon_error=1');
    exit;
}

// Formule lue dans la désignation de la ligne principale (« … — Formule Mensuelle (1 mois) »), sinon générique.
$plan_label = 'Abonnement';
$designation = (string)($lines[0]['designation'] ?? '');
if (preg_match('/Formule\s+(.+)$/u', $designation, $m)) {
    $plan_label = trim($m[1]);
}
$expiry_fr = !empty($inv['period_end']) ? date('d/m/Y', strtotime($inv['period_end'])) : 'À vie';

$secretSign = getenv('RECEIPT_SIGN_SECRET') ?: '';
$receiptUrl = $secretSign !== '' ? invoice_receipt_url_for_invoice($inv, $secretSign) : '';
$ok = sendPaymentConfirmedEmail(
    $email,
    $resto_nom,
    $plan_label,
    $expiry_fr,
    (float)$inv['total_ttc'],
    (string)($inv['pay_reference'] ?? ''),
    !empty($inv['paid_at']) ? date('d/m/Y', strtotime($inv['paid_at'])) : date('d/m/Y'),
    $receiptUrl,
    (string)$inv['number']
);

header('Location: ../super_admin.php?tab=bons&' . ($ok ? 'bon_sent=1' : 'bon_error=1'));
exit;
