<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require_once '../config/subscription.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) { die("Non autorisé"); }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    die("Méthode non autorisée.");
}

$resto_id = (int)($_POST['resto_id'] ?? 0);
$duration = $_POST['duration'] ?? '1_month';
if ($resto_id <= 0) {
    header('Location: ../super_admin.php');
    exit;
}
$pdo = getDB();

// 1. Récupérer la date d'expiration actuelle
$stmt = $pdo->prepare("SELECT expires_at FROM restaurants WHERE id = ?");
$stmt->execute([$resto_id]);
$resto_row = $stmt->fetch();
if (!$resto_row) {
    header('Location: ../super_admin.php');
    exit;
}
$current_expiry = $resto_row['expires_at'];

// 2. Calculer la nouvelle date
// Si l'abonnement est encore actif, on ajoute à la date actuelle. Sinon, on repart d'aujourd'hui.
$period = sub_period($current_expiry, $duration === '1_year' ? 'yearly' : 'monthly');
$new_expiry = $period['end'];

// 3. Mettre à jour le restaurant
$stmtUpdate = $pdo->prepare("UPDATE restaurants SET expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
$stmtUpdate->execute([$new_expiry, $resto_id]);

header('Location: ../super_admin.php');
exit;