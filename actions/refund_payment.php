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
    $refund_amount = (float)($_POST['refund_amount'] ?? 0);
    $reason        = trim($_POST['reason'] ?? '');

    if ($reason === '') {
        $reason = "Remboursement effectué par l'administrateur.";
    }

    if ($payment_id <= 0 || $refund_amount <= 0) {
        header('Location: ../super_admin.php?tab=refunds&error=invalid_refund');
        exit;
    }

    $stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ?");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch();

    if ($payment && ($payment['statut'] ?? '') === 'valide') {
        $montant_total   = (float)$payment['montant'];
        $already_refund  = (float)($payment['refunded_amount'] ?? 0);
        $remaining_max   = max(0.0, round($montant_total - $already_refund, 2));

        if ($remaining_max <= 0 || $refund_amount > $remaining_max) {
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

        $pdo->beginTransaction();
        try {
            $stmtUpd = $pdo->prepare("
                UPDATE payments
                SET statut = :statut,
                    refunded_amount = :refunded_amount,
                    refund_reason = :reason,
                    refunded_at = NOW(),
                    admin_note = COALESCE(admin_note || ' | ', '') || :note
                WHERE id = :id
            ");
            $stmtUpd->bindValue(':statut', $new_status, PDO::PARAM_STR);
            $stmtUpd->bindValue(':refunded_amount', (string)$new_refunded_total, PDO::PARAM_STR);
            $stmtUpd->bindValue(':reason', $reason, PDO::PARAM_STR);
            $stmtUpd->bindValue(':note', 'Remboursé : ' . number_format($refund_amount, 0, ',', ' ') . ' DZD (' . $reason . ')', PDO::PARAM_STR);
            $stmtUpd->bindValue(':id', $payment_id, PDO::PARAM_INT);
            $stmtUpd->execute();

            if ($days_to_remove > 0 && $plan !== 'lifetime') {
                $stmtResto = $pdo->prepare("SELECT expires_at, plan FROM restaurants WHERE id = ?");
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
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            die("Erreur lors du remboursement : " . $e->getMessage());
        }
    }
}

header('Location: ../super_admin.php?tab=refunds');
exit;
