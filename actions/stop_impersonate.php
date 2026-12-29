<?php
require '../config/db.php';

// --- Étape 1 du retour admin : session gérant uniquement ---
// On lit les marqueurs d'impersonation, on dépose un fichier-jeton à usage
// unique, puis on redirige vers stop_impersonate_confirm.php qui travaillera
// lui aussi avec une seule session (admin) par requête. Enchaîner plusieurs
// sessions dans une même requête perdait la session admin restaurée.
session_name('FENNEC_GERANT');
session_start();
$admin_id = (int)($_SESSION['impersonated_by'] ?? 0);
$gerant_token_hash = (string)($_SESSION['impersonate_token_hash'] ?? '');
session_write_close();

if ($admin_id <= 0 || $gerant_token_hash === '') {
    error_log('stop_impersonate_diag: no_markers admin_id=' . $admin_id . ' has_token=' . ($gerant_token_hash !== '' ? '1' : '0'));
    header('Location: stop_impersonate_cleanup.php?next=login');
    exit;
}

$record_file = cacheDir() . 'imp_' . $gerant_token_hash . '.json';
$record = json_encode([
    'admin_id' => $admin_id,
    'token_hash' => $gerant_token_hash,
    'expires' => time() + 3600,
]);
if (@file_put_contents($record_file, $record, LOCK_EX) === false) {
    error_log('stop_impersonate_diag: record_write_failed admin_id=' . $admin_id);
    header('Location: stop_impersonate_cleanup.php?next=login');
    exit;
}
error_log('stop_impersonate_diag: record_written admin_id=' . $admin_id);

header('Location: stop_impersonate_confirm.php');
exit;
