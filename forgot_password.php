<?php
require 'config/db.php';
require_once 'config/security.php';
require 'actions/email_helper.php';

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $pdo = getDB();
    $ip = client_ip();
    // Comptage atomique : une rafale parallèle ne peut pas dépasser le plafond IP.
    $ip_limited = !rate_limit_try_hit('forgot:' . $ip, 5, 3600);

    // On récupère aussi reset_last_request pour l'anti-spam
    $stmt = $pdo->prepare("SELECT u.id, u.email, u.reset_last_request, r.nom as resto_nom FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.email = ? AND u.role = 'gerant'");
    $stmt->execute([$email]);
    $user = $ip_limited ? false : $stmt->fetch();

    // 🛡️ SÉCURITÉ : On affiche TOUJOURS le même message final
    $message = "Si cet email est enregistré, un lien de réinitialisation vous a été envoyé.";
    $messageType = "success";
    if ($ip_limited) {
        $message = "Trop de demandes depuis votre connexion. Réessayez plus tard.";
        $messageType = "error";
    }

    if ($user) {
        // 🛡️ ANTI-SPAM : plafond journalier par compte, indépendant de l'IP
        // (lecture seule ici ; la consommation se fait après le claim atomique).
        if (rate_limit_count('forgot_daily:' . $user['id'], 86400) >= 5) {
            // On ignore en silence : le message reste identique pour tout le monde (aucune fuite sur l'existence du compte)
        } else {
            // Générer le token et la date d'expiration
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));
            $now = date('Y-m-d H:i:s');
            $cooldown_cutoff = date('Y-m-d H:i:s', time() - 120);

            // Claim atomique du cooldown 2 min : une seule requête parallèle
            // peut mettre à jour la ligne, les autres reçoivent rowCount() === 0.
            $stmtUpdate = $pdo->prepare("UPDATE users SET reset_token = ?, reset_expires = ?, reset_last_request = ? WHERE id = ? AND (reset_last_request IS NULL OR reset_last_request <= ?)");
            $stmtUpdate->execute([hash('sha256', $token), $expires, $now, $user['id'], $cooldown_cutoff]);

            if ($stmtUpdate->rowCount() === 0) {
                // Demande trop récente (ou course perdue) : silence, message inchangé.
            } elseif (!rate_limit_try_hit('forgot_daily:' . $user['id'], 5, 86400)) {
                // Plafond journalier atteint entre la lecture et le claim : rien n'est envoyé.
            } else {
                $resetLink = "https://menu.fennetech.com/reset_password.php?token=" . $token;

                // 📧 EMAIL 1 : Envoi du lien
                $reset_sent = sendResetEmail($user['email'], $user['resto_nom'], $resetLink);

                // 📧 EMAIL 2 : Envoi de l'alerte de sécurité (on ne bloque pas si ça échoue)
                sendSecurityAlert($user['email'], $user['resto_nom']);

                if (!$reset_sent) {
                    // Si l'API Brevo plante, on affiche une erreur technique
                    $message = "Erreur technique lors de l'envoi de l'email. Veuillez réessayer.";
                    $messageType = "error";
                }
            }
        }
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
    <title>Mot de passe oublié - FenneTech</title>
    <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>
    <div class="login-card">
        <h1 style="font-size: 1.5rem;">Mot de passe oublié</h1>
        <p style="text-align:center; font-size:0.85rem; color:#6b7280; margin-bottom: 1.5rem;">Entrez votre email pour recevoir un lien de réinitialisation.</p>
        
        <?php if($message): ?>
            <div class="error-msg" style="background: <?= $messageType === 'success' ? '#dcfce7' : '#fee2e2' ?>; color: <?= $messageType === 'success' ? '#166534' : '#991b1b' ?>; border-color: <?= $messageType === 'success' ? '#bbf7d0' : '#fecaca' ?>;">
                <?= htmlspecialchars($message) ?>
            </div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Email</label>
                <input type="email" name="email" placeholder="votre@email.com" required>
            </div>
            <button type="submit" class="btn-submit">Envoyer le lien</button>
        </form>
        
        <div style="text-align: center; margin-top: 1.5rem;">
            <a href="login.php" style="color: var(--text-gray); font-size: 0.85rem; text-decoration: none;">Retour à la connexion</a>
        </div>
    </div>
</body>
</html>