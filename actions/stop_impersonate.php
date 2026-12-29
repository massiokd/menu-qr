<?php
require '../config/db.php';

// --- Récupération des marqueurs depuis la session gérant d'impersonation ---
session_name('FENNEC_GERANT');
session_start();
$admin_id = (int)($_SESSION['impersonated_by'] ?? 0);
$gerant_token_hash = (string)($_SESSION['impersonate_token_hash'] ?? '');

// On détruit la session gérant dans tous les cas, avant toute restauration admin.
$_SESSION = array();
session_destroy();

if ($admin_id <= 0 || $gerant_token_hash === '') {
    error_log('stop_impersonate_diag: no_markers admin_id=' . $admin_id . ' has_token=' . ($gerant_token_hash !== '' ? '1' : '0'));
    header('Location: ../login.php');
    exit;
}

// --- Vérification du jeton lié dans la session admin d'origine ---
session_name('FENNEC_ADMIN');
session_start();
$session_admin_id = (int)($_SESSION['impersonate_admin_id'] ?? 0);
$admin_token_hash = (string)($_SESSION['impersonate_token_hash'] ?? '');
unset($_SESSION['impersonate_admin_id'], $_SESSION['impersonate_token_hash']);

$token_ok = $session_admin_id === $admin_id
    && $admin_token_hash !== ''
    && hash_equals($admin_token_hash, $gerant_token_hash);

if (!$token_ok) {
    error_log('stop_impersonate_diag: token_mismatch admin_id_match=' . ($session_admin_id === $admin_id ? '1' : '0') . ' has_admin_token=' . ($admin_token_hash !== '' ? '1' : '0'));
    $_SESSION = array();
    session_destroy();
    header('Location: ../login.php');
    exit;
}

// --- Re-vérification en base : compte toujours super_admin actif ---
$admin = false;
try {
    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT id, restaurant_id FROM users WHERE id = ? AND role = 'super_admin' AND is_active = true LIMIT 1");
    $stmt->execute([$admin_id]);
    $admin = $stmt->fetch();
} catch (Throwable $e) {
    error_log('stop_impersonate_diag: db_exception ' . $e->getMessage());
}

if (!$admin) {
    error_log('stop_impersonate_diag: admin_not_found_or_inactive admin_id=' . $admin_id);
    $_SESSION = array();
    session_destroy();
    header('Location: ../login.php');
    exit;
}

error_log('stop_impersonate_diag: success admin_id=' . $admin_id);

// Le 2FA avait été validé avant l'impersonation (impersonate.php l'exige) et
// le jeton lié prouve qu'il s'agit de la même session admin : on restaure.
session_regenerate_id(true);
$_SESSION['user_id'] = (int)$admin['id'];
$_SESSION['restaurant_id'] = $admin['restaurant_id'];
$_SESSION['role'] = 'super_admin';
$_SESSION['super_admin_2fa_verified'] = true;
session_write_close();

header('Location: ../super_admin.php');
exit;
