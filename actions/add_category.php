<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { 
    die("Erreur : Session expirée."); 
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nom = trim($_POST['nom'] ?? '');
    $nom_ar = trim($_POST['nom_ar'] ?? '');
    $nom_en = trim($_POST['nom_en'] ?? '');
    $predefined_slug = trim($_POST['predefined_slug'] ?? '');

    $nom_ar = empty($nom_ar) ? null : $nom_ar;
    $nom_en = empty($nom_en) ? null : $nom_en;
    $predefined_slug = empty($predefined_slug) ? null : $predefined_slug;

    if (empty($nom)) {
        die("Erreur : Le nom de la catégorie est vide.");
    }

    try {
        $pdo = getDB();
        $image_url = null;

        // 1. Si une image est uploadée manuellement → priorité
        if (isset($_FILES['image_cat']) && $_FILES['image_cat']['size'] > 0) {
            if ($_FILES['image_cat']['error'] !== UPLOAD_ERR_OK) {
                die("Erreur d'upload PHP : Code " . $_FILES['image_cat']['error']);
            }
            $image_url = uploadToSupabase($_FILES['image_cat'], 'cat');
            if (!$image_url) {
                die("Erreur : L'image n'a pas pu être envoyée sur Supabase.");
            }
        }
        // 2. Sinon si une catégorie prédéfinie est choisie → on hérite de son image
        elseif (!empty($predefined_slug)) {
            $stmtPre = $pdo->prepare("SELECT image_url FROM predefined_categories WHERE slug = ? LIMIT 1");
            $stmtPre->execute([$predefined_slug]);
            $libImage = $stmtPre->fetchColumn();
            if (!empty($libImage)) {
                $image_url = $libImage;
            }
            // Si pas d'image dans la biblio → on laisse null, l'emoji fallback s'affichera
        }

        // Insertion
        $stmt = $pdo->prepare("
            INSERT INTO categories (restaurant_id, nom, nom_ar, nom_en, image_url, predefined_slug) 
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$_SESSION['restaurant_id'], $nom, $nom_ar, $nom_en, $image_url, $predefined_slug]);
        clearMenuCacheByRestaurant($pdo, $_SESSION['restaurant_id']);

    } catch (Exception $e) {
        error_log('Add category error: ' . $e->getMessage());
        die("Erreur lors de l'enregistrement de la catégorie. Veuillez réessayer.");
    }
}
header('Location: ../admin/admin.php');
exit;