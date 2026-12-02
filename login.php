<?php
require 'config/db.php';

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    $pdo = getDB();
    $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(email) = ? AND is_active = true LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if ($user) {
        $lockoutTs = !empty($user['lockout_until']) ? strtotime((string)$user['lockout_until']) : false;
        if ($lockoutTs !== false && $lockoutTs > time()) {
            $error = "Compte temporairement bloqué suite à plusieurs échecs. Réessayez plus tard.";
        } elseif (password_verify($password, $user['password_hash'])) {
            $stmtReset = $pdo->prepare("UPDATE users SET failed_attempts = 0, lockout_until = NULL WHERE id = ?");
            $stmtReset->execute([$user['id']]);

            if ($user['role'] === 'super_admin') {
                session_name('FENNEC_ADMIN');
                session_start();
                session_regenerate_id(true);
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['restaurant_id'] = $user['restaurant_id'];
                $_SESSION['role'] = 'super_admin';
                session_write_close();
                header('Location: super_admin.php');
                exit;
            } else {
                session_name('FENNEC_GERANT');
                session_start();
                session_regenerate_id(true);
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['restaurant_id'] = $user['restaurant_id'];
                $_SESSION['role'] = $user['role'];
                session_write_close();
                header('Location: admin/accueil.php');
                exit;
            }
        } else {
            $attempts = (int)($user['failed_attempts'] ?? 0) + 1;
            if ($attempts >= 5) {
                $lockout = date('Y-m-d H:i:s', strtotime('+15 minutes'));
                $stmtLock = $pdo->prepare("UPDATE users SET failed_attempts = ?, lockout_until = ? WHERE id = ?");
                $stmtLock->execute([$attempts, $lockout, $user['id']]);
                $error = "Trop de tentatives échouées. Compte bloqué pendant 15 minutes.";
            } else {
                $stmtFail = $pdo->prepare("UPDATE users SET failed_attempts = ? WHERE id = ?");
                $stmtFail->execute([$attempts, $user['id']]);
                $error = "Email ou mot de passe incorrect. (Tentative $attempts/5)";
            }
        }
    } else {
        $error = "Email ou mot de passe incorrect.";
    }
} else {
    // Redirection uniquement lors d'un accès GET (pas pendant une soumission de formulaire)
    session_name('FENNEC_ADMIN');
    session_start();
    if (!empty($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'super_admin') {
        session_write_close();
        header('Location: super_admin.php');
        exit;
    }
    session_write_close();

    session_name('FENNEC_GERANT');
    session_start();
    if (!empty($_SESSION['user_id']) && ($_SESSION['role'] ?? '') !== 'super_admin') {
        session_write_close();
        header('Location: admin/accueil.php');
        exit;
    }
    session_write_close();
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23c2410c' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><rect x='3' y='3' width='18' height='18' rx='2' ry='2'></rect><path d='M8 8h.01M16 8h.01M8 16h.01M16 16h.01M12 12h.01'></path></svg>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Connexion - FenneTech — Menu Digital</title>
    <link rel="manifest" href="admin/manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="apple-touch-icon" href="admin/icons/android-chrome-192x192.png">
    <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>
    <div class="login-card">
        <!-- Logo FenneTech -->
        <div style="text-align: center; margin-bottom: 1.5rem;">
            <img src="assets/images/FenneTechLogo.png" alt="FenneTech" style="height: 65px; width: auto; margin: 0 auto;">
        </div>

        <h1>Espace Gérant</h1>

        <?php if($error): ?>
            <div class="error-msg"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Email</label>
                <input type="email" name="email" placeholder="votre@email.com" required autocomplete="off">
            </div>
            <div class="form-group">
                <label>Mot de passe</label>
                <div class="password-wrapper">
                    <input type="password" name="password" id="login-pass" required>
                    <button type="button" class="toggle-password" onclick="togglePassword('login-pass', this)">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    </button>
                </div>
            </div>
            <div style="text-align: center; margin-top: 1rem;">
                <a href="forgot_password.php" style="color: var(--text-gray); font-size: 0.85rem; text-decoration: none;">Mot de passe oublié ?</a>
            </div>
            <button type="submit" class="btn-submit">Se connecter</button>
        </form>
        <div style="text-align: center; margin-top: 1.5rem; font-size: 0.85rem;">
            <span style="color: var(--text-gray);">Nouveau sur FenneTech ?</span>
            <a href="register.php" style="color: var(--brand); font-weight: bold; text-decoration: none;">Créer un compte</a>
        </div>
    </div>

    <script>
        function togglePassword(inputId, iconElement) {
            const input = document.getElementById(inputId);
            if (input.type === "password") {
                input.type = "text";
                iconElement.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';
            } else {
                input.type = "password";
                iconElement.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
            }
        }

        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('admin/service-worker.js')
                    .then(registration => {
                        console.log('ServiceWorker enregistré:', registration.scope);
                    })
                    .catch(error => {
                        console.log('Échec PWA:', error);
                    });
            });
        }
    </script>
</body>
</html>
