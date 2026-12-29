<?php
require '../config/db.php';

// --- Étape 2 du retour admin : session admin uniquement ---
// Vérifie le jeton lié (session admin + fichier-jeton déposé par l'étape 1),
// re-vérifie le compte en base, puis restaure la session super-admin.
session_name('FENNEC_ADMIN');
session_start();
$session_admin_id = (int)($_SESSION['impersonate_admin_id'] ?? 0);
$admin_token_hash = (string)($_SESSION['impersonate_token_hash'] ?? '');
unset($_SESSION['impersonate_admin_id'], $_SESSION['impersonate_token_hash']);

$fail = null;
$admin = false;

if ($admin_token_hash === '') {
    $fail = 'token_mismatch';
    error_log('stop_impersonate_diag: token_mismatch has_admin_token=0');
} else {
    $record_file = cacheDir() . 'imp_' . $admin_token_hash . '.json';
    $record = null;
    if (is_file($record_file)) {
        $record = json_decode((string)@file_get_contents($record_file), true);
        @unlink($record_file); // usage unique, dans tous les cas
    }

    $record_ok = is_array($record)
        && (int)($record['admin_id'] ?? 0) === $session_admin_id
        && $session_admin_id > 0
        && hash_equals((string)($record['token_hash'] ?? ''), $admin_token_hash)
        && (int)($record['expires'] ?? 0) >= time();

    if (!$record_ok) {
        $fail = 'record_invalid';
        error_log('stop_impersonate_diag: record_invalid has_record=' . (is_array($record) ? '1' : '0'));
    }
}

if ($fail === null) {
    // --- Re-vérification en base : compte toujours super_admin actif ---
    try {
        $pdo = getDB();
        $stmt = $pdo->prepare("SELECT id, restaurant_id FROM users WHERE id = ? AND role = 'super_admin' AND is_active = true LIMIT 1");
        $stmt->execute([$session_admin_id]);
        $admin = $stmt->fetch();
    } catch (Throwable $e) {
        error_log('stop_impersonate_diag: db_exception ' . $e->getMessage());
    }

    if (!$admin) {
        $fail = 'admin_not_found_or_inactive';
        error_log('stop_impersonate_diag: admin_not_found_or_inactive admin_id=' . $session_admin_id);
    }
}

if ($fail === null) {
    error_log('stop_impersonate_diag: success admin_id=' . $session_admin_id);

    // Le 2FA avait été validé avant l'impersonation (impersonate.php l'exige) et
    // le jeton lié prouve qu'il s'agit de la même session admin : on restaure.
    // Pas de régénération d'id ici : l'id admin a déjà été régénéré au login
    // (après mot de passe + 2FA), et le changer dans cette chaîne de
    // redirections empêche le navigateur de le recevoir.
    $_SESSION['user_id'] = (int)$admin['id'];
    $_SESSION['restaurant_id'] = $admin['restaurant_id'];
    $_SESSION['role'] = 'super_admin';
    $_SESSION['super_admin_2fa_verified'] = true;
    session_write_close();
    header('Location: stop_impersonate_cleanup.php?next=super_admin');
    exit;
}

session_write_close();
header('Location: stop_impersonate_cleanup.php?next=login');
exit;
