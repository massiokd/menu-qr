<?php
require 'config/db.php';
require_once 'config/security.php';
require 'actions/email_helper.php';


$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nom_resto = trim($_POST['nom_resto'] ?? '');
    $telephone = trim($_POST['telephone'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $confirm_email = strtolower(trim($_POST['confirm_email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    // Slug de base dérivé du nom (ex: "Le Comptoir" -> "le-comptoir").
    // Le NOM n'a pas à être unique : plusieurs établissements peuvent s'appeler pareil.
    // Seul le slug (URL publique du menu) doit l'être : on lui ajoutera -2, -3… si besoin.
    $slugBase = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $nom_resto)));
    $slugBase = trim($slugBase, '-');
    if ($slugBase === '') {
        // Nom en arabe (ou sans lettres latines) : on génère un identifiant unique
        $slugBase = 'resto-' . bin2hex(random_bytes(3));
    }

    if (empty($nom_resto) || empty($telephone) || empty($email) || empty($confirm_email) || empty($password)) {
        $error = "Tous les champs sont obligatoires.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "L'adresse email semble invalide. Vérifiez-la bien, le mail de confirmation partira dessus.";
    } elseif ($email !== $confirm_email) {
        $error = "Les deux adresses email ne correspondent pas. Vérifiez‑les bien : c'est dessus que partira le mail d'activation.";
    } elseif (strlen($password) < 8) {
        $error = "Le mot de passe doit contenir au moins 8 caractères.";
    } elseif ($password !== $confirm_password) {
        $error = "Les deux mots de passe ne correspondent pas.";
    } else {
        $pdo = getDB();

        // Seul l'EMAIL doit être unique (le nom, lui, peut être repris par un autre établissement).
        $stmtCheck = $pdo->prepare("SELECT id, email_verified FROM users WHERE email = ?");
        $stmtCheck->execute([$email]);
        $existingUser = $stmtCheck->fetch();

        $ip = client_ip();
        // Comptage atomique : une rafale parallèle ne peut pas dépasser le plafond IP.
        $reg_limited = !rate_limit_try_hit('register:' . $ip, 5, 3600);

        if ($reg_limited) {
            $error = "Trop d'inscriptions depuis votre connexion. Réessayez plus tard.";
        } elseif ($existingUser && $existingUser['email_verified']) {
            $error = "Cet email est déjà utilisé. Connectez-vous, ou utilisez un autre email.";
        } elseif ($existingUser) {
            // Compte créé mais jamais activé (ex : faute de frappe dans l'email) :
            // pas de doublon, on oriente vers la correction / le renvoi du mail.
            $error = "Un compte non activé existe déjà pour cet email. Si l'adresse est fausse ou le mail perdu, <a href=\"resend_verification.php\" style=\"font-weight:700;text-decoration:underline;\">corrigez l'email ou renvoyez le lien d'activation</a>.";
        } else {
            $expirySupported = email_token_expiry_supported($pdo);
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $expires_at = date('Y-m-d 23:59:59', strtotime('+14 days'));

            // Slug unique : base, puis -2, -3… si déjà pris (homonymes, casse, ponctuation…)
            $makeSlug = function ($n) use ($slugBase) {
                if ($n <= 1) return substr($slugBase, 0, 150);
                $suffix = '-' . $n;
                return rtrim(substr($slugBase, 0, 150 - strlen($suffix)), '-') . $suffix;
            };
            $stmtSlug = $pdo->prepare("SELECT 1 FROM restaurants WHERE slug = ?");
            $slugNum = 1;
            $slug = $makeSlug(1);
            while (true) {
                $stmtSlug->execute([$slug]);
                if (!$stmtSlug->fetchColumn()) break;
                $slugNum++;
                $slug = $makeSlug($slugNum);
                if ($slugNum > 999) break;
            }

            // Transaction + envoi du mail ; si un homonyme s'inscrit en même temps et prend
            // le slug entre le contrôle et l'insert (violation 23505), on réessaie avec le suivant.
            for ($attempt = 1; $attempt <= 5 && $error === '' && $success === ''; $attempt++) {
                $pdo->beginTransaction();
                try {
                    // 1. Créer le restaurant (Essai 14 jours) — INACTIF tant que l'email n'est pas vérifié
                    $stmtResto = $pdo->prepare("INSERT INTO restaurants (nom, slug, email, telephone, plan, expires_at, is_active, subscription_status) VALUES (?, ?, ?, ?, 'trial', ?, false, 'active')");
                    $stmtResto->execute([$nom_resto, $slug, $email, $telephone, $expires_at]);
                    $resto_id = $pdo->lastInsertId();

                    // 2. Créer l'utilisateur (inactif jusqu'à la vérification)
                    $token = bin2hex(random_bytes(32));
                    if ($expirySupported) {
                        $stmtUser = $pdo->prepare("INSERT INTO users (restaurant_id, email, password_hash, role, is_active, email_verified, email_token, email_token_expires) VALUES (?, ?, ?, 'gerant', false, false, ?, ?)");
                        $stmtUser->execute([$resto_id, $email, $hash, hash('sha256', $token), date('Y-m-d H:i:s', strtotime('+48 hours'))]);
                    } else {
                        $stmtUser = $pdo->prepare("INSERT INTO users (restaurant_id, email, password_hash, role, is_active, email_verified, email_token) VALUES (?, ?, ?, 'gerant', false, false, ?)");
                        $stmtUser->execute([$resto_id, $email, $hash, hash('sha256', $token)]);
                    }

                    // 3. Envoyer l'email de vérification (commit seulement si Brevo accepte)
                    // Anti-spam par boîte destinataire normalisée (sans « +tag »),
                    // indépendant de l'IP : les variantes « +tag » livrées dans la
                    // même boîte ne permettent plus de contourner l'unicité de l'email.
                    $toParts = explode('@', $email, 2);
                    $canonicalTarget = strtolower(explode('+', $toParts[0] ?? '')[0] . '@' . ($toParts[1] ?? ''));
                    if (!rate_limit_try_hit('register_mail_to:' . $canonicalTarget, 3, 86400)) {
                        $pdo->rollBack();
                        $error = "Trop d'inscriptions pour cette adresse email. Réessayez plus tard.";
                        break;
                    }
                    $verifyLink = "https://menu.fennetech.com/verify.php?token=" . $token;
                    if (sendVerificationEmail($email, $nom_resto, $verifyLink)) {
                        $pdo->commit();
                        $success = "Votre compte a été créé ! Un email d'activation a été envoyé à <strong>" . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') . "</strong>. Vérifiez votre boîte mail (et vos spams) pour l'activer."
                            . "<br>Le lien de votre menu sera : <strong>menu.php?slug=" . htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') . "</strong>"
                            . "<br>Adresse fausse ou mail non reçu ? <a href=\"resend_verification.php\" style=\"font-weight:700;text-decoration:underline;\">Corrigez l'email ou renvoyez le lien</a>.";
                    } else {
                        $pdo->rollBack();
                        $error = "Erreur lors de l'envoi de l'email. Veuillez réessayer.";
                    }
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $isSlugConflict = ($e->getCode() === '23505' && strpos($e->getMessage(), 'restaurants_slug') !== false);
                    if ($isSlugConflict && $attempt < 5) {
                        $slugNum++;
                        $slug = $makeSlug($slugNum);
                        continue;
                    }
                    $error = "Une erreur est survenue lors de la création du compte.";
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $error = "Une erreur est survenue lors de la création du compte.";
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Créer un compte - FenneTech</title>
    <!-- FAVICON QR CODE -->
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    
    <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>
    <div class="login-card" style="max-width: 450px; padding: 2rem;">
        <!-- Logo FenneTech -->
        <div style="text-align: center; margin-bottom: 1rem;">
                        <img src="assets/images/FenneTechLogo.png" alt="FenneTech" style="height: 60px; width: auto; margin: 0 auto;">
        </div>

        <h1 style="font-size: 1.5rem; text-align: center; margin-bottom: 0.5rem;">Créer un compte</h1>
        <p style="text-align: center; font-size: 0.85rem; color: #6b7280; margin-bottom: 1.5rem;">14 jours d'essai gratuit. Sans engagement.</p>
        
        <?php if($error): ?>
            <div class="error-msg"><?= $error ?></div>
        <?php endif; ?>

        <?php if($success): ?>
            <div style="background: #dcfce7; color: #166534; padding: 0.75rem; border-radius: 0.5rem; font-size: 0.875rem; text-align: center; margin-bottom: 1rem; border: 1px solid #bbf7d0;">
                <?= $success ?>
            </div>
        <?php else: ?>
            <form method="POST">
                <div class="form-group">
                    <label>Nom du restaurant</label>
                    <input type="text" name="nom_resto" placeholder="Ex: Pizzeria Chez Paul" required value="<?= htmlspecialchars($_POST['nom_resto'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label>Numéro de téléphone</label>
                    <input type="tel" name="telephone" placeholder="Ex: 0550 12 34 56" required value="<?= htmlspecialchars($_POST['telephone'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label>Email</label>
                    <input type="email" name="email" placeholder="votre@email.com" required value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label>Confirmer l'email</label>
                    <input type="email" name="confirm_email" placeholder="Répétez votre email" required value="<?= htmlspecialchars($_POST['confirm_email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <p style="font-size:0.78rem;color:#6b7280;margin-top:0.35rem;">Le mail d'activation partira sur cette adresse : vérifiez-la bien.</p>
                </div>
                
                <div class="form-group">
                    <label>Mot de passe</label>
                    <div class="password-wrapper">
                        <input type="password" name="password" id="reg-pass" placeholder="Min. 8 caractères" required>
                        <button type="button" class="toggle-password" onclick="togglePassword('reg-pass', this)">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                </div>

                <div class="form-group">
                    <label>Confirmer le mot de passe</label>
                    <div class="password-wrapper">
                        <input type="password" name="confirm_password" id="reg-conf" placeholder="Répétez le mot de passe" required>
                        <button type="button" class="toggle-password" onclick="togglePassword('reg-conf', this)">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn-submit" style="margin-top: 1rem;">Démarrer mon essai gratuit</button>
            </form>
        <?php endif; ?>
        
        <div style="text-align: center; margin-top: 1.5rem;">
            <a href="login.php" style="color: var(--text-gray); font-size: 0.85rem; text-decoration: none;">Déjà un compte ? Se connecter</a>
        </div>
    </div>

    <script>
        function togglePassword(inputId, iconElement) {
            const input = document.getElementById(inputId);
            if (input.type === "password") {
                input.type = "text";
                iconElement.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';
            } else {
                input.type = "password";
                iconElement.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
            }
        }
    </script>
</body>
</html>