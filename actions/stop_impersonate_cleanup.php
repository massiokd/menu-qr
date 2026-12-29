<?php
require '../config/db.php';

// --- Étape 3 du retour admin : session gérant uniquement ---
// Détruit la session gérant d'impersonation, puis redirige selon l'étape 2.
$next = (($_GET['next'] ?? '') === 'super_admin') ? 'super_admin' : 'login';

session_name('FENNEC_GERANT');
session_start();
if (isset($_SESSION['impersonated_by'])) {
    error_log('stop_impersonate_diag: cleanup destroyed next=' . $next);
    $_SESSION = array();
    session_destroy();
} else {
    error_log('stop_impersonate_diag: cleanup no_impersonation next=' . $next);
    session_write_close();
}

header('Location: ' . ($next === 'super_admin' ? '../super_admin.php' : '../login.php'));
exit;
