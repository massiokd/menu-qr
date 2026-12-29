<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'gerant') {
    http_response_code(403);
    echo json_encode(['success' => false]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false]);
    exit;
}

$pdo = getDB();
$theme = $_POST['theme'] ?? 'classique';
if (!in_array($theme, ['classique', 'minuit', 'ocean', 'jardin', 'tokyo', 'rustique', 'rose', 'fastfood', 'minimaliste', 'royal', 'toscane', 'hiver'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false]);
    exit;
}
$resto_id = $_SESSION['restaurant_id'];

$stmt = $pdo->prepare("UPDATE restaurants SET theme = ? WHERE id = ?");
$stmt->execute([$theme, $resto_id]);
clearMenuCacheByRestaurant($pdo, $resto_id);

echo json_encode(['success' => true]);