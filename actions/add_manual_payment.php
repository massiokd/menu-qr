<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require 'email_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $resto_id = (int)($_POST['resto_id'] ?? 0);
    $plan = $_POST['plan'] ?? 'monthly';
    $montant_brut = (float)($_POST['montant'] ?? 0); // Montant entré par l'admin

    $allowed_plans = ['monthly', '3_months', 'yearly', 'lifetime'];
    if ($resto_id <= 0 || !in_array($plan, $allowed_plans, true)) {
        header('Location: ../super_admin.php?error=invalid_input');
        exit;
    }

    // 1. Récupérer les prix officiels pour valider le montant
    $stmtSettings = $pdo->query("SELECT key, value FROM app_settings");
    $settings = [];
    while ($row = $stmtSettings->fetch()) {
        $settings[$row['key']] = (float)$row['value'];
    }
    
    $prix_officiels = [
        'monthly'  => $settings['price_monthly'] ?? 900,
        '3_months' => $settings['price_3_months'] ?? 2400,
        'yearly'   => $settings['price_yearly'] ?? 8400,
        'lifetime' => $settings['price_lifetime'] ?? 14900,
    ];

    // On utilise le prix officiel, pas le montant tapé à la main
    $montant_valide = (int)round($prix_officiels[$plan]);

    $pdo->beginTransaction();
    try {
        // 2. Calculer la nouvelle date d'expiration
        $stmtCurrent = $pdo->prepare("SELECT expires_at FROM restaurants WHERE id = ?");
        $stmtCurrent->execute([$resto_id]);
        $current_expiry = $stmtCurrent->fetchColumn();

        $now = new DateTime();
        $baseDate = clone $now;
        if (!empty($current_expiry) && strtotime($current_expiry) > $now->getTimestamp()) {
            $baseDate = new DateTime($current_expiry);
        }

        $expires_at = null;
        if ($plan === 'monthly') {
            $baseDate->modify('+1 month');
            $expires_at = $baseDate->format('Y-m-d H:i:s');
        } elseif ($plan === '3_months') {
            $baseDate->modify('+3 months');
            $expires_at = $baseDate->format('Y-m-d H:i:s');
        } elseif ($plan === 'yearly') {
            $baseDate->modify('+1 year');
            $expires_at = $baseDate->format('Y-m-d H:i:s');
        }

        // 3. Générer une référence unique pour la comptabilité (ex: MAN-20261206-A1B2)
        $reference_unique = 'MAN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));

        // 4. Enregistrer le paiement
        $stmt = $pdo->prepare("INSERT INTO payments (restaurant_id, plan, montant, statut, reference, admin_note) VALUES (?, ?, ?, 'valide', ?, ?)");
        $stmt->execute([
            $resto_id, 
            $plan, 
            $montant_valide, 
            $reference_unique, 
            "Encaissé en espèces par l'admin (ID: " . $_SESSION['user_id'] . ")"
        ]);

        // 5. Mettre à jour le restaurant
        $stmtResto = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
        $stmtResto->execute([$plan, $expires_at, $resto_id]);

        // Si tout s'est bien passé, on valide la transaction
        $pdo->commit();

        // 6. Envoyer l'email (en dehors de la transaction pour ne pas la bloquer si Brevo plante)
        $stmtUser = $pdo->prepare("SELECT u.email, r.nom as resto_nom FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.restaurant_id = ? AND u.role = 'gerant'");
        $stmtUser->execute([$resto_id]);
        $user = $stmtUser->fetch();

        if ($user) {
            $expiry_fr = ($plan === 'lifetime' || $expires_at === null) ? 'À vie' : $baseDate->format('d/m/Y');
            $plans_fr = ['monthly' => 'Mensuel', '3_months' => '3 Mois', 'yearly' => 'Annuel', 'lifetime' => 'À vie'];
            sendPaymentConfirmedEmail($user['email'], $user['resto_nom'], $plans_fr[$plan] ?? $plan, $expiry_fr);
        }

    } catch (Exception $e) {
        // En cas d'erreur, on annule TOUT. Pas d'argent sans abonnement.
        $pdo->rollBack();
        error_log("Erreur paiement manuel : " . $e->getMessage());
        header('Location: ../super_admin.php?error=manual_payment_failed');
        exit;
    }
}

header('Location: ../super_admin.php?success=manual_payment');
exit;