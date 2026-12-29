<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé.");
}

$pdo = getDB();
$action = $_POST['action'] ?? '';

if ($action === 'add_resto') {
    $nom = trim($_POST['nom'] ?? '');
    $slug = strtolower(trim($_POST['slug'] ?? ''));
    $email = strtolower(trim($_POST['email'] ?? ''));
    $telephone = trim($_POST['telephone'] ?? '');
    $password = $_POST['password'] ?? '';
    $is_test = isset($_POST['is_test']);
    $referrer_name = trim($_POST['referrer_name'] ?? '');
    $commission = max(0.0, min(100.0, (float)($_POST['commission_percentage'] ?? 0)));

    if ($nom === '' || $slug === '' || $email === '') {
        die("Nom, slug et email sont obligatoires.");
    }
    if (empty($password)) {
        die("Le mot de passe est obligatoire.");
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $expires_at = date('Y-m-d H:i:s', strtotime('+14 days'));

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO restaurants (nom, slug, email, telephone, plan, expires_at, is_active, is_test, referrer_name, commission_percentage)
            VALUES (:nom, :slug, :email, :telephone, 'trial', :expires_at, :is_active, :is_test, :referrer_name, :commission)
        ");
        $stmt->bindValue(':nom', $nom, PDO::PARAM_STR);
        $stmt->bindValue(':slug', $slug, PDO::PARAM_STR);
        $stmt->bindValue(':email', $email, PDO::PARAM_STR);
        $stmt->bindValue(':telephone', $telephone, PDO::PARAM_STR);
        $stmt->bindValue(':expires_at', $expires_at, PDO::PARAM_STR);
        $stmt->bindValue(':is_active', true, PDO::PARAM_BOOL);
        $stmt->bindValue(':is_test', $is_test, PDO::PARAM_BOOL);
        $stmt->bindValue(':referrer_name', $referrer_name !== '' ? $referrer_name : null, $referrer_name !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':commission', (string)$commission, PDO::PARAM_STR);
        $stmt->execute();

        $resto_id = (int)$pdo->lastInsertId();

        $stmtUser = $pdo->prepare("
            INSERT INTO users (restaurant_id, email, password_hash, role, is_active, email_verified)
            VALUES (:resto_id, :email, :password_hash, 'gerant', :is_active, :email_verified)
        ");
        $stmtUser->bindValue(':resto_id', $resto_id, PDO::PARAM_INT);
        $stmtUser->bindValue(':email', $email, PDO::PARAM_STR);
        $stmtUser->bindValue(':password_hash', $hash, PDO::PARAM_STR);
        $stmtUser->bindValue(':is_active', true, PDO::PARAM_BOOL);
        $stmtUser->bindValue(':email_verified', true, PDO::PARAM_BOOL);
        $stmtUser->execute();

        $stmtCat = $pdo->prepare("
            INSERT INTO categories (restaurant_id, nom, ordre)
            VALUES (:resto_id, 'Menu Principal', 1)
        ");
        $stmtCat->bindValue(':resto_id', $resto_id, PDO::PARAM_INT);
        $stmtCat->execute();

        $pdo->commit();
        header('Location: ../super_admin.php?success=1');
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('super_admin_actions création : ' . $e->getMessage());
        die("Erreur lors de la création. Réessayez.");
    }
}

if ($action === 'update_resto') {
    $resto_id = (int)($_POST['resto_id'] ?? 0);
    $nom = trim($_POST['nom'] ?? '');
    $plan = $_POST['plan'] ?? 'trial';
    $is_test = isset($_POST['is_test']);
    $referrer_name = trim($_POST['referrer_name'] ?? '');
    $commission = max(0.0, min(100.0, (float)($_POST['commission_percentage'] ?? 0)));

    if ($resto_id <= 0 || !in_array($plan, ['trial', 'monthly', '3_months', 'yearly', 'lifetime'], true)) {
        header('Location: ../super_admin.php?error=invalid_resto');
        exit;
    }

    // L'expiration n'est recalculée que si le plan change réellement :
    // une simple édition (nom, toggle…) ne doit pas prolonger l'abonnement.
    $stmtCur = $pdo->prepare("SELECT plan, expires_at FROM restaurants WHERE id = ?");
    $stmtCur->execute([$resto_id]);
    $current = $stmtCur->fetch();
    if (!$current) {
        header('Location: ../super_admin.php?error=invalid_resto');
        exit;
    }

    $expires_at = $current['expires_at'];
    if ((string)$current['plan'] !== (string)$plan) {
        $expires_at = null;
        if ($plan === 'trial') {
            $expires_at = date('Y-m-d H:i:s', strtotime('+14 days'));
        } elseif ($plan === 'monthly') {
            $expires_at = date('Y-m-d H:i:s', strtotime('+1 month'));
        } elseif ($plan === '3_months') {
            $expires_at = date('Y-m-d H:i:s', strtotime('+3 months'));
        } elseif ($plan === 'yearly') {
            $expires_at = date('Y-m-d H:i:s', strtotime('+1 year'));
        }
    }

    $sql = $nom !== ''
        ? "UPDATE restaurants SET nom = :nom, plan = :plan, expires_at = :expires_at, is_test = :is_test, referrer_name = :referrer_name, commission_percentage = :commission WHERE id = :id"
        : "UPDATE restaurants SET plan = :plan, expires_at = :expires_at, is_test = :is_test, referrer_name = :referrer_name, commission_percentage = :commission WHERE id = :id";

    $stmt = $pdo->prepare($sql);
    if ($nom !== '') {
        $stmt->bindValue(':nom', $nom, PDO::PARAM_STR);
    }
    $stmt->bindValue(':plan', $plan, PDO::PARAM_STR);
    $stmt->bindValue(':expires_at', $expires_at, $expires_at !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $stmt->bindValue(':is_test', $is_test, PDO::PARAM_BOOL);
    $stmt->bindValue(':referrer_name', $referrer_name !== '' ? $referrer_name : null, $referrer_name !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $stmt->bindValue(':commission', (string)$commission, PDO::PARAM_STR);
    $stmt->bindValue(':id', $resto_id, PDO::PARAM_INT);
    $pdo->beginTransaction();
    try {
        $stmt->execute();

        if (isset($_POST['toggle_active'])) {
            $stmtToggle = $pdo->prepare("UPDATE restaurants SET is_active = NOT is_active WHERE id = :id");
            $stmtToggle->bindValue(':id', $resto_id, PDO::PARAM_INT);
            $stmtToggle->execute();
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('super_admin_actions mise à jour : ' . $e->getMessage());
        header('Location: ../super_admin.php?error=invalid_resto');
        exit;
    }

    clearMenuCacheByRestaurant($pdo, $resto_id);

    header('Location: ../super_admin.php');
    exit;
}

header('Location: ../super_admin.php');
exit;