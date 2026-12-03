<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') {
    header('Location: ../login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../admin/subscription.php');
    exit;
}

$pdo = getDB();
$resto_id = (int)($_SESSION['restaurant_id'] ?? 0);
$plan = $_POST['plan'] ?? '';

if ($resto_id <= 0) {
    header('Location: ../admin/subscription.php?error=invalid_session');
    exit;
}

$stmtResto = $pdo->prepare("SELECT id, nom, email, is_early_adopter FROM restaurants WHERE id = ?");
$stmtResto->execute([$resto_id]);
$resto = $stmtResto->fetch();

if (!$resto) {
    header('Location: ../admin/subscription.php?error=invalid_session');
    exit;
}

$stmtSettings = $pdo->query("SELECT key, value FROM app_settings");
$settings = [];
while ($row = $stmtSettings->fetch()) {
    $settings[$row['key']] = (float)$row['value'];
}

$prix = [
    'monthly'  => $settings['price_monthly'] ?? 900,
    '3_months' => $settings['price_3_months'] ?? 2400,
    'yearly'   => $settings['price_yearly'] ?? 8400,
];

if (!array_key_exists($plan, $prix)) {
    header('Location: ../admin/subscription.php?error=invalid_plan');
    exit;
}

$discounts = [
    'monthly'  => 0.25,
    '3_months' => 0.20,
    'yearly'   => 0.16,
];

$montant = (int)round($prix[$plan]);
if (!empty($resto['is_early_adopter']) && isset($discounts[$plan])) {
    $montant = (int)round($prix[$plan] * (1 - $discounts[$plan]));
}

$stmtInsert = $pdo->prepare("
    INSERT INTO payments (restaurant_id, plan, montant, payment_method, statut)
    VALUES (?, ?, ?, 'chargily', 'en_attente')
    RETURNING id
");
$stmtInsert->execute([$resto_id, $plan, $montant]);
$payment_id = (int)$stmtInsert->fetchColumn();

$secretKey = getenv('CHARGILY_SECRET_KEY') ?: '';
$mode      = getenv('CHARGILY_MODE') ?: 'test';
$apiUrl    = ($mode === 'live')
    ? 'https://pay.chargily.net/api/v2/checkouts'
    : 'https://pay.chargily.net/test/api/v2/checkouts';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseUrl = $scheme . '://' . $host;

$payload = [
    'amount'           => $montant,
    'currency'         => 'dzd',
    'success_url'      => $baseUrl . '/admin/subscription.php?chargily=success',
    'failure_url'      => $baseUrl . '/admin/subscription.php?chargily=failed',
    'webhook_endpoint' => $baseUrl . '/actions/chargily_webhook.php',
    'description'      => 'Abonnement FenneTech (' . $plan . ') - ' . $resto['nom'],
    'locale'           => 'fr',
    'metadata'         => [
        'payment_id'    => (string)$payment_id,
        'restaurant_id' => (string)$resto_id,
        'plan'          => $plan,
    ],
];

$ch = curl_init($apiUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => [
        'Authorization: Bearer ' . $secretKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ],
    CURLOPT_POSTFIELDS     => json_encode($payload),
    CURLOPT_TIMEOUT        => 20,
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$data = json_decode($response, true);

if ($httpCode >= 200 && $httpCode < 300 && !empty($data['checkout_url']) && !empty($data['id'])) {
    $stmtUpd = $pdo->prepare("UPDATE payments SET chargily_checkout_id = ? WHERE id = ?");
    $stmtUpd->execute([$data['id'], $payment_id]);

    header('Location: ' . $data['checkout_url']);
    exit;
}

$stmtFail = $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = 'Erreur initialisation Chargily Pay' WHERE id = ?");
$stmtFail->execute([$payment_id]);

header('Location: ../admin/subscription.php?error=chargily_init');
exit;