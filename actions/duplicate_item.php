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

$item_id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if ($item_id > 0) {
    $pdo = getDB();
    $resto_id = (int)$_SESSION['restaurant_id'];

    // 1. Récupérer l'item original
    $stmt = $pdo->prepare("
        SELECT i.* FROM items i 
        JOIN categories c ON i.category_id = c.id 
        WHERE i.id = ? AND c.restaurant_id = ?
    ");
    $stmt->execute([$item_id, $resto_id]);
    $item = $stmt->fetch();

    if ($item) {
        $pdo->beginTransaction();
        try {
            // 2. Calculer le nouvel ordre
            $stmtOrder = $pdo->prepare("SELECT MAX(ordre) FROM items WHERE category_id = ?");
            $stmtOrder->execute([$item['category_id']]);
            $new_ordre = (int)$stmtOrder->fetchColumn() + 1;

            // 3. Préparer les nouveaux noms
            $nom    = $item['nom'] . ' (Copie)';
            $nom_ar = !empty($item['nom_ar']) ? $item['nom_ar'] . ' (نسخة)' : null;
            $nom_en = !empty($item['nom_en']) ? $item['nom_en'] . ' (Copy)' : null;

            // 4. Insérer la copie (avec tags)
            $stmtInsert = $pdo->prepare("
                INSERT INTO items (category_id, nom, description, prix, ancien_prix, image_url, disponible, ordre, nom_ar, description_ar, nom_en, description_en, tags) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtInsert->execute([
                $item['category_id'],
                $nom,
                $item['description'],
                $item['prix'],
                $item['ancien_prix'] ?? null,
                $item['image_url'],
                $item['disponible'],
                $new_ordre,
                $nom_ar,
                $item['description_ar'],
                $nom_en,
                $item['description_en'],
                $item['tags'] ?? null
            ]);
            $new_item_id = (int)$pdo->lastInsertId();

            // 5. ✅ Copier les suppléments
            $stmtGetSupp = $pdo->prepare("SELECT * FROM item_supplements WHERE item_id = ? ORDER BY ordre ASC");
            $stmtGetSupp->execute([$item_id]);
            $supps = $stmtGetSupp->fetchAll();

            if (!empty($supps)) {
                $stmtInsSupp = $pdo->prepare("
                    INSERT INTO item_supplements (item_id, nom_fr, nom_ar, nom_en, prix, ordre) 
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                foreach ($supps as $sup) {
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
            error_log('Duplicate item error: ' . $e->getMessage());
            header('Location: ../admin/admin.php?error=duplicate_failed');
            exit;
        }

        header('Location: ../admin/admin.php?cat_id=' . $item['category_id'] . '&success=duplicated');
        exit;
    }
}

header('Location: ../admin/admin.php');
exit;