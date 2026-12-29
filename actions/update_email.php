<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'gerant') { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $new_email = strtolower(trim($_POST['new_email'] ?? ''));
    $current_pass = $_POST['current_password'] ?? '';
    if (!filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        header('Location: ../admin/settings.php?tab=securite&error=email_taken');
        exit;
    }
    $pdo = getDB();

    // 1. Vérifier le mot de passe actuel (plafond d'essais comme pour le mot de passe)
    if (rate_limit_count('pwd_change:' . (int)$_SESSION['user_id'], 900) >= 5) {
        header('Location: ../admin/settings.php?tab=securite&error=wrong_password');
        exit;
    }
    $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($current_pass, $user['password_hash'])) {
        rate_limit_hit_if_below('pwd_change:' . (int)$_SESSION['user_id'], 5, 900);
        header('Location: ../admin/settings.php?tab=securite&error=wrong_password');
        exit;
    }

    // 2. Vérifier si le nouvel email n'est pas déjà pris
    $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
    $stmtCheck->execute([$new_email, $_SESSION['user_id']]);
    if ($stmtCheck->fetch()) {
        header('Location: ../admin/settings.php?tab=securite&error=email_taken');
        exit;
    }

    // 3. Mettre à jour (users + restaurant dans une seule transaction)
    $pdo->beginTransaction();
    try {
        $stmtUpdate = $pdo->prepare("UPDATE users SET email = ? WHERE id = ?");
        $stmtUpdate->execute([$new_email, $_SESSION['user_id']]);
        // L'e-mail de l'établissement suit celui de connexion (il sert sur les factures)
        if (!empty($_SESSION['restaurant_id'])) {
            $stmtResto = $pdo->prepare("UPDATE restaurants SET email = ? WHERE id = ?");
            $stmtResto->execute([$new_email, (int)$_SESSION['restaurant_id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('update_email : ' . $e->getMessage());
        header('Location: ../admin/settings.php?tab=securite&error=email_taken');
        exit;
    }

    // Autres sessions révoquées + nouvel id pour la session courante
    invalidate_user_sessions($_SESSION['user_id'], session_id());
    session_regenerate_id(true);
    header('Location: ../admin/settings.php?tab=securite&success=email');
    exit;
}
