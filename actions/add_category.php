<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require 'upload_helper.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SESSION['restaurant_id'])) {
    $nom = $_POST['nom'];
    $image_url = null;
    
    // Upload de l'image si présente
    if (isset($_FILES['image_cat']) && $_FILES['image_cat']['size'] > 0) {
        $image_url = uploadToSupabase($_FILES['image_cat'], 'cat');
    }

    $pdo = getDB();
    $stmt = $pdo->prepare("INSERT INTO categories (restaurant_id, nom, image_url) VALUES (?, ?, ?)");
    $stmt->execute([$_SESSION['restaurant_id'], $nom, $image_url]);
}
header('Location: ../admin/admin.php');
exit;