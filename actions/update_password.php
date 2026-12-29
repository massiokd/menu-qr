<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'gerant') { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current_pass = $_POST['current_password'] ?? '';
    $new_pass = $_POST['new_password'] ?? '';
    $confirm_pass = $_POST['confirm_password'] ?? '';

    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();

    // Plafond d'essais du mot de passe actuel (session volée = brute-force borné)
    if (rate_limit_count('pwd_change:' . (int)$_SESSION['user_id'], 900) >= 5) {
        header('Location: ../admin/settings.php?tab=securite&error=wrong_password');
        exit;
    }

    // 1. Vérifier le mot de passe actuel
    if (!$user || !password_verify($current_pass, $user['password_hash'])) {
        rate_limit_hit_if_below('pwd_change:' . (int)$_SESSION['user_id'], 5, 900);
        header('Location: ../admin/settings.php?tab=securite&error=wrong_password');
        exit;
    }

    // 2. Vérifier la correspondance des nouveaux
    if ($new_pass !== $confirm_pass) {
        header('Location: ../admin/settings.php?tab=securite&error=mismatch');
        exit;
    }

    // 3. Vérifier la longueur (même politique que l'inscription / le reset)
    if (strlen($new_pass) < 8) {
        header('Location: ../admin/settings.php?tab=securite&error=short');
        exit;
    }

    // 4. Mise à jour, puis invalidation des autres sessions de ce compte
    $hash = password_hash($new_pass, PASSWORD_DEFAULT);
    $stmtUpdate = $pdo->prepare("UPDATE users SET password_hash = ?, failed_attempts = 0, lockout_until = NULL WHERE id = ?");
    $stmtUpdate->execute([$hash, $_SESSION['user_id']]);
    invalidate_user_sessions($_SESSION['user_id'], session_id());

    header('Location: ../admin/settings.php?tab=securite&success=password');
    exit;
}
