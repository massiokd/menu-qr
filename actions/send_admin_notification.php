<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    header('Location: ../login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../super_admin.php');
    exit;
}

$title   = trim($_POST['title'] ?? '');
$message = trim($_POST['message'] ?? '');
$type    = in_array($_POST['notif_type'] ?? 'info', ['info', 'warning', 'success'], true) ? $_POST['notif_type'] : 'info';
$target  = (!empty($_POST['target_restaurant_id'])) ? (int)$_POST['target_restaurant_id'] : null;

if ($title === '' || $message === '') {
    header('Location: ../super_admin.php?error=empty_notif');
    exit;
}

$pdo  = getDB();
$stmt = $pdo->prepare("
    INSERT INTO admin_notifications (title, message, notif_type, target_restaurant_id)
    VALUES (:title, :message, :type, :target)
");
$stmt->execute([
    ':title'   => $title,
    ':message' => $message,
    ':type'    => $type,
    ':target'  => $target,
]);

header('Location: ../super_admin.php?success=notif_sent');
exit;