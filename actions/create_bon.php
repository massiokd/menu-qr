<?php
// actions/create_bon.php — création MANUELLE d'un bon (reçu de paiement) à partir de rien,
// par le super-admin : restaurant, formule, montant, période et informations client saisis.
// Aucun paiement dans le système n'est requis (payment_id = NULL) et aucun moyen de paiement
// n'est demandé ni affiché. La grille tarifaire (catalogue 1200/3000/10000/14900,
// remises « premiers clients » 25 %/20 %/16 %) sert à libeller correctement la ventilation.
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require_once '../config/invoice.php';
require_once '../config/subscription.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../super_admin.php?tab=bons');
    exit;
}

$pdo = getDB();

$clean = function ($key, $max) {
    $v = trim((string)($_POST[$key] ?? ''));
    $v = preg_replace('/\s+/u', ' ', $v);
    return mb_substr($v, 0, $max, 'UTF-8');
};
$cleanDate = function ($key) {
    $v = trim((string)($_POST[$key] ?? ''));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
};

$resto_id = (int)($_POST['resto_id'] ?? 0);
$plan     = (string)($_POST['plan'] ?? '');
$montant  = round((float)($_POST['montant'] ?? 0), 2);

$allowed_plans = ['monthly', '3_months', 'yearly', 'lifetime'];
if ($resto_id <= 0 || !in_array($plan, $allowed_plans, true) || $montant <= 0) {
    header('Location: ../super_admin.php?tab=bons&bon_error=1');
    exit;
}

$period_start = $cleanDate('period_start');
$period_end   = $cleanDate('period_end');
$paid_date    = $cleanDate('paid_date');
$period_start_dt = $period_start !== '' ? $period_start . ' 00:00:00' : null;
$period_end_dt   = $period_end !== '' ? $period_end . ' 23:59:59' : null;
$paid_at         = $paid_date !== '' ? $paid_date . ' 00:00:00' : null;
if ($plan === 'lifetime') {
    $period_start_dt = null;
    $period_end_dt = null;
}

$buyer_override = [
    'name'     => $clean('buyer_name', 160),
    'address'  => $clean('buyer_address', 300),
    'activity' => $clean('buyer_activity', 160),
    'nif'      => $clean('buyer_nif', 40),
    'rc'       => $clean('buyer_rc', 60),
    'nis'      => $clean('buyer_nis', 40),
    'email'    => $clean('buyer_email', 150),
    'phone'    => $clean('buyer_phone', 30),
];
$designation = $clean('designation', 200);

// Tarif attendu pour libeller la remise éventuelle (catalogue moins remise « premiers clients »).
$stmtEarly = $pdo->prepare("SELECT is_early_adopter FROM restaurants WHERE id = ?");
$stmtEarly->execute([$resto_id]);
$hasEarlyDiscount = (bool)$stmtEarly->fetchColumn();
$catalogue = sub_catalogue_prices($pdo);
$pricing = sub_plan_pricing($catalogue[$plan], $plan, $hasEarlyDiscount);
$discountLabel = null;
if ($pricing['discount'] > 0 && round($montant, 2) !== round((float)$pricing['payable'], 2)) {
    $discountLabel = 'Remise';
}

try {
    $pdo->beginTransaction();
    $number = invoice_issue(
        $pdo,
        null,
        $resto_id,
        $plan,
        $period_start_dt,
        $period_end_dt,
        $montant,
        '',
        'bon',
        [
            'buyer'          => $buyer_override,
            'paid_at'        => $paid_at,
            'discount_label' => $discountLabel,
            'designation'    => $designation !== '' ? $designation : null,
        ]
    );
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Création bon manuel échouée : ' . $e->getMessage());
    header('Location: ../super_admin.php?tab=bons&bon_error=1');
    exit;
}

header('Location: ../super_admin.php?tab=bons&bon_created=' . urlencode((string)$number));
exit;
