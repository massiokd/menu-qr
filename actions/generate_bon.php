<?php
// actions/generate_bon.php — génération manuelle d'un bon de paiement par le super-admin.
// Sans &send : ouvre le bon (crée si absent). Avec &send=1 : génère si absent puis renvoie
// le bon par e-mail au gérant, et revient à l'onglet Paiements.
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require 'email_helper.php';
require_once '../config/invoice.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    die("Méthode non autorisée.");
}

$payment_id = (int)($_POST['id'] ?? 0);
$send = (($_POST['send'] ?? '') === '1');
$back_tab = (($_POST['back'] ?? '') === 'bons') ? 'bons' : 'payments';
$pdo = getDB();

$redirectBack = function ($extra = '') use ($back_tab) {
    header('Location: ../super_admin.php?tab=' . $back_tab . $extra);
    exit;
};

if ($payment_id <= 0) $redirectBack('&bon_error=1');

$stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ?");
$stmt->execute([$payment_id]);
$payment = $stmt->fetch();
if (!$payment || ($payment['statut'] ?? '') !== 'valide') $redirectBack('&bon_error=1');

$inv = invoice_get_or_issue($pdo, $payment_id, 'bon');
if (!$inv) $redirectBack('&bon_error=1');

$secretSign = getenv('RECEIPT_SIGN_SECRET') ?: '';
if ($secretSign === '') $redirectBack('&bon_error=1');
$receiptUrl = invoice_receipt_url('bon', $payment_id, $secretSign);

if (!$send) {
    if ($back_tab === 'bons') {
        // Depuis la section Bons : retour à la liste avec le numéro créé (ou déjà existant).
        $redirectBack('&bon_created=' . urlencode((string)$inv['number']));
    }
    header('Location: ' . $receiptUrl);
    exit;
}

// Renvoi par e-mail au gérant (mêmes informations que l'envoi automatique initial).
$stmtInfo = $pdo->prepare("SELECT u.email, r.nom AS resto_nom, r.expires_at, r.plan FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.restaurant_id = ? AND u.role = 'gerant'");
$stmtInfo->execute([(int)$payment['restaurant_id']]);
$info = $stmtInfo->fetch();
if (!$info) $redirectBack('&bon_error=1');

$plan_noms = ['trial' => 'Essai gratuit', 'monthly' => 'Mensuel', '3_months' => '3 Mois', 'yearly' => 'Annuel', 'lifetime' => 'À vie'];
$plan_affichage = $plan_noms[$payment['plan']] ?? $payment['plan'];
$expiry_fr = ($payment['plan'] === 'lifetime' || empty($inv['period_end']))
    ? 'À vie'
    : date('d/m/Y', strtotime($inv['period_end']));
$reference = !empty($payment['reference']) ? $payment['reference'] : '';

$ok = sendPaymentConfirmedEmail(
    $info['email'],
    $info['resto_nom'],
    $plan_affichage,
    $expiry_fr,
    $payment['montant'] ?? null,
    $reference,
    date('d/m/Y', strtotime($inv['paid_at'] ?? 'now')),
    $receiptUrl,
    $inv['number']
);

$redirectBack($ok ? '&bon_sent=1' : '&bon_error=1');
