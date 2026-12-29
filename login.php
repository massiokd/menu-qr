<?php
require 'config/db.php';
require_once 'config/security.php';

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
$showSecondCodeForm = false;
$showResendLink = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $ip = client_ip();
    $ip_blocked = rate_limit_count('login:' . $ip, 900) >= 15;

    if ($ip_blocked) {
        $error = "Trop de tentatives depuis votre connexion. Réessayez dans quelques minutes.";
    }
    // Cas A : retour vers l'écran normal de connexion
    elseif (isset($_POST['cancel_second_code'])) {
        session_name('FENNEC_ADMIN');
        session_start();
        unset($_SESSION['pending_super_admin_id'], $_SESSION['super_admin_2fa_verified']);
        session_write_close();
    }
    // Cas B : soumission du 2e code texte pour le Super Admin
    elseif (isset($_POST['second_code'])) {
        $codeSaisi = trim((string)($_POST['second_code'] ?? ''));

        session_name('FENNEC_ADMIN');
        session_start();
        $pendingId = (int)($_SESSION['pending_super_admin_id'] ?? 0);

        if ($pendingId > 0) {
            $stmtUser = $pdo->prepare("SELECT * FROM users WHERE id = ? AND is_active = true LIMIT 1");
            $stmtUser->execute([$pendingId]);
            $adminUser = $stmtUser->fetch();

            $stmtHash = $pdo->prepare("SELECT value FROM app_settings WHERE key = 'super_admin_code_hash' LIMIT 1");
            $stmtHash->execute();
            $storedHash = (string)($stmtHash->fetchColumn() ?? '');

            if ($adminUser && $adminUser['role'] === 'super_admin') {
                $lockoutTs = !empty($adminUser['lockout_until']) ? strtotime((string)$adminUser['lockout_until']) : false;
                if ($lockoutTs !== false && $lockoutTs > time()) {
                    $error = "Email ou mot de passe incorrect, ou compte temporairement bloqué. Réessayez plus tard.";
                    $showSecondCodeForm = true;
                } elseif (rate_limit_count('2fa:' . $adminUser['id'], 900) >= 5) {
                    $error = "Trop de tentatives. Réessayez dans quelques minutes.";
                    $showSecondCodeForm = true;
                } elseif ($storedHash !== '' && password_verify($codeSaisi, $storedHash)) {
                    $stmtReset = $pdo->prepare("UPDATE users SET failed_attempts = 0, lockout_until = NULL WHERE id = ?");
                    $stmtReset->execute([$adminUser['id']]);

                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int)$adminUser['id'];
                    $_SESSION['restaurant_id'] = $adminUser['restaurant_id'];
                    $_SESSION['role'] = 'super_admin';
                    $_SESSION['super_admin_2fa_verified'] = true;
                    unset($_SESSION['pending_super_admin_id']);
                    session_write_close();

                    header('Location: super_admin.php');
                    exit;
                } else {
                    rate_limit_hit_if_below('2fa:' . $adminUser['id'], 5, 900);
                    rate_limit_hit_if_below('login:' . $ip, 15, 900);
                    // Incrément atomique en base (plus de lecture +1 concurrente perdue)
                    $stmtFail = $pdo->prepare("UPDATE users SET failed_attempts = COALESCE(failed_attempts, 0) + 1, lockout_until = CASE WHEN COALESCE(failed_attempts, 0) + 1 >= 5 THEN ?::timestamp ELSE lockout_until END WHERE id = ? RETURNING failed_attempts");
                    $stmtFail->execute([date('Y-m-d H:i:s', strtotime('+15 minutes')), $adminUser['id']]);
                    $attempts = (int)$stmtFail->fetchColumn();
                    if ($attempts >= 5) {
                        $error = "Trop de tentatives échouées. Compte bloqué pendant 15 minutes.";
                    } else {
                        $error = "Deuxième code incorrect. (Tentative $attempts/5)";
                    }
                    $showSecondCodeForm = true;
                }
            } else {
                unset($_SESSION['pending_super_admin_id'], $_SESSION['super_admin_2fa_verified']);
                $error = "Session invalide, reconnectez-vous.";
            }
        } else {
            $error = "Session expirée, reconnectez-vous.";
        }
        session_write_close();
    }
    // Cas C : connexion standard (email + mot de passe)
    else {
        $email = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        // Comptes inactifs inclus : on doit pouvoir dire « pas encore activé » après mot de passe correct
        $stmt = $pdo->prepare("SELECT * FROM users WHERE LOWER(email) = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        $acct_key = 'acct:' . $ip . ':' . sha1($email);

        if (rate_limit_count($acct_key, 900) >= 5) {
            $error = "Email ou mot de passe incorrect, ou compte temporairement bloqué. Réessayez plus tard.";
        } elseif ($user) {
            $lockoutTs = !empty($user['lockout_until']) ? strtotime((string)$user['lockout_until']) : false;
            if ($lockoutTs !== false && $lockoutTs > time()) {
                $error = "Email ou mot de passe incorrect, ou compte temporairement bloqué. Réessayez plus tard.";
            } elseif (password_verify($password, $user['password_hash'])) {
                // Migration transparente des anciens hashes vers le coût actuel
                if (password_needs_rehash((string)$user['password_hash'], PASSWORD_DEFAULT)) {
                    $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
                        ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                }
                // Compte gérant jamais activé (email non confirmé) : pas de session, on propose la correction/renvoi.
                // N'affiché qu'après mot de passe correct, pour ne rien révéler à un tiers.
                if ($user['role'] === 'gerant' && empty($user['email_verified']) && empty($user['is_active'])) {
                    $error = "Ce compte n'est pas encore activé. Vérifiez votre boîte mail, ou corrigez l'adresse si elle était fausse.";
                    $showResendLink = true;
                } elseif (empty($user['is_active'])) {
                    // Compte désactivé (hors cas « jamais activé » ci-dessus) : erreur générique, comme avant
                    $error = "Email ou mot de passe incorrect.";
                } elseif ($user['role'] === 'super_admin') {
                    // Le super admin garde son compteur jusqu'à la validation du 2e code (sinon contournement possible)
                    session_name('FENNEC_ADMIN');
                    session_start();
                    session_regenerate_id(true);
                    $_SESSION['pending_super_admin_id'] = (int)$user['id'];
                    $_SESSION['super_admin_2fa_verified'] = false;
                    session_write_close();

                    $showSecondCodeForm = true;
                } else {
                    $stmtReset = $pdo->prepare("UPDATE users SET failed_attempts = 0, lockout_until = NULL WHERE id = ?");
                    $stmtReset->execute([$user['id']]);

                    session_name('FENNEC_GERANT');
                    session_start();
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = (int)$user['id'];
                    $_SESSION['restaurant_id'] = $user['restaurant_id'];
                    $_SESSION['role'] = $user['role'];
                    session_write_close();

                    header('Location: admin/accueil.php');
                    exit;
                }
            } else {
                rate_limit_hit_if_below('login:' . $ip, 15, 900);
                rate_limit_hit_if_below($acct_key, 5, 900);
                // Incrément atomique en base (plus de lecture +1 concurrente perdue)
                $stmtFail = $pdo->prepare("UPDATE users SET failed_attempts = COALESCE(failed_attempts, 0) + 1, lockout_until = CASE WHEN COALESCE(failed_attempts, 0) + 1 >= 20 THEN ?::timestamp ELSE lockout_until END WHERE id = ? RETURNING failed_attempts");
                $stmtFail->execute([date('Y-m-d H:i:s', strtotime('+15 minutes')), $user['id']]);
                $attempts = (int)$stmtFail->fetchColumn();
                if ($attempts >= 20) {
                    $error = "Email ou mot de passe incorrect, ou compte temporairement bloqué. Réessayez plus tard.";
                } else {
                    $error = "Email ou mot de passe incorrect.";
                }
            }
        } else {
            rate_limit_hit_if_below('login:' . $ip, 15, 900);
            rate_limit_hit_if_below($acct_key, 5, 900);
            $error = "Email ou mot de passe incorrect.";
        }
    }
} else {
    // Redirection uniquement lors d'un accès GET
    session_name('FENNEC_ADMIN');
    session_start();
    if (
        !empty($_SESSION['user_id'])
        && ($_SESSION['role'] ?? '') === 'super_admin'
        && !empty($_SESSION['super_admin_2fa_verified'])
    ) {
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
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Connexion - FenneTech — Menu Digital</title>
    <link rel="manifest" href="admin/manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>
    <div class="login-card">
        <!-- Logo FenneTech -->
        <div style="text-align: center; margin-bottom: 1.5rem;">
            <img src="assets/images/FenneTechLogo.png" alt="FenneTech" style="height: 65px; width: auto; margin: 0 auto;">
        </div>

        <h1><?= $showSecondCodeForm ? 'Double Vérification Admin' : 'Espace Gérant' ?></h1>

        <?php if ($error): ?>
            <div class="error-msg"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php if ($showResendLink): ?>
                <p style="text-align:center;font-size:0.85rem;margin-top:-0.35rem;margin-bottom:1rem;"><a href="resend_verification.php" style="color:var(--brand);font-weight:700;">Corriger mon email / renvoyer l'activation</a></p>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($showSecondCodeForm): ?>
            <form method="POST">
                <div class="form-group">
                    <label>Code de sécurité Super Admin</label>
                    <div class="password-wrapper">
                        <input type="password" name="second_code" id="second-code-input" placeholder="Saisissez votre code texte" required autocomplete="off" autofocus>
                        <button type="button" class="toggle-password" onclick="togglePassword('second-code-input', this)">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                </div>
                <button type="submit" class="btn-submit">Valider et accéder</button>
            </form>
            <form method="POST" style="margin-top: 0.75rem;">
                <button type="submit" name="cancel_second_code" value="1" style="width: 100%; background: transparent; border: none; color: var(--text-gray); font-size: 0.85rem; cursor: pointer; text-decoration: underline;">
                    Revenir à l'écran de connexion
                </button>
            </form>
        <?php else: ?>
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
                    <span style="color: var(--text-gray); font-size: 0.85rem;"> · </span>
                    <a href="resend_verification.php" style="color: var(--text-gray); font-size: 0.85rem; text-decoration: none;">Email d'activation non reçu ?</a>
                </div>
                <button type="submit" class="btn-submit">Se connecter</button>
            </form>
            <div style="text-align: center; margin-top: 1.5rem; font-size: 0.85rem;">
                <span style="color: var(--text-gray);">Nouveau sur FenneTech ?</span>
                <a href="register.php" style="color: var(--brand); font-weight: bold; text-decoration: none;">Créer un compte</a>
            </div>
        <?php endif; ?>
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
