<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé.");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $referrer_name = trim($_POST['referrer_name'] ?? '');
    $payout_month  = trim($_POST['payout_month'] ?? '');
    $amount_paid   = (float)($_POST['amount_paid'] ?? 0);
    $mark_paid     = ($_POST['mark_paid'] ?? '0') === '1';

    if ($referrer_name !== '' && preg_match('/^\d{4}-\d{2}$/', $payout_month) && $amount_paid >= 0) {
        if ($mark_paid) {
            $stmt = $pdo->prepare("
                INSERT INTO referrer_payouts (referrer_name, payout_month, amount_paid, is_paid, paid_at)
                VALUES (:name, :month, :amount, true, NOW())
                ON CONFLICT (referrer_name, payout_month)
                DO UPDATE SET
                    amount_paid = EXCLUDED.amount_paid,
                    is_paid = true,
                    paid_at = NOW()
            ");
            $stmt->bindValue(':name', $referrer_name, PDO::PARAM_STR);
            $stmt->bindValue(':month', $payout_month, PDO::PARAM_STR);
            $stmt->bindValue(':amount', (string)$amount_paid, PDO::PARAM_STR);
            $stmt->execute();
        } else {
            $stmt = $pdo->prepare("
                UPDATE referrer_payouts
                SET is_paid = false, paid_at = NULL
                WHERE referrer_name = :name AND payout_month = :month
            ");
            $stmt->bindValue(':name', $referrer_name, PDO::PARAM_STR);
            $stmt->bindValue(':month', $payout_month, PDO::PARAM_STR);
            $stmt->execute();
        }
    }

    header('Location: ../super_admin.php?comm_month=' . urlencode($payout_month));
    exit;
}

header('Location: ../super_admin.php');
exit;