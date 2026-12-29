<?php
// actions/save_settings.php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();

    // Prix bornés : jamais 0 (plan gratuit accidentel) ni délirants
    $values = [
        'price_monthly'       => min(1000000.0, max(1.0, (float)($_POST['price_monthly'] ?? 1200))),
        'price_3_months'      => min(1000000.0, max(1.0, (float)($_POST['price_3_months'] ?? 3000))),
        'price_yearly'        => min(1000000.0, max(1.0, (float)($_POST['price_yearly'] ?? 10000))),
        'price_lifetime'      => min(1000000.0, max(1.0, (float)($_POST['price_lifetime'] ?? 14900))),
        'tax_sales_percent'   => max(0.0, min(100.0, (float)($_POST['tax_sales_percent'] ?? 0))),
        'tax_fixed_monthly'   => min(1000000.0, max(0.0, (float)($_POST['tax_fixed_monthly'] ?? 0))),
        'insurance_monthly'   => min(1000000.0, max(0.0, (float)($_POST['insurance_monthly'] ?? 0))),
        'subscriptions_monthly' => min(1000000.0, max(0.0, (float)($_POST['subscriptions_monthly'] ?? 0))),
    ];
    $saveError = false;

    $pdo->beginTransaction();
    try {
        $stmtUpdate = $pdo->prepare("UPDATE app_settings SET value = ? WHERE key = ?");
        $stmtInsert = $pdo->prepare("INSERT INTO app_settings (key, value) VALUES (?, ?)");

        foreach ($values as $key => $val) {
            $strVal = (string)$val;
            $stmtUpdate->execute([$strVal, $key]);
            if ($stmtUpdate->rowCount() === 0) {
                $stmtInsert->execute([$key, $strVal]);
            }
        }

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log('save_settings : ' . $e->getMessage());
        $saveError = true;
    }

    if (!empty($saveError)) {
        header('Location: ../super_admin.php?error=settings_failed');
        exit;
    }
}

header('Location: ../super_admin.php?success=settings_saved');
exit;