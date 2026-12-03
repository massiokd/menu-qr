<?php
session_name('FENNEC_GERANT');
session_start();
require '../../config/db.php';
header('Content-Type: application/json; charset=utf-8');

$restaurant_id = (int)($_SESSION['restaurant_id'] ?? 0);
$notif_id      = (int)($_POST['notification_id'] ?? 0);

if ($restaurant_id <= 0 || $notif_id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false]);
    exit;
}

$pdo  = getDB();
$stmt = $pdo->prepare("
    INSERT INTO admin_notification_reads (notification_id, restaurant_id)
    VALUES (:notif_id, :resto_id)
    ON CONFLICT (notification_id, restaurant_id) DO NOTHING
");
$stmt->execute([
    ':notif_id' => $notif_id,
    ':resto_id' => $restaurant_id,
]);

echo json_encode(['ok' => true]);
