<?php
require 'config/db.php';
require_once 'config/security.php';
require 'actions/email_helper.php';

// Page de secours pour un compte créé mais jamais activé :
// - renvoi du lien d'activation (mail perdu / spams)
// - correction de l'email saisi à l'inscription (faute de frappe)
//
// Sécurité : l'accès exige le MOT DE PASSE du compte. Identification par l'email
// saisi à l'inscription (même faux) ou, en repli, par le nom exact de l'établissement.
// Le compte reste inactif tant que le lien envoyé à la NOUVELLE adresse n'est pas cliqué.

$message = '';
$messageType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $emailSaisi = strtolower(trim($_POST['email'] ?? ''));
    $nomResto = trim($_POST['nom_resto'] ?? '');
    $password = $_POST['password'] ?? '';
    $newEmail = strtolower(trim($_POST['new_email'] ?? ''));
    $confirmNewEmail = strtolower(trim($_POST['confirm_new_email'] ?? ''));

    $pdo = getDB();
    $ip = client_ip();
    $idKey = $emailSaisi !== '' ? $emailSaisi : ('nom:' . strtolower($nomResto));
    $ipLimited = rate_limit_count('resend_verify:' . $ip, 3600) >= 5;
    $acctLimited = rate_limit_count('resend_acct:' . $ip . ':' . sha1($idKey), 900) >= 5;

    if ($password === '') {
        $message = "Saisissez le mot de passe du compte pour continuer.";
        $messageType = "error";
    } elseif ($emailSaisi === '' && $nomResto === '') {
        $message = "Indiquez l'email utilisé à l'inscription, ou le nom exact de l'établissement.";
        $messageType = "error";
    } elseif (($newEmail === '') !== ($confirmNewEmail === '') || ($newEmail !== '' && (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || $newEmail !== $confirmNewEmail))) {
        $message = "Le nouvel email est invalide, ou les deux saisies ne correspondent pas (remplissez les deux ou aucun).";
        $messageType = "error";
    } elseif ($ipLimited || $acctLimited) {
        $message = "Trop de tentatives depuis votre connexion. Réessayez plus tard.";
        $messageType = "error";
    } else {
        if (!$ipLimited) rate_limit_hit_if_below('resend_verify:' . $ip, 5, 3600);

        // Retrouve le compte non activé visé : email d'abord (même politique de
        // verrouillage qu'au login), repli par nom ensuite si l'email ne donne rien.
        $account = null;
        $locked = false;
        $triedIds = [];

        if ($emailSaisi !== '') {
            $stmt = $pdo->prepare("SELECT u.id, u.email, u.password_hash, u.restaurant_id, u.failed_attempts, u.lockout_until, r.nom AS resto_nom FROM users u JOIN restaurants r ON r.id = u.restaurant_id WHERE LOWER(u.email) = ? AND u.role = 'gerant' AND u.email_verified = false AND u.is_active = false LIMIT 1");
            $stmt->execute([$emailSaisi]);
            $candidate = $stmt->fetch();
            if ($candidate) {
                $triedIds[] = (int)$candidate['id'];
                $lockoutTs = !empty($candidate['lockout_until']) ? strtotime((string)$candidate['lockout_until']) : false;
                if ($lockoutTs !== false && $lockoutTs > time()) {
                    $locked = true;
                } elseif (password_verify($password, $candidate['password_hash'])) {
                    $account = $candidate;
                } else {
                    // Incrément atomique (même politique qu'au login)
                    $pdo->prepare("UPDATE users SET failed_attempts = COALESCE(failed_attempts, 0) + 1, lockout_until = CASE WHEN COALESCE(failed_attempts, 0) + 1 >= 20 THEN ?::timestamp ELSE lockout_until END WHERE id = ?")
                        ->execute([date('Y-m-d H:i:s', strtotime('+15 minutes')), $candidate['id']]);
                }
            }
        }

        if (!$account && !$locked && $nomResto !== '') {
            // Repli par nom : plusieurs établissements peuvent porter le même nom,
            // on teste le mot de passe sur les candidats non activés (plafonné à 5,
            // comptes verrouillés exclus, candidat déjà testé par email exclu).
            $stmt = $pdo->prepare("SELECT u.id, u.email, u.password_hash, u.restaurant_id, u.lockout_until, r.nom AS resto_nom FROM users u JOIN restaurants r ON r.id = u.restaurant_id WHERE LOWER(r.nom) = LOWER(?) AND u.role = 'gerant' AND u.email_verified = false AND u.is_active = false ORDER BY u.id ASC LIMIT 5");
            $stmt->execute([$nomResto]);
            $nomTriedIds = [];
            foreach ($stmt->fetchAll() as $candidate) {
                if (in_array((int)$candidate['id'], $triedIds, true)) continue;
                $lockoutTs = !empty($candidate['lockout_until']) ? strtotime((string)$candidate['lockout_until']) : false;
                if ($lockoutTs !== false && $lockoutTs > time()) continue;
                if (password_verify($password, $candidate['password_hash'])) {
                    $account = $candidate;
                    break;
                }
                $nomTriedIds[] = (int)$candidate['id'];
            }
            // Échec sur tous les candidats par nom : verrouillage par compte,
            // comme le chemin email (les homonymes précédents ne sont pénalisés
            // que si le mot de passe ne correspond à aucun candidat).
            if (!$account && $nomTriedIds !== []) {
                $stmtFail = $pdo->prepare("UPDATE users SET failed_attempts = COALESCE(failed_attempts, 0) + 1, lockout_until = CASE WHEN COALESCE(failed_attempts, 0) + 1 >= 20 THEN ?::timestamp ELSE lockout_until END WHERE id = ?");
                foreach ($nomTriedIds as $failedId) {
                    $stmtFail->execute([date('Y-m-d H:i:s', strtotime('+15 minutes')), $failedId]);
                }
            }
        }

        if ($locked) {
            rate_limit_hit_if_below('resend_acct:' . $ip . ':' . sha1($idKey), 5, 900);
            $message = "Trop de tentatives sur ce compte. Réessayez plus tard.";
            $messageType = "error";
        } elseif (!$account) {
            rate_limit_hit_if_below('resend_acct:' . $ip . ':' . sha1($idKey), 5, 900);
            // Message neutre : ne confirme ni l'existence du compte, ni le bon mot de passe
            $message = "Si un compte non activé correspond à ces informations, un email de vérification vient d'être envoyé à l'adresse du compte.";
            $messageType = "success";
        } else {
            rate_limit_hit_if_below('resend_acct:' . $ip . ':' . sha1($idKey), 5, 900);
            $targetEmail = $newEmail !== '' ? $newEmail : $account['email'];

            if ($targetEmail !== $account['email']) {
                $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE email = ?");
                $stmtCheck->execute([$targetEmail]);
                if ($stmtCheck->fetch()) {
                    $message = "Ce nouvel email est déjà utilisé par un compte. Connectez-vous avec, ou choisissez-en un autre.";
                    $messageType = "error";
                }
            }

            if ($message === '') {
                // 🛡️ Anti-spam par compte ET par destinataire, indépendant de l'IP :
                // cooldown 60 s/compte, 5 envois/h/compte, 3/h et 10/jour par
                // boîte destinataire normalisée (sans suffixe « +tag »).
                // Le cooldown atomique sérialise les requêtes parallèles du même compte.
                $toParts = explode('@', $targetEmail, 2);
                $canonicalTarget = strtolower(explode('+', $toParts[0] ?? '')[0] . '@' . ($toParts[1] ?? ''));
                $mailLimited = !rate_limit_try_hit('verify_mail_cd:' . $account['id'], 1, 60)
                    || rate_limit_count('verify_mail_acct:' . $account['id'], 3600) >= 5
                    || rate_limit_count('verify_mail_to_h:' . $canonicalTarget, 3600) >= 3
                    || rate_limit_count('verify_mail_to_d:' . $canonicalTarget, 86400) >= 10
                    || !rate_limit_try_hit('verify_mail_acct:' . $account['id'], 5, 3600)
                    || !rate_limit_try_hit('verify_mail_to_h:' . $canonicalTarget, 3, 3600)
                    || !rate_limit_try_hit('verify_mail_to_d:' . $canonicalTarget, 10, 86400);
                if ($mailLimited) {
                    $message = "Trop de demandes pour cet email. Réessayez dans quelques instants.";
                    $messageType = "error";
                }
            }

            if ($message === '') {
                $expirySupported = email_token_expiry_supported($pdo);
                $token = bin2hex(random_bytes(32));
                $verifyLink = "https://menu.fennetech.com/verify.php?token=" . $token;

                $pdo->beginTransaction();
                try {
                    if ($targetEmail !== $account['email']) {
                        // L'email de l'établissement suit celui de connexion (pattern update_email.php)
                        $pdo->prepare("UPDATE users SET email = ? WHERE id = ?")->execute([$targetEmail, $account['id']]);
                        $pdo->prepare("UPDATE restaurants SET email = ? WHERE id = ?")->execute([$targetEmail, $account['restaurant_id']]);
                    }
                    $setToken = $expirySupported
                        ? "email_token = ?, email_token_expires = ?, is_active = false, email_verified = false, failed_attempts = 0, lockout_until = NULL"
                        : "email_token = ?, is_active = false, email_verified = false, failed_attempts = 0, lockout_until = NULL";
                    $stmtToken = $pdo->prepare("UPDATE users SET " . $setToken . " WHERE id = ? AND email_verified = false");
                    if ($expirySupported) {
                        $stmtToken->execute([hash('sha256', $token), date('Y-m-d H:i:s', strtotime('+48 hours')), $account['id']]);
                    } else {
                        $stmtToken->execute([hash('sha256', $token), $account['id']]);
                    }
                    if ($stmtToken->rowCount() === 0) {
                        // Le compte vient d'être vérifié entre-temps : tout annuler plutôt
                        // que d'envoyer un lien jamais stocké (et désactiver un resto actif)
                        throw new Exception('token_update_race');
                    }
                    // Le compte n'a jamais été activé : l'essai repart de 14 jours à partir de maintenant
                    $pdo->prepare("UPDATE restaurants SET expires_at = ?, is_active = false WHERE id = ?")
                        ->execute([date('Y-m-d 23:59:59', strtotime('+14 days')), $account['restaurant_id']]);

                    if (sendVerificationEmail($targetEmail, $account['resto_nom'], $verifyLink)) {
                        $pdo->commit();
                        $message = "Un nouvel email d'activation a été envoyé à <strong>" . htmlspecialchars($targetEmail, ENT_QUOTES, 'UTF-8') . "</strong>. Cliquez sur le lien dans ce mail pour activer votre compte (vérifiez aussi vos spams).";
                        $messageType = "success";
                    } else {
                        $pdo->rollBack();
                        $message = "Erreur technique lors de l'envoi de l'email. Réessayez dans quelques instants.";
                        $messageType = "error";
                    }
                } catch (PDOException $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $message = ($e->getCode() === '23505')
                        ? "Ce nouvel email est déjà utilisé par un compte. Choisissez-en un autre."
                        : "Une erreur est survenue. Réessayez dans quelques instants.";
                    $messageType = "error";
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $message = "Une erreur est survenue. Réessayez dans quelques instants.";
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Email d'activation - FenneTech</title>
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    <link rel="stylesheet" href="assets/css/login.css">
</head>
<body>
    <div class="login-card" style="max-width: 450px; padding: 2rem;">
        <div style="text-align: center; margin-bottom: 1rem;">
            <img src="assets/images/FenneTechLogo.png" alt="FenneTech" style="height: 60px; width: auto; margin: 0 auto;">
        </div>

        <h1 style="font-size: 1.5rem; text-align: center; margin-bottom: 0.5rem;">Activer mon compte</h1>
        <p style="text-align:center; font-size: 0.85rem; color: #6b7280; margin-bottom: 1.5rem;">Vous n'avez pas reçu le mail d'activation, ou l'adresse saisie à l'inscription était fausse ? Renvoyez-le, ou corrigez l'adresse.</p>

        <?php if($message): ?>
            <div class="error-msg" style="background: <?= $messageType === 'success' ? '#dcfce7' : '#fee2e2' ?>; color: <?= $messageType === 'success' ? '#166534' : '#991b1b' ?>; border-color: <?= $messageType === 'success' ? '#bbf7d0' : '#fecaca' ?>;">
                <?= $message ?>
            </div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Email utilisé lors de l'inscription</label>
                <input type="email" name="email" placeholder="votre@email.com (même si incorrecte)" value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label>Nom exact de l'établissement (si vous ne connaissez plus l'email saisi)</label>
                <input type="text" name="nom_resto" placeholder="Ex: Pizzeria Chez Paul" value="<?= htmlspecialchars($_POST['nom_resto'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label>Mot de passe du compte</label>
                <div class="password-wrapper">
                    <input type="password" name="password" id="resend-pass" required>
                    <button type="button" class="toggle-password" onclick="togglePassword('resend-pass', this)">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    </button>
                </div>
            </div>
            <div class="form-group">
                <label>Nouvel email (si l'ancien est faux — sinon laissez vide)</label>
                <input type="email" name="new_email" placeholder="La bonne adresse email" value="<?= htmlspecialchars($_POST['new_email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label>Confirmer le nouvel email</label>
                <input type="email" name="confirm_new_email" placeholder="Répétez la bonne adresse" value="<?= htmlspecialchars($_POST['confirm_new_email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <button type="submit" class="btn-submit" style="margin-top: 1rem;">Renvoyer / corriger l'email d'activation</button>
        </form>

        <a href="<?= htmlspecialchars(fennec_whatsapp_url("Bonjour, je n'arrive pas à activer mon compte FenneTech : je n'ai pas reçu l'email d'activation"), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" style="display:flex;align-items:center;justify-content:center;gap:0.5rem;background:#25D366;color:#fff;font-weight:700;font-size:1rem;padding:0.9rem 1rem;border-radius:0.7rem;text-decoration:none;margin-top:1rem;box-shadow:0 10px 20px -8px rgba(37,211,102,.5);">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path></svg>
            Besoin d'aide ? Écrivez-nous sur WhatsApp
        </a>

        <div style="text-align: center; margin-top: 1.5rem;">
            <a href="login.php" style="color: var(--text-gray); font-size: 0.85rem;">Retour à la connexion</a>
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
