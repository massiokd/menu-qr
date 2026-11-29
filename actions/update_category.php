<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { 
    die("Erreur : Session expirée."); 
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $cat_id = $_POST['category_id'] ?? 0;
    $nom = trim($_POST['nom'] ?? '');
    $resto_id = $_SESSION['restaurant_id'];

    if (empty($nom)) {
        die("Erreur : Le nom est vide.");
    }

    try {
        // Si une nouvelle image est uploadée
        if (isset($_FILES['image_cat']) && $_FILES['image_cat']['size'] > 0) {
            if ($_FILES['image_cat']['error'] !== UPLOAD_ERR_OK) {
                die("Erreur d'upload : Code " . $_FILES['image_cat']['error']);
            }
            $image_url = uploadToSupabase($_FILES['image_cat'], 'cat');
            if (!$image_url) {
                die("Erreur : L'image n'a pas pu être envoyée.");
            }
            
            // Supprimer l'ancienne image
            $stmtOld = $pdo->prepare("SELECT image_url FROM categories WHERE id = ? AND restaurant_id = ?");
            $stmtOld->execute([$cat_id, $resto_id]);
            $old_img = $stmtOld->fetchColumn();
            if ($old_img) deleteFromSupabase($old_img);
            
            $stmt = $pdo->prepare("UPDATE categories SET nom = ?, image_url = ? WHERE id = ? AND restaurant_id = ?");
            $stmt->execute([$nom, $image_url, $cat_id, $resto_id]);
        } else {
            // Juste mise à jour du texte
            $stmt = $pdo->prepare("UPDATE categories SET nom = ? WHERE id = ? AND restaurant_id = ?");
            $stmt->execute([$nom, $cat_id, $resto_id]);
        }
    } catch (Exception $e) {
        die("Erreur Base de données : " . $e->getMessage());
    }
}
header('Location: ../admin/admin.php');
exit;