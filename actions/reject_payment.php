<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $payment_id = (int)($_POST['payment_id'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    if ($reason === '') {
        $reason = "Paiement refusé par l'administrateur.";
    }

    $pdo = getDB();

    $stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND statut = 'en_attente'");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch();

    if ($payment) {
        $resto_id = (int)$payment['restaurant_id'];

        // 1. Mettre à jour le paiement
        $stmtPay = $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = ? WHERE id = ?");
        $stmtPay->execute([$reason, $payment_id]);

        // 2. Vérifier le plan et la date d'expiration actuelle
        $stmtCurrent = $pdo->prepare("SELECT plan, expires_at FROM restaurants WHERE id = ?");
        $stmtCurrent->execute([$resto_id]);
        $restoInfo = $stmtCurrent->fetch();

        $plan = $restoInfo['plan'] ?? '';
        $current_expiry = $restoInfo['expires_at'] ?? null;

        $is_still_valid = ($plan === 'lifetime')
            || (!empty($current_expiry) && strtotime($current_expiry) > time());

        // 3. Garder actif si encore valide (ou à vie), sinon suspendre
        if ($is_still_valid) {
            $stmtResto = $pdo->prepare("UPDATE restaurants SET subscription_status = 'active' WHERE id = ?");
            $stmtResto->execute([$resto_id]);
        } else {
            $stmtResto = $pdo->prepare("UPDATE restaurants SET subscription_status = 'suspended', is_active = false WHERE id = ?");
            $stmtResto->execute([$resto_id]);
        }
    }
}

header('Location: ../super_admin.php');
exit;