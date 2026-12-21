<?php
use Chargily\ChargilyPay\Auth\Credentials;
use Chargily\ChargilyPay\ChargilyPay;

// Diagnostic Chargily — CLI UNIQUEMENT (jamais exécutable via HTTP).
// Usage (dans le conteneur, variables déjà définies) :
//   php tools/chargily_doctor.php                  -> contrôle credentials + solde
//   php tools/chargily_doctor.php <checkout_id>    -> relit un checkout
//   php tools/chargily_doctor.php --create-test    -> crée un checkout TEST (refusé en mode live)
// Aucune clé n'est jamais affichée : seules longueurs et empreintes SHA-256 tronquées.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI uniquement.\n");
}

$autoloadId = __DIR__ . '/../vendor/autoload.php';
if (!file_exists($autoloadId)) {
    fwrite(STDERR, "ERREUR: vendor/autoload.php introuvable (déployer l'image avec Composer).\n");
    exit(1);
}
require_once $autoloadId;

function doctor_fingerprint(string $value): string
{
    return $value === '' ? '(absente)' : strlen($value) . ' car. sha256:' . substr(hash('sha256', $value), 0, 8);
}

$mode      = getenv('CHARGILY_MODE') ?: 'test';
$publicKey = getenv('CHARGILY_PUBLIC_KEY') ?: '';
$secretKey = getenv('CHARGILY_SECRET_KEY') ?: '';

echo "== Configuration ==
";
echo "CHARGILY_MODE        : $mode\n";
echo "CHARGILY_PUBLIC_KEY  : " . doctor_fingerprint($publicKey) . "\n";
echo "CHARGILY_SECRET_KEY  : " . doctor_fingerprint($secretKey) . "\n";

$erreurs = [];
if (!in_array($mode, ['live', 'test'], true)) $erreurs[] = "CHARGILY_MODE doit valoir exactement 'live' ou 'test'";
if (strlen($publicKey) < 16) $erreurs[] = "CHARGILY_PUBLIC_KEY absente ou trop courte (<16)";
if (strlen($secretKey) < 16) $erreurs[] = "CHARGILY_SECRET_KEY absente ou trop courte (<16)";
if (trim($publicKey) !== $publicKey || trim($secretKey) !== $secretKey) $erreurs[] = "espaces en début/fin de clé détectés";

if ($erreurs) {
    foreach ($erreurs as $e) echo "ERREUR: $e\n";
    exit(1);
}

try {
    $credentials = new Credentials(['mode' => $mode, 'public' => $publicKey, 'secret' => $secretKey]);
    $client = new ChargilyPay($credentials);
    echo "Credentials SDK      : OK (mode=$mode)\n";
} catch (Throwable $e) {
    fwrite(STDERR, "ERREUR credentials SDK: " . $e->getMessage() . "\n");
    exit(1);
}

$args = (isset($argv) && is_array($argv)) ? array_slice($argv, 1) : [];
$createTest = in_array('--create-test', $args, true);
$checkoutIdArg = null;
foreach ($args as $arg) {
    if ($arg !== '--create-test' && $arg !== '' && $arg[0] !== '-') $checkoutIdArg = $arg;
}

// Solde : valide que le couple de clés est accepté par l'API du mode courant
try {
    $wallet = $client->balance()->get();
    echo "Solde (validation clés) : " . ($wallet ? 'OK' : 'réponse vide') . "\n";
} catch (Throwable $e) {
    echo "Solde : échec - " . mb_substr($e->getMessage(), 0, 300) . "\n";
}

if ($checkoutIdArg !== null) {
    try {
        $checkout = $client->checkouts()->get($checkoutIdArg);
        if (!$checkout) {
            echo "Checkout $checkoutIdArg : introuvable (404) dans le mode $mode\n";
        } else {
            echo "Checkout $checkoutIdArg :\n";
            echo "  status        : " . var_export($checkout->getStatus(), true) . "\n";
            echo "  amount        : " . var_export($checkout->getAmount(), true) . "\n";
            echo "  currency      : " . var_export($checkout->getCurrency(), true) . "\n";
            echo "  payment_method: " . var_export($checkout->getPaymentMethod(), true) . "\n";
            echo "  url           : " . ($checkout->getUrl() ? $checkout->getUrl() : '(sans URL)') . "\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "ERREUR lecture checkout: " . mb_substr($e->getMessage(), 0, 300) . "\n");
        exit(1);
    }
}

if ($createTest) {
    if ($mode !== 'test') {
        fwrite(STDERR, "REFUS: --create-test exige CHARGILY_MODE=test (aucun checkout réel créé accidentellement).\n");
        exit(1);
    }
    try {
        $checkout = $client->checkouts()->create([
            'amount'           => 900,
            'currency'         => 'dzd',
            'success_url'      => 'https://menu.fennetech.com/admin/subscription.php?chargily=success',
            'failure_url'      => 'https://menu.fennetech.com/admin/subscription.php?chargily=failed',
            'webhook_endpoint' => 'https://menu.fennetech.com/actions/chargily_webhook.php',
            'description'      => 'FenneTech diagnostic test',
            'locale'           => 'fr',
            'metadata'         => ['doctor' => '1'],
        ]);
        echo "Checkout test créé : id=" . ($checkout ? $checkout->getId() : '(null)') . "\n";
        echo "URL (à ouvrir dans un navigateur sans bloqueur) : " . ($checkout ? $checkout->getUrl() : '(null)') . "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "ERREUR création checkout test: " . mb_substr($e->getMessage(), 0, 300) . "\n");
        exit(1);
    }
}

echo "OK\n";
