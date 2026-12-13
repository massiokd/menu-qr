<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require_once '../config/security.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $nom = $_POST['nom'] ?? '';
    $nom_ar = $_POST['nom_ar'] ?? null;
    $nom_en = $_POST['nom_en'] ?? null;
    $slogan = $_POST['slogan'] ?? '';
    $slogan_ar = $_POST['slogan_ar'] ?? null;
    $slogan_en = $_POST['slogan_en'] ?? null;
    
    // On nettoie pour mettre NULL si c'est vide
    $nom_ar = empty($nom_ar) ? null : trim($nom_ar);
    $nom_en = empty($nom_en) ? null : trim($nom_en);
    $slogan_ar = empty($slogan_ar) ? null : trim($slogan_ar);
    $slogan_en = empty($slogan_en) ? null : trim($slogan_en);

    $telephone = $_POST['telephone'] ?? '';
    $telephone_2 = $_POST['telephone_2'] ?? '';
    $telephone_3 = $_POST['telephone_3'] ?? '';
    // Liens : on accepte lien complet, pseudo ou adresse sans https. Si un lien est inutilisable,
    // l'ancien est conservé et un avertissement s'affiche (rien n'est effacé par erreur).
    $link_warning = false;
    $stmtOldLinks = $pdo->prepare("SELECT google_maps_url, instagram_url, facebook_url, tiktok_url FROM restaurants WHERE id = ?");
    $stmtOldLinks->execute([(int)$_SESSION['restaurant_id']]);
    $old_links = $stmtOldLinks->fetch() ?: [];
    $resolve_link = function ($field, $network) use ($old_links, &$link_warning) {
        $raw = trim((string)($_POST[$field] ?? ''));
        if ($raw === '') return '';
        $clean = clean_url($raw, $network);
        if ($clean === '') {
            $link_warning = true;
            return (string)($old_links[$field] ?? '');
        }
        return $clean;
    };
    $google_maps_url = $resolve_link('google_maps_url', '');
    $instagram = $resolve_link('instagram_url', 'instagram');
    $facebook = $resolve_link('facebook_url', 'facebook');
    $tiktok = $resolve_link('tiktok_url', 'tiktok');
    
    // Récupération des horaires
    $hours_post = $_POST['hours'] ?? [];
    $hours_clean = [];
    
    foreach ($hours_post as $day => $times) {
        if (isset($times['closed']) && $times['closed'] == '1') {
            continue; 
        }
        if (!empty($times['open']) && !empty($times['close'])) {
            $hours_clean[$day] = ['open' => $times['open'], 'close' => $times['close']];
        }
    }
    $opening_hours = json_encode($hours_clean);

    $stmt = $pdo->prepare("UPDATE restaurants SET nom=?, nom_ar=?, nom_en=?, slogan=?, slogan_ar=?, slogan_en=?, telephone=?, telephone_2=?, telephone_3=?, google_maps_url=?, instagram_url=?, facebook_url=?, tiktok_url=?, opening_hours=? WHERE id=?");
    $stmt->execute([$nom, $nom_ar, $nom_en, $slogan, $slogan_ar, $slogan_en, $telephone, $telephone_2, $telephone_3, $google_maps_url, $instagram, $facebook, $tiktok, $opening_hours, $_SESSION['restaurant_id']]);
    clearMenuCacheByRestaurant($pdo, $_SESSION['restaurant_id']);
}

header('Location: ../admin/settings.php?success=profile' . ($link_warning ? '&warn=link' : ''));
exit;