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

$stmtResto = $pdo->prepare("SELECT id, nom, email, plan, is_early_adopter FROM restaurants WHERE id = ?");
$stmtResto->execute([$resto_id]);
$resto = $stmtResto->fetch();

if (!$resto) {
    header('Location: ../admin/subscription.php?error=invalid_session');
    exit;
}

if (($resto['plan'] ?? '') === 'lifetime') {
    header('Location: ../admin/subscription.php?error=lifetime_active');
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

// Fail-fast AVANT toute insertion : une config invalide ne doit créer aucune ligne en_attente
$secretKey = getenv('CHARGILY_SECRET_KEY') ?: '';
$mode      = getenv('CHARGILY_MODE') ?: 'test';
if ($secretKey === '' || !in_array($mode, ['live', 'test'], true)) {
    error_log('Chargily checkout : configuration invalide (clé secrète absente ou CHARGILY_MODE inconnu)');
    header('Location: ../admin/subscription.php?error=chargily_init');
    exit;
}

$stmtInsert = $pdo->prepare("
    INSERT INTO payments (restaurant_id, plan, montant, payment_method, statut)
    VALUES (?, ?, ?, 'chargily', 'en_attente')
    RETURNING id
");
$stmtInsert->execute([$resto_id, $plan, $montant]);
$payment_id = (int)$stmtInsert->fetchColumn();

$apiUrl    = ($mode === 'live')
    ? 'https://pay.chargily.net/api/v2/checkouts'
    : 'https://pay.chargily.net/test/api/v2/checkouts';

$baseUrl = 'https://menu.fennetech.com'; // Sécurité : URL forcée pour éviter le phishing

// Nom tronqué/nettoyé : la description peut être transmise à SATIM, on évite les valeurs longues ou à caractères de contrôle
$restoNomNettoye = mb_substr(preg_replace('/[\s\x00-\x1F\x7F]+/', ' ', trim((string)($resto['nom'] ?? ''))) ?? '', 0, 60);

$payload = [
    'amount'           => $montant,
    'currency'         => 'dzd',
    'success_url'      => $baseUrl . '/admin/subscription.php?chargily=success',
    'failure_url'      => $baseUrl . '/admin/subscription.php?chargily=failed',
    'webhook_endpoint' => $baseUrl . '/actions/chargily_webhook.php',
    'description'      => 'Abonnement FenneTech (' . $plan . ')' . ($restoNomNettoye !== '' ? ' - ' . $restoNomNettoye : ''),
    'locale'           => 'fr',
    // Format objet déjà validé en production ; le webhook sait aussi relire un tableau d'objets si Chargily le renvoie ainsi
    'metadata'         => [
        'payment_id'    => (string)$payment_id,
        'restaurant_id' => (string)$resto_id,
        'plan'          => $plan,
    ],
];

$postFields = json_encode($payload, JSON_UNESCAPED_UNICODE);
if ($postFields === false) {
    error_log('Chargily checkout : encodage JSON du checkout impossible (payment_id=' . $payment_id . ')');
    $stmtFailJson = $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = 'Erreur initialisation Chargily Pay' WHERE id = ?");
    $stmtFailJson->execute([$payment_id]);
    header('Location: ../admin/subscription.php?error=chargily_init');
    exit;
}

$ch = curl_init($apiUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
    CURLOPT_HTTPHEADER     => [
        'Authorization: Bearer ' . $secretKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ],
    CURLOPT_POSTFIELDS     => $postFields,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT        => 20,
]);

$response    = curl_exec($ch);
$curlErrno   = curl_errno($ch);
$curlError   = curl_error($ch);
$httpCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

$data        = is_string($response) ? json_decode($response, true) : null;
$checkoutUrl = is_array($data) ? safe_url($data['checkout_url'] ?? '') : '';
$checkoutHost = $checkoutUrl !== '' ? (string)parse_url($checkoutUrl, PHP_URL_HOST) : '';

if ($httpCode >= 200 && $httpCode < 300 && $checkoutHost === 'pay.chargily.dz' && !empty($data['id'])) {
    $stmtUpd = $pdo->prepare("UPDATE payments SET chargily_checkout_id = ? WHERE id = ?");
    $stmtUpd->execute([$data['id'], $payment_id]);

    header('Location: ' . $checkoutUrl);
    exit;
}

// Échec d'initialisation : journaliser pour diagnostic (jamais la clé, jamais le payload complet)
error_log(sprintf(
    'Chargily checkout : création refusée (payment_id=%d http=%d curl_errno=%d curl_error=%s corps=%s)',
    $payment_id,
    $httpCode,
    $curlErrno,
    $curlError,
    mb_substr(is_string($response) ? $response : '', 0, 500)
));

$stmtFail = $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = 'Erreur initialisation Chargily Pay' WHERE id = ?");
$stmtFail->execute([$payment_id]);

header('Location: ../admin/subscription.php?error=chargily_init');
exit;