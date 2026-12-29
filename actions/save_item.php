<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require_once '../config/security.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { die("Non autorisé"); }

// ==========================================
// SÉCURITÉ ANTI-VOL (IDOR)
// ==========================================
$pdo = getDB();
$resto_id = (int)$_SESSION['restaurant_id'];
$category_id = (int)($_POST['category_id'] ?? 0);
$item_id_check = (int)($_POST['item_id'] ?? 0);
$existing_image = $_POST['existing_image'] ?? '';
$delete_image = (int)($_POST['delete_image'] ?? 0);

// 1. Vérifier que la catégorie cible appartient bien au resto
$stmtCheckCat = $pdo->prepare("SELECT id FROM categories WHERE id = ? AND restaurant_id = ?");
$stmtCheckCat->execute([$category_id, $resto_id]);
if (!$stmtCheckCat->fetch()) {
    die("Erreur de sécurité : Catégorie invalide.");
}

// 2. Vérifier que le plat (si on le modifie) appartient bien au resto
if ($item_id_check > 0) {
    $stmtCheckItem = $pdo->prepare("
        SELECT i.id FROM items i 
        JOIN categories c ON i.category_id = c.id 
        WHERE i.id = ? AND c.restaurant_id = ?
    ");
    $stmtCheckItem->execute([$item_id_check, $resto_id]);
    if (!$stmtCheckItem->fetch()) {
        die("Erreur de sécurité : Plat introuvable.");
    }
}

// 3. Vérifier que l'image qu'on tente de supprimer appartient bien au resto
if ($delete_image === 1 && !empty($existing_image)) {
    $stmtCheckImg = $pdo->prepare("
        SELECT i.id FROM items i 
        JOIN categories c ON i.category_id = c.id 
        WHERE i.image_url = ? AND c.restaurant_id = ?
    ");
    $stmtCheckImg->execute([$existing_image, $resto_id]);
    if (!$stmtCheckImg->fetch()) {
        // Si l'image n'appartient pas au resto, on refuse la suppression
        die("Erreur de sécurité : Tentative de suppression d'une image non autorisée.");
    }
}
// ==========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $item_id = $_POST['item_id'] ?? null;
    $category_id = $_POST['category_id'];
    $nom = $_POST['nom'];
    $description = $_POST['description'];
    $prix = max(0.0, (float)($_POST['prix'] ?? 0));
    $promo_active = isset($_POST['promo_active']) && $_POST['promo_active'] === '1';
    $ancien_prix_input = $_POST['ancien_prix'] ?? '';
    $existing_image = $_POST['existing_image'] ?? '';
    
    // Traductions
    $nom_ar = $_POST['nom_ar'] ?? null;
    $description_ar = $_POST['description_ar'] ?? null;
    $nom_en = $_POST['nom_en'] ?? null;
    $description_en = $_POST['description_en'] ?? null;

    $tags = isset($_POST['tags']) ? implode(',', $_POST['tags']) : null;
    $nom_ar = empty($nom_ar) ? null : trim($nom_ar);
    $description_ar = empty($description_ar) ? null : trim($description_ar);
    $nom_en = empty($nom_en) ? null : trim($nom_en);
    $description_en = empty($description_en) ? null : trim($description_en);

    $image_url = $existing_image; 
    $delete_image = $_POST['delete_image'] ?? 0;

    if ($delete_image == 1) {
        if (!empty($existing_image) && !imageUsedElsewhere($pdo, $existing_image, (int)$item_id)) {
            deleteFromSupabase($existing_image);
        }
        $image_url = null;
    }

    $fileToUpload = null;
    if (isset($_FILES['image_camera']) && $_FILES['image_camera']['size'] > 0) {
        $fileToUpload = $_FILES['image_camera'];
    } elseif (isset($_FILES['image_gallery']) && $_FILES['image_gallery']['size'] > 0) {
        $fileToUpload = $_FILES['image_gallery'];
    }

    if ($fileToUpload) {
        $new_url = uploadToSupabase($fileToUpload, 'plat');
        if ($new_url) {
            if (!empty($existing_image) && $delete_image == 0 && !imageUsedElsewhere($pdo, $existing_image, (int)$item_id)) {
                deleteFromSupabase($existing_image);
            }
            $image_url = $new_url;
        } else {
            $redirectUrl = $item_id ? "item_form.php?id=$item_id&error=upload_failed" : "item_form.php?cat_id=$category_id&error=upload_failed";
            header("Location: ../admin/$redirectUrl");
            exit;
        }
    }

    // Transaction pour item + supplǸments
    $pdo->beginTransaction();
    try {
        // Promotion explicite uniquement : la baisse de prix ne l'active jamais d'office
        $ancien_prix = null;
        if ($promo_active && $ancien_prix_input !== '' && $ancien_prix_input !== null) {
            $ancien_prix_val = (float)$ancien_prix_input;
            if ($ancien_prix_val > $prix) {
                $ancien_prix = $ancien_prix_val;
            }
        }

        // 1. Insert / Update de l'item
        if ($item_id) {
            $stmt = $pdo->prepare("UPDATE items SET category_id=?, nom=?, description=?, prix=?, ancien_prix=?, image_url=?, nom_ar=?, description_ar=?, nom_en=?, description_en=?, tags=? WHERE id=?");
            $stmt->execute([$category_id, $nom, $description, $prix, $ancien_prix, $image_url, $nom_ar, $description_ar, $nom_en, $description_en, $tags, $item_id]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO items (category_id, nom, description, prix, ancien_prix, image_url, nom_ar, description_ar, nom_en, description_en, tags) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$category_id, $nom, $description, $prix, $ancien_prix, $image_url, $nom_ar, $description_ar, $nom_en, $description_en, $tags]);
            $item_id = $pdo->lastInsertId();
        }

        // 2. Suppléments : DELETE puis INSERT
        if ($item_id) {
            $pdo->prepare("DELETE FROM item_supplements WHERE item_id = ?")->execute([$item_id]);

            if (!empty($_POST['supplements']) && is_array($_POST['supplements'])) {
                $stmtIns = $pdo->prepare("
                    INSERT INTO item_supplements (item_id, nom_fr, nom_ar, nom_en, prix, ordre) 
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $ordre = 0;
                foreach ($_POST['supplements'] as $sup) {
                    $s_nom_fr = trim($sup['nom_fr'] ?? '');
                    if (empty($s_nom_fr)) continue;

                    $s_nom_ar = trim($sup['nom_ar'] ?? '');
                    $s_nom_en = trim($sup['nom_en'] ?? '');
                    $s_prix = max(0, (float)($sup['prix'] ?? 0));

                    $stmtIns->execute([
                        $item_id,
                        $s_nom_fr,
                        $s_nom_ar !== '' ? $s_nom_ar : null,
                        $s_nom_en !== '' ? $s_nom_en : null,
                        $s_prix,
                        $ordre++
                    ]);
                }
            }
        }

        $pdo->commit();
        clearMenuCacheByRestaurant($pdo, $resto_id);

    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Save item error: " . $e->getMessage());
        die("Erreur lors de l'enregistrement : " . $e->getMessage());
    }
}

header('Location: ../admin/admin.php?cat_id=' . $category_id);
exit;