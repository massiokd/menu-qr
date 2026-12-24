<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require_once '../config/security.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') {
    header('Location: ../login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Location: ../admin/admin.php');
    exit;
}

$cat_id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$resto_id = (int)$_SESSION['restaurant_id'];
$pdo = getDB();

if ($cat_id <= 0 || $resto_id <= 0) {
    header('Location: ../admin/admin.php');
    exit;
}

// 1. Vérifier que la catégorie appartient bien à ce resto et récupérer son image + slug
$stmt = $pdo->prepare("SELECT id, image_url, predefined_slug FROM categories WHERE id = ? AND restaurant_id = ?");
$stmt->execute([$cat_id, $resto_id]);
$cat = $stmt->fetch();

if (!$cat) {
    header('Location: ../admin/admin.php');
    exit;
}

// 2. Récupérer toutes les images des plats de cette catégorie (pour les nettoyer du Storage)
$stmtItems = $pdo->prepare("SELECT id, image_url FROM items WHERE category_id = ?");
$stmtItems->execute([$cat_id]);
$items_to_delete = $stmtItems->fetchAll();

// 3. Nettoyer les images des plats sur Supabase Storage
// (toutes les images stockées dans items.image_url sont des uploads custom du gérant)
foreach ($items_to_delete as $item) {
    if (!empty($item['image_url']) && !imageUsedElsewhere($pdo, $item['image_url'], 0, $cat_id)) {
        deleteFromSupabase($item['image_url']);
    }
}

// 4. Nettoyer l'image de la catégorie sur Supabase Storage
// ⚠️ SEULEMENT si la catégorie est personnalisée (pas liée à la biblio)
//    → si predefined_slug est rempli, l'image appartient à predefined_categories, on la garde
if (empty($cat['predefined_slug']) 
    && !empty($cat['image_url']) 
    && strpos($cat['image_url'], '/assets/predefined/') === false
    && !imageUsedElsewhere($pdo, $cat['image_url'], 0, $cat_id)) {
    deleteFromSupabase($cat['image_url']);
}

// 5. Supprimer la catégorie
// Le ON DELETE CASCADE supprime automatiquement :
//   - les items de cette catégorie
//   - les item_supplements de ces items
$stmtDel = $pdo->prepare("DELETE FROM categories WHERE id = ? AND restaurant_id = ?");
$stmtDel->execute([$cat_id, $resto_id]);

clearMenuCacheByRestaurant($pdo, $resto_id);
header('Location: ../admin/admin.php');
exit;