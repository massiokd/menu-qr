<?php
// actions/email_helper.php

// Fonction de sécurité pour nettoyer les variables dans les emails
function esc($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function sendEmailBrevo($apiKey, $to, $subject, $html) {
    $senderEmail = "contact@fennetech.com";
    $senderName = "FenneTech";

    if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        error_log('email_helper : destinataire invalide, envoi annulé');
        return false;
    }
    $subject = mb_substr(str_replace(["\r", "\n"], ' ', (string)$subject), 0, 200, 'UTF-8');

    $data = [
        "sender" => [
            "name" => $senderName,
            "email" => $senderEmail
        ],
        "to" => [
            ["email" => $to]
        ],
        "subject" => $subject,
        "htmlContent" => $html
    ];

    $json = json_encode($data);
    if ($json === false) {
        error_log('email_helper : encodage JSON impossible, envoi annulé');
        return false;
    }

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'api-key: ' . $apiKey,
        'Content-Type: application/json',
        'Accept: application/json'
    ]);
    // On ajoute un timeout pour ne pas bloquer le serveur si Brevo est lent
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode != 201 && $httpCode != 200) {
        error_log("BREVO_ERROR ($httpCode): " . $response);
    }

    return $httpCode == 201 || $httpCode == 200;
}

// --- FONCTION DE DESIGN COMMUNE ---
function getEmailTemplate($title, $content, $btnText = '', $btnLink = '') {
    $logoUrl = "https://menu.fennetech.com/assets/images/FenneTechLogo.png";
    
    // On sécurise le titre et le bouton
    $safeTitle = esc($title);

    $buttonHtml = '';
    if (!empty($btnText) && !empty($btnLink) && preg_match('#^https?://#i', trim((string)$btnLink))) {
        $safeBtnText = esc($btnText);
        $safeBtnLink = esc($btnLink);
        $buttonHtml = "
        <table role='presentation' align='center' cellpadding='0' cellspacing='0' border='0' style='margin: 30px auto;'>
          <tr>
            <td bgcolor='#c2410c' style='background-color: #c2410c; border-radius: 8px; padding: 14px 28px;'>
              <a href='{$safeBtnLink}' style='color: #ffffff; text-decoration: none; font-weight: bold; font-size: 15px; display: inline-block;'>{$safeBtnText}</a>
            </td>
          </tr>
        </table>
        <p style='text-align: center; font-size: 13px; color: #9ca3af; margin: 0 0 24px 0;'>Si le bouton ne fonctionne pas, copiez ce lien dans votre navigateur :<br><a href='{$safeBtnLink}' style='color: #c2410c; word-break: break-all;'>{$safeBtnLink}</a></p>";
    }

    return "
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset='UTF-8'>
        <meta name='viewport' content='width=device-width, initial-scale=1.0'>
    </head>
    <body style='margin: 0; padding: 0; background-color: #f9fafb; font-family: Arial, sans-serif;'>
        <table width='100%' border='0' cellspacing='0' cellpadding='0' style='background-color: #f9fafb; padding: 40px 20px;'>
            <tr>
                <td align='center'>
                    <table width='100%' max-width='600' border='0' cellspacing='0' cellpadding='0' style='background-color: #ffffff; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); overflow: hidden; max-width: 600px;'>
                        <!-- HEADER -->
                        <tr>
                            <td align='center' style='padding: 30px 20px; border-bottom: 1px solid #f3f4f6;'>
                                <img src='{$logoUrl}' alt='FenneTech' style='height: 60px; width: auto; max-width: 100%;'>
                            </td>
                        </tr>
                        <!-- CONTENT -->
                        <tr>
                            <td style='padding: 40px 30px; color: #1c1917;'>
                                <h2 style='margin: 0 0 20px 0; font-size: 22px; color: #1c1917;'>{$safeTitle}</h2>
                                <div style='font-size: 16px; line-height: 1.6; color: #4b5563;'>
                                    {$content}
                                </div>
                                {$buttonHtml}
                            </td>
                        </tr>
                        <!-- FOOTER -->
                        <tr>
                            <td align='center' style='padding: 20px; background-color: #f9fafb; border-top: 1px solid #f3f4f6; font-size: 12px; color: #9ca3af;'>
                                <p style='margin: 0 0 5px 0;'>© " . date('Y') . " FenneTech. Tous droits réservés.</p>
                                <p style='margin: 0;'>L'innovation digitale au service des établissements de restauration algériens.</p>
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </body>
    </html>
    ";
}

