<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    die("Non autorisé.");
}

$pdo = getDB();
$action = $_POST['action'] ?? '';

if ($action === 'add_resto') {
    $nom = $_POST['nom'];
    $slug = strtolower(trim($_POST['slug']));
    $email = strtolower(trim($_POST['email']));
    $telephone = $_POST['telephone'] ?? '';
    $password = $_POST['password'] ?? '';
    $is_test = isset($_POST['is_test']) ? true : false;
    $referrer_name = trim($_POST['referrer_name'] ?? '');
    $commission = (float)($_POST['commission_percentage'] ?? 0);
    
    if (empty($password)) { die("Le mot de passe est obligatoire."); }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $expires_at = date('Y-m-d H:i:s', strtotime('+14 days'));

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("INSERT INTO restaurants (nom, slug, email, telephone, plan, expires_at, is_active, is_test, referrer_name, commission_percentage) VALUES (?, ?, ?, ?, 'trial', ?, true, ?, ?, ?)");
        $stmt->execute([$nom, $slug, $email, $telephone, $expires_at, $is_test, $referrer_name, $commission]);
        $resto_id = $pdo->lastInsertId();

        $stmtUser = $pdo->prepare("INSERT INTO users (restaurant_id, email, password_hash, role, is_active, email_verified) VALUES (?, ?, ?, 'gerant', true, true)");
        $stmtUser->execute([$resto_id, $email, $hash]);

        $stmtCat = $pdo->prepare("INSERT INTO categories (restaurant_id, nom, ordre) VALUES (?, 'Menu Principal', 1)");
        $stmtCat->execute([$resto_id]);

        $pdo->commit();
        header('Location: ../super_admin.php?success=1');
    } catch (Exception $e) {
        $pdo->rollBack();
        die("Erreur lors de la création : " . $e->getMessage());
    }
}

if ($action === 'update_resto') {
    $resto_id = $_POST['resto_id'];
    $plan = $_POST['plan'];
    $is_test = isset($_POST['is_test']) ? true : false;
    $referrer_name = trim($_POST['referrer_name'] ?? '');
    $commission = (float)($_POST['commission_percentage'] ?? 0);
    
    $expires_at = null;
    if ($plan === 'trial') { $expires_at = date('Y-m-d H:i:s', strtotime('+14 days')); }
    elseif ($plan === 'monthly') { $expires_at = date('Y-m-d H:i:s', strtotime('+1 month')); }
    elseif ($plan === 'yearly') { $expires_at = date('Y-m-d H:i:s', strtotime('+1 year')); }

    // On met à jour le plan, les infos de commission, et le mode test
    $stmt = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_test = ?, referrer_name = ?, commission_percentage = ? WHERE id = ?");
    $stmt->execute([$plan, $expires_at, $is_test, $referrer_name, $commission, $resto_id]);

    if (isset($_POST['toggle_active'])) {
        $stmtToggle = $pdo->prepare("UPDATE restaurants SET is_active = NOT is_active WHERE id = ?");
        $stmtToggle->execute([$resto_id]);
    }

   header('Location: ../super_admin.php');
}