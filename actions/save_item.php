<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $item_id = $_POST['item_id'] ?? null;
    $category_id = $_POST['category_id'];
    $nom = $_POST['nom'];
    $description = $_POST['description'];
    $prix = $_POST['prix'];
    $existing_image = $_POST['existing_image'] ?? '';
    
    // Traductions
    $nom_ar = $_POST['nom_ar'] ?? null;
    $description_ar = $_POST['description_ar'] ?? null;
    $nom_en = $_POST['nom_en'] ?? null;
    $description_en = $_POST['description_en'] ?? null;

        $tags = isset($_POST['tags']) ? implode(',', $_POST['tags']) : null;
    // On nettoie pour mettre NULL si c'est vide (plus propre en BDD)
    $nom_ar = empty($nom_ar) ? null : trim($nom_ar);
    $description_ar = empty($description_ar) ? null : trim($description_ar);
    $nom_en = empty($nom_en) ? null : trim($nom_en);
    $description_en = empty($description_en) ? null : trim($description_en);

    $image_url = $existing_image; 
    $delete_image = $_POST['delete_image'] ?? 0;

    // Si le gérant a cliqué sur la corbeille
    if ($delete_image == 1) {
        if (!empty($existing_image)) {
            deleteFromSupabase($existing_image); // On supprime de Supabase
        }
        $image_url = null;
    }

    // Gestion de l'upload (si une nouvelle image est choisie)
    $fileToUpload = null;
    if (isset($_FILES['image_camera']) && $_FILES['image_camera']['size'] > 0) {
        $fileToUpload = $_FILES['image_camera'];
    } elseif (isset($_FILES['image_gallery']) && $_FILES['image_gallery']['size'] > 0) {
        $fileToUpload = $_FILES['image_gallery'];
    }

    if ($fileToUpload) {
        $new_url = uploadToSupabase($fileToUpload, 'plat');
        if ($new_url) {
            // Si on upload une nouvelle image, on supprime l'ancienne si elle existe encore
            if (!empty($existing_image) && $delete_image == 0) {
                deleteFromSupabase($existing_image);
            }
            $image_url = $new_url;
        } else {
            $redirectUrl = $item_id ? "item_form.php?id=$item_id&error=upload_failed" : "item_form.php?cat_id=$category_id&error=upload_failed";
            header("Location: ../admin/$redirectUrl");
            exit;
        }
    }

    // Sauvegarde en base
    if ($item_id) {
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

        $stmt = $pdo->prepare("UPDATE items SET category_id=?, nom=?, description=?, prix=?, ancien_prix=?, image_url=?, nom_ar=?, description_ar=?, nom_en=?, description_en=?, tags=? WHERE id=?");
        $stmt->execute([$category_id, $nom, $description, $prix, $nouvel_ancien_prix, $image_url, $nom_ar, $description_ar, $nom_en, $description_en, $tags, $item_id]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO items (category_id, nom, description, prix, image_url, nom_ar, description_ar, nom_en, description_en, tags) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$category_id, $nom, $description, $prix, $image_url, $nom_ar, $description_ar, $nom_en, $description_en, $tags]);
    }
}

header('Location: ../admin/admin.php?cat_id=' . $category_id);
exit;