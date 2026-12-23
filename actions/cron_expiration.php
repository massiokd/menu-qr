<?php
require '../config/db.php';
require 'email_helper.php';

// Sécurité : On demande un mot de passe secret dans l'URL
$secret_key = getenv('CRON_SECRET');
if (!$secret_key || !isset($_GET['key']) || !hash_equals($secret_key, $_GET['key'])) {
    die("Accès refusé.");
}

$pdo = getDB();

// Une seule exécution par jour : un cron lancé plusieurs fois (ou toutes les heures) n'envoie jamais d'e-mails en double.
$claim = $pdo->prepare("
    INSERT INTO app_settings (key, value) VALUES ('cron_expiration_last_run', ?)
    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value WHERE app_settings.value <> EXCLUDED.value
");
$claim->execute([date('Y-m-d')]);
if ($claim->rowCount() === 0) {
    die("Déjà exécuté aujourd'hui.");
}

// --- 0. NETTOYER LES COMPTES JAMAIS ACTIVÉS (email jamais confirmé) ---
// Après 30 jours sans activation, l'établissement (essai jamais démarré) est supprimé :
// CASCADE libère le slug et l'email. Garde-fous : restaurant ET gérant inactifs
// (un compte legacy actif mais non vérifié n'est JAMAIS supprimé), aucun paiement,
// aucune facture, aucun gérant vérifié sur le même restaurant. Le DELETE re-teste
// toutes les gardes (pas seulement le SELECT) pour éviter toute course.
$cleanup_count = 0;
$cleanup_cutoff = date('Y-m-d H:i:s', strtotime('-30 days'));
$stmtCleanup = $pdo->prepare("
    SELECT r.id
    FROM restaurants r
    JOIN users u ON u.restaurant_id = r.id AND u.role = 'gerant' AND u.email_verified = false AND u.is_active = false
    WHERE r.is_active = false
      AND u.created_at < ?
      AND NOT EXISTS (SELECT 1 FROM users uv WHERE uv.restaurant_id = r.id AND uv.role = 'gerant' AND uv.email_verified = true)
      AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.restaurant_id = r.id)
      AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.restaurant_id = r.id)
");
$stmtCleanup->execute([$cleanup_cutoff]);
$stmtDel = $pdo->prepare("
    DELETE FROM restaurants r
    WHERE r.id = ?
      AND r.is_active = false
      AND EXISTS (SELECT 1 FROM users u WHERE u.restaurant_id = r.id AND u.role = 'gerant' AND u.email_verified = false AND u.is_active = false AND u.created_at < ?)
      AND NOT EXISTS (SELECT 1 FROM users uv WHERE uv.restaurant_id = r.id AND uv.role = 'gerant' AND uv.email_verified = true)
      AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.restaurant_id = r.id)
      AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.restaurant_id = r.id)
");
foreach ($stmtCleanup->fetchAll() as $stale) {
    clearMenuCacheByRestaurant($pdo, (int)$stale['id']);
    $stmtDel->execute([(int)$stale['id'], $cleanup_cutoff]);
    if ($stmtDel->rowCount() > 0) $cleanup_count++;
}

// --- 1. VÉRIFIER LES EXPIRATIONS DANS 3 JOURS ---
$date_3_jours = date('Y-m-d', strtotime('+3 days'));
$stmt = $pdo->prepare("
    SELECT u.email, r.nom as resto_nom, r.expires_at 
    FROM users u 
    JOIN restaurants r ON u.restaurant_id = r.id 
    WHERE u.role = 'gerant' 
    AND r.is_active = true 
    AND r.plan != 'lifetime' 
    AND DATE(r.expires_at) = ?
");
$stmt->execute([$date_3_jours]);
$expiring_soon = $stmt->fetchAll();

foreach ($expiring_soon as $user) {
    $expiry_date_fr = date('d/m/Y', strtotime($user['expires_at']));
    sendExpiringSoonEmail($user['email'], $user['resto_nom'], 3, $expiry_date_fr);
}

// --- 2. VÉRIFIER LES EXPIRATIONS AUJOURD'HUI (ou récentes) ---
$today = date('Y-m-d', strtotime('-1 day')); // abonnements terminés hier à 23:59 : l'e-mail « a expiré » part le lendemain matin
$stmt = $pdo->prepare("
    SELECT u.email, r.nom as resto_nom 
    FROM users u 
    JOIN restaurants r ON u.restaurant_id = r.id 
    WHERE u.role = 'gerant' 
    AND r.is_active = true 
    AND r.plan != 'lifetime' 
    AND DATE(r.expires_at) = ?
");
$stmt->execute([$today]);
$expired = $stmt->fetchAll();

foreach ($expired as $user) {
    sendExpiredEmail($user['email'], $user['resto_nom']);
}

echo "Vérification terminée. " . count($expiring_soon) . " avertissements envoyés, " . count($expired) . " expirations notifiées, " . $cleanup_count . " comptes non activés supprimés.";
?>