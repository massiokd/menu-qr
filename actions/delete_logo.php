<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $resto_id = $_SESSION['restaurant_id'];

    $stmt = $pdo->prepare("SELECT logo_url FROM restaurants WHERE id = ?");
    $stmt->execute([$resto_id]);
    $logo = $stmt->fetchColumn();

    if ($logo) {
        // Base d'abord, fichier ensuite (et seulement s'il n'est plus utilisé ailleurs)
        $stmtUpdate = $pdo->prepare("UPDATE restaurants SET logo_url = NULL WHERE id = ?");
        $stmtUpdate->execute([$resto_id]);
        clearMenuCacheByRestaurant($pdo, $resto_id);
        if (!imageUsedElsewhere($pdo, $logo, 0, 0, $resto_id)) {
            deleteFromSupabase($logo);
        }
    }
}
header('Location: ../admin/settings.php?tab=branding');
exit;