// 1. Email de réinitialisation de mot de passe
function sendResetEmail($toEmail, $restoName, $resetLink) {
    $apiKey = getenv('BREVO_API_KEY');
    if (!$apiKey) return false;

    $safeResto = esc($restoName);
    $title = "Réinitialisation de mot de passe";
    $content = "
        <p>Bonjour,</p>
        <p>Vous avez demandé à réinitialiser le mot de passe de votre compte pour l'établissement <strong>{$safeResto}</strong>.</p>
        <p>Cliquez sur le bouton ci-dessous pour choisir un nouveau mot de passe. Ce lien expirera dans 1 heure.</p>
        <p style='font-size: 13px; color: #9ca3af; margin-top: 20px;'>Si vous n'êtes pas à l'origine de cette demande, vous pouvez ignorer cet email en toute sécurité.</p>
    ";

    $html = getEmailTemplate($title, $content, "Choisir un nouveau mot de passe", $resetLink);
    return sendEmailBrevo($apiKey, $toEmail, $title, $html);
}

// 2. Alerte de sécurité (anti-phishing)
function sendSecurityAlert($toEmail, $restoName) {
    $apiKey = getenv('BREVO_API_KEY');
    if (!$apiKey) return false;

    $safeResto = esc($restoName);
    $title = "Alerte de sécurité";
    $content = "
        <p>Bonjour,</p>
        <p>Une demande de réinitialisation de mot de passe a été effectuée pour le compte de l'établissement <strong>{$safeResto}</strong>.</p>
        <p>Si vous êtes à l'origine de cette demande, vous pouvez ignorer cet email et utiliser le lien reçu séparément.</p>
        <p style='color: #dc2626; font-weight: bold;'>Si vous n'avez rien demandé, quelqu'un essaie peut-être d'accéder à votre compte. Contactez-nous immédiatement.</p>
    ";

    $html = getEmailTemplate($title, $content);
    return sendEmailBrevo($apiKey, $toEmail, $title, $html);
}

// 3. Abonnement expire bientôt
function sendExpiringSoonEmail($toEmail, $restoName, $daysLeft, $expiryDate) {
    $apiKey = getenv('BREVO_API_KEY');
    if (!$apiKey) return false;

    $safeResto = esc($restoName);
    $safeDays = esc($daysLeft);
    $safeDate = esc($expiryDate);

    $title = "Votre abonnement expire bientôt";
    $content = "
        <p>Bonjour,</p>
        <p>L'abonnement de votre établissement <strong>{$safeResto}</strong> expire dans <strong>{$safeDays} jours</strong> (le {$safeDate}).</p>
        <p>Pour éviter que votre menu ne devienne inaccessible à vos clients, nous vous invitons à renouveler votre abonnement dès maintenant.</p>
    ";

    $html = getEmailTemplate($title, $content, "Se connecter pour renouveler", "https://menu.fennetech.com/admin/subscription.php");
    return sendEmailBrevo($apiKey, $toEmail, $title, $html);
}

// 4. Abonnement expiré
function sendExpiredEmail($toEmail, $restoName) {
    $apiKey = getenv('BREVO_API_KEY');
    if (!$apiKey) return false;

    $safeResto = esc($restoName);
    $title = "Votre abonnement a expiré";
    $content = "
        <p>Bonjour,</p>
        <p>L'abonnement de votre établissement <strong>{$safeResto}</strong> a expiré.</p>
        <p>Votre menu n'est plus accessible par vos clients pour le moment. Pour le réactiver et retrouver vos statistiques, veuillez régulariser votre situation.</p>
    ";

    $html = getEmailTemplate($title, $content, "Réactiver mon compte", "https://menu.fennetech.com/admin/subscription.php");
    return sendEmailBrevo($apiKey, $toEmail, $title, $html);
}

