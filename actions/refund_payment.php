<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    die("Non autorisé.");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $payment_id = (int)($_POST['payment_id'] ?? 0);
    $refund_amount = (float)($_POST['refund_amount'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    $suspend_resto = isset($_POST['suspend_resto']);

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

    if ($payment) {
        $max_refund = (float)$payment['montant'];
        if ($refund_amount > $max_refund) {
            $refund_amount = $max_refund;
        }

        $pdo->beginTransaction();
        try {
            $new_status = ($refund_amount >= $max_refund) ? 'rembourse' : $payment['statut'];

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
            $stmtUpd->bindValue(':refunded_amount', (string)$refund_amount, PDO::PARAM_STR);
            $stmtUpd->bindValue(':reason', $reason, PDO::PARAM_STR);
            $stmtUpd->bindValue(':note', 'Remboursé : ' . number_format($refund_amount, 0, ',', ' ') . ' DZD (' . $reason . ')', PDO::PARAM_STR);
            $stmtUpd->bindValue(':id', $payment_id, PDO::PARAM_INT);
            $stmtUpd->execute();

            if ($suspend_resto) {
                $stmtResto = $pdo->prepare("
                    UPDATE restaurants
                    SET is_active = false,
                        subscription_status = 'suspended'
                    WHERE id = :resto_id
                ");
                $stmtResto->bindValue(':resto_id', (int)$payment['restaurant_id'], PDO::PARAM_INT);
                $stmtResto->execute();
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