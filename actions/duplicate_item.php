<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { die("Non autorisé"); }

if (isset($_GET['id'])) {
    $item_id = $_GET['id'];
    $pdo = getDB();
    $resto_id = $_SESSION['restaurant_id'];

    // 1. Récupérer l'item original (en vérifiant qu'il appartient bien à ce resto)
    $stmt = $pdo->prepare("
        SELECT i.* FROM items i 
        JOIN categories c ON i.category_id = c.id 
        WHERE i.id = ? AND c.restaurant_id = ?
    ");
    $stmt->execute([$item_id, $resto_id]);
    $item = $stmt->fetch();

    if ($item) {
        // 2. Calculer le nouvel ordre (le plus grand ordre de la catégorie + 1)
        $stmtOrder = $pdo->prepare("SELECT MAX(ordre) FROM items WHERE category_id = ?");
        $stmtOrder->execute([$item['category_id']]);
        $new_ordre = (int)$stmtOrder->fetchColumn() + 1;

        // 3. Préparer les nouveaux noms avec " (Copie)"
        $nom = $item['nom'] . ' (Copie)';
        $nom_ar = !empty($item['nom_ar']) ? $item['nom_ar'] . ' (نسخة)' : null;
        $nom_en = !empty($item['nom_en']) ? $item['nom_en'] . ' (Copy)' : null;

        // 4. Insérer la copie
        $stmtInsert = $pdo->prepare("
            INSERT INTO items (category_id, nom, description, prix, image_url, disponible, ordre, nom_ar, description_ar, nom_en, description_en) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtInsert->execute([
            $item['category_id'], 
            $nom, 
            $item['description'], 
            $item['prix'], 
            $item['image_url'], 
            $item['disponible'], 
            $new_ordre,
            $nom_ar,
            $item['description_ar'],
            $nom_en,
            $item['description_en']
        ]);

        header('Location: ../admin/admin.php?cat_id=' . $item['category_id'] . '&success=duplicated');
        exit;
    }
}

header('Location: ../admin/admin.php');
exit;