<?php
require '../config/db.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    die("Méthode non autorisée.");
}

// --- Étape 1 du retour admin : session gérant uniquement ---
// Lit les marqueurs d'impersonation et vérifie, via le cookie admin présenté
// par le navigateur, l'enregistrement déposé à l'entrée (indexé par cet id).
// Puis redirige vers stop_impersonate_confirm.php (session admin uniquement).
session_name('FENNEC_GERANT');
session_start();
$admin_id = (int)($_SESSION['impersonated_by'] ?? 0);
$gerant_token_hash = (string)($_SESSION['impersonate_token_hash'] ?? '');
$admin_cookie_id = (string)($_COOKIE['FENNEC_ADMIN'] ?? '');
session_write_close();

if ($admin_id <= 0 || $gerant_token_hash === '' || !preg_match('/^[A-Za-z0-9,-]{22,128}$/', $admin_cookie_id)) {
    header('Location: stop_impersonate_cleanup.php?next=login');
    exit;
}

$record_file = cacheDir() . 'imp_admin_' . $admin_cookie_id . '.json';
$record = is_file($record_file) ? json_decode((string)@file_get_contents($record_file), true) : null;

$record_ok = is_array($record)
    && (int)($record['admin_id'] ?? 0) === $admin_id
    && hash_equals((string)($record['token_hash'] ?? ''), $gerant_token_hash)
    && (int)($record['expires'] ?? 0) >= time();

if (!$record_ok) {
    header('Location: stop_impersonate_cleanup.php?next=login');
    exit;
}

// Transfert du jeton à l'étape 2 par formulaire POST auto-soumis :
// un GET direct sur confirm (cookie admin seul) ne suffit donc plus.
?>
<form id="imp-confirm-form" method="POST" action="stop_impersonate_confirm.php">
    <input type="hidden" name="token_hash" value="<?= htmlspecialchars($gerant_token_hash, ENT_QUOTES, 'UTF-8') ?>">
</form>
<script>document.getElementById('imp-confirm-form').submit();</script>
<noscript><button type="submit" form="imp-confirm-form">Confirmer le retour admin</button></noscript>
<?php
exit;
