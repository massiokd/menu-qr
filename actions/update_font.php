<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

if (!isset($_SESSION['user_id'])) { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!in_array($_POST['font_family'] ?? '', ['Plus Jakarta Sans', 'Poppins', 'Montserrat', 'Lora'], true)) {
        http_response_code(400);
        echo json_encode(['success' => false]);
        exit;
    }
    $pdo = getDB();
    $stmt = $pdo->prepare("UPDATE restaurants SET font_family = ? WHERE id = ?");
    $stmt->execute([$_POST['font_family'], $_SESSION['restaurant_id']]);
    clearMenuCacheByRestaurant($pdo, $_SESSION['restaurant_id']);
}

echo json_encode(['success' => true]);