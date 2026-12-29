<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) { die("Non autorisé"); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $resto_id = (int)($_POST['resto_id'] ?? 0);
    $days = (int)($_POST['days'] ?? 0);

    if ($resto_id > 0 && $days >= 1 && $days <= 3650) {
        $pdo = getDB();

        $pdo->beginTransaction();
        try {
            // Ligne verrouillée : pas de lecture-modification-écriture concurrente perdue
            $stmt = $pdo->prepare("SELECT expires_at FROM restaurants WHERE id = ? FOR UPDATE");
            $stmt->execute([$resto_id]);
            $current_expiry = $stmt->fetchColumn();

            if ($current_expiry !== false) {
                // Si la date existe et est dans le futur, on ajoute à partir de cette date.
                // Sinon (expiré ou jamais défini), on repart d'aujourd'hui.
                if ($current_expiry && strtotime($current_expiry) > time()) {
                    $base_date = $current_expiry;
                } else {
                    $base_date = date('Y-m-d H:i:s');
                }

                $new_expiry = date('Y-m-d H:i:s', strtotime($base_date . " +$days days"));

                $stmtUpdate = $pdo->prepare("UPDATE restaurants SET expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
                $stmtUpdate->execute([$new_expiry, $resto_id]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('add_days : ' . $e->getMessage());
            header('Location: ../super_admin.php?error=days_failed');
            exit;
        }
    }
}
header('Location: ../super_admin.php?success=days_added');
exit;
