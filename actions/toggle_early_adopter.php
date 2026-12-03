<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $restoId = (int)($_POST['restaurant_id'] ?? 0);
    $enable  = !empty($_POST['is_early_adopter']);

    if ($restoId > 0) {
        if ($enable) {
            $countStmt = $pdo->query("SELECT COUNT(*) FROM restaurants WHERE is_early_adopter = TRUE");
            $currentCount = (int)$countStmt->fetchColumn();

            $checkStmt = $pdo->prepare("SELECT is_early_adopter FROM restaurants WHERE id = ?");
            $checkStmt->execute([$restoId]);
            $alreadyEnabled = (bool)$checkStmt->fetchColumn();

            if (!$alreadyEnabled && $currentCount >= 10) {
                header('Location: ../super_admin.php?error=early_adopter_limit');
                exit;
            }
        }

        $stmt = $pdo->prepare("UPDATE restaurants SET is_early_adopter = ? WHERE id = ?");
        $stmt->execute([$enable, $restoId]);
    }
}

header('Location: ../super_admin.php?success=early_adopter_updated');
exit;