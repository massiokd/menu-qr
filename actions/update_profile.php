<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $nom = $_POST['nom'] ?? '';
    $slogan = $_POST['slogan'] ?? '';
    $telephone = $_POST['telephone'] ?? '';
    $telephone_2 = $_POST['telephone_2'] ?? '';
    $telephone_3 = $_POST['telephone_3'] ?? '';
    $google_maps_url = $_POST['google_maps_url'] ?? '';
    $instagram = $_POST['instagram_url'] ?? '';
    $facebook = $_POST['facebook_url'] ?? '';
    $tiktok = $_POST['tiktok_url'] ?? '';
    
    // Récupération des horaires
    $hours_post = $_POST['hours'] ?? [];
    $hours_clean = [];
    
    foreach ($hours_post as $day => $times) {
        // Si la case "Fermé" est cochée, on ignore ce jour
        if (isset($times['closed']) && $times['closed'] == '1') {
            continue; 
        }
        
        // Si les heures sont remplies et valides
        if (!empty($times['open']) && !empty($times['close'])) {
            $hours_clean[$day] = ['open' => $times['open'], 'close' => $times['close']];
        }
    }
    
    // On encode le tableau JSON (les jours fermés n'y seront pas)
    $opening_hours = json_encode($hours_clean);

    $stmt = $pdo->prepare("UPDATE restaurants SET nom=?, slogan=?, telephone=?, telephone_2=?, telephone_3=?, google_maps_url=?, instagram_url=?, facebook_url=?, tiktok_url=?, opening_hours=? WHERE id=?");
    $stmt->execute([$nom, $slogan, $telephone, $telephone_2, $telephone_3, $google_maps_url, $instagram, $facebook, $tiktok, $opening_hours, $_SESSION['restaurant_id']]);
}

header('Location: ../admin/settings.php?success=profile');
exit;