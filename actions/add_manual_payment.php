<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require 'email_helper.php';
require_once '../config/invoice.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $resto_id = (int)($_POST['resto_id'] ?? 0);
    $plan = $_POST['plan'] ?? 'monthly';
    $montant_brut = (float)($_POST['montant'] ?? 0); // Montant entré par l'admin

    $allowed_plans = ['monthly', '3_months', 'yearly', 'lifetime'];
    $payment_method = (string)($_POST['payment_method'] ?? 'especes');
    if (!in_array($payment_method, ['especes', 'cheque', 'ccp_baridimob'], true)) $payment_method = 'especes';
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

        $period_start = $baseDate->format('Y-m-d H:i:s');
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

        // 4. Enregistrer le paiement (moyen choisi par l'admin : espèces, chèque ou CCP/BaridiMob)
        $method_labels = ['especes' => 'espèces', 'cheque' => 'chèque', 'ccp_baridimob' => 'CCP/BaridiMob'];
        $stmt = $pdo->prepare("INSERT INTO payments (restaurant_id, plan, montant, statut, reference, admin_note, payment_method) VALUES (?, ?, ?, 'valide', ?, ?, ?) RETURNING id");
        $stmt->execute([
            $resto_id,
            $plan,
            $montant_valide,
            $reference_unique,
            "Encaissé par " . ($method_labels[$payment_method] ?? 'espèces') . " par l'admin (ID: " . $_SESSION['user_id'] . ")",
            $payment_method
        ]);
        $payment_id = (int)$stmt->fetchColumn();

        // 4bis. Bon de paiement (reçu simple, sans moyen de paiement affiché), sans jamais bloquer le paiement
        $bon_number = null;
        try {
            $pdo->exec('SAVEPOINT invoice_sp');
            $bon_number = invoice_issue($pdo, $payment_id, $resto_id, $plan, ($plan === 'lifetime' ? null : $period_start), $expires_at, (float)$montant_valide, $payment_method, 'bon', ['simple_lines' => true]);
            $pdo->exec('RELEASE SAVEPOINT invoice_sp');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK TO SAVEPOINT invoice_sp');
            error_log('Bon non émis (paiement manuel #' . $payment_id . ') : ' . $e->getMessage());
        }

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
            $secretSign = getenv('RECEIPT_SIGN_SECRET') ?: '';
            $receiptUrl = $secretSign !== '' ? invoice_receipt_url('bon', $payment_id, $secretSign) : '';
            sendPaymentConfirmedEmail($user['email'], $user['resto_nom'], $plans_fr[$plan] ?? $plan, $expiry_fr, $montant_valide, $reference_unique, date('d/m/Y'), $receiptUrl, $bon_number);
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