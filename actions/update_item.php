<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'gerant') {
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
    $prix_raw = trim((string)($_POST['prix'] ?? ''));
    if ($prix_raw === '' || !is_numeric($prix_raw) || (float)$prix_raw < 0) {
        echo json_encode(['success' => false, 'message' => 'Prix invalide : indiquez un prix de 0 DA ou plus.']);
        exit;
    }
    $prix = (float)$prix_raw;

    // Changement de prix rapide : ne crée jamais de promo ; garde une promo existante si elle reste valide
    $stmt = $pdo->prepare("UPDATE items SET prix = ?, ancien_prix = CASE WHEN ancien_prix IS NOT NULL AND ancien_prix > ? THEN ancien_prix ELSE NULL END WHERE id = ?");
    $stmt->execute([$prix, $prix, $item_id]);

    clearMenuCacheByRestaurant($pdo, $resto_id);
    echo json_encode(['success' => true]);
}
elseif ($action === 'clear_promo') {
    $stmt = $pdo->prepare("UPDATE items SET ancien_prix = NULL WHERE id = ?");
    $stmt->execute([$item_id]);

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