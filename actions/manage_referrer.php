<?php
// actions/manage_referrer.php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo    = getDB();
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $name = trim($_POST['name'] ?? '');
        $comm = max(0.0, min(100.0, (float)str_replace(',', '.', $_POST['default_commission'] ?? '0')));

        if ($name !== '') {
            $stmt = $pdo->prepare("
                INSERT INTO referrers (name, default_commission)
                VALUES (?, ?)
                ON CONFLICT (name) DO UPDATE SET default_commission = EXCLUDED.default_commission
            ");
            $stmt->execute([$name, $comm]);
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare("DELETE FROM referrers WHERE id = ?");
            $stmt->execute([$id]);
        }
    }
}

header('Location: ../super_admin.php?success=referrer_updated');
exit;