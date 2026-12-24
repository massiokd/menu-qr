<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { http_response_code(403); die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Location: ../admin/admin.php');
    exit;
}

$cat_id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if ($cat_id > 0) {
    $pdo = getDB();
    $resto_id = (int)$_SESSION['restaurant_id'];

    // 1. Récupérer la catégorie
    $stmt = $pdo->prepare("SELECT * FROM categories WHERE id = ? AND restaurant_id = ?");
    $stmt->execute([$cat_id, $resto_id]);
    $cat = $stmt->fetch();

    if ($cat) {
        $pdo->beginTransaction();
        try {
            // 2. Calculer le nouvel ordre
            $stmtOrder = $pdo->prepare("SELECT MAX(ordre) FROM categories WHERE restaurant_id = ?");
            $stmtOrder->execute([$resto_id]);
            $new_ordre = (int)$stmtOrder->fetchColumn() + 1;

            // 3. Préparer les noms
            $nom = $cat['nom'] . ' (Copie)';
            $nom_ar = !empty($cat['nom_ar']) ? $cat['nom_ar'] . ' (نسخة)' : null;
            $nom_en = !empty($cat['nom_en']) ? $cat['nom_en'] . ' (Copy)' : null;

            // 4. Insérer la nouvelle catégorie (avec predefined_slug pour garder le lien biblio)
            $stmtInsertCat = $pdo->prepare("
                INSERT INTO categories (restaurant_id, nom, nom_ar, nom_en, image_url, ordre, predefined_slug) 
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtInsertCat->execute([
                $resto_id, $nom, $nom_ar, $nom_en, 
                $cat['image_url'], $new_ordre, 
                $cat['predefined_slug'] ?? null
            ]);
            $new_cat_id = (int)$pdo->lastInsertId();

            // 5. Copier tous les plats + leurs suppléments
            $stmtItems = $pdo->prepare("SELECT * FROM items WHERE category_id = ?");
            $stmtItems->execute([$cat_id]);
            $items = $stmtItems->fetchAll();

            $stmtInsertItem = $pdo->prepare("
                INSERT INTO items (category_id, nom, description, prix, ancien_prix, image_url, disponible, ordre, nom_ar, description_ar, nom_en, description_en, tags) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtGetSupp = $pdo->prepare("SELECT * FROM item_supplements WHERE item_id = ? ORDER BY ordre ASC");
            $stmtInsSupp = $pdo->prepare("
                INSERT INTO item_supplements (item_id, nom_fr, nom_ar, nom_en, prix, ordre) 
                VALUES (?, ?, ?, ?, ?, ?)
            ");

            foreach ($items as $item) {
                $item_nom    = $item['nom'] . ' (Copie)';
                $item_nom_ar = !empty($item['nom_ar']) ? $item['nom_ar'] . ' (نسخة)' : null;
                $item_nom_en = !empty($item['nom_en']) ? $item['nom_en'] . ' (Copy)' : null;

                $stmtInsertItem->execute([
                    $new_cat_id,
                    $item_nom,
                    $item['description'],
                    $item['prix'],
                    $item['ancien_prix'] ?? null,
                    $item['image_url'],
                    $item['disponible'],
                    $item['ordre'],
                    $item_nom_ar,
                    $item['description_ar'],
                    $item_nom_en,
                    $item['description_en'],
                    $item['tags'] ?? null
                ]);
                $new_item_id = (int)$pdo->lastInsertId();

                // ✅ Copier les suppléments
                $stmtGetSupp->execute([$item['id']]);
                foreach ($stmtGetSupp->fetchAll() as $sup) {
                    $stmtInsSupp->execute([
                        $new_item_id,
                        $sup['nom_fr'],
                        $sup['nom_ar'],
                        $sup['nom_en'],
                        $sup['prix'],
                        $sup['ordre']
                    ]);
                }
            }

            $pdo->commit();
            clearMenuCacheByRestaurant($pdo, $resto_id);
        } catch (Exception $e) {
            $pdo->rollBack();
            error_log('Duplicate category error: ' . $e->getMessage());
            header('Location: ../admin/admin.php?error=duplicate_failed');
            exit;
        }

        header('Location: ../admin/admin.php?cat_id=' . $new_cat_id . '&success=duplicated');
        exit;
    }
}

header('Location: ../admin/admin.php');
exit;