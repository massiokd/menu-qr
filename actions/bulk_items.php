<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require_once '../config/security.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'gerant') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Non autorisé']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode non autorisée']);
    exit;
}

$pdo = getDB();
$resto_id = (int)$_SESSION['restaurant_id'];
$action = $_POST['action'] ?? '';
$raw_ids = $_POST['ids'] ?? [];
if (!is_array($raw_ids)) $raw_ids = [];
$ids = [];
foreach ($raw_ids as $raw) {
    $id = (int)$raw;
    if ($id > 0) $ids[] = $id;
}
$ids = array_values(array_unique($ids));

if (count($ids) > 200) {
    echo json_encode(['success' => false, 'message' => 'Sélectionnez au maximum 200 plats à la fois.']);
    exit;
}

if (empty($ids)) {
    echo json_encode(['success' => false, 'message' => 'Sélectionnez au moins un plat.']);
    exit;
}

$placeholders = implode(',', array_fill(0, count($ids), '?'));
$scope_params = array_merge($ids, [$resto_id]);

try {
    if ($action === 'set_dispo') {
        $disponible_sql = (($_POST['disponible'] ?? '0') === '1') ? 'true' : 'false';
        $stmt = $pdo->prepare("
            UPDATE items SET disponible = $disponible_sql
            WHERE id IN ($placeholders)
              AND category_id IN (SELECT id FROM categories WHERE restaurant_id = ?)
        ");
        $stmt->execute($scope_params);
        $count = $stmt->rowCount();
    } elseif ($action === 'delete') {
        // Récupérer les images des plats du resto avant suppression (nettoyage storage)
        $stmtSel = $pdo->prepare("
            SELECT i.image_url FROM items i
            JOIN categories c ON i.category_id = c.id
            WHERE i.id IN ($placeholders) AND c.restaurant_id = ?
        ");
        $stmtSel->execute($scope_params);
        $images = [];
        foreach ($stmtSel->fetchAll() as $row) {
            if (!empty($row['image_url'])) $images[$row['image_url']] = true;
        }

        $stmt = $pdo->prepare("
            DELETE FROM items
            WHERE id IN ($placeholders)
              AND category_id IN (SELECT id FROM categories WHERE restaurant_id = ?)
        ");
        $stmt->execute($scope_params);
        $count = $stmt->rowCount();

        // Supprimer les fichiers devenus inutilisés (les lignes sont déjà supprimées)
        foreach (array_keys($images) as $url) {
            if (strpos($url, '/assets/predefined/') === false && !imageUsedElsewhere($pdo, $url, 0)) {
                deleteFromSupabase($url);
            }
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'Action inconnue']);
        exit;
    }
} catch (Throwable $e) {
    error_log('bulk_items: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Erreur : l’action n’a pas été enregistrée. Réessayez.']);
    exit;
}

clearMenuCacheByRestaurant($pdo, $resto_id);
echo json_encode(['success' => true, 'count' => $count]);
