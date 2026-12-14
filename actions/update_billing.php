<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') {
    header('Location: ../login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $clean = function ($key, $max) {
        $v = trim((string)($_POST[$key] ?? ''));
        $v = preg_replace('/\s+/u', ' ', $v);
        return mb_substr($v, 0, $max, 'UTF-8');
    };
    $pdo = getDB();
    $stmt = $pdo->prepare("UPDATE restaurants SET billing_name = ?, billing_address = ?, billing_nif = ?, billing_rc = ?, billing_nis = ?, billing_activity = ? WHERE id = ?");
    $stmt->execute([
        $clean('billing_name', 160), $clean('billing_address', 300), $clean('billing_nif', 40),
        $clean('billing_rc', 60), $clean('billing_nis', 40), $clean('billing_activity', 160),
        (int)$_SESSION['restaurant_id'],
    ]);
}

header('Location: ../admin/subscription.php?billing=saved');
exit;
