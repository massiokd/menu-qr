<?php
require '../config/db.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    die("Méthode non autorisée.");
}

// --- Étape 2 du retour admin : session admin uniquement ---
// Retrouve l'enregistrement par l'id de session présenté (le cookie admin),
// vérifie le compte en base, puis restaure la session super-admin.
session_name('FENNEC_ADMIN');
session_start();
$sid = session_id();
$session_token_hash = (string)($_SESSION['impersonate_token_hash'] ?? '');
unset($_SESSION['impersonate_admin_id'], $_SESSION['impersonate_token_hash']);
$posted_token_hash = (string)($_POST['token_hash'] ?? '');

$record_file = cacheDir() . 'imp_admin_' . $sid . '.json';
$record = null;
if (is_file($record_file)) {
    $record = json_decode((string)@file_get_contents($record_file), true);
    @unlink($record_file); // usage unique, dans tous les cas
}
$fail = null;
$admin = false;
$admin_id = is_array($record) ? (int)($record['admin_id'] ?? 0) : 0;

$token_ok = is_array($record)
    && $posted_token_hash !== ''
    && hash_equals((string)($record['token_hash'] ?? ''), $posted_token_hash)
    && ($session_token_hash === '' || hash_equals((string)($record['token_hash'] ?? ''), $session_token_hash));

if (!is_array($record) || $admin_id <= 0 || !$token_ok || (int)($record['expires'] ?? 0) < time()) {
    $fail = 'record_invalid';
}

if ($fail === null) {
    // --- Re-vérification en base : compte toujours super_admin actif ---
    try {
        $pdo = getDB();
        $stmt = $pdo->prepare("SELECT id, restaurant_id FROM users WHERE id = ? AND role = 'super_admin' AND is_active = true LIMIT 1");
        $stmt->execute([$admin_id]);
        $admin = $stmt->fetch();
    } catch (Throwable $e) {
        error_log('stop_impersonate_confirm : vérification admin impossible : ' . $e->getMessage());
    }

    if (!$admin) {
        $fail = 'admin_not_found_or_inactive';
    }
}

if ($fail === null) {
    // Le 2FA avait été validé avant l'impersonation (impersonate.php l'exige) et
    // l'enregistrement lié à cette session admin prouve qu'il s'agit bien de la
    // session d'origine : on restaure. Pas de régénération d'id ici : l'id admin
    // a déjà été régénéré au login (après mot de passe + 2FA), et le changer dans
    // cette chaîne de redirections empêche le navigateur de le recevoir.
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
