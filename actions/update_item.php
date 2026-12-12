<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Non autorisé']);
    exit;
}

$pdo = getDB();
$resto_id = $_SESSION['restaurant_id'];
$action = $_POST['action'] ?? '';
$item_id = $_POST['item_id'] ?? 0;

// Vérifier que l'item appartient bien au restaurant connecté
$stmtCheck = $pdo->prepare("
    SELECT i.id FROM items i 
    JOIN categories c ON i.category_id = c.id 
    WHERE i.id = ? AND c.restaurant_id = ?
");
$stmtCheck->execute([$item_id, $resto_id]);
if (!$stmtCheck->fetch()) {
    echo json_encode(['success' => false, 'message' => 'Plat introuvable']);
    exit;
}

// Traitement des actions
if ($action === 'update_prix') {
    $prix = $_POST['prix'] ?? 0;
    
    // Logique de promotion (identique à save_item.php)
    $stmtCurrent = $pdo->prepare("SELECT prix, ancien_prix FROM items WHERE id = ?");
    $stmtCurrent->execute([$item_id]);
    $current = $stmtCurrent->fetch();
    $prix_actuel = $current['prix'];
    $ancien_prix_actuel = $current['ancien_prix'];

    if ($prix < $prix_actuel) {
        if (empty($ancien_prix_actuel)) {
            $nouvel_ancien_prix = $prix_actuel;
        } else {
            $nouvel_ancien_prix = $ancien_prix_actuel;
        }
    } else {
        $nouvel_ancien_prix = null;
    }

    $stmt = $pdo->prepare("UPDATE items SET prix = ?, ancien_prix = ? WHERE id = ?");
    $stmt->execute([$prix, $nouvel_ancien_prix, $item_id]);
    
    clearMenuCacheByRestaurant($pdo, $resto_id);
    echo json_encode(['success' => true]);
} 
elseif ($action === 'toggle_dispo') {
    $stmt = $pdo->prepare("UPDATE items SET disponible = NOT disponible WHERE id = ? RETURNING disponible");
    $stmt->execute([$item_id]);
    $newStatus = $stmt->fetchColumn();
    clearMenuCacheByRestaurant($pdo, $resto_id);
    echo json_encode(['success' => true, 'new_status' => $newStatus]);
}
else {
    echo json_encode(['success' => false, 'message' => 'Action inconnue']);
}