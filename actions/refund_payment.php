<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé.");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $payment_id    = (int)($_POST['payment_id'] ?? 0);
    $refund_amount = round((float)($_POST['refund_amount'] ?? 0), 2);
    $reason        = trim($_POST['reason'] ?? '');

    if ($reason === '') {
        $reason = "Remboursement effectué par l'administrateur.";
    }

    if ($payment_id <= 0 || $refund_amount <= 0) {
        header('Location: ../super_admin.php?tab=refunds&error=invalid_refund');
        exit;
    }

    // Transaction et verrou AVANT lecture : deux remboursements simultanés sur
    // le même paiement sont sérialisés, le plafond restant est recalculé sur
    // la valeur verrouillée (l'ancien code lisait hors transaction).
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? FOR UPDATE");
        $stmt->execute([$payment_id]);
        $payment = $stmt->fetch();

        if (!$payment || ($payment['statut'] ?? '') !== 'valide') {
            $pdo->rollBack();
            header('Location: ../super_admin.php?tab=refunds');
            exit;
        }

        $montant_total       = (float)$payment['montant'];
        $already_refund_raw  = $payment['refunded_amount'] ?? 0;
        $already_refund      = (float)$already_refund_raw;
        $remaining_max       = max(0.0, round($montant_total - $already_refund, 2));

        if ($remaining_max <= 0 || $refund_amount > $remaining_max) {
            $pdo->rollBack();
            header('Location: ../super_admin.php?tab=refunds&error=invalid_refund');
            exit;
        }

        $new_refunded_total = round($already_refund + $refund_amount, 2);
        $new_status         = ($new_refunded_total >= $montant_total) ? 'rembourse' : $payment['statut'];

        // Durée totale du plan en jours
        $plan_days = [
            'monthly'  => 30,
            '3_months' => 90,
            'yearly'   => 365,
        ];
        $plan = $payment['plan'] ?? '';
        $days_to_remove = 0;

        if ($montant_total > 0 && isset($plan_days[$plan])) {
            $ratio = min(1.0, max(0.0, $refund_amount / $montant_total));
            $days_to_remove = (int)round($plan_days[$plan] * $ratio);
        }

        // L'UPDATE re-vérifie statut et montant déjà remboursé lus sous verrou :
        // si une autre requête a modifié la ligne entre-temps, rowCount() = 0.
        $stmtUpd = $pdo->prepare("
            UPDATE payments
            SET statut = :statut,
                refunded_amount = :refunded_amount,
                refund_reason = :reason,
                refunded_at = NOW(),
                admin_note = COALESCE(admin_note || ' | ', '') || :note
            WHERE id = :id AND statut = 'valide' AND refunded_amount = :expected_refunded
        ");
        $stmtUpd->bindValue(':statut', $new_status, PDO::PARAM_STR);
        $stmtUpd->bindValue(':refunded_amount', (string)$new_refunded_total, PDO::PARAM_STR);
        $stmtUpd->bindValue(':reason', $reason, PDO::PARAM_STR);
        $stmtUpd->bindValue(':note', 'Remboursé : ' . number_format($refund_amount, 0, ',', ' ') . ' DZD (' . $reason . ')', PDO::PARAM_STR);
        $stmtUpd->bindValue(':id', $payment_id, PDO::PARAM_INT);
        $stmtUpd->bindValue(':expected_refunded', (string)$already_refund_raw, PDO::PARAM_STR);
        $stmtUpd->execute();

        if ($stmtUpd->rowCount() !== 1) {
            $pdo->rollBack();
            header('Location: ../super_admin.php?tab=refunds&error=invalid_refund');
            exit;
        }

        if ($days_to_remove > 0 && $plan !== 'lifetime') {
            $stmtResto = $pdo->prepare("SELECT expires_at, plan FROM restaurants WHERE id = ? FOR UPDATE");
            $stmtResto->execute([(int)$payment['restaurant_id']]);
            $resto = $stmtResto->fetch();

            if ($resto && ($resto['plan'] ?? '') !== 'lifetime' && !empty($resto['expires_at'])) {
                $now = new DateTime();
                $currentExpiry = new DateTime($resto['expires_at']);
                $candidateExpiry = clone $currentExpiry;
                $candidateExpiry->modify('-' . $days_to_remove . ' days');

                if ($candidateExpiry < $now) {
                    $candidateExpiry = $now;
                }

                $stmtExp = $pdo->prepare("UPDATE restaurants SET expires_at = :expires_at WHERE id = :id");
                $stmtExp->bindValue(':expires_at', $candidateExpiry->format('Y-m-d H:i:s'), PDO::PARAM_STR);
                $stmtExp->bindValue(':id', (int)$payment['restaurant_id'], PDO::PARAM_INT);
                $stmtExp->execute();
            }
        }

        $pdo->commit();
        header('Location: ../super_admin.php?tab=refunds&success=refunded');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('refund_payment : ' . $e->getMessage());
        header('Location: ../super_admin.php?tab=refunds&error=invalid_refund');
        exit;
    }
}

header('Location: ../super_admin.php?tab=refunds');
exit;