// 5. Paiement validé + BON de paiement (reçu simple, sans moyen de paiement).
//    Le paramètre $invoiceNumber reçoit désormais le numéro du bon (BON-AAAA-NNNN) quand il est émis.
function sendPaymentConfirmedEmail(
    $toEmail,
    $restoName,
    $plan,
    $expiryDate,
    $amount = null,
    $reference = '',
    $paymentDate = null,
    $receiptUrl = '',
    $invoiceNumber = null
) {
    $apiKey = getenv('BREVO_API_KEY');
    if (!$apiKey) return false;

    $dateStr = esc($paymentDate ?: date('d/m/Y'));
    $refStr = $reference ? esc($reference) : 'N/A';
    $amountStr = ($amount !== null && $amount !== '')
        ? number_format((float)$amount, 0, ',', ' ') . ' DZD'
        : 'Selon formule';

    $safeResto = esc($restoName);
    $safePlan  = esc($plan);
    $safeExp   = esc($expiryDate);
    $isBonLink = is_string($receiptUrl) && strpos($receiptUrl, 'type=bon') !== false;
    if ($invoiceNumber) {
        $invTitle = (strpos((string)$invoiceNumber, 'BON-') === 0 ? 'BON DE PAIEMENT N° ' : 'FACTURE N° ') . esc($invoiceNumber);
    } else {
        $invTitle = 'BON DE PAIEMENT';
    }

    $receiptBox = "
        <div style='background:#f9fafb; border:1px solid #e5e7eb; border-radius:10px; padding:18px; margin:20px 0; font-size:14px; color:#1c1917;'>
            <div style='font-weight:bold; font-size:15px; margin-bottom:10px; color:#c2410c;'>{$invTitle}</div>
            <p style='margin:4px 0;'><strong>Émetteur :</strong> FenneTech (OUAKED Massinissa, auto-entrepreneur)</p>
            <p style='margin:4px 0;'><strong>Client / Établissement :</strong> {$safeResto}</p>
            <p style='margin:4px 0;'><strong>Date du paiement :</strong> {$dateStr}</p>
            <p style='margin:4px 0;'><strong>Référence :</strong> {$refStr}</p>
            <p style='margin:4px 0;'><strong>Formule :</strong> {$safePlan} (valide jusqu'au {$safeExp})</p>
            <p style='margin:8px 0 0 0; font-size:15px;'><strong>Montant payé :</strong> {$amountStr}</p>
        </div>
    ";

    $title = "Votre paiement a été validé";
    $content = "
        <p>Bonjour,</p>
        <p>Nous avons le plaisir de vous informer que le paiement pour votre établissement <strong>{$safeResto}</strong> a bien été validé.</p>
        <p>Votre abonnement <strong>{$safePlan}</strong> est maintenant actif jusqu'au <strong>{$safeExp}</strong>.</p>
        {$receiptBox}
        <p>Merci pour votre confiance.</p>
    ";

    if (!empty($receiptUrl)) {
        $btnText = $isBonLink ? "Télécharger / Imprimer le bon" : "Télécharger / Imprimer la facture";
        $btnLink = $receiptUrl;
    } else {
        $btnText = "Accéder à mon menu";
        $btnLink = "https://menu.fennetech.com/admin/admin.php";
    }

    $html = getEmailTemplate($title, $content, $btnText, $btnLink);
    return sendEmailBrevo($apiKey, $toEmail, $title, $html);
}

// 5bis. Facture créée manuellement par le super-admin, envoyée au gérant à sa demande uniquement.
function sendInvoiceEmail($toEmail, $restoName, $invoiceNumber, $amount, $paymentDate, $receiptUrl) {
    $apiKey = getenv('BREVO_API_KEY');
    if (!$apiKey) return false;

    $seller = [];
    $sellerFile = __DIR__ . '/../config/seller.php';
    if (is_file($sellerFile)) {
        $loaded = require $sellerFile;
        if (is_array($loaded)) $seller = $loaded;
    }
    $nif = (string)($seller['nif'] ?? '');

    $safeResto = esc($restoName);
    $safeNum   = esc($invoiceNumber);
    $amountStr = number_format((float)$amount, 0, ',', ' ') . ' DZD';
    $dateStr   = $paymentDate ?: date('d/m/Y');
    $nifLine   = $nif !== '' ? (' — NIF : <strong>' . esc($nif) . '</strong>') : '';

    $title = "Votre facture FenneTech N° " . (string)$invoiceNumber;
    $content = "
        <p>Bonjour,</p>
        <p>Vous trouverez ci-dessous votre facture FenneTech pour votre établissement <strong>{$safeResto}</strong>.</p>
        <div style='background:#f9fafb; border:1px solid #e5e7eb; border-radius:10px; padding:18px; margin:20px 0; font-size:14px; color:#1c1917;'>
            <div style='font-weight:bold; font-size:15px; margin-bottom:10px; color:#c2410c;'>FACTURE N° {$safeNum}</div>
            <p style='margin:4px 0;'><strong>Émetteur :</strong> FenneTech (OUAKED Massinissa, auto-entrepreneur){$nifLine}</p>
            <p style='margin:4px 0;'><strong>Client / Établissement :</strong> {$safeResto}</p>
            <p style='margin:4px 0;'><strong>Date du paiement :</strong> {$dateStr}</p>
            <p style='margin:8px 0 0 0; font-size:15px;'><strong>Montant :</strong> {$amountStr}</p>
        </div>
        <p>Merci pour votre confiance.</p>
    ";

    $btnText = !empty($receiptUrl) ? "Télécharger / Imprimer la facture" : "Accéder à mon menu";
    $btnLink = !empty($receiptUrl) ? $receiptUrl : "https://menu.fennetech.com/admin/admin.php";

    $html = getEmailTemplate($title, $content, $btnText, $btnLink);
    return sendEmailBrevo($apiKey, $toEmail, $title, $html);
}

// 6. Confirmation de création de compte
function sendVerificationEmail($toEmail, $restoName, $verifyLink) {
    $apiKey = getenv('BREVO_API_KEY');
    if (!$apiKey) return false;

    $safeResto = esc($restoName);
    $title = "Bienvenue sur FenneTech";
    $content = "
        <p>Bonjour,</p>
        <p>Votre compte pour l'établissement <strong>{$safeResto}</strong> a bien été créé.</p>
        <p>Pour activer votre compte et commencer à configurer votre menu digital, veuillez cliquer sur le bouton ci-dessous :</p>
    ";

    $html = getEmailTemplate($title, $content, "Activer mon compte", $verifyLink);
    return sendEmailBrevo($apiKey, $toEmail, $title, $html);
}
?>