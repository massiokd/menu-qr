<?php
// actions/create_invoice.php — création MANUELLE d'une facture par le super-admin.
// Deux modes : depuis un paiement validé existant (payment_id > 0, pré-rempli dans le formulaire),
// ou libre (payment_id = 0, restaurant + informations saisies à la main).
// La facture est figée à l'émission (invoices), comme avant ; seul son déclenchement change.
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require_once '../config/invoice.php';
require_once '../config/subscription.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../super_admin.php?tab=factures');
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

$resto_id   = (int)($_POST['resto_id'] ?? 0);
$payment_id = (int)($_POST['payment_id'] ?? 0);
$plan       = (string)($_POST['plan'] ?? '');
$montant    = round((float)($_POST['montant'] ?? 0), 2);
$method     = (string)($_POST['payment_method'] ?? '');

$allowed_plans   = ['monthly', '3_months', 'yearly', 'lifetime'];
$allowed_methods = ['ccp_baridimob', 'chargily', 'cheque', 'especes'];

if ($resto_id <= 0 || !in_array($plan, $allowed_plans, true) || !in_array($method, $allowed_methods, true) || $montant <= 0) {
    header('Location: ../super_admin.php?tab=factures&invoice_error=1');
    exit;
}

// Si la facture est rattachée à un paiement : il doit exister, être validé et appartenir au restaurant choisi.
if ($payment_id > 0) {
    $stmtPay = $pdo->prepare("SELECT id, restaurant_id, statut, plan, montant FROM payments WHERE id = ?");
    $stmtPay->execute([$payment_id]);
    $pay = $stmtPay->fetch();
    if (!$pay || $pay['statut'] !== 'valide' || (int)$pay['restaurant_id'] !== $resto_id) {
        header('Location: ../super_admin.php?tab=factures&invoice_error=1');
        exit;
    }
    // Plan et montant de la facture = ceux réellement encaissés sur le paiement
    if (!in_array((string)$pay['plan'], $allowed_plans, true)) {
        header('Location: ../super_admin.php?tab=factures&invoice_error=1');
        exit;
    }
    $plan = (string)$pay['plan'];
    $montant = round((float)$pay['montant'], 2);
}

// Dates : champs date HTML (AAAA-MM-JJ) convertis en horodatages boutique.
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

// Informations du client données par le gérant : seuls les champs remplis surchargent
// les coordonnées enregistrées de l'établissement (voir invoice_issue).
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

// Tarif attendu (catalogue 1200/3000/10000/14900, remise « premiers clients » le cas échéant)
// pour libeller correctement la ligne de remise dans la facture.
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
        $payment_id > 0 ? $payment_id : null,
        $resto_id,
        $plan,
        $period_start_dt,
        $period_end_dt,
        $montant,
        $method,
        'facture',
        [
            'buyer'           => $buyer_override,
            'paid_at'         => $paid_at,
            'discount_label'  => $discountLabel,
            'designation'     => $designation !== '' ? $designation : null,
        ]
    );
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Création facture manuelle échouée : ' . $e->getMessage());
    header('Location: ../super_admin.php?tab=factures&invoice_error=1');
    exit;
}

header('Location: ../super_admin.php?tab=factures&invoice_created=' . urlencode((string)$number));
exit;
