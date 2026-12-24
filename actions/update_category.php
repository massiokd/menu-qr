<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require_once '../config/security.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { 
    die("Erreur : Session expirée."); 
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $cat_id = (int)($_POST['category_id'] ?? 0);
    $nom = trim($_POST['nom'] ?? '');
    $nom_ar = trim($_POST['nom_ar'] ?? '');
    $nom_en = trim($_POST['nom_en'] ?? '');
    $delete_image = (int)($_POST['delete_image'] ?? 0);
    $predefined_slug = trim($_POST['predefined_slug'] ?? '');
    $unlink_predefined = (int)($_POST['unlink_predefined'] ?? 0);

    $nom_ar = empty($nom_ar) ? null : $nom_ar;
    $nom_en = empty($nom_en) ? null : $nom_en;
    $predefined_slug = empty($predefined_slug) ? null : $predefined_slug;

    $resto_id = $_SESSION['restaurant_id'];

    if (empty($nom)) { die("Erreur : Le nom est vide."); }
    if ($cat_id <= 0) { die("Erreur : Catégorie invalide."); }

    try {
        // 1. Récupérer l'état actuel
        $stmtOld = $pdo->prepare("SELECT image_url, predefined_slug FROM categories WHERE id = ? AND restaurant_id = ?");
        $stmtOld->execute([$cat_id, $resto_id]);
        $current = $stmtOld->fetch();
        if (!$current) { die("Erreur : Catégorie introuvable."); }

        $old_img = $current['image_url'];
        $old_slug = $current['predefined_slug'];

        $image_url = $old_img;

        // 2. Traiter l'image
        if ($delete_image === 1) {
            if (!empty($old_img) && empty($old_slug) && !imageUsedElsewhere($pdo, $old_img, 0, (int)$cat_id)) {
                deleteFromSupabase($old_img);
            }
            $image_url = null;
        }

        if (isset($_FILES['image_cat']) && $_FILES['image_cat']['size'] > 0) {
            $new_img = uploadToSupabase($_FILES['image_cat'], 'cat');
            if ($new_img) {
                if (!empty($old_img) && $delete_image === 0 && empty($old_slug) && !imageUsedElsewhere($pdo, $old_img, 0, (int)$cat_id)) {
                    deleteFromSupabase($old_img);
                }
                $image_url = $new_img;
            }
        } 
        // 3. Si on change de catégorie prédéfinie (et pas d'upload manuel)
        elseif (!$unlink_predefined && $predefined_slug !== $old_slug && !empty($predefined_slug)) {
            $stmtPre = $pdo->prepare("SELECT image_url FROM predefined_categories WHERE slug = ? LIMIT 1");
            $stmtPre->execute([$predefined_slug]);
            $libImage = $stmtPre->fetchColumn();
            $image_url = !empty($libImage) ? $libImage : null;
        } 
        // 4. Si on délie de la bibliothèque
        elseif ($unlink_predefined === 1) {
            $predefined_slug = null;
        }

        // 5. Update
        $stmt = $pdo->prepare("
            UPDATE categories 
            SET nom = ?, nom_ar = ?, nom_en = ?, image_url = ?, predefined_slug = ? 
            WHERE id = ? AND restaurant_id = ?
        ");
        $stmt->execute([$nom, $nom_ar, $nom_en, $image_url, $predefined_slug, $cat_id, $resto_id]);
        clearMenuCacheByRestaurant($pdo, $resto_id);

    } catch (Exception $e) {
        error_log('Update category error: ' . $e->getMessage());
        die("Erreur lors de la mise à jour de la catégorie. Veuillez réessayer.");
    }
}
header('Location: ../admin/admin.php');
exit;