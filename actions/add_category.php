<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { 
    die("Erreur : Session expirée."); 
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nom = trim($_POST['nom'] ?? '');
    $nom_ar = trim($_POST['nom_ar'] ?? '');
    $nom_en = trim($_POST['nom_en'] ?? '');
    
    // On nettoie pour mettre NULL si c'est vide (plus propre en BDD)
    $nom_ar = empty($nom_ar) ? null : $nom_ar;
    $nom_en = empty($nom_en) ? null : $nom_en;

    $image_url = null;
    
    if (empty($nom)) {
        die("Erreur : Le nom de la catégorie est vide.");
    }

    // Upload de l'image si présente
    if (isset($_FILES['image_cat']) && $_FILES['image_cat']['size'] > 0) {
        if ($_FILES['image_cat']['error'] !== UPLOAD_ERR_OK) {
            die("Erreur d'upload PHP : Code " . $_FILES['image_cat']['error']);
        }
        $image_url = uploadToSupabase($_FILES['image_cat'], 'cat');
        if (!$image_url) {
            die("Erreur : L'image n'a pas pu être envoyée sur Supabase.");
        }
    }

    try {
        $pdo = getDB();
        $stmt = $pdo->prepare("INSERT INTO categories (restaurant_id, nom, nom_ar, nom_en, image_url) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$_SESSION['restaurant_id'], $nom, $nom_ar, $nom_en, $image_url]);
    } catch (Exception $e) {
        die("Erreur Base de données : " . $e->getMessage());
    }
}
header('Location: ../admin/admin.php');
exit;