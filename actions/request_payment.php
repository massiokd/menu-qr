<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $resto_id = (int)($_SESSION['restaurant_id'] ?? 0);

    if ($resto_id <= 0) {
        header('Location: ../admin/subscription.php?error=invalid_session');
        exit;
    }

    // Seules les demandes MANUELLES (justificatif) bloquent une nouvelle demande :
    // un paiement par carte abandonné ne doit pas empêcher d'envoyer un justificatif.
    $stmtCheck = $pdo->prepare("SELECT id FROM payments WHERE restaurant_id = ? AND statut = 'en_attente' AND COALESCE(payment_method, '') <> 'chargily'");
    $stmtCheck->execute([$resto_id]);
    if ($stmtCheck->fetch()) {
        header('Location: ../admin/subscription.php?error=already_pending');
        exit;
    }

    $stmtResto = $pdo->prepare("SELECT is_early_adopter FROM restaurants WHERE id = ? LIMIT 1");
    $stmtResto->execute([$resto_id]);
    $hasEarlyDiscount = (bool)$stmtResto->fetchColumn();

    $plan = $_POST['plan'] ?? '';
    $reference = mb_substr(trim($_POST['reference'] ?? ''), 0, 100);

    $stmtSettings = $pdo->query("SELECT key, value FROM app_settings");
    $settings = [];
    while ($row = $stmtSettings->fetch()) {
        $settings[$row['key']] = (float)$row['value'];
    }

    $prix = [
        'monthly'  => $settings['price_monthly'] ?? 1200,
        '3_months' => $settings['price_3_months'] ?? 3000,
        'yearly'   => $settings['price_yearly'] ?? 10000,
    ];

    if (!array_key_exists($plan, $prix)) {
        header('Location: ../admin/subscription.php?error=invalid_plan');
        exit;
    }

    $discounts = [
        'monthly'  => 0.25,
        '3_months' => 0.20,
        'yearly'   => 0.16,
    ];

    $montant = (int)round($prix[$plan]);
    if ($hasEarlyDiscount && isset($discounts[$plan])) {
        $montant = (int)round($prix[$plan] * (1 - $discounts[$plan]));
    }

    $receipt_url = '';
    if (isset($_FILES['receipt']) && $_FILES['receipt']['size'] > 0) {
        $new_url = uploadToSupabase($_FILES['receipt'], 'recu');
        if ($new_url) {
            $receipt_url = $new_url;
        } else {
            header('Location: ../admin/subscription.php?error=upload_failed');
            exit;
        }
    } else {
        header('Location: ../admin/subscription.php?error=no_receipt');
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO payments (restaurant_id, plan, montant, reference, receipt_url, statut) VALUES (?, ?, ?, ?, ?, 'en_attente')");
    $stmt->execute([$resto_id, $plan, $montant, $reference, $receipt_url]);

    $stmtUpdate = $pdo->prepare("UPDATE restaurants SET subscription_status = 'pending_verification', is_active = (is_active OR subscription_status = 'suspended') WHERE id = ?");
    $stmtUpdate->execute([$resto_id]);

    header('Location: ../admin/subscription.php?success=1');
    exit;
}

header('Location: ../admin/subscription.php');
exit;