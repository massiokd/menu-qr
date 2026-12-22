<?php
use Chargily\ChargilyPay\Auth\Credentials;
use Chargily\ChargilyPay\ChargilyPay;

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
    'monthly'  => $settings['price_monthly'] ?? 1200,
    '3_months' => $settings['price_3_months'] ?? 3000,
    'yearly'   => $settings['price_yearly'] ?? 10000,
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

// Fail-fast AVANT toute insertion : une config invalide ne doit créer aucune ligne en_attente.
// Le SDK exige le couple public+secret du même mode et de la même Application.
$publicKey  = getenv('CHARGILY_PUBLIC_KEY') ?: '';
$secretKey  = getenv('CHARGILY_SECRET_KEY') ?: '';
$mode       = getenv('CHARGILY_MODE') ?: 'test';
$autoloadId = __DIR__ . '/../vendor/autoload.php';
if ($publicKey === '' || $secretKey === '' || !in_array($mode, ['live', 'test'], true) || !file_exists($autoloadId)) {
    error_log('Chargily checkout : configuration invalide (clé publique/secrète absente, CHARGILY_MODE inconnu ou vendor manquant)');
    header('Location: ../admin/subscription.php?error=chargily_init');
    exit;
}
require_once $autoloadId;

$stmtInsert = $pdo->prepare("
    INSERT INTO payments (restaurant_id, plan, montant, payment_method, statut)
    VALUES (?, ?, ?, 'chargily', 'en_attente')
    RETURNING id
");
$stmtInsert->execute([$resto_id, $plan, $montant]);
$payment_id = (int)$stmtInsert->fetchColumn();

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
    'metadata'         => [
        'payment_id'    => (string)$payment_id,
        'restaurant_id' => (string)$resto_id,
        'plan'          => $plan,
    ],
];

$checkout = null;
try {
    $credentials = new Credentials([
        'mode'   => $mode,
        'public' => $publicKey,
        'secret' => $secretKey,
    ]);
    $client = new ChargilyPay($credentials);
    $checkout = $client->checkouts()->create($payload);
} catch (Throwable $e) {
    // Le message d'exception du SDK peut contenir le corps d'erreur de l'API : tronqué, jamais de clé.
    error_log('Chargily checkout : création SDK refusée (payment_id=' . $payment_id . ') : ' . mb_substr($e->getMessage(), 0, 500));
}

$checkoutUrl  = $checkout ? safe_url((string)($checkout->getUrl() ?? '')) : '';
$checkoutId   = $checkout ? (string)($checkout->getId() ?? '') : '';
$checkoutHost = $checkoutUrl !== '' ? (string)parse_url($checkoutUrl, PHP_URL_HOST) : '';

if ($checkout && $checkoutId !== '' && $checkoutHost === 'pay.chargily.dz') {
    $stmtUpd = $pdo->prepare("UPDATE payments SET chargily_checkout_id = ? WHERE id = ?");
    $stmtUpd->execute([$checkoutId, $payment_id]);

    header('Location: ' . $checkoutUrl);
    exit;
}

// Échec d'initialisation (exception déjà journalisée ci-dessus)
if (!$checkout) {
    error_log('Chargily checkout : aucun checkout retourné par le SDK (payment_id=' . $payment_id . ')');
}

$stmtFail = $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = 'Erreur initialisation Chargily Pay' WHERE id = ?");
$stmtFail->execute([$payment_id]);

header('Location: ../admin/subscription.php?error=chargily_init');
exit;
