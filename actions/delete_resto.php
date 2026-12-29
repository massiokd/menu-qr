<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $resto_id = (int)($_POST['resto_id'] ?? 0);
    // Confirmation explicite côté serveur (le modal demande de taper SUPPRIMER)
    if ($resto_id <= 0 || strtoupper(trim($_POST['confirm_text'] ?? '')) !== 'SUPPRIMER') {
        header('Location: ../super_admin.php?error=delete_confirm');
        exit;
    }
    $pdo = getDB();
    // Le ON DELETE CASCADE supprimera tout (users, categories, items, payments)
    clearMenuCacheByRestaurant($pdo, $resto_id);
    $stmt = $pdo->prepare("DELETE FROM restaurants WHERE id = ?");
    $stmt->execute([$resto_id]);
    if ($stmt->rowCount() === 0) {
        header('Location: ../super_admin.php?error=invalid_resto');
        exit;
    }
}
header('Location: ../super_admin.php?success=deleted');
exit;