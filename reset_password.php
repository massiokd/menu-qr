<?php
require 'config/db.php';

$token = $_GET['token'] ?? '';
$error = '';
$success = '';

$pdo = getDB();

// Vérifier si le token est valide
$stmt = $pdo->prepare("SELECT id FROM users WHERE reset_token IN (?, ?) AND reset_expires > (NOW() AT TIME ZONE 'Africa/Algiers')");
$stmt->execute([$token, hash('sha256', (string)$token)]);
$user = $stmt->fetch();

if (!$user) {
    die("Ce lien de réinitialisation est invalide ou a expiré. Veuillez refaire une demande.");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm'] ?? '';

    if (strlen($password) < 8) {
        $error = "Le mot de passe doit contenir au moins 8 caractères.";
    } elseif ($password !== $confirm) {
        $error = "Les mots de passe ne correspondent pas.";
    } else {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmtUpdate = $pdo->prepare("UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires = NULL, failed_attempts = 0, lockout_until = NULL WHERE id = ?");
        $stmtUpdate->execute([$hash, $user['id']]);
        invalidate_user_sessions($user['id']);

        $success = "Votre mot de passe a été mis à jour avec succès !";
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nouveau mot de passe - FenneTech</title>
    <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>
    <div class="login-card">
        <h1 style="font-size: 1.5rem;">Nouveau mot de passe</h1>
        
        <?php if($error): ?>
            <div class="error-msg"><?= $error ?></div>
        <?php endif; ?>

        <?php if($success): ?>
            <div style="background: #dcfce7; color: #166534; padding: 0.75rem; border-radius: 0.5rem; font-size: 0.875rem; text-align: center; margin-bottom: 1rem; border: 1px solid #bbf7d0;">
                <?= $success ?>
            </div>
            <a href="login.php" class="btn-submit" style="display:block; text-align:center; text-decoration:none; margin-top:1rem;">Se connecter</a>
        <?php else: ?>
            <form method="POST">
                <div class="form-group">
                    <label>Nouveau mot de passe</label>
                    <input type="password" name="password" required placeholder="Min. 8 caractères">
                </div>
                <div class="form-group">
                    <label>Confirmer le mot de passe</label>
                    <input type="password" name="confirm" required>
                </div>
                <button type="submit" class="btn-submit">Mettre à jour</button>
            </form>
        <?php endif; ?>
    </div>
</body>
</html>