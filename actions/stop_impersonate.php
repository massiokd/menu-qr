<?php
require '../config/db.php';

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

error_log('stop_impersonate_diag: hop1 has_admin_cookie=' . ($admin_cookie_id !== '' ? '1' : '0') . ' admin_cookie_prefix=' . substr($admin_cookie_id, 0, 8));

if ($admin_id <= 0 || $gerant_token_hash === '' || $admin_cookie_id === '') {
    error_log('stop_impersonate_diag: no_markers admin_id=' . $admin_id . ' has_token=' . ($gerant_token_hash !== '' ? '1' : '0'));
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
    error_log('stop_impersonate_diag: hop1_record_invalid has_record=' . (is_array($record) ? '1' : '0'));
    header('Location: stop_impersonate_cleanup.php?next=login');
    exit;
}

error_log('stop_impersonate_diag: hop1_ok admin_id=' . $admin_id);
header('Location: stop_impersonate_confirm.php');
exit;
