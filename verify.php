<?php
require 'config/db.php';

$token = $_GET['token'] ?? '';
$message = '';
$isSuccess = false;

if (!empty($token)) {
    $pdo = getDB();
    
    // On cherche un utilisateur avec ce token
    $stmt = $pdo->prepare("SELECT id FROM users WHERE email_token IN (?, ?) AND email_verified = false");
    $stmt->execute([$token, hash('sha256', (string)$token)]);
    $user = $stmt->fetch();

    if ($user) {
        // On active le compte
        $stmtUpdate = $pdo->prepare("UPDATE users SET email_verified = true, is_active = true, email_token = NULL WHERE id = ?");
        $stmtUpdate->execute([$user['id']]);
        
        $message = "Votre compte a été activé avec succès ! Vous pouvez maintenant vous connecter.";
        $isSuccess = true;
    } else {
        $message = "Ce lien d'activation est invalide ou a déjà été utilisé.";
    }
} else {
    $message = "Lien d'activation manquant.";
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activation du compte - FenneTech</title>
    <!-- FAVICON QR CODE -->
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    
    <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>
    <div class="login-card" style="text-align: center;">
        <div style="font-size: 4rem; margin-bottom: 1rem;">
            <?= $isSuccess ? '🎉' : '⚠️' ?>
        </div>
        <h1 style="font-size: 1.5rem; margin-bottom: 1rem;"><?= $isSuccess ? 'Compte activé !' : 'Erreur' ?></h1>
        
        <p style="font-size: 0.95rem; color: #6b7280; margin-bottom: 2rem;">
            <?= $message ?>
        </p>
        
        <?php if($isSuccess): ?>
            <a href="login.php" class="btn-submit" style="display:block; text-align:center; text-decoration:none;">Se connecter</a>
        <?php else: ?>
            <a href="register.php" style="color: var(--brand); font-weight: bold; text-decoration: none;">Retour à l'inscription</a>
        <?php endif; ?>
    </div>
</body>
</html>