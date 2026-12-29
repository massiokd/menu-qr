<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) { die("Non autorisé"); }

$resto_id = (int)($_GET['resto_id'] ?? 0);
if ($resto_id <= 0) {
    header('Location: ../super_admin.php');
    exit;
}
$pdo = getDB();

// On cherche l'utilisateur gérant de ce restaurant
$stmt = $pdo->prepare("SELECT id FROM users WHERE restaurant_id = ? AND role = 'gerant' LIMIT 1");
$stmt->execute([$resto_id]);
$user = $stmt->fetch();

if ($user) {
    $admin_id = (int)$_SESSION['user_id'];

    // Jeton d'impersonation : lié aux deux sessions (admin et gérant).
    // Pendant l'impersonation, la session admin est vidée de ses droits
    // (user_id/role/2FA retirés) : son cookie seul ne donne plus rien.
    // stop_impersonate.php exigera ce même jeton pour restaurer l'admin.
    $token_hash = hash('sha256', bin2hex(random_bytes(32)));
    $_SESSION['impersonate_admin_id'] = $admin_id;
    $_SESSION['impersonate_token_hash'] = $token_hash;
    unset($_SESSION['user_id'], $_SESSION['role'], $_SESSION['restaurant_id'], $_SESSION['super_admin_2fa_verified']);

    // Enregistrement indexé par l'id de session admin : le retour vérifiera la
    // possession du cookie admin (cet id) plutôt que le contenu de la session,
    // qui ne s'est pas révélé fiable à relire à l'étape de confirmation.
    $admin_sid = session_id();
    $admin_record_file = cacheDir() . 'imp_admin_' . $admin_sid . '.json';
    @file_put_contents($admin_record_file, json_encode([
        'admin_id' => $admin_id,
        'admin_session_id' => $admin_sid,
        'token_hash' => $token_hash,
        'expires' => time() + 3600,
    ]), LOCK_EX);
    error_log('impersonate_diag: admin_record_written sid_prefix=' . substr($admin_sid, 0, 8));

    session_write_close();

    // On ouvre la session Gérant (nouvel id : pas de fixation de session)
    session_name('FENNEC_GERANT');
    session_start();
    session_regenerate_id(true);

    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['restaurant_id'] = $resto_id;
    $_SESSION['role'] = 'gerant';
    $_SESSION['impersonated_by'] = $admin_id;
    $_SESSION['impersonate_token_hash'] = $token_hash;
    error_log('impersonate_diag: token stored admin_id=' . $admin_id . ' resto_id=' . $resto_id . ' gerant_user_id=' . (int)$user['id']);

    header('Location: ../admin/admin.php');
    exit;
}
header('Location: ../super_admin.php');
exit;
