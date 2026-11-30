<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { die("Non autorisé"); }

if (isset($_GET['id'])) {
    $cat_id = $_GET['id'];
    $pdo = getDB();
    $resto_id = $_SESSION['restaurant_id'];

    // 1. Récupérer la catégorie
    $stmt = $pdo->prepare("SELECT * FROM categories WHERE id = ? AND restaurant_id = ?");
    $stmt->execute([$cat_id, $resto_id]);
    $cat = $stmt->fetch();

    if ($cat) {
        // 2. Calculer le nouvel ordre
        $stmtOrder = $pdo->prepare("SELECT MAX(ordre) FROM categories WHERE restaurant_id = ?");
        $stmtOrder->execute([$resto_id]);
        $new_ordre = (int)$stmtOrder->fetchColumn() + 1;

        // 3. Préparer les noms
        $nom = $cat['nom'] . ' (Copie)';
        $nom_ar = !empty($cat['nom_ar']) ? $cat['nom_ar'] . ' (نسخة)' : null;
        $nom_en = !empty($cat['nom_en']) ? $cat['nom_en'] . ' (Copy)' : null;

        // 4. Insérer la nouvelle catégorie
        $stmtInsertCat = $pdo->prepare("INSERT INTO categories (restaurant_id, nom, nom_ar, nom_en, image_url, ordre) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtInsertCat->execute([$resto_id, $nom, $nom_ar, $nom_en, $cat['image_url'], $new_ordre]);
        $new_cat_id = $pdo->lastInsertId();

        // 5. Récupérer et copier tous les plats de cette catégorie
        $stmtItems = $pdo->prepare("SELECT * FROM items WHERE category_id = ?");
        $stmtItems->execute([$cat_id]);
        $items = $stmtItems->fetchAll();

        $stmtInsertItem = $pdo->prepare("
            INSERT INTO items (category_id, nom, description, prix, image_url, disponible, ordre, nom_ar, description_ar, nom_en, description_en) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($items as $item) {
            $item_nom = $item['nom'] . ' (Copie)';
            $item_nom_ar = !empty($item['nom_ar']) ? $item['nom_ar'] . ' (نسخة)' : null;
            $item_nom_en = !empty($item['nom_en']) ? $item['nom_en'] . ' (Copy)' : null;
            
            $stmtInsertItem->execute([
                $new_cat_id, 
                $item_nom, 
                $item['description'], 
                $item['prix'], 
                $item['image_url'], 
                $item['disponible'], 
                $item['ordre'],
                $item_nom_ar,
                $item['description_ar'],
                $item_nom_en,
                $item['description_en']
            ]);
        }

        header('Location: ../admin/admin.php?cat_id=' . $new_cat_id . '&success=duplicated');
        exit;
    }
}

header('Location: ../admin/admin.php');
exit;