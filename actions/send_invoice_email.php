<?php
// actions/send_invoice_email.php — envoi manuel d'une facture (créée par le super-admin)
// au gérant de l'établissement. Aucun envoi automatique de facture n'existe plus.
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require 'email_helper.php';
require_once '../config/invoice.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../super_admin.php?tab=factures');
    exit;
}

$invoice_id = (int)($_POST['invoice_id'] ?? 0);
$pdo = getDB();

$stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? AND doc_type = 'facture'");
$stmt->execute([$invoice_id]);
$inv = $stmt->fetch();
if (!$inv) {
    header('Location: ../super_admin.php?tab=factures&invoice_error=1');
    exit;
}

$buyer = json_decode((string)$inv['buyer'], true) ?: [];
$email = trim((string)($buyer['email'] ?? ''));

$resto_nom = (string)($buyer['shop'] ?? $buyer['name'] ?? '');
if ($email === '' || $resto_nom === '') {
    // Repli : coordonnées de connexion du gérant de l'établissement rattaché.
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
    header('Location: ../super_admin.php?tab=factures&invoice_error=1');
    exit;
}

$secretSign = getenv('RECEIPT_SIGN_SECRET') ?: '';
$receiptUrl = $secretSign !== '' ? invoice_receipt_url_for_invoice($inv, $secretSign) : '';
$ok = sendInvoiceEmail(
    $email,
    $resto_nom,
    (string)$inv['number'],
    (float)$inv['total_ttc'],
    !empty($inv['paid_at']) ? date('d/m/Y', strtotime($inv['paid_at'])) : date('d/m/Y'),
    $receiptUrl
);

header('Location: ../super_admin.php?tab=factures&' . ($ok ? 'invoice_mailed=1' : 'invoice_error=1'));
exit;
