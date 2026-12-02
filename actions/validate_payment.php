<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require 'email_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    die("Non autorisé");
}

$payment_id = (int)($_GET['id'] ?? 0);
$pdo = getDB();

// 1. On récupère le paiement
$stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND statut = 'en_attente'");
$stmt->execute([$payment_id]);
$payment = $stmt->fetch();

if ($payment) {
    // Récupération dynamique des tarifs depuis app_settings
    $stmtSettings = $pdo->query("SELECT key, value FROM app_settings");
    $settings = [];
    while ($row = $stmtSettings->fetch()) {
        $settings[$row['key']] = (float)$row['value'];
    }

    $prix = [
        'monthly'  => $settings['price_monthly'] ?? 900,
        '3_months' => $settings['price_3_months'] ?? 2400,
        'yearly'   => $settings['price_yearly'] ?? 8400,
        'lifetime' => $settings['price_lifetime'] ?? 14900,
    ];

    $plan = $payment['plan'];
    if (!isset($prix[$plan]) || (float)$payment['montant'] != (float)$prix[$plan]) {
        die("Erreur critique : Le montant du paiement ne correspond pas au plan sélectionné. Paiement bloqué.");
    }

    $resto_id = (int)$payment['restaurant_id'];

    // 2. Date d'expiration actuelle du restaurant
    $stmtCurrent = $pdo->prepare("SELECT expires_at FROM restaurants WHERE id = ?");
    $stmtCurrent->execute([$resto_id]);
    $current_expiry = $stmtCurrent->fetchColumn();

// 3. Base de calcul : date d'envoi de la preuve (created_at), ou expiration actuelle si plus tardive
    $requestDate = !empty($payment['created_at']) ? new DateTime($payment['created_at']) : new DateTime();
    $baseDate = clone $requestDate;

    if (!empty($current_expiry) && strtotime($current_expiry) > $baseDate->getTimestamp()) {
        $baseDate = new DateTime($current_expiry);
    }

    $expires_at = null;
    if ($plan === 'monthly') {
        $baseDate->modify('+1 month');
        $expires_at = $baseDate->format('Y-m-d H:i:s');
    } elseif ($plan === '3_months') {
        $baseDate->modify('+3 months');
        $expires_at = $baseDate->format('Y-m-d H:i:s');
    } elseif ($plan === 'yearly') {
        $baseDate->modify('+1 year');
        $expires_at = $baseDate->format('Y-m-d H:i:s');
    }

    // 4. Mise à jour du restaurant
    $stmtUpdate = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
    $stmtUpdate->execute([$plan, $expires_at, $resto_id]);

    // 5. Mise à jour du paiement
    $note_admin = "Votre paiement a été vérifié et validé avec succès. Merci !";
    $stmtPay = $pdo->prepare("UPDATE payments SET statut = 'valide', admin_note = ? WHERE id = ?");
    $stmtPay->execute([$note_admin, $payment_id]);

    // 6. Récupération des infos pour l'email après mise à jour
    $stmtInfo = $pdo->prepare("SELECT u.email, r.nom as resto_nom, r.expires_at, r.plan FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.restaurant_id = ? AND u.role = 'gerant'");
    $stmtInfo->execute([$resto_id]);
    $info = $stmtInfo->fetch();

    // 7. Envoi de l'email
    if ($info) {
        $expiry_date_fr = ($info['plan'] === 'lifetime' || empty($info['expires_at'])) ? 'À vie' : date('d/m/Y', strtotime($info['expires_at']));
        $plan_noms = ['trial' => 'Essai gratuit', 'monthly' => 'Mensuel', '3_months' => '3 Mois', 'yearly' => 'Annuel', 'lifetime' => 'À vie'];
        $plan_affichage = $plan_noms[$info['plan']] ?? $info['plan'];

        sendPaymentConfirmedEmail($info['email'], $info['resto_nom'], $plan_affichage, $expiry_date_fr);
    }
}

header('Location: ../super_admin.php');
exit;