<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require_once '../config/security.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') {
    http_response_code(403);
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Location: ../admin/admin.php');
    exit;
}

$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$resto_id = (int)$_SESSION['restaurant_id'];
$pdo = getDB();

if ($id <= 0 || $resto_id <= 0) {
    header('Location: ../admin/admin.php');
    exit;
}

// 1. Vérifier que le plat appartient bien à ce resto + récupérer son image
$stmt = $pdo->prepare("
    SELECT i.id, i.image_url 
    FROM items i 
    JOIN categories c ON i.category_id = c.id 
    WHERE i.id = ? AND c.restaurant_id = ?
");
$stmt->execute([$id, $resto_id]);
$item = $stmt->fetch();

if ($item) {
    // 2. Nettoyer l'image du Storage Supabase (si elle existe)
if (!empty($item['image_url']) && strpos($item['image_url'], '/assets/predefined/') === false && !imageUsedElsewhere($pdo, $item['image_url'], (int)$item['id'])) {
    deleteFromSupabase($item['image_url']);
}

    // 3. Supprimer le plat
    // Le ON DELETE CASCADE supprime automatiquement les item_supplements
    $stmtDel = $pdo->prepare("
        DELETE FROM items 
        WHERE id = ? AND category_id IN (
            SELECT id FROM categories WHERE restaurant_id = ?
        )
    ");
    $stmtDel->execute([$id, $resto_id]);
}

clearMenuCacheByRestaurant($pdo, $resto_id);
header('Location: ../admin/admin.php');
exit;