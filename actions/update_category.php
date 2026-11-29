<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require 'upload_helper.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $cat_id = $_POST['category_id'] ?? 0;
    $nom = trim($_POST['nom'] ?? '');
    $resto_id = $_SESSION['restaurant_id'];

    if (!empty($nom)) {
        // Si une nouvelle image est uploadée
        if (isset($_FILES['image_cat']) && $_FILES['image_cat']['size'] > 0) {
            $image_url = uploadToSupabase($_FILES['image_cat'], 'cat');
            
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
    }
}
header('Location: ../admin/admin.php');
exit;