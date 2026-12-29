<?php
require '../config/db.php';

// --- Lecture des marqueurs depuis la session gérant d'impersonation ---
session_name('FENNEC_GERANT');
session_start();
$admin_id = (int)($_SESSION['impersonated_by'] ?? 0);
$gerant_token_hash = (string)($_SESSION['impersonate_token_hash'] ?? '');

// Fermeture propre (PAS de destruction ici) : basculer de session dans la même
// requête fonctionne après un session_write_close(), pas après un destroy().
session_write_close();

$fail = null;

if ($admin_id <= 0 || $gerant_token_hash === '') {
    $fail = 'no_markers';
    error_log('stop_impersonate_diag: no_markers admin_id=' . $admin_id . ' has_token=' . ($gerant_token_hash !== '' ? '1' : '0'));
} else {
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
        $fail = 'token_mismatch';
        error_log('stop_impersonate_diag: token_mismatch admin_id_match=' . ($session_admin_id === $admin_id ? '1' : '0') . ' has_admin_token=' . ($admin_token_hash !== '' ? '1' : '0'));
    } else {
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
            $fail = 'admin_not_found_or_inactive';
            error_log('stop_impersonate_diag: admin_not_found_or_inactive admin_id=' . $admin_id);
        } else {
            error_log('stop_impersonate_diag: success admin_id=' . $admin_id);

            // Le 2FA avait été validé avant l'impersonation (impersonate.php l'exige) et
            // le jeton lié prouve qu'il s'agit de la même session admin : on restaure.
            // Pas de régénération d'id ici : l'id admin a déjà été régénéré au login
            // (après mot de passe + 2FA), et le changer dans cette chaîne de
            // redirections multi-sessions empêche le navigateur de le recevoir.
            $_SESSION['user_id'] = (int)$admin['id'];
            $_SESSION['restaurant_id'] = $admin['restaurant_id'];
            $_SESSION['role'] = 'super_admin';
            $_SESSION['super_admin_2fa_verified'] = true;
        }
    }

    // Ferme la session admin (restaurée si succès, marqueurs retirés sinon).
    session_write_close();
}

// --- Nettoyage de la session gérant d'impersonation ---
// Basculement après fermeture propre : la session gérant se recharge correctement.
session_name('FENNEC_GERANT');
session_start();
if (isset($_SESSION['impersonated_by'])) {
    $_SESSION = array();
    session_destroy();
} else {
    session_write_close();
}

if ($fail !== null) {
    header('Location: ../login.php');
    exit;
}

header('Location: ../super_admin.php');
exit;
