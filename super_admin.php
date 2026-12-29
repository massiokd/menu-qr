<?php
session_name('FENNEC_ADMIN');
session_start();
require 'config/db.php';
require_once 'config/invoice.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    header('Location: login.php');
    exit;
}

$pdo = getDB();
$plans_fr = [
    'trial'    => 'Essai',
    'monthly'  => 'Mensuel',
    '3_months' => '3 Mois',
    'yearly'   => 'Annuel',
    'lifetime' => 'À vie',
];

// --- RÉCUPÉRATION DES TARIFS ---
$stmtSettings = $pdo->query("SELECT * FROM app_settings");
$settings = [];
while ($row = $stmtSettings->fetch()) {
    $settings[$row['key']] = $row['value'];
}
$price_monthly  = (float)($settings['price_monthly'] ?? 1200);
$price_3_months = (float)($settings['price_3_months'] ?? 3000);
$price_yearly   = (float)($settings['price_yearly'] ?? 10000);
$price_lifetime = (float)($settings['price_lifetime'] ?? 14900);


// --- FILTRES DU TABLEAU DE BORD ---
$allowed_periods = ['this_month', '7d', '30d', '3m', '6m', 'year', 'all', 'custom'];
$f_period  = (isset($_GET['f_period']) && in_array($_GET['f_period'], $allowed_periods, true)) ? $_GET['f_period'] : 'all';
$f_from    = (isset($_GET['f_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['f_from'])) ? $_GET['f_from'] : '';
$f_to      = (isset($_GET['f_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['f_to'])) ? $_GET['f_to'] : '';
$f_plan    = (isset($_GET['f_plan']) && array_key_exists($_GET['f_plan'], $plans_fr)) ? $_GET['f_plan'] : '';
$f_method  = (isset($_GET['f_method']) && in_array($_GET['f_method'], ['chargily', 'manual'], true)) ? $_GET['f_method'] : '';
$f_ref     = isset($_GET['f_ref']) ? trim($_GET['f_ref']) : '';

// Construction des conditions SQL (paiements & restaurants)
$payWhere    = ["p.statut = 'valide'", "r.is_test = false"];
$payParams   = [];
$restoWhere  = ["r.is_test = false"];
$restoParams = [];

if ($f_period === 'this_month') {
    $payWhere[]    = "TO_CHAR(p.created_at, 'YYYY-MM') = TO_CHAR(NOW(), 'YYYY-MM')";
    $restoWhere[]  = "TO_CHAR(r.created_at, 'YYYY-MM') = TO_CHAR(NOW(), 'YYYY-MM')";
} elseif ($f_period === '7d') {
    $payWhere[]    = "p.created_at >= NOW() - INTERVAL '7 days'";
    $restoWhere[]  = "r.created_at >= NOW() - INTERVAL '7 days'";
} elseif ($f_period === '30d') {
    $payWhere[]    = "p.created_at >= NOW() - INTERVAL '30 days'";
    $restoWhere[]  = "r.created_at >= NOW() - INTERVAL '30 days'";
} elseif ($f_period === '3m') {
    $payWhere[]    = "p.created_at >= NOW() - INTERVAL '3 months'";
    $restoWhere[]  = "r.created_at >= NOW() - INTERVAL '3 months'";
} elseif ($f_period === '6m') {
    $payWhere[]    = "p.created_at >= NOW() - INTERVAL '6 months'";
    $restoWhere[]  = "r.created_at >= NOW() - INTERVAL '6 months'";
} elseif ($f_period === 'year') {
    $payWhere[]    = "DATE_PART('year', p.created_at) = DATE_PART('year', NOW())";
    $restoWhere[]  = "DATE_PART('year', r.created_at) = DATE_PART('year', NOW())";
} elseif ($f_period === 'custom') {
    if ($f_from !== '') {
        $payWhere[]    = "p.created_at::date >= :from_d";
        $restoWhere[]  = "r.created_at::date >= :from_d";
        $payParams[':from_d']   = $f_from;
        $restoParams[':from_d'] = $f_from;
    }
    if ($f_to !== '') {
        $payWhere[]    = "p.created_at::date <= :to_d";
        $restoWhere[]  = "r.created_at::date <= :to_d";
        $payParams[':to_d']   = $f_to;
        $restoParams[':to_d'] = $f_to;
    }
}

if ($f_plan !== '') {
    $payWhere[]    = "p.plan = :plan";
    $restoWhere[]  = "r.plan = :plan";
    $payParams[':plan']   = $f_plan;
    $restoParams[':plan'] = $f_plan;
}

if ($f_method === 'chargily') {
    $payWhere[] = "p.payment_method = 'chargily'";
} elseif ($f_method === 'manual') {
    $payWhere[] = "(p.payment_method IS NULL OR p.payment_method != 'chargily')";
}

if ($f_ref !== '') {
    $payWhere[]    = "r.referrer_name = :ref";
    $restoWhere[]  = "r.referrer_name = :ref";
    $payParams[':ref']   = $f_ref;
    $restoParams[':ref'] = $f_ref;
}

$paySqlWhere   = implode(' AND ', $payWhere);
$restoSqlWhere = implode(' AND ', $restoWhere);

// --- STATISTIQUES FILTRÉES ---
$stmtRev = $pdo->prepare("
    SELECT COALESCE(SUM(p.montant), 0)
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE $paySqlWhere
");
$stmtRev->execute($payParams);
$total_rev = (float)$stmtRev->fetchColumn();

$stmtMrr = $pdo->prepare("
    SELECT COALESCE(SUM(
        CASE
            WHEN r.plan = 'monthly' THEN :monthly
            WHEN r.plan = '3_months' THEN (:three_months / 3.0)
            WHEN r.plan = 'yearly' THEN (:yearly / 12.0)
            ELSE 0
        END
    ), 0)
    FROM restaurants r
    WHERE r.is_active = true
      AND r.plan != 'lifetime'
      AND (r.expires_at > NOW() OR r.expires_at IS NULL)
      AND " . str_replace('r.', 'r.', $restoSqlWhere)
);
$stmtMrr->execute(array_merge($restoParams, [
    ':monthly'      => $price_monthly,
    ':three_months' => $price_3_months,
    ':yearly'       => $price_yearly,
]));
$mrr = (float)$stmtMrr->fetchColumn();

$stmtActive = $pdo->prepare("
    SELECT COUNT(*)
    FROM restaurants r
    WHERE r.is_active = true
      AND (r.plan = 'lifetime' OR r.expires_at > NOW())
      AND $restoSqlWhere
");
$stmtActive->execute($restoParams);
$active_clients = (int)$stmtActive->fetchColumn();

$pending_payments = (int)$pdo->query("
    SELECT COUNT(*)
    FROM payments
    WHERE statut = 'en_attente'
")->fetchColumn();


// --- ALERTE EXPIRATION ---
$stmtExpiring = $pdo->query("
    SELECT id, nom, expires_at
    FROM restaurants
    WHERE is_active = true
      AND is_test = false
      AND plan != 'lifetime'
      AND expires_at BETWEEN NOW() AND NOW() + INTERVAL '3 days'
    ORDER BY expires_at ASC
");
$expiring_soon = $stmtExpiring->fetchAll();

// --- GRAPHIQUES (FILTRÉS) ---
$chartPayWhere  = $paySqlWhere;
$chartPayParams = $payParams;
if ($f_period === 'all') {
    $chartPayWhere .= " AND p.created_at >= NOW() - INTERVAL '6 months'";
}

$stmtChartRev = $pdo->prepare("
    SELECT TO_CHAR(p.created_at, 'YYYY-MM') as month, COALESCE(SUM(p.montant), 0) as total
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE $chartPayWhere
    GROUP BY month
    ORDER BY month ASC
");
$stmtChartRev->execute($chartPayParams);
$chart_data = $stmtChartRev->fetchAll();
$chart_labels = [];
$chart_values = [];
foreach ($chart_data as $row) {
    $chart_labels[] = $row['month'];
    $chart_values[] = (float)$row['total'];
}

$chartRestoWhere  = $restoSqlWhere;
$chartRestoParams = $restoParams;
if ($f_period === 'all') {
    $chartRestoWhere .= " AND r.created_at >= NOW() - INTERVAL '6 months'";
}

$stmtChartClients = $pdo->prepare("
    SELECT TO_CHAR(r.created_at, 'YYYY-MM') as month, COUNT(*) as total
    FROM restaurants r
    WHERE $chartRestoWhere
    GROUP BY month
    ORDER BY month ASC
");
$stmtChartClients->execute($chartRestoParams);
$new_clients_data = $stmtChartClients->fetchAll();
$new_clients_labels = [];
$new_clients_values = [];
foreach ($new_clients_data as $row) {
    $new_clients_labels[] = $row['month'];
    $new_clients_values[] = (int)$row['total'];
}

// --- CALCUL DES COMMISSIONS APPORTEURS PAR MOIS (REMISE À 0 CHAQUE MOIS) ---
$tax_sales_percent     = max(0.0, min(100.0, (float)($settings['tax_sales_percent'] ?? 0)));
$tax_fixed_monthly     = max(0.0, (float)($settings['tax_fixed_monthly'] ?? 0));
$insurance_monthly     = max(0.0, (float)($settings['insurance_monthly'] ?? 0));
$subscriptions_monthly = max(0.0, (float)($settings['subscriptions_monthly'] ?? 0));

$monthly_fixed_charges = $tax_fixed_monthly + $insurance_monthly + $subscriptions_monthly;

// Mois sélectionné (par défaut : le mois en cours, ex: '2026-12')
$current_month  = date('Y-m');
$selected_month = (isset($_GET['comm_month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['comm_month']))
    ? $_GET['comm_month']
    : $current_month;

// Liste des mois disponibles (mois en cours + mois passés ayant des paiements ou règlements)
$months_from_db = $pdo->query("
    SELECT DISTINCT TO_CHAR(created_at, 'YYYY-MM') AS m FROM payments
    UNION
    SELECT DISTINCT payout_month AS m FROM referrer_payouts
    ORDER BY m DESC
")->fetchAll(PDO::FETCH_COLUMN);

$available_months = array_values(array_unique(array_merge([$current_month, $selected_month], $months_from_db)));
rsort($available_months);

// 1. CA validé du mois sélectionné (net de remboursements, hors tests)
$stmtMonthCa = $pdo->prepare("
    SELECT COALESCE(SUM(GREATEST(0, p.montant - COALESCE(p.refunded_amount, 0))), 0)
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE p.statut = 'valide'
      AND r.is_test = false
      AND TO_CHAR(p.created_at, 'YYYY-MM') = :month
");
$stmtMonthCa->execute([':month' => $selected_month]);
$ca_selected_month = (float)$stmtMonthCa->fetchColumn();

// 2. Ventes validées par apporteur sur le mois sélectionné uniquement
$stmtCommissions = $pdo->prepare("
    SELECT r.referrer_name,
           r.commission_percentage,
           COALESCE(SUM(GREATEST(0, p.montant - COALESCE(p.refunded_amount, 0))), 0) AS total_ventes
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE p.statut = 'valide'
      AND r.is_test = false
      AND r.referrer_name IS NOT NULL
      AND TRIM(r.referrer_name) != ''
      AND TO_CHAR(p.created_at, 'YYYY-MM') = :month
    GROUP BY r.referrer_name, r.commission_percentage
    ORDER BY r.referrer_name ASC
");
$stmtCommissions->execute([':month' => $selected_month]);
$raw_commissions = $stmtCommissions->fetchAll();

// 3. Statuts de paiement des apporteurs pour ce mois
$stmtPayouts = $pdo->prepare("
    SELECT referrer_name, amount_paid, is_paid, paid_at
    FROM referrer_payouts
    WHERE payout_month = :month
");
$stmtPayouts->execute([':month' => $selected_month]);
$payouts_by_ref = [];
while ($pr = $stmtPayouts->fetch()) {
    $payouts_by_ref[trim($pr['referrer_name'])] = $pr;
}

// 4. Regrouper par apporteur pour le mois sélectionné
$grouped_commissions = [];
foreach ($raw_commissions as $row) {
    $name          = trim($row['referrer_name']);
    $ventes_brutes = (float)$row['total_ventes'];
    $pct_comm      = (float)$row['commission_percentage'];

    $impot_vente   = round($ventes_brutes * ($tax_sales_percent / 100.0), 2);
    $apres_impot_v = max(0.0, $ventes_brutes - $impot_vente);

    $part_fixes = 0.0;
    if ($ca_selected_month > 0 && $monthly_fixed_charges > 0) {
        $part_fixes = round($monthly_fixed_charges * ($ventes_brutes / $ca_selected_month), 2);
    }

    $base_nette = max(0.0, round($apres_impot_v - $part_fixes, 2));
    $commission = round($base_nette * ($pct_comm / 100.0), 2);

    if (!isset($grouped_commissions[$name])) {
        $payoutInfo = $payouts_by_ref[$name] ?? null;
        $grouped_commissions[$name] = [
            'referrer_name'    => $name,
            'rates'            => [],
            'total_ventes'     => 0.0,
            'deductions_total' => 0.0,
            'base_nette'       => 0.0,
            'total_commission' => 0.0,
            'is_paid'          => !empty($payoutInfo['is_paid']),
            'paid_at'          => $payoutInfo['paid_at'] ?? null,
            'amount_paid'      => (float)($payoutInfo['amount_paid'] ?? 0),
        ];
    }

    if (!in_array($pct_comm, $grouped_commissions[$name]['rates'], true)) {
        $grouped_commissions[$name]['rates'][] = $pct_comm;
    }
    $grouped_commissions[$name]['total_ventes']     += $ventes_brutes;
    $grouped_commissions[$name]['deductions_total'] += round($impot_vente + $part_fixes, 2);
    $grouped_commissions[$name]['base_nette']       += $base_nette;
    $grouped_commissions[$name]['total_commission'] += $commission;
}

$commissions_data = array_values($grouped_commissions);

// --- CALCUL DU BÉNÉFICE NET RÉEL (CUMUL GLOBAL POUR LA CARTE DU HAUT) ---
$stmtGlobalAll = $pdo->query("
    SELECT COALESCE(SUM(GREATEST(0, p.montant - COALESCE(p.refunded_amount, 0))), 0) AS total_ca,
           COUNT(DISTINCT TO_CHAR(p.created_at, 'YYYY-MM')) AS active_months
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE p.statut = 'valide' AND r.is_test = false
");
$globalAllRow = $stmtGlobalAll->fetch();
$total_fixed_charges_global = $monthly_fixed_charges * max(1, (int)($globalAllRow['active_months'] ?? 1));
$total_sales_tax_deducted   = round((float)$total_rev * ($tax_sales_percent / 100.0), 2);
$total_commissions_payout   = (float)$pdo->query("SELECT COALESCE(SUM(amount_paid), 0) FROM referrer_payouts WHERE is_paid = true")->fetchColumn();

$net_profit = round(
    (float)$total_rev - $total_sales_tax_deducted - $total_fixed_charges_global - $total_commissions_payout,
    2
);
// --- REMBOURSEMENTS (HORS TESTS) ---
$total_refunded_global = (float)$pdo->query("
    SELECT COALESCE(SUM(COALESCE(p.refunded_amount, 0)), 0)
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE r.is_test = false
      AND (COALESCE(p.refunded_amount, 0) > 0 OR p.statut = 'rembourse')
")->fetchColumn();
$total_refunded_global = round($total_refunded_global, 2);

$net_revenue_after_refunds = max(0.0, round((float)$total_rev - $total_refunded_global, 2));
$net_profit = round($net_profit - $total_refunded_global, 2);

$stmtEligiblePay = $pdo->query("
    SELECT p.id, p.plan, p.montant, COALESCE(p.refunded_amount, 0) AS refunded_amount,
           p.statut, p.created_at, p.reference, p.payment_method, p.chargily_checkout_id,
           r.id AS resto_id, r.nom AS resto_nom, r.is_test
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE p.statut = 'valide'
      AND COALESCE(p.refunded_amount, 0) < p.montant
    ORDER BY p.created_at DESC
    LIMIT 200
");
$eligible_payments = $stmtEligiblePay->fetchAll();

$stmtRefundsList = $pdo->query("
    SELECT p.id, p.plan, p.montant, COALESCE(p.refunded_amount, 0) AS refunded_amount, p.refund_reason, p.refunded_at, p.statut, p.created_at, r.nom AS resto_nom
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE COALESCE(p.refunded_amount, 0) > 0 OR p.statut = 'rembourse'
    ORDER BY COALESCE(p.refunded_at, p.created_at) DESC
");
$refunds_list = $stmtRefundsList->fetchAll();

// --- RECHERCHE & PAGINATION ---
$page   = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit  = 10;
$offset = ($page - 1) * $limit;
$search = isset($_GET['search']) ? trim($_GET['search']) : '';

$whereClause = "WHERE 1=1";
$params = [];
if ($search !== '') {
    $whereClause .= " AND (nom ILIKE ? OR slug ILIKE ? OR email ILIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

$total_restos = $pdo->prepare("SELECT COUNT(*) FROM restaurants $whereClause");
$total_restos->execute($params);
$total_count = (int)$total_restos->fetchColumn();
$total_pages = max(1, (int)ceil($total_count / $limit));

$stmt = $pdo->prepare("SELECT * FROM restaurants $whereClause ORDER BY created_at DESC LIMIT $limit OFFSET $offset");
$stmt->execute($params);
$restos = $stmt->fetchAll();

// --- INTERCEPTION POUR LA RECHERCHE AJAX ---
if (isset($_GET['ajax_search'])) {
    if (empty($restos)) {
        echo '<tr><td colspan="6" class="text-center py-6 text-gray-500">Aucun restaurant trouvé.</td></tr>';
    } else {
        $stmtP = $pdo->prepare("SELECT id FROM payments WHERE restaurant_id = ? AND statut = 'en_attente' LIMIT 1");
        foreach ($restos as $r) {
            $is_expired = $r['plan'] !== 'lifetime' && !empty($r['expires_at']) && strtotime($r['expires_at']) < time();
            $is_online  = !empty($r['is_active']) && !$is_expired;
            $stmtP->execute([$r['id']]);
            $has_pending = (bool)$stmtP->fetch();
            $jsName = json_encode($r['nom'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
            $jsExpiry = json_encode($r['expires_at'] ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
            $jsResto = htmlspecialchars(json_encode($r, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
            ?>
            <tr class="border-b border-gray-50 hover:bg-gray-50 transition-colors <?= !empty($r['is_test']) ? 'bg-gray-100 opacity-60' : '' ?>">
                <td class="p-4">
                    <div class="font-bold text-gray-800"><?= htmlspecialchars($r['nom']) ?></div>
                    <div class="text-xs text-gray-500">/<?= htmlspecialchars($r['slug']) ?></div>
                    <?php if (!empty($r['is_test'])): ?><span class="inline-block mt-1 bg-gray-200 text-gray-600 text-[10px] font-bold px-2 py-0.5 rounded-full">MODE TEST</span><?php endif; ?>
                    <?php if ($has_pending): ?><span class="inline-block mt-1 bg-yellow-100 text-yellow-700 text-[10px] font-bold px-2 py-0.5 rounded-full">⚠️ Paiement en attente</span><?php endif; ?>
                    <?php if (!empty($r['referrer_name'])): ?>
                        <span class="inline-block mt-1 bg-purple-100 text-purple-700 text-[10px] font-bold px-2 py-0.5 rounded-full" title="Apporteur d'affaires">
                            <i class="fa-solid fa-handshake"></i> <?= htmlspecialchars($r['referrer_name']) ?> (<?= htmlspecialchars((string)$r['commission_percentage']) ?>%)
                        </span>
                    <?php endif; ?>
                </td>
                <td class="p-4"><span class="bg-gray-100 text-gray-700 px-2.5 py-1 rounded-md text-xs font-bold uppercase"><?= htmlspecialchars($plans_fr[$r['plan']] ?? $r['plan']) ?></span></td>
                <td class="p-4 text-sm text-gray-600"><?= $r['plan'] === 'lifetime' ? '<span class="text-green-600 font-bold">À vie</span>' : (!empty($r['expires_at']) ? date('d/m/Y', strtotime($r['expires_at'])) : 'Non défini') ?></td>
                <td class="p-4"><?php if ($is_online): ?><span class="bg-green-100 text-green-700 px-2.5 py-1 rounded-md text-xs font-bold">En ligne</span><?php else: ?><span class="bg-red-100 text-red-700 px-2.5 py-1 rounded-md text-xs font-bold">Hors ligne</span><?php endif; ?></td>
                <td class="p-4 text-center">
                    <button type="button" onclick="toggleTestMode(<?= (int)$r['id'] ?>, this)" class="px-3 py-1 rounded-full text-xs font-bold transition-colors <?= !empty($r['is_test']) ? 'bg-gray-800 text-white' : 'bg-gray-200 text-gray-600 hover:bg-gray-300' ?>">
                        <?= !empty($r['is_test']) ? 'TEST' : 'RÉEL' ?>
                    </button>
                </td>
                <td class="p-4 text-right whitespace-nowrap">
                    <form action="actions/impersonate.php" method="POST" class="inline" onsubmit="return confirm('Prendre le contrôle de ce compte ?')"><input type="hidden" name="resto_id" value="<?= (int)$r['id'] ?>"><button type="submit" class="text-gray-400 hover:text-purple-600 p-2 inline-block" title="Se connecter en tant que"><i class="fa-solid fa-user-secret"></i></button></form>
                    <button type="button" onclick='openStatsModal(<?= (int)$r['id'] ?>, <?= $jsName ?>)' class="text-gray-400 hover:text-blue-600 p-2" title="Statistiques"><i class="fa-solid fa-eye"></i></button>
                    <button type="button" class="sa-qr-btn text-gray-400 hover:text-orange-600 p-2" title="QR Code" data-nom="<?= htmlspecialchars($r['nom'], ENT_QUOTES, 'UTF-8') ?>" data-slug="<?= htmlspecialchars($r['slug'], ENT_QUOTES, 'UTF-8') ?>" data-logo="<?= htmlspecialchars($r['logo_url'] ?? '', ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-qrcode"></i></button>

                    <div class="relative inline-block text-left ml-1">
                        <button type="button" onclick="toggleKebab(event, this)" class="text-gray-400 hover:text-gray-800 p-2 rounded-full hover:bg-gray-100 transition-colors relative z-10"><i class="fa-solid fa-ellipsis-vertical"></i></button>

                        <div class="kebab-dropdown fixed w-48 bg-white rounded-xl shadow-xl border border-gray-100 flex-col z-[9999] py-1">
                            <button type="button" onclick='openAddDaysModal(<?= (int)$r['id'] ?>, <?= $jsName ?>, <?= $jsExpiry ?>)' class="text-left w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"><i class="fa-solid fa-calendar-plus w-4 text-green-500"></i> Ajouter des jours</button>
                            <button type="button" onclick="openEmailModal(<?= (int)$r['id'] ?>)" class="text-left w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"><i class="fa-solid fa-envelope w-4 text-indigo-500"></i> Envoyer un email</button>
                            <form action="actions/reset_password_admin.php" method="POST" onsubmit="return confirm('Réinitialiser le mot de passe ?')">
                                <input type="hidden" name="resto_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" class="text-left w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"><i class="fa-solid fa-key w-4 text-yellow-500"></i> Reset mot de passe</button>
                            </form>
                            <div class="h-px bg-gray-100 my-1"></div>
                            <button type="button" onclick="openEditModal(<?= $jsResto ?>)" class="text-left w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"><i class="fa-solid fa-pen w-4 text-orange-500"></i> Modifier</button>
                            <button type="button" onclick='openDeleteModal(<?= (int)$r['id'] ?>, <?= $jsName ?>)' class="text-left w-full px-4 py-2 text-sm text-red-600 hover:bg-red-50 flex items-center gap-2"><i class="fa-solid fa-trash w-4"></i> Supprimer</button>
                        </div>
                    </div>
                </td>
            </tr>
            <?php
        }
    }
    exit;
}

// --- HISTORIQUE PAIEMENTS (filtres serveur pf_* , indépendants des filtres tableau de bord f_*) ---
$pf_statut = (isset($_GET['pf_statut']) && in_array($_GET['pf_statut'], ['en_attente', 'valide', 'refuse', 'rembourse'], true)) ? $_GET['pf_statut'] : '';
$pf_plan   = (isset($_GET['pf_plan']) && array_key_exists($_GET['pf_plan'], $plans_fr)) ? $_GET['pf_plan'] : '';
$pf_method = (isset($_GET['pf_method']) && in_array($_GET['pf_method'], ['chargily', 'ccp_baridimob', 'cheque', 'especes', 'manuel'], true)) ? $_GET['pf_method'] : '';
$pf_period = (isset($_GET['pf_period']) && in_array($_GET['pf_period'], $allowed_periods, true)) ? $_GET['pf_period'] : 'all';
$pf_from   = (isset($_GET['pf_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['pf_from'])) ? $_GET['pf_from'] : '';
$pf_to     = (isset($_GET['pf_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['pf_to'])) ? $_GET['pf_to'] : '';
$pf_q      = isset($_GET['pf_q']) ? trim((string)$_GET['pf_q']) : '';

$payHistWhere = ["1=1"];
$payHistParams = [];
if ($pf_statut !== '') {
    $payHistWhere[] = "p.statut = :pf_statut";
    $payHistParams[':pf_statut'] = $pf_statut;
}
if ($pf_plan !== '') {
    $payHistWhere[] = "p.plan = :pf_plan";
    $payHistParams[':pf_plan'] = $pf_plan;
}
if ($pf_method === 'manuel') {
    $payHistWhere[] = "COALESCE(p.payment_method, '') <> 'chargily'";
} elseif ($pf_method === 'ccp_baridimob') {
    $payHistWhere[] = "(p.payment_method = 'ccp_baridimob' OR p.payment_method IS NULL)";
} elseif ($pf_method !== '') {
    $payHistWhere[] = "p.payment_method = :pf_method";
    $payHistParams[':pf_method'] = $pf_method;
}
if ($pf_period === 'this_month') {
    $payHistWhere[] = "TO_CHAR(p.created_at, 'YYYY-MM') = TO_CHAR(NOW(), 'YYYY-MM')";
} elseif ($pf_period === '7d') {
    $payHistWhere[] = "p.created_at >= NOW() - INTERVAL '7 days'";
} elseif ($pf_period === '30d') {
    $payHistWhere[] = "p.created_at >= NOW() - INTERVAL '30 days'";
} elseif ($pf_period === '3m') {
    $payHistWhere[] = "p.created_at >= NOW() - INTERVAL '3 months'";
} elseif ($pf_period === '6m') {
    $payHistWhere[] = "p.created_at >= NOW() - INTERVAL '6 months'";
} elseif ($pf_period === 'year') {
    $payHistWhere[] = "DATE_PART('year', p.created_at) = DATE_PART('year', NOW())";
} elseif ($pf_period === 'custom') {
    if ($pf_from !== '') {
        $payHistWhere[] = "p.created_at::date >= :pf_from";
        $payHistParams[':pf_from'] = $pf_from;
    }
    if ($pf_to !== '') {
        $payHistWhere[] = "p.created_at::date <= :pf_to";
        $payHistParams[':pf_to'] = $pf_to;
    }
}
if ($pf_q !== '') {
    $payHistWhere[] = "(r.nom ILIKE :pf_q1 OR COALESCE(p.reference, '') ILIKE :pf_q2 OR COALESCE(p.chargily_checkout_id, '') ILIKE :pf_q3 OR CAST(p.id AS text) = :pf_q_id)";
    $payHistParams[':pf_q1'] = '%' . $pf_q . '%';
    $payHistParams[':pf_q2'] = '%' . $pf_q . '%';
    $payHistParams[':pf_q3'] = '%' . $pf_q . '%';
    $payHistParams[':pf_q_id'] = $pf_q;
}
$payHistSqlWhere = implode(' AND ', $payHistWhere);

$stmtPayHistCount = $pdo->prepare("SELECT COUNT(*) FROM payments p JOIN restaurants r ON p.restaurant_id = r.id WHERE $payHistSqlWhere");
$stmtPayHistCount->execute($payHistParams);
$payHistTotal = (int)$stmtPayHistCount->fetchColumn();

$stmtPaymentsHist = $pdo->prepare("
    SELECT p.*, r.nom as resto_nom
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    WHERE $payHistSqlWhere
    ORDER BY p.created_at DESC
    LIMIT 100
");
$stmtPaymentsHist->execute($payHistParams);
$payments = $stmtPaymentsHist->fetchAll();
$all_restos_for_select = $pdo->query("
    SELECT id, nom, slug, plan, subscription_status, expires_at, telephone, is_early_adopter,
           billing_name, billing_address, billing_activity, billing_nif, billing_rc, billing_nis,
           (SELECT COUNT(*) FROM payments p WHERE p.restaurant_id = restaurants.id AND p.statut = 'en_attente' AND COALESCE(p.payment_method, '') <> 'chargily') AS pending_count,
           (SELECT u.email FROM users u WHERE u.restaurant_id = restaurants.id AND u.role = 'gerant' ORDER BY u.id LIMIT 1) AS gerant_email
    FROM restaurants ORDER BY nom ASC
")->fetchAll();

// --- FACTURES MANUELLES (super-admin) : paiements validés proposés + factures déjà émises ---
$invoice_payments = $pdo->query("
    SELECT p.id, p.plan, p.montant, p.payment_method, p.reference, p.created_at,
           r.id AS resto_id, r.nom AS resto_nom, r.telephone AS resto_telephone,
           r.billing_name, r.billing_address, r.billing_activity, r.billing_nif, r.billing_rc, r.billing_nis,
           (SELECT u.email FROM users u WHERE u.restaurant_id = r.id AND u.role = 'gerant' ORDER BY u.id LIMIT 1) AS gerant_email,
           b.period_start AS bon_start, b.period_end AS bon_end
    FROM payments p
    JOIN restaurants r ON p.restaurant_id = r.id
    LEFT JOIN invoices b ON b.payment_id = p.id AND b.doc_type = 'bon'
    WHERE p.statut = 'valide'
    ORDER BY p.created_at DESC
    LIMIT 300
")->fetchAll();

$factures_list = [];
try {
    $factures_list = $pdo->query("
        SELECT i.*, r.nom AS resto_nom, p.reference AS pay_ref
        FROM invoices i
        LEFT JOIN restaurants r ON r.id = i.restaurant_id
        LEFT JOIN payments p ON p.id = i.payment_id
        WHERE i.doc_type = 'facture'
        ORDER BY i.id DESC
        LIMIT 100
    ")->fetchAll();
} catch (Throwable $e) {
    error_log('Liste des factures super-admin indisponible : ' . $e->getMessage());
}
$sign_secret_inv = getenv('RECEIPT_SIGN_SECRET') ?: '';

// --- BONS (reçus) : liste des bons émis + paiements validés sans encore de bon ---
$bons_list = [];
try {
    $bons_list = $pdo->query("
        SELECT i.*, r.nom AS resto_nom, p.reference AS pay_ref
        FROM invoices i
        LEFT JOIN restaurants r ON r.id = i.restaurant_id
        LEFT JOIN payments p ON p.id = i.payment_id
        WHERE i.doc_type = 'bon'
        ORDER BY i.id DESC
        LIMIT 100
    ")->fetchAll();
} catch (Throwable $e) {
    error_log('Liste des bons super-admin indisponible : ' . $e->getMessage());
}
$bons_pending_payments = [];
try {
    $bons_pending_payments = $pdo->query("
        SELECT p.id, p.plan, p.montant, p.reference, p.created_at, r.nom AS resto_nom
        FROM payments p
        JOIN restaurants r ON p.restaurant_id = r.id
        LEFT JOIN invoices b ON b.payment_id = p.id AND b.doc_type = 'bon'
        WHERE p.statut = 'valide' AND b.id IS NULL
        ORDER BY p.created_at DESC
        LIMIT 50
    ")->fetchAll();
} catch (Throwable $e) {
    error_log('Liste des paiements sans bon indisponible : ' . $e->getMessage());
}
// --- LISTE DES APPORTEURS D'AFFAIRES ---
$referrers_list = $pdo->query("SELECT id, name, default_commission FROM referrers ORDER BY name ASC")->fetchAll();

// --- SUGGESTIONS ---
$stmtSugg = $pdo->query("
    SELECT s.*, r.nom as resto_nom
    FROM suggestions s
    JOIN restaurants r ON s.restaurant_id = r.id
    ORDER BY s.created_at DESC
");
$suggestions = $stmtSugg->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>FenneTech - Super Admin</title>
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/qr-print.css?v=2">
    <script src="https://cdn.jsdelivr.net/npm/qr-code-styling@1.5.0/lib/qr-code-styling.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="assets/js/qr-download.js?v=2"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap');
        body { font-family: 'Inter', sans-serif; }
        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: #f1f1f1; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 3px; }
.kebab-dropdown {
    display: none;
    background-color: #ffffff !important;
    opacity: 1 !important;
    filter: none !important;
}
.kebab-dropdown.show {
    display: flex;
}
    </style>
</head>
<body class="bg-gray-100 flex h-screen overflow-hidden relative">

    <div id="mobile-overlay" class="fixed inset-0 bg-black/50 z-30 hidden md:hidden" onclick="toggleSidebar()"></div>

    <!-- SIDEBAR -->
    <aside id="sidebar" class="fixed inset-y-0 left-0 w-64 bg-gray-900 text-white flex flex-col shadow-2xl z-40 transform -translate-x-full md:relative md:translate-x-0 transition-transform duration-300 ease-in-out">
        <div class="h-20 flex items-center justify-between px-4 border-b border-gray-800">
            <img src="assets/images/FenneTechLogo.png" alt="FenneTech" class="h-10 w-auto mx-auto">
            <button type="button" class="md:hidden text-gray-400 hover:text-white" onclick="toggleSidebar()"><i class="fa-solid fa-xmark text-xl"></i></button>
        </div>
        <nav class="flex-1 py-6 flex flex-col gap-2 px-4 overflow-y-auto">
            <a href="#" onclick="showTab('dashboard'); return false;" id="nav-dashboard" class="nav-link flex items-center gap-3 px-4 py-3 rounded-lg bg-orange-600 text-white transition-all"><i class="fa-solid fa-chart-pie w-5"></i> Tableau de Bord</a>
            <a href="#" onclick="showTab('restaurants'); return false;" id="nav-restaurants" class="nav-link flex items-center gap-3 px-4 py-3 rounded-lg text-gray-400 hover:bg-gray-800 hover:text-white transition-all"><i class="fa-solid fa-store w-5"></i> Restaurants</a>
            <a href="#" onclick="showTab('payments'); return false;" id="nav-payments" class="nav-link flex items-center gap-3 px-4 py-3 rounded-lg text-gray-400 hover:bg-gray-800 hover:text-white transition-all"><i class="fa-solid fa-money-bill-wave w-5"></i> Paiements</a>
            <a href="#" onclick="showTab('bons'); return false;" id="nav-bons" class="nav-link flex items-center gap-3 px-4 py-3 rounded-lg text-gray-400 hover:bg-gray-800 hover:text-white transition-all"><i class="fa-solid fa-receipt w-5"></i> Bons</a>
            <a href="#" onclick="showTab('factures'); return false;" id="nav-factures" class="nav-link flex items-center gap-3 px-4 py-3 rounded-lg text-gray-400 hover:bg-gray-800 hover:text-white transition-all"><i class="fa-solid fa-file-invoice w-5"></i> Factures</a>
            <a href="#" onclick="showTab('refunds'); return false;" id="nav-refunds" class="nav-link flex items-center gap-3 px-4 py-3 rounded-lg text-gray-400 hover:bg-gray-800 hover:text-white transition-all"><i class="fa-solid fa-rotate-left w-5"></i> Remboursements</a>
            <a href="#" onclick="showTab('suggestions'); return false;" id="nav-suggestions" class="nav-link flex items-center gap-3 px-4 py-3 rounded-lg text-gray-400 hover:bg-gray-800 hover:text-white transition-all"><i class="fa-solid fa-lightbulb w-5"></i> Suggestions</a>
            <a href="#" onclick="showTab('settings'); return false;" id="nav-settings" class="nav-link flex items-center gap-3 px-4 py-3 rounded-lg text-gray-400 hover:bg-gray-800 hover:text-white transition-all"><i class="fa-solid fa-gear w-5"></i> Paramètres</a>
        </nav>
        <div class="p-4 border-t border-gray-800">
            <a href="logout.php" class="flex items-center gap-3 px-4 py-3 rounded-lg text-red-400 hover:bg-red-500/10 hover:text-red-300 transition-all"><i class="fa-solid fa-arrow-right-from-bracket w-5"></i> Déconnexion</a>
        </div>
    </aside>

    <!-- MAIN CONTENT -->
    <main class="flex-1 flex flex-col overflow-y-auto">
        <header class="bg-white h-20 flex items-center justify-between px-4 md:px-8 shadow-sm z-10 shrink-0">
            <div class="flex items-center gap-3">
                <button type="button" class="md:hidden text-gray-600 hover:text-gray-900" onclick="toggleSidebar()"><i class="fa-solid fa-bars text-xl"></i></button>
                <h1 class="text-xl md:text-2xl font-bold text-gray-800" id="page-title">Tableau de Bord</h1>
            </div>
            <div class="flex items-center gap-4">
                <span class="hidden sm:inline text-sm font-medium text-gray-500">Admin FenneTech</span>
                <div class="w-10 h-10 bg-orange-100 text-orange-600 rounded-full flex items-center justify-center font-bold"><i class="fa-solid fa-user-shield"></i></div>
            </div>
        </header>



<!-- TAB: DASHBOARD -->
        <div id="tab-dashboard" class="p-4 md:p-8">
            <form method="GET" action="super_admin.php" id="dashboard-filters-form" class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 mb-6">
                <input type="hidden" name="comm_month" value="<?= htmlspecialchars($selected_month) ?>">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end">
                    <div>
                        <label for="f_period" class="block text-xs font-bold text-gray-500 uppercase mb-1">Période</label>
                        <select name="f_period" id="f_period" onchange="toggleCustomDates(this.value)" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-gray-50 focus:border-orange-500 outline-none">
                            <option value="all" <?= $f_period === 'all' ? 'selected' : '' ?>>Toute la période</option>
                            <option value="this_month" <?= $f_period === 'this_month' ? 'selected' : '' ?>>Mois en cours</option>
                            <option value="7d" <?= $f_period === '7d' ? 'selected' : '' ?>>7 derniers jours</option>
                            <option value="30d" <?= $f_period === '30d' ? 'selected' : '' ?>>30 derniers jours</option>
                            <option value="3m" <?= $f_period === '3m' ? 'selected' : '' ?>>3 derniers mois</option>
                            <option value="6m" <?= $f_period === '6m' ? 'selected' : '' ?>>6 derniers mois</option>
                            <option value="year" <?= $f_period === 'year' ? 'selected' : '' ?>>Cette année</option>
                            <option value="custom" <?= $f_period === 'custom' ? 'selected' : '' ?>>Dates personnalisées</option>
                        </select>
                    </div>

                    <div>
                        <label for="f_plan" class="block text-xs font-bold text-gray-500 uppercase mb-1">Formule</label>
                        <select name="f_plan" id="f_plan" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-gray-50 focus:border-orange-500 outline-none">
                            <option value="">Toutes les formules</option>
                            <?php foreach ($plans_fr as $pKey => $pLabel): ?>
                                <option value="<?= htmlspecialchars($pKey) ?>" <?= $f_plan === $pKey ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($pLabel) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div>
                        <label for="f_method" class="block text-xs font-bold text-gray-500 uppercase mb-1">Mode de paiement</label>
                        <select name="f_method" id="f_method" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-gray-50 focus:border-orange-500 outline-none">
                            <option value="">Tous les modes</option>
                            <option value="chargily" <?= $f_method === 'chargily' ? 'selected' : '' ?>>E-Paiement (Chargily)</option>
                            <option value="manual" <?= $f_method === 'manual' ? 'selected' : '' ?>>Manuel (Cash / CCP / BaridiMob)</option>
                        </select>
                    </div>

                    <div>
                        <label for="f_ref" class="block text-xs font-bold text-gray-500 uppercase mb-1">Apporteur</label>
                        <select name="f_ref" id="f_ref" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-gray-50 focus:border-orange-500 outline-none">
                            <option value="">Tous les apporteurs</option>
                            <?php foreach ($referrers_list as $ref): ?>
                                <option value="<?= htmlspecialchars($ref['name']) ?>" <?= $f_ref === $ref['name'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ref['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="flex gap-2">
                        <button type="submit" class="flex-1 bg-orange-600 hover:bg-orange-700 text-white font-bold py-2 px-4 rounded-lg text-sm transition">
                            <i class="fa-solid fa-filter mr-1"></i> Filtrer
                        </button>
                        <a href="super_admin.php" class="bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold py-2 px-3 rounded-lg text-sm transition" title="Réinitialiser">
                            <i class="fa-solid fa-rotate-left"></i>
                        </a>
</div>
                </div>

                <div id="custom-dates-row" class="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-3 pt-3 border-t border-gray-100 <?= $f_period === 'custom' ? '' : 'hidden' ?>">
                    <div>
                        <label for="f_from" class="block text-xs font-bold text-gray-500 uppercase mb-1">Du</label>
                        <input type="date" name="f_from" id="f_from" value="<?= htmlspecialchars($f_from) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-gray-50 focus:border-orange-500 outline-none">
                    </div>
                    <div>
                        <label for="f_to" class="block text-xs font-bold text-gray-500 uppercase mb-1">Au</label>
                        <input type="date" name="f_to" id="f_to" value="<?= htmlspecialchars($f_to) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-gray-50 focus:border-orange-500 outline-none">
                    </div>
                </div>
            </form>

            <?php if (count($expiring_soon) > 0): ?>
                <div class="bg-orange-50 border-l-4 border-orange-500 p-4 rounded-r-xl mb-6 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="flex items-start sm:items-center gap-3">
                        <i class="fa-solid fa-triangle-exclamation text-orange-500 text-xl mt-1 sm:mt-0"></i>
                        <div>
                            <h4 class="font-bold text-orange-800 text-sm">Abonnements expirant bientôt (dans moins de 3 jours) :</h4>
                            <div class="text-xs text-orange-700 mt-1 flex flex-wrap gap-2">
                                <?php foreach ($expiring_soon as $exp): ?>
                                    <span class="bg-orange-100 px-2 py-0.5 rounded font-semibold">
                                        <?= htmlspecialchars($exp['nom']) ?> (le <?= date('d/m', strtotime($exp['expires_at'])) ?>)
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <button type="button" onclick="showTab('restaurants')" class="text-xs bg-orange-600 text-white px-3 py-1.5 rounded-lg font-bold hover:bg-orange-700 self-start sm:self-auto shrink-0">Gérer</button>
                </div>
            <?php endif; ?>

<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4 md:gap-6 mb-8">
                <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100"><div class="flex items-center justify-between mb-4"><h3 class="text-sm font-bold text-gray-500 uppercase">Revenu Total</h3><div class="w-8 h-8 bg-green-100 text-green-600 rounded-full flex items-center justify-center"><i class="fa-solid fa-wallet"></i></div></div><p class="text-3xl font-extrabold text-gray-800"><?= number_format((float)$total_rev, 0, ',', ' ') ?> <span class="text-lg text-gray-400">DZD</span></p></div>
                <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100"><div class="flex items-center justify-between mb-4"><h3 class="text-sm font-bold text-gray-500 uppercase">MRR (Mensuel)</h3><div class="w-8 h-8 bg-blue-100 text-blue-600 rounded-full flex items-center justify-center"><i class="fa-solid fa-chart-line"></i></div></div><p class="text-3xl font-extrabold text-gray-800"><?= number_format((float)$mrr, 0, ',', ' ') ?> <span class="text-lg text-gray-400">DZD</span></p></div>
                <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100"><div class="flex items-center justify-between mb-4"><h3 class="text-sm font-bold text-gray-500 uppercase">Clients Actifs</h3><div class="w-8 h-8 bg-purple-100 text-purple-600 rounded-full flex items-center justify-center"><i class="fa-solid fa-users"></i></div></div><p class="text-3xl font-extrabold text-gray-800"><?= (int)$active_clients ?></p></div>
                <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 border-l-4 border-l-orange-500"><div class="flex items-center justify-between mb-4"><h3 class="text-sm font-bold text-gray-500 uppercase">À Valider</h3><div class="w-8 h-8 bg-orange-100 text-orange-600 rounded-full flex items-center justify-center"><i class="fa-solid fa-clock"></i></div></div><p class="text-3xl font-extrabold text-gray-800"><?= (int)$pending_payments ?></p></div>
                <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 border-l-4 <?= $net_profit >= 0 ? 'border-l-emerald-500' : 'border-l-red-500' ?>">
                    <div class="flex items-center justify-between mb-4">
                        <h3 class="text-sm font-bold text-gray-500 uppercase">Bénéfice Net</h3>
                        <div class="w-8 h-8 <?= $net_profit >= 0 ? 'bg-emerald-100 text-emerald-600' : 'bg-red-100 text-red-600' ?> rounded-full flex items-center justify-center">
                            <i class="fa-solid fa-sack-dollar"></i>
                        </div>
                    </div>
                    <p class="text-2xl xl:text-3xl font-extrabold <?= $net_profit >= 0 ? 'text-emerald-700' : 'text-red-600' ?>">
                        <?= number_format($net_profit, 2, ',', ' ') ?> <span class="text-base font-bold text-gray-400">DZD</span>
                    </p>
                    <p class="text-[11px] text-gray-400 mt-2">
                        Après charges (<?= number_format($total_sales_tax_deducted + $total_fixed_charges_global, 0, ',', ' ') ?>) & commissions (<?= number_format($total_commissions_payout, 0, ',', ' ') ?>)
                    </p>
                </div>
            </div>


            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
                <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100"><h3 class="text-lg font-bold text-gray-800 mb-4">Évolution des Revenus</h3><div class="h-64 w-full"><canvas id="revenueChart"></canvas></div></div>
                <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100"><h3 class="text-lg font-bold text-gray-800 mb-4">Nouveaux Clients</h3><div class="h-64 w-full"><canvas id="clientsChart"></canvas></div></div>
            </div>

<div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 mb-8">
                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3 mb-5">
                    <div>
                        <h3 class="text-lg font-bold text-gray-800">
                            <i class="fa-solid fa-handshake text-purple-500 mr-2"></i>
                            Commissions des apporteurs d'affaires
                        </h3>
                        <p class="text-xs text-gray-500 mt-0.5">
                            Remise à zéro automatique chaque 1er du mois · Charges : <strong><?= number_format($monthly_fixed_charges, 2, ',', ' ') ?> DZD/mois</strong>
                            <?php if ($tax_sales_percent > 0): ?> · Impôt vente : <strong><?= htmlspecialchars((string)$tax_sales_percent) ?>%</strong><?php endif; ?>
                        </p>
                    </div>

<form method="GET" action="super_admin.php" class="flex items-center gap-2">
                        <input type="hidden" name="f_period" value="<?= htmlspecialchars($f_period) ?>">
                        <input type="hidden" name="f_from" value="<?= htmlspecialchars($f_from) ?>">
                        <input type="hidden" name="f_to" value="<?= htmlspecialchars($f_to) ?>">
                        <input type="hidden" name="f_plan" value="<?= htmlspecialchars($f_plan) ?>">
                        <input type="hidden" name="f_method" value="<?= htmlspecialchars($f_method) ?>">
                        <input type="hidden" name="f_ref" value="<?= htmlspecialchars($f_ref) ?>">
                        <label for="comm_month" class="text-xs font-bold uppercase text-gray-500">Mois :</label>
                        <select name="comm_month" id="comm_month" onchange="this.form.submit()" class="border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold text-gray-800 bg-gray-50 focus:border-purple-500 outline-none">
                            <?php foreach ($available_months as $m):
                                $ts = strtotime($m . '-01');
                                $label = date('m/Y', $ts) . ($m === $current_month ? ' (Mois en cours)' : '');
                            ?>
                                <option value="<?= htmlspecialchars($m) ?>" <?= $m === $selected_month ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>

                <?php if (empty($commissions_data)): ?>
                    <div class="p-6 bg-gray-50 rounded-xl border border-dashed border-gray-200 text-center text-sm text-gray-500">
                        Aucune commission générée sur le mois <strong><?= htmlspecialchars(date('m/Y', strtotime($selected_month . '-01'))) ?></strong> (compteur à <strong>0,00 DZD</strong>).
                    </div>
                <?php else: ?>
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                        <?php foreach ($commissions_data as $comm):
                            $ratesLabel = implode('% / ', array_map(fn($r) => rtrim(rtrim(number_format($r, 2, '.', ''), '0'), '.'), $comm['rates'])) . '%';
                            $isPaid = !empty($comm['is_paid']);
                        ?>
                            <div class="p-4 rounded-xl border flex flex-col justify-between gap-3 <?= $isPaid ? 'bg-emerald-50/40 border-emerald-200' : 'bg-gray-50 border-gray-200' ?>">
                                <div class="flex justify-between items-start gap-2">
                                    <div>
                                        <div class="flex items-center gap-2">
                                            <p class="font-bold text-gray-800"><?= htmlspecialchars($comm['referrer_name']) ?></p>
                                            <?php if ($isPaid): ?>
                                                <span class="bg-emerald-100 text-emerald-700 text-[10px] font-bold px-2 py-0.5 rounded-full">
                                                    <i class="fa-solid fa-check mr-1"></i>PAYÉ
                                                </span>
                                            <?php else: ?>
                                                <span class="bg-amber-100 text-amber-700 text-[10px] font-bold px-2 py-0.5 rounded-full">
                                                    EN ATTENTE
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <p class="text-xs text-gray-500 mt-0.5">Taux : <?= htmlspecialchars($ratesLabel) ?> sur base nette</p>
                                    </div>
                                    <div class="text-right">
                                        <p class="text-xs text-gray-500 uppercase font-bold"><?= $isPaid ? 'Versé' : 'À payer' ?></p>
                                        <p class="text-lg font-extrabold <?= $isPaid ? 'text-emerald-600' : 'text-purple-600' ?>">
                                            <?= number_format($comm['total_commission'], 2, ',', ' ') ?> DZD
                                        </p>
                                    </div>
                                </div>

                                <div class="text-xs text-gray-600 border-t border-gray-200 pt-2 flex flex-col gap-1">
                                    <div class="flex justify-between"><span>Ventes brutes :</span><span><?= number_format($comm['total_ventes'], 2, ',', ' ') ?> DZD</span></div>
                                    <div class="flex justify-between text-red-600"><span>Charges déduites :</span><span>-<?= number_format($comm['deductions_total'], 2, ',', ' ') ?> DZD</span></div>
                                    <div class="flex justify-between font-bold text-gray-800"><span>Base nette :</span><span><?= number_format($comm['base_nette'], 2, ',', ' ') ?> DZD</span></div>
                                </div>

                                <form action="actions/toggle_referrer_payout.php" method="POST" class="pt-2 border-t border-gray-200 flex items-center justify-between gap-2">
                                    <input type="hidden" name="referrer_name" value="<?= htmlspecialchars($comm['referrer_name']) ?>">
                                    <input type="hidden" name="payout_month" value="<?= htmlspecialchars($selected_month) ?>">
                                    <input type="hidden" name="amount_paid" value="<?= htmlspecialchars((string)$comm['total_commission']) ?>">

                                    <?php if ($isPaid): ?>
                                        <span class="text-[11px] text-emerald-700 font-medium">
                                            Payé le <?= !empty($comm['paid_at']) ? date('d/m/Y', strtotime($comm['paid_at'])) : '-' ?>
                                        </span>
                                        <input type="hidden" name="mark_paid" value="0">
                                        <button type="submit" class="text-xs font-bold text-gray-600 hover:text-red-600 bg-white border border-gray-300 px-3 py-1.5 rounded-lg transition">
                                            Annuler
                                        </button>
<?php else: ?>
                                        <span class="text-[11px] text-gray-500">Mois <?= htmlspecialchars(preg_match('/^\d{4}-\d{2}$/', $selected_month) ? date('m/Y', strtotime($selected_month . '-01')) : $selected_month) ?></span>
                                        <input type="hidden" name="mark_paid" value="1">
                                        <button type="submit" class="text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 px-3 py-1.5 rounded-lg transition">
                                            <i class="fa-solid fa-check mr-1"></i>Marquer payé
                                        </button>
                                    <?php endif; ?>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB: RESTAURANTS -->
        <div id="tab-restaurants" class="p-4 md:p-8 hidden">
            <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
                <div class="flex-1 flex gap-2 w-full md:w-auto relative">
                    <i class="fa-solid fa-search absolute left-4 top-1/2 transform -translate-y-1/2 text-gray-400"></i>
                    <input type="text" id="searchInput" value="<?= htmlspecialchars($search) ?>" placeholder="Rechercher un restaurant..." onkeyup="searchRestos(this.value)" onkeydown="if(event.key === 'Enter'){event.preventDefault();}" class="w-full md:w-80 border border-gray-300 rounded-lg pl-10 pr-4 py-2 focus:border-orange-500 outline-none">
                    <button type="button" id="clearSearchBtn" onclick="clearSearch()" class="bg-gray-200 text-gray-700 px-3 py-2 rounded-lg font-bold hover:bg-gray-300 hidden items-center justify-center"><i class="fa-solid fa-xmark"></i></button>
                </div>

                <div class="flex gap-2 w-full md:w-auto">
                    <a href="actions/export_csv.php?type=restos" class="flex-1 md:flex-none justify-center bg-green-600 hover:bg-green-700 text-white px-4 py-2.5 rounded-lg font-bold shadow-sm flex items-center gap-2"><i class="fa-solid fa-file-excel"></i> Exporter</a>
                    <button type="button" onclick="openModal('add-resto-modal')" class="flex-1 md:flex-none justify-center bg-orange-600 hover:bg-orange-700 text-white px-5 py-2.5 rounded-lg font-bold shadow-md flex items-center gap-2"><i class="fa-solid fa-plus"></i> Ajouter</button>
                </div>
            </div>

            <div class="bg-white rounded-2xl shadow-sm border border-gray-100">
                <div class="overflow-x-auto w-full rounded-2xl">
                    <table class="w-full text-left border-collapse min-w-[800px]">
                        <thead>
                            <tr class="bg-gray-50 text-gray-500 text-sm border-b border-gray-100">
                                <th class="p-4 font-bold rounded-tl-2xl">Restaurant</th>
                                <th class="p-4 font-bold">Plan</th>
                                <th class="p-4 font-bold">Expiration</th>
                                <th class="p-4 font-bold">Statut</th>
                                <th class="p-4 font-bold text-center">Mode Test</th>
                                <th class="p-4 font-bold text-right rounded-tr-2xl">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="restos-tbody">
                            <?php if (empty($restos)): ?>
                                <tr><td colspan="6" class="text-center py-6 text-gray-500">Aucun restaurant trouvé.</td></tr>
                            <?php endif; ?>

                            <?php
                            $stmtP = $pdo->prepare("SELECT id FROM payments WHERE restaurant_id = ? AND statut = 'en_attente' LIMIT 1");
                            foreach ($restos as $r):
                                $is_expired = $r['plan'] !== 'lifetime' && !empty($r['expires_at']) && strtotime($r['expires_at']) < time();
                                $is_online  = !empty($r['is_active']) && !$is_expired;
                                $stmtP->execute([$r['id']]);
                                $has_pending = (bool)$stmtP->fetch();
                                $jsName = json_encode($r['nom'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
                                $jsExpiry = json_encode($r['expires_at'] ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT);
                                $jsResto = htmlspecialchars(json_encode($r, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8');
                            ?>
                            <tr class="border-b border-gray-50 hover:bg-gray-50 transition-colors <?= !empty($r['is_test']) ? 'bg-gray-100 opacity-60' : '' ?>">
                                <td class="p-4">
                                    <div class="font-bold text-gray-800"><?= htmlspecialchars($r['nom']) ?></div>
                                    <div class="text-xs text-gray-500">/<?= htmlspecialchars($r['slug']) ?></div>
                                    <?php if (!empty($r['is_test'])): ?><span class="inline-block mt-1 bg-gray-200 text-gray-600 text-[10px] font-bold px-2 py-0.5 rounded-full">MODE TEST</span><?php endif; ?>
                                    <?php if ($has_pending): ?><span class="inline-block mt-1 bg-yellow-100 text-yellow-700 text-[10px] font-bold px-2 py-0.5 rounded-full">⚠️ Paiement en attente</span><?php endif; ?>
                                    <?php if (!empty($r['referrer_name'])): ?>
                                        <span class="inline-block mt-1 bg-purple-100 text-purple-700 text-[10px] font-bold px-2 py-0.5 rounded-full" title="Apporteur d'affaires">
                                            <i class="fa-solid fa-handshake"></i> <?= htmlspecialchars($r['referrer_name']) ?> (<?= htmlspecialchars((string)$r['commission_percentage']) ?>%)
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="p-4"><span class="bg-gray-100 text-gray-700 px-2.5 py-1 rounded-md text-xs font-bold uppercase"><?= htmlspecialchars($plans_fr[$r['plan']] ?? $r['plan']) ?></span></td>
                                <td class="p-4 text-sm text-gray-600"><?= $r['plan'] === 'lifetime' ? '<span class="text-green-600 font-bold">À vie</span>' : (!empty($r['expires_at']) ? date('d/m/Y', strtotime($r['expires_at'])) : 'Non défini') ?></td>
                                <td class="p-4"><?php if ($is_online): ?><span class="bg-green-100 text-green-700 px-2.5 py-1 rounded-md text-xs font-bold">En ligne</span><?php else: ?><span class="bg-red-100 text-red-700 px-2.5 py-1 rounded-md text-xs font-bold">Hors ligne</span><?php endif; ?></td>
                                <td class="p-4 text-center">
                                    <button type="button" onclick="toggleTestMode(<?= (int)$r['id'] ?>, this)" class="px-3 py-1 rounded-full text-xs font-bold transition-colors <?= !empty($r['is_test']) ? 'bg-gray-800 text-white' : 'bg-gray-200 text-gray-600 hover:bg-gray-300' ?>">
                                        <?= !empty($r['is_test']) ? 'TEST' : 'RÉEL' ?>
                                    </button>
                                </td>
                                <td class="p-4 text-right whitespace-nowrap">
                                    <form action="actions/impersonate.php" method="POST" class="inline" onsubmit="return confirm('Prendre le contrôle de ce compte ?')"><input type="hidden" name="resto_id" value="<?= (int)$r['id'] ?>"><button type="submit" class="text-gray-400 hover:text-purple-600 p-2 inline-block" title="Se connecter en tant que"><i class="fa-solid fa-user-secret"></i></button></form>
                                    <button type="button" onclick='openStatsModal(<?= (int)$r['id'] ?>, <?= $jsName ?>)' class="text-gray-400 hover:text-blue-600 p-2" title="Statistiques"><i class="fa-solid fa-eye"></i></button>
                    <button type="button" class="sa-qr-btn text-gray-400 hover:text-orange-600 p-2" title="QR Code" data-nom="<?= htmlspecialchars($r['nom'], ENT_QUOTES, 'UTF-8') ?>" data-slug="<?= htmlspecialchars($r['slug'], ENT_QUOTES, 'UTF-8') ?>" data-logo="<?= htmlspecialchars($r['logo_url'] ?? '', ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-qrcode"></i></button>

                                    <div class="relative inline-block text-left ml-1">
                                        <button type="button" onclick="toggleKebab(event, this)" class="text-gray-400 hover:text-gray-800 p-2 rounded-full hover:bg-gray-100 transition-colors relative z-10"><i class="fa-solid fa-ellipsis-vertical"></i></button>

                                        <div class="kebab-dropdown fixed w-48 bg-white rounded-xl shadow-xl border border-gray-100 flex-col z-[9999] py-1">
                                            <button type="button" onclick='openAddDaysModal(<?= (int)$r['id'] ?>, <?= $jsName ?>, <?= $jsExpiry ?>)' class="text-left w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"><i class="fa-solid fa-calendar-plus w-4 text-green-500"></i> Ajouter des jours</button>
                                            <button type="button" onclick="openEmailModal(<?= (int)$r['id'] ?>)" class="text-left w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"><i class="fa-solid fa-envelope w-4 text-indigo-500"></i> Envoyer un email</button>
                                            <form action="actions/reset_password_admin.php" method="POST" onsubmit="return confirm('Réinitialiser le mot de passe ?')">
                                                <input type="hidden" name="resto_id" value="<?= (int)$r['id'] ?>">
                                                <button type="submit" class="text-left w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"><i class="fa-solid fa-key w-4 text-yellow-500"></i> Reset mot de passe</button>
                                            </form>
                                            <div class="h-px bg-gray-100 my-1"></div>
                                            <button type="button" onclick="openEditModal(<?= $jsResto ?>)" class="text-left w-full px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 flex items-center gap-2"><i class="fa-solid fa-pen w-4 text-orange-500"></i> Modifier</button>
                                            <button type="button" onclick='openDeleteModal(<?= (int)$r['id'] ?>, <?= $jsName ?>)' class="text-left w-full px-4 py-2 text-sm text-red-600 hover:bg-red-50 flex items-center gap-2"><i class="fa-solid fa-trash w-4"></i> Supprimer</button>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div id="pagination-container" class="<?= $search !== '' ? 'hidden' : '' ?>">
                <?php if ($total_pages > 1): ?>
                <div class="flex flex-col sm:flex-row justify-between items-center mt-6 bg-white px-4 py-3 rounded-2xl border border-gray-100 shadow-sm gap-4">
                    <span class="text-sm text-gray-500">Affichage <?= $offset + 1 ?> à <?= min($offset + $limit, $total_count) ?> sur <?= $total_count ?> restos</span>
                    <div class="flex flex-wrap gap-1 justify-center">
                        <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                            <a href="?page=<?= $i ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>" class="px-3 py-1 rounded <?= $i === $page ? 'bg-orange-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200' ?>"><?= $i ?></a>
                        <?php endfor; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- TAB: PAYMENTS -->
<div id="tab-payments" class="p-4 md:p-8 hidden">
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
        <div>
            <h2 class="text-xl font-bold text-gray-800">Historique des Paiements</h2>
            <p class="text-xs text-gray-500 mt-0.5"><?= count($payments) ?> paiement(s) affiché(s) sur <?= $payHistTotal ?> pour ces filtres (100 maximum affichés)</p>
        </div>
        <div class="flex flex-col sm:flex-row gap-2 w-full md:w-auto">
            <button type="button" onclick="openModal('manual-payment-modal');updateManualAmount()" class="justify-center bg-orange-600 hover:bg-orange-700 text-white px-4 py-2 rounded-lg font-bold shadow-md flex items-center gap-2 text-sm whitespace-nowrap"><i class="fa-solid fa-plus"></i> Ajouter un paiement</button>
            <a href="actions/export_csv.php?type=payments" class="justify-center bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg font-bold shadow-sm flex items-center gap-2 text-sm whitespace-nowrap"><i class="fa-solid fa-file-excel"></i> Exporter</a>
        </div>
    </div>

    <form method="GET" action="super_admin.php" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 mb-6">
        <input type="hidden" name="tab" value="payments">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <div class="lg:col-span-2">
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Recherche</label>
                <input type="text" name="pf_q" value="<?= htmlspecialchars($pf_q, ENT_QUOTES, 'UTF-8') ?>" placeholder="Restaurant, référence, N° paiement, ID Chargily..." class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:border-orange-500 outline-none">
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Statut</label>
                <select name="pf_statut" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:border-orange-500 outline-none">
                    <option value="" <?= $pf_statut === '' ? 'selected' : '' ?>>Tous les statuts</option>
                    <option value="en_attente" <?= $pf_statut === 'en_attente' ? 'selected' : '' ?>>En attente</option>
                    <option value="valide" <?= $pf_statut === 'valide' ? 'selected' : '' ?>>Validé</option>
                    <option value="refuse" <?= $pf_statut === 'refuse' ? 'selected' : '' ?>>Refusé</option>
                    <option value="rembourse" <?= $pf_statut === 'rembourse' ? 'selected' : '' ?>>Remboursé</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Formule</label>
                <select name="pf_plan" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:border-orange-500 outline-none">
                    <option value="">Toutes les formules</option>
                    <?php foreach ($plans_fr as $pk => $pl): ?>
                    <option value="<?= htmlspecialchars($pk, ENT_QUOTES, 'UTF-8') ?>" <?= $pf_plan === $pk ? 'selected' : '' ?>><?= htmlspecialchars($pl, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Moyen de paiement</label>
                <select name="pf_method" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:border-orange-500 outline-none">
                    <option value="" <?= $pf_method === '' ? 'selected' : '' ?>>Tous les moyens</option>
                    <option value="chargily" <?= $pf_method === 'chargily' ? 'selected' : '' ?>>E-Paiement (Chargily)</option>
                    <option value="ccp_baridimob" <?= $pf_method === 'ccp_baridimob' ? 'selected' : '' ?>>CCP / BaridiMob</option>
                    <option value="cheque" <?= $pf_method === 'cheque' ? 'selected' : '' ?>>Chèque</option>
                    <option value="especes" <?= $pf_method === 'especes' ? 'selected' : '' ?>>Espèces</option>
                    <option value="manuel" <?= $pf_method === 'manuel' ? 'selected' : '' ?>>Manuel (hors Chargily)</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Période</label>
                <select name="pf_period" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:border-orange-500 outline-none">
                    <option value="all" <?= $pf_period === 'all' ? 'selected' : '' ?>>Toutes périodes</option>
                    <option value="this_month" <?= $pf_period === 'this_month' ? 'selected' : '' ?>>Ce mois</option>
                    <option value="7d" <?= $pf_period === '7d' ? 'selected' : '' ?>>7 derniers jours</option>
                    <option value="30d" <?= $pf_period === '30d' ? 'selected' : '' ?>>30 derniers jours</option>
                    <option value="3m" <?= $pf_period === '3m' ? 'selected' : '' ?>>3 derniers mois</option>
                    <option value="6m" <?= $pf_period === '6m' ? 'selected' : '' ?>>6 derniers mois</option>
                    <option value="year" <?= $pf_period === 'year' ? 'selected' : '' ?>>Cette année</option>
                    <option value="custom" <?= $pf_period === 'custom' ? 'selected' : '' ?>>Personnalisée (dates ci-dessous)</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Du</label>
                <input type="date" name="pf_from" value="<?= htmlspecialchars($pf_from, ENT_QUOTES, 'UTF-8') ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:border-orange-500 outline-none">
            </div>
            <div>
                <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Au</label>
                <input type="date" name="pf_to" value="<?= htmlspecialchars($pf_to, ENT_QUOTES, 'UTF-8') ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:border-orange-500 outline-none">
            </div>
        </div>
        <div class="flex flex-col sm:flex-row gap-2 mt-4">
            <button type="submit" class="justify-center bg-orange-600 hover:bg-orange-700 text-white px-4 py-2 rounded-lg font-bold text-sm flex items-center gap-2"><i class="fa-solid fa-filter"></i> Filtrer</button>
            <a href="super_admin.php?tab=payments" class="justify-center bg-gray-100 hover:bg-gray-200 text-gray-700 px-4 py-2 rounded-lg font-bold text-sm flex items-center gap-2"><i class="fa-solid fa-rotate-left"></i> Réinitialiser</a>
        </div>
    </form>

    <?php if (isset($_GET['bon_sent'])): ?>
        <div class="mb-4 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-xl text-sm font-semibold">Bon renvoyé par e-mail au gérant.</div>
    <?php endif; ?>
    <?php if (isset($_GET['bon_error'])): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Impossible de générer ou d'envoyer le bon pour ce paiement.</div>
    <?php endif; ?>
    <?php if (isset($_GET['success']) && $_GET['success'] === 'manual_payment' && !empty($_GET['pid'])): ?>
        <?php
        $stmtMp = $pdo->prepare("SELECT p.montant, p.plan, p.reference, r.nom, r.plan AS resto_plan, r.expires_at, i.number AS bon_number FROM payments p JOIN restaurants r ON r.id = p.restaurant_id LEFT JOIN invoices i ON i.payment_id = p.id AND i.doc_type = 'bon' WHERE p.id = ?");
        $stmtMp->execute([(int)$_GET['pid']]);
        $mp = $stmtMp->fetch();
        if ($mp):
            $mpExpiry = (!empty($mp['resto_plan']) && $mp['resto_plan'] === 'lifetime') ? 'À vie' : (!empty($mp['expires_at']) ? 'expire le ' . date('d/m/Y', strtotime($mp['expires_at'])) : 'À vie');
        ?>
        <div class="mb-4 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-xl text-sm font-semibold">
            Paiement ajouté : <?= htmlspecialchars((string)$mp['nom'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($plans_fr[$mp['plan']] ?? (string)$mp['plan'], ENT_QUOTES, 'UTF-8') ?> · <?= number_format((float)$mp['montant'], 0, ',', ' ') ?> DZD · réf. <?= htmlspecialchars((string)$mp['reference'], ENT_QUOTES, 'UTF-8') ?> · abonnement <?= htmlspecialchars($mpExpiry, ENT_QUOTES, 'UTF-8') ?>
            <?php if (!empty($mp['bon_number'])): ?>· Bon n° <?= htmlspecialchars((string)$mp['bon_number'], ENT_QUOTES, 'UTF-8') ?> <form action="actions/generate_bon.php" method="POST" target="_blank" class="inline"><input type="hidden" name="id" value="<?= (int)$_GET['pid'] ?>"><button type="submit" class="underline font-bold" style="background:none;border:none;padding:0;cursor:pointer;font:inherit;color:inherit">Voir le bon</button></form> · <form action="actions/generate_bon.php" method="POST" class="inline" onsubmit="return confirm('Renvoyer le bon par e-mail au gérant ?')"><input type="hidden" name="id" value="<?= (int)$_GET['pid'] ?>"><input type="hidden" name="send" value="1"><button type="submit" class="underline font-bold" style="background:none;border:none;padding:0;cursor:pointer;font:inherit;color:inherit">Renvoyer par e-mail</button></form><?php endif; ?>
        </div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] === 'manual_payment_failed'): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Échec de l'ajout du paiement : aucun encaissement n'a été enregistré. Vérifiez la configuration (bon de paiement) et réessayez.</div>
    <?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] === 'montant_ecart_sans_motif'): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Montant différent du tarif attendu : le motif de l'écart est obligatoire. Aucun encaissement n'a été enregistré.</div>
    <?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] === 'invalid_input'): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Données invalides pour l'ajout du paiement. Aucun encaissement n'a été enregistré.</div>
    <?php endif; ?>
    <?php if (isset($_GET['success']) && $_GET['success'] === 'payment_deleted'): ?>
        <div class="mb-4 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-xl text-sm font-semibold">Paiement supprimé définitivement, avec son bon et la prolongation d'abonnement associée.</div>
    <?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] === 'delete_payment_failed'): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Erreur technique lors de la suppression. Aucun changement n'a été effectué — le détail est dans les logs du serveur.</div>
    <?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] === 'delete_payment_not_found'): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Suppression impossible : paiement introuvable (déjà supprimé ?). Aucun changement n'a été effectué.</div>
    <?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] === 'delete_payment_not_eligible'): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Suppression refusée : ce paiement n'est pas éligible (paiement Chargily, déjà remboursé, ou statut autre que validé/en attente). Aucun changement n'a été effectué.</div>
    <?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] === 'delete_payment_migration_missing'): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Suppression impossible : la migration <code>sql/payment_delete_invoice.sql</code> n'est pas encore appliquée sur la base de production. Appliquez-la, puis réessayez. Aucun changement n'a été effectué.</div>
    <?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] === 'delete_payment_has_invoice'): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Suppression refusée : une facture ou un avoir est lié à ce paiement. Il ne peut pas être supprimé.</div>
    <?php endif; ?>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-100">
        <div class="overflow-x-auto w-full rounded-2xl">
            <table class="w-full text-left border-collapse min-w-[900px]">
                <thead>
                    <tr class="bg-gray-50 text-gray-500 text-sm border-b border-gray-100">
                        <th class="p-4 font-bold rounded-tl-2xl">Date</th>
                        <th class="p-4 font-bold">Restaurant</th>
                        <th class="p-4 font-bold">Référence</th>
                        <th class="p-4 font-bold">Mode</th>
                        <th class="p-4 font-bold">Plan</th>
                        <th class="p-4 font-bold">Montant</th>
                        <th class="p-4 font-bold">Statut</th>
                        <th class="p-4 font-bold">Reçu</th>
                        <th class="p-4 font-bold text-right rounded-tr-2xl">Actions</th>
                    </tr>
                </thead>
                <tbody id="payments-tbody">
                    <?php foreach ($payments as $p):
                        $datePart = !empty($p['created_at']) ? date('Ymd', strtotime($p['created_at'])) : date('Ymd');
                        $refDisplay = !empty($p['reference'])
                            ? $p['reference']
                            : ('FNT-' . $datePart . '-' . str_pad((string)$p['id'], 5, '0', STR_PAD_LEFT));
                        $isChargily = (($p['payment_method'] ?? '') === 'chargily');
                        $canDeletePayment = !$isChargily && empty($p['chargily_checkout_id'])
                            && in_array((string)($p['payment_method'] ?? ''), ['', 'especes', 'cheque', 'ccp_baridimob'], true)
                            && (float)($p['refunded_amount'] ?? 0) <= 0;
                        $planLabel  = $plans_fr[$p['plan']] ?? $p['plan'];
                        $searchText = mb_strtolower($refDisplay . ' ' . $p['resto_nom'] . ' ' . $planLabel . ' ' . $p['plan'] . ' ' . $p['montant'] . ' ' . $p['statut'] . ' ' . ($p['chargily_checkout_id'] ?? ''), 'UTF-8');
                    ?>
                    <tr class="payment-row border-b border-gray-50 hover:bg-gray-50" data-search="<?= htmlspecialchars($searchText) ?>">
                        <td class="p-4 text-sm text-gray-600 whitespace-nowrap"><?= date('d/m/Y H:i', strtotime($p['created_at'])) ?></td>
                        <td class="p-4 font-bold text-gray-800"><?= htmlspecialchars($p['resto_nom']) ?></td>
                        <td class="p-4 text-xs font-mono font-semibold text-gray-700 whitespace-nowrap"><?= htmlspecialchars($refDisplay) ?></td>
                        <td class="p-4 whitespace-nowrap">
                            <?php if ($isChargily): ?>
                                <span class="bg-indigo-100 text-indigo-700 px-2 py-0.5 rounded text-xs font-bold">E-Paiement</span>
                            <?php elseif (($p['payment_method'] ?? '') === 'cheque'): ?>
                                <span class="bg-purple-100 text-purple-700 px-2 py-0.5 rounded text-xs font-bold">Chèque</span>
                            <?php elseif (($p['payment_method'] ?? '') === 'especes'): ?>
                                <span class="bg-amber-100 text-amber-700 px-2 py-0.5 rounded text-xs font-bold">Espèces</span>
                            <?php else: ?>
                                <span class="bg-gray-100 text-gray-700 px-2 py-0.5 rounded text-xs font-bold">Manuel</span>
                            <?php endif; ?>
                        </td>
                        <td class="p-4 text-sm uppercase font-bold text-gray-500"><?= htmlspecialchars($planLabel) ?></td>
                        <td class="p-4 font-bold text-gray-800 whitespace-nowrap"><?= number_format((float)$p['montant'], 0, ',', ' ') ?> DZD</td>
                        <td class="p-4">
                            <?php if ($p['statut'] === 'valide'): ?>
                                <span class="bg-green-100 text-green-700 px-2 py-1 rounded text-xs font-bold whitespace-nowrap">Validé</span>
                            <?php elseif ($p['statut'] === 'refuse'): ?>
                                <span class="bg-red-100 text-red-700 px-2 py-1 rounded text-xs font-bold whitespace-nowrap">Refusé</span>
                            <?php elseif ($p['statut'] === 'rembourse'): ?>
                                <span class="bg-rose-100 text-rose-700 px-2 py-1 rounded text-xs font-bold whitespace-nowrap">Remboursé</span>
                            <?php else: ?>
                                <span class="bg-yellow-100 text-yellow-700 px-2 py-1 rounded text-xs font-bold whitespace-nowrap">En attente</span>
                            <?php endif; ?>
                        </td>
                        <td class="p-4">
                            <?php if (!empty($p['receipt_url'])): ?>
                                <a href="<?= htmlspecialchars($p['receipt_url']) ?>" target="_blank" class="text-blue-500 hover:underline text-sm whitespace-nowrap"><i class="fa-solid fa-file-invoice"></i> Voir</a>
                            <?php endif; ?>
                        </td>
                        <td class="p-4 text-right whitespace-nowrap">
                            <?php if ($p['statut'] === 'en_attente'): ?>
                                <?php if ($isChargily): ?>
                                    <span class="text-xs text-gray-500 italic">Auto (Chargily)</span>
                                <?php else: ?>
                                    <form action="actions/validate_payment.php" method="POST" class="inline" onsubmit="return confirm('Valider ?')"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button type="submit" class="bg-green-500 text-white px-3 py-1 rounded text-xs font-bold hover:bg-green-600">Valider</button></form>
                                    <button type="button" onclick="openRejectModal(<?= (int)$p['id'] ?>)" class="bg-red-500 text-white px-3 py-1 rounded text-xs font-bold hover:bg-red-600 ml-1">Refuser</button>
                                    <?php if ($canDeletePayment): ?>
                                    <form action="actions/delete_payment.php" method="POST" class="inline" onsubmit="return confirm('Supprimer définitivement ce paiement en attente ? Cette action est irréversible.')">
                                        <input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
                                        <button type="submit" class="bg-white border border-red-300 text-red-600 px-3 py-1 rounded text-xs font-bold hover:bg-red-50 ml-1" title="Supprimer définitivement ce paiement"><i class="fa-solid fa-trash"></i> Supprimer</button>
                                    </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php elseif ($p['statut'] === 'valide'): ?>
                                <form action="actions/generate_bon.php" method="POST" target="_blank" class="inline"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button type="submit" class="bg-orange-100 text-orange-700 px-3 py-1 rounded text-xs font-bold hover:bg-orange-200" title="Voir / générer le bon de paiement"><i class="fa-solid fa-receipt"></i> Bon</button></form>
                                <form action="actions/generate_bon.php" method="POST" class="inline" onsubmit="return confirm('Renvoyer le bon par e-mail au gérant ?')"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="send" value="1"><button type="submit" class="bg-orange-600 text-white px-3 py-1 rounded text-xs font-bold hover:bg-orange-700 ml-1" title="Renvoyer le bon par e-mail au gérant"><i class="fa-solid fa-envelope"></i></button></form>
                                <?php if ($canDeletePayment): ?>
                                <form action="actions/delete_payment.php" method="POST" class="inline" onsubmit="return confirm('Supprimer définitivement ce paiement ?\n\nLe bon de paiement et la prolongation d\'abonnement associés seront supprimés. L\'e-mail déjà envoyé au gérant ne peut pas être rappelé.\n\nCette action est irréversible.')">
                                    <input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
                                    <button type="submit" class="bg-white border border-red-300 text-red-600 px-3 py-1 rounded text-xs font-bold hover:bg-red-50 ml-1" title="Supprimer définitivement ce paiement, son bon et sa prolongation"><i class="fa-solid fa-trash"></i> Supprimer</button>
                                </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($payments)): ?>
                    <tr><td colspan="9" class="p-6 text-center text-sm text-gray-500">Aucun paiement ne correspond à ces filtres. <a href="super_admin.php?tab=payments" class="text-orange-600 font-bold hover:underline">Réinitialiser les filtres</a></td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB: BONS (reçus de paiement, génération manuelle ou automatique) -->
<div id="tab-bons" class="p-4 md:p-8 hidden">
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
        <div>
            <h2 class="text-xl font-bold text-gray-800">Bons</h2>
            <p class="text-xs text-gray-500 mt-0.5">Reçus de paiement simples, sans moyen de paiement. Générés automatiquement à la validation d'un paiement, ou manuellement ici à partir de rien.</p>
        </div>
        <button type="button" onclick="openModal('create-bon-modal'); fillBonForm()" class="justify-center bg-orange-600 hover:bg-orange-700 text-white px-4 py-2 rounded-lg font-bold shadow-md flex items-center gap-2 text-sm whitespace-nowrap"><i class="fa-solid fa-plus"></i> Créer un bon (à partir de rien)</button>
    </div>

    <?php if (!empty($_GET['bon_created'])): ?>
        <div class="mb-4 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-xl text-sm font-semibold">Bon prêt : <?= htmlspecialchars((string)$_GET['bon_created'], ENT_QUOTES, 'UTF-8') ?> — retrouvez-le dans la liste ci-dessous pour l'imprimer ou l'envoyer.</div>
    <?php endif; ?>
    <?php if (isset($_GET['bon_sent'])): ?>
        <div class="mb-4 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-xl text-sm font-semibold">Bon envoyé par e-mail au client.</div>
    <?php endif; ?>
    <?php if (isset($_GET['bon_error'])): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Échec de l'opération sur le bon. Vérifiez les informations saisies (restaurant, montant, dates) et réessayez.</div>
    <?php endif; ?>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 mb-6">
        <h3 class="text-sm font-bold text-gray-800 mb-1">Paiements validés sans bon</h3>
        <p class="text-xs text-gray-500 mb-3">Générez le bon manuellement pour ces paiements (par exemple d'anciens paiements encaissés avant l'envoi automatique).</p>
        <?php if (empty($bons_pending_payments)): ?>
            <p class="text-sm text-gray-500">Aucun paiement validé en attente de bon.</p>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse min-w-[700px]">
                <tbody>
                <?php foreach ($bons_pending_payments as $pp):
                    $ppRef = !empty($pp['reference']) ? $pp['reference'] : ('FNT-' . (!empty($pp['created_at']) ? date('Ymd', strtotime($pp['created_at'])) : date('Ymd')) . '-' . str_pad((string)$pp['id'], 5, '0', STR_PAD_LEFT));
                ?>
                    <tr class="border-b border-gray-50 hover:bg-gray-50">
                        <td class="p-3 text-sm text-gray-600 whitespace-nowrap"><?= !empty($pp['created_at']) ? date('d/m/Y', strtotime($pp['created_at'])) : '—' ?></td>
                        <td class="p-3 text-sm font-bold text-gray-800"><?= htmlspecialchars($pp['resto_nom'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-3 text-sm font-mono text-gray-600 whitespace-nowrap"><?= htmlspecialchars($ppRef, ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-3 text-sm text-gray-600 whitespace-nowrap"><?= htmlspecialchars($plans_fr[$pp['plan']] ?? $pp['plan'], ENT_QUOTES, 'UTF-8') ?> · <?= number_format((float)$pp['montant'], 0, ',', ' ') ?> DZD</td>
                        <td class="p-3 text-right whitespace-nowrap"><form action="actions/generate_bon.php" method="POST" class="inline"><input type="hidden" name="id" value="<?= (int)$pp['id'] ?>"><input type="hidden" name="back" value="bons"><button type="submit" class="bg-orange-100 text-orange-700 px-3 py-1 rounded text-xs font-bold hover:bg-orange-200"><i class="fa-solid fa-receipt"></i> Générer le bon</button></form></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-100">
        <div class="overflow-x-auto w-full rounded-2xl">
            <table class="w-full text-left border-collapse min-w-[900px]">
                <thead>
                    <tr class="bg-gray-50 text-gray-500 text-sm border-b border-gray-100">
                        <th class="p-4 font-bold rounded-tl-2xl">N° Bon</th>
                        <th class="p-4 font-bold">Date d'émission</th>
                        <th class="p-4 font-bold">Restaurant</th>
                        <th class="p-4 font-bold">Client</th>
                        <th class="p-4 font-bold">Paiement</th>
                        <th class="p-4 font-bold">Montant</th>
                        <th class="p-4 font-bold text-right rounded-tr-2xl">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($bons_list)): ?>
                    <tr><td colspan="7" class="p-6 text-center text-sm text-gray-500">Aucun bon pour le moment. Ils apparaissent ici dès qu'un paiement est validé, ou cliquez sur « Créer un bon ».</td></tr>
                <?php endif; ?>
                <?php foreach ($bons_list as $bonRow):
                    $bonBuyer = json_decode((string)$bonRow['buyer'], true) ?: [];
                    $bonViewUrl = $sign_secret_inv !== '' ? invoice_receipt_url_for_invoice($bonRow, $sign_secret_inv) : '';
                ?>
                    <tr class="border-b border-gray-50 hover:bg-gray-50">
                        <td class="p-4 text-sm font-bold text-gray-800 whitespace-nowrap"><?= htmlspecialchars($bonRow['number'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-4 text-sm text-gray-600 whitespace-nowrap"><?= !empty($bonRow['issued_at']) ? date('d/m/Y', strtotime($bonRow['issued_at'])) : '—' ?></td>
                        <td class="p-4 text-sm text-gray-800"><?= htmlspecialchars($bonRow['resto_nom'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-4 text-sm text-gray-600"><?= htmlspecialchars($bonBuyer['name'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-4 text-sm text-gray-600 whitespace-nowrap"><?= !empty($bonRow['pay_ref']) ? htmlspecialchars($bonRow['pay_ref'], ENT_QUOTES, 'UTF-8') : '<span class="italic text-gray-400">Libre</span>' ?></td>
                        <td class="p-4 text-sm font-bold text-gray-800 whitespace-nowrap"><?= number_format((float)$bonRow['total_ttc'], 0, ',', ' ') ?> DZD</td>
                        <td class="p-4 text-right whitespace-nowrap">
                            <?php if ($bonViewUrl !== ''): ?>
                                <a href="<?= htmlspecialchars($bonViewUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="bg-gray-100 text-gray-700 px-3 py-1 rounded text-xs font-bold hover:bg-gray-200"><i class="fa-solid fa-eye"></i> Voir / Imprimer</a>
                            <?php else: ?>
                                <span class="text-xs text-gray-400 italic">Lien indisponible (config)</span>
                            <?php endif; ?>
                            <form action="actions/send_bon_email.php" method="POST" class="inline" onsubmit="return confirm('Envoyer ce bon par e-mail au client ?')">
                                <input type="hidden" name="invoice_id" value="<?= (int)$bonRow['id'] ?>">
                                <button type="submit" class="bg-orange-600 text-white px-3 py-1 rounded text-xs font-bold hover:bg-orange-700 ml-1"><i class="fa-solid fa-envelope"></i> Envoyer</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB: INVOICES (création manuelle uniquement) -->
<div id="tab-factures" class="p-4 md:p-8 hidden">
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center mb-6 gap-4">
        <div>
            <h2 class="text-xl font-bold text-gray-800">Factures</h2>
            <p class="text-xs text-gray-500 mt-0.5">Factures créées manuellement. Aucune facture n'est plus générée automatiquement : les paiements validés reçoivent un bon (reçu).</p>
        </div>
        <button type="button" onclick="openModal('create-invoice-modal'); toggleInvoiceMode()" class="justify-center bg-orange-600 hover:bg-orange-700 text-white px-4 py-2 rounded-lg font-bold shadow-md flex items-center gap-2 text-sm whitespace-nowrap"><i class="fa-solid fa-plus"></i> Créer une facture</button>
    </div>

    <?php if (!empty($_GET['invoice_created'])): ?>
        <div class="mb-4 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-xl text-sm font-semibold">Facture créée : <?= htmlspecialchars((string)$_GET['invoice_created'], ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if (isset($_GET['invoice_mailed'])): ?>
        <div class="mb-4 bg-green-50 border border-green-200 text-green-800 px-4 py-3 rounded-xl text-sm font-semibold">Facture envoyée par e-mail au gérant.</div>
    <?php endif; ?>
    <?php if (isset($_GET['invoice_error'])): ?>
        <div class="mb-4 bg-red-50 border border-red-200 text-red-800 px-4 py-3 rounded-xl text-sm font-semibold">Échec de l'opération sur la facture. Vérifiez les informations saisies (montant, dates, restaurant) et réessayez.</div>
    <?php endif; ?>

    <div class="bg-white rounded-2xl shadow-sm border border-gray-100">
        <div class="overflow-x-auto w-full rounded-2xl">
            <table class="w-full text-left border-collapse min-w-[900px]">
                <thead>
                    <tr class="bg-gray-50 text-gray-500 text-sm border-b border-gray-100">
                        <th class="p-4 font-bold rounded-tl-2xl">N° Facture</th>
                        <th class="p-4 font-bold">Date d'émission</th>
                        <th class="p-4 font-bold">Restaurant</th>
                        <th class="p-4 font-bold">Client</th>
                        <th class="p-4 font-bold">Moyen</th>
                        <th class="p-4 font-bold">Montant</th>
                        <th class="p-4 font-bold text-right rounded-tr-2xl">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($factures_list)): ?>
                    <tr><td colspan="7" class="p-6 text-center text-sm text-gray-500">Aucune facture pour le moment. Cliquez sur « Créer une facture » pour en émettre une manuellement.</td></tr>
                <?php endif; ?>
                <?php foreach ($factures_list as $invRow):
                    $invBuyer = json_decode((string)$invRow['buyer'], true) ?: [];
                    $viewUrl = $sign_secret_inv !== '' ? invoice_receipt_url_for_invoice($invRow, $sign_secret_inv) : '';
                ?>
                    <tr class="border-b border-gray-50 hover:bg-gray-50">
                        <td class="p-4 text-sm font-bold text-gray-800 whitespace-nowrap"><?= htmlspecialchars($invRow['number'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-4 text-sm text-gray-600 whitespace-nowrap"><?= !empty($invRow['issued_at']) ? date('d/m/Y', strtotime($invRow['issued_at'])) : '—' ?></td>
                        <td class="p-4 text-sm text-gray-800"><?= htmlspecialchars($invRow['resto_nom'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-4 text-sm text-gray-600"><?= htmlspecialchars($invBuyer['name'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-4 text-sm text-gray-600 whitespace-nowrap"><?= htmlspecialchars($invRow['payment_label'] !== '' ? $invRow['payment_label'] : ($invRow['payment_method'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="p-4 text-sm font-bold text-gray-800 whitespace-nowrap"><?= number_format((float)$invRow['total_ttc'], 0, ',', ' ') ?> DZD</td>
                        <td class="p-4 text-right whitespace-nowrap">
                            <?php if ($viewUrl !== ''): ?>
                                <a href="<?= htmlspecialchars($viewUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="bg-gray-100 text-gray-700 px-3 py-1 rounded text-xs font-bold hover:bg-gray-200"><i class="fa-solid fa-eye"></i> Voir / Imprimer</a>
                            <?php else: ?>
                                <span class="text-xs text-gray-400 italic">Lien indisponible (config)</span>
                            <?php endif; ?>
                            <form action="actions/send_invoice_email.php" method="POST" class="inline" onsubmit="return confirm('Envoyer cette facture par e-mail au gérant ?')">
                                <input type="hidden" name="invoice_id" value="<?= (int)$invRow['id'] ?>">
                                <button type="submit" class="bg-orange-600 text-white px-3 py-1 rounded text-xs font-bold hover:bg-orange-700 ml-1"><i class="fa-solid fa-envelope"></i> Envoyer</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- TAB: REFUNDS -->
        <div id="tab-refunds" class="p-4 md:p-8 hidden">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-6">
                <div>
                    <h2 class="text-xl font-bold text-gray-800">Remboursements</h2>
                    <p class="text-sm text-gray-500">Filtrez par restaurant puis recherchez le paiement à rembourser.</p>
                </div>
                <div class="bg-rose-50 border border-rose-200 rounded-xl px-4 py-3 text-right">
                    <span class="text-xs font-bold uppercase text-rose-600 block">Total remboursé</span>
                    <span class="text-xl font-extrabold text-rose-700"><?= number_format($total_refunded_global, 2, ',', ' ') ?> DZD</span>
                </div>
            </div>

            <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 mb-6">
                <h3 class="text-base font-bold text-gray-800 mb-4">Enregistrer un remboursement</h3>

                <form action="actions/refund_payment.php" method="POST" class="space-y-4">
                    <!-- Étape 1 & 2 : Choix et recherche du restaurant -->
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 p-4 bg-gray-50 rounded-xl border border-gray-200">
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">1. Rechercher un restaurant</label>
                            <input type="text" id="refund-resto-search" oninput="filterRefundPayments()" placeholder="Tapez le nom du restaurant..." class="w-full border border-gray-300 rounded-lg p-2.5 text-sm bg-white focus:border-rose-500 outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Restaurant filtré</label>
                            <select id="refund-resto-select" onchange="filterRefundPayments()" class="w-full border border-gray-300 rounded-lg p-2.5 text-sm bg-white focus:border-rose-500 outline-none">
                                <option value="">— Tous les restaurants —</option>
                                <?php foreach ($all_restos_for_select as $ar): ?>
                                    <option value="<?= (int)$ar['id'] ?>" data-name="<?= htmlspecialchars(mb_strtolower($ar['nom'], 'UTF-8')) ?>">
                                        <?= htmlspecialchars($ar['nom'], ENT_QUOTES, 'UTF-8') ?><?= !empty($ar['slug']) ? ' (/' . htmlspecialchars($ar['slug'], ENT_QUOTES, 'UTF-8') . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

<!-- Étape 3 : Recherche + sélection du paiement -->
<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
    <div>
        <label class="block text-xs font-bold text-gray-600 uppercase mb-1">2. Rechercher un paiement (Référence, N°, formule...)</label>
        <input type="text" id="refund-payment-search" oninput="filterRefundPayments()" placeholder="Ex: FNT-20261203-00024, #24, Mensuel..." class="w-full border border-gray-300 rounded-lg p-2.5 text-sm focus:border-rose-500 outline-none">
    </div>
    <div>
        <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Paiement concerné</label>
        <select name="payment_id" id="refund-payment-select" required class="w-full border border-gray-300 rounded-lg p-2.5 text-sm bg-white focus:border-rose-500 outline-none">
            <option value="">— Choisir un paiement —</option>
            <?php foreach ($eligible_payments as $ep):
                $reste = max(0, (float)$ep['montant'] - (float)$ep['refunded_amount']);
                $planLabel = $plans_fr[$ep['plan']] ?? $ep['plan'];
                $dateLabel = !empty($ep['created_at']) ? date('d/m/Y', strtotime($ep['created_at'])) : '';
                $datePart  = !empty($ep['created_at']) ? date('Ymd', strtotime($ep['created_at'])) : date('Ymd');
                $refLabel  = !empty($ep['reference'])
                    ? $ep['reference']
                    : ('FNT-' . $datePart . '-' . str_pad((string)$ep['id'], 5, '0', STR_PAD_LEFT));
                $modeTag   = (($ep['payment_method'] ?? '') === 'chargily') ? 'E-Paiement' : ((($ep['payment_method'] ?? '') === 'cheque') ? 'Chèque' : 'Manuel');
                $extraId   = !empty($ep['chargily_checkout_id']) ? (' ' . $ep['chargily_checkout_id']) : '';

                $optionText = $refLabel . ' (#' . (int)$ep['id'] . ' · ' . $modeTag . ') — ' . $ep['resto_nom'] . ' · ' . $planLabel . ' (' . number_format((float)$ep['montant'], 0, ',', ' ') . ' DZD, reste ' . number_format($reste, 0, ',', ' ') . ' DZD · ' . $dateLabel . ')';
                $searchBlob = mb_strtolower($refLabel . ' #' . (int)$ep['id'] . ' ' . $modeTag . $extraId . ' ' . $ep['resto_nom'] . ' ' . $planLabel . ' ' . $ep['plan'] . ' ' . $ep['montant'] . ' ' . $dateLabel, 'UTF-8');
            ?>
                <option value="<?= (int)$ep['id'] ?>"
                        data-resto="<?= (int)$ep['resto_id'] ?>"
                        data-resto-name="<?= htmlspecialchars(mb_strtolower($ep['resto_nom'], 'UTF-8')) ?>"
                        data-search="<?= htmlspecialchars($searchBlob) ?>"
                        data-reste="<?= htmlspecialchars((string)$reste) ?>">
                    <?= htmlspecialchars($optionText) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
</div>

                    <!-- Montant, motif et validation -->
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 items-end">
                        <div>
                            <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Montant remboursé (DZD)</label>
                            <input type="number" name="refund_amount" id="refund-amount-input" step="0.01" min="1" required placeholder="Ex: 900" class="w-full border border-gray-300 rounded-lg p-2.5 text-sm focus:border-rose-500 outline-none">
                        </div>

                        <div>
                            <label class="block text-xs font-bold text-gray-600 uppercase mb-1">Motif</label>
                            <input type="text" name="reason" placeholder="Ex: Annulation / erreur de virement" class="w-full border border-gray-300 rounded-lg p-2.5 text-sm focus:border-rose-500 outline-none">
                        </div>

<div class="flex flex-col gap-2">
    <button type="submit" class="w-full bg-rose-600 hover:bg-rose-700 text-white font-bold py-2.5 px-4 rounded-lg text-sm transition">
        Valider le remboursement
    </button>
</div>
                    </div>
                </form>
            </div>

            <div class="bg-white rounded-2xl shadow-sm border border-gray-100">
                <div class="overflow-x-auto w-full rounded-2xl">
                    <table class="w-full text-left border-collapse min-w-[750px]">
                        <thead>
                            <tr class="bg-gray-50 text-gray-500 text-sm border-b border-gray-100">
                                <th class="p-4 font-bold rounded-tl-2xl">Date</th>
                                <th class="p-4 font-bold">Restaurant</th>
                                <th class="p-4 font-bold">Plan</th>
                                <th class="p-4 font-bold">Payé</th>
                                <th class="p-4 font-bold">Remboursé</th>
                                <th class="p-4 font-bold rounded-tr-2xl">Motif</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($refunds_list)): ?>
                                <tr><td colspan="6" class="text-center py-6 text-gray-500">Aucun remboursement enregistré pour le moment.</td></tr>
                            <?php else: ?>
                                <?php foreach ($refunds_list as $rf): ?>
                                    <tr class="border-b border-gray-50 hover:bg-gray-50">
                                        <td class="p-4 text-sm text-gray-600 whitespace-nowrap">
                                            <?= !empty($rf['refunded_at']) ? date('d/m/Y H:i', strtotime($rf['refunded_at'])) : date('d/m/Y H:i', strtotime($rf['created_at'])) ?>
                                        </td>
                                        <td class="p-4 font-bold text-gray-800"><?= htmlspecialchars($rf['resto_nom']) ?></td>
                                        <td class="p-4 text-sm uppercase font-bold text-gray-500"><?= htmlspecialchars($plans_fr[$rf['plan']] ?? $rf['plan']) ?></td>
                                        <td class="p-4 font-bold text-gray-800 whitespace-nowrap"><?= number_format((float)$rf['montant'], 0, ',', ' ') ?> DZD</td>
                                        <td class="p-4 font-bold text-rose-600 whitespace-nowrap"><?= number_format((float)$rf['refunded_amount'], 0, ',', ' ') ?> DZD</td>
                                        <td class="p-4 text-sm text-gray-600"><?= htmlspecialchars($rf['refund_reason'] ?? '-') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>



<!-- TAB: SETTINGS -->
        <div id="tab-settings" class="p-4 md:p-8 hidden">
            <h2 class="text-xl font-bold text-gray-800 mb-6">Paramètres des Tarifs & Charges</h2>
            <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 max-w-2xl">
                <form action="actions/save_settings.php" method="POST" class="flex flex-col gap-4">
                    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-4">
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Prix catalogue Mensuel (DZD, avant remise premiers clients)</label><input type="number" name="price_monthly" value="<?= htmlspecialchars((string)$price_monthly) ?>" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Prix catalogue 3 Mois (DZD, avant remise)</label><input type="number" name="price_3_months" value="<?= htmlspecialchars((string)$price_3_months) ?>" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Prix catalogue Annuel (DZD, avant remise)</label><input type="number" name="price_yearly" value="<?= htmlspecialchars((string)$price_yearly) ?>" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Prix À Vie (DZD)</label><input type="number" name="price_lifetime" value="<?= htmlspecialchars((string)$price_lifetime) ?>" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none"></div>
                    </div>

                    <div class="border-t border-gray-100 pt-4 mt-2">
                        <h3 class="text-base font-bold text-gray-800 mb-1">Charges & Déductions (Calcul des commissions)</h3>
                        <p class="text-xs text-gray-500 mb-3">Déduites avant d'appliquer le pourcentage de l'apporteur sur le mois sélectionné.</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Impôt sur vente (%)</label>
                                <input type="number" step="0.01" min="0" max="100" name="tax_sales_percent" value="<?= htmlspecialchars((string)$tax_sales_percent) ?>" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none">
                            </div>
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Impôt fixe mensuel (DZD)</label>
                                <input type="number" step="0.01" min="0" name="tax_fixed_monthly" value="<?= htmlspecialchars((string)$tax_fixed_monthly) ?>" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none">
                            </div>
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Assurance mensuelle (DZD)</label>
                                <input type="number" step="0.01" min="0" name="insurance_monthly" value="<?= htmlspecialchars((string)$insurance_monthly) ?>" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none">
                            </div>
                            <div>
                                <label class="block text-sm font-bold text-gray-700 mb-1">Abonnements / Outils / mois (DZD)</label>
                                <input type="number" step="0.01" min="0" name="subscriptions_monthly" value="<?= htmlspecialchars((string)$subscriptions_monthly) ?>" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none">
                            </div>
                        </div>
                    </div>

<button type="submit" class="bg-orange-600 text-white px-6 py-2.5 rounded-lg font-bold hover:bg-orange-700 w-full sm:w-max mt-2">Mettre à jour</button>
                </form>
            </div>

            <div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 max-w-2xl mt-6">
                <h3 class="text-lg font-bold text-gray-800 mb-1">
                    <i class="fa-solid fa-handshake text-purple-500 mr-2"></i> Apporteurs d'affaires enregistrés
                </h3>
                <p class="text-xs text-gray-500 mb-4">Ajoute tes apporteurs ici pour les sélectionner directement lors de la création ou modification d'un restaurant.</p>

                <form action="actions/manage_referrer.php" method="POST" class="flex flex-col sm:flex-row gap-3 mb-5">
                    <input type="hidden" name="action" value="add">
                    <input type="text" name="name" placeholder="Nom de l'apporteur (ex: Ilyes)" required class="flex-1 border border-gray-300 rounded-lg p-2.5 text-sm focus:border-purple-500 outline-none">
                    <input type="number" step="0.01" min="0" max="100" name="default_commission" placeholder="Commission %" required class="w-full sm:w-36 border border-gray-300 rounded-lg p-2.5 text-sm focus:border-purple-500 outline-none">
                    <button type="submit" class="bg-purple-600 hover:bg-purple-700 text-white px-5 py-2.5 rounded-lg font-bold text-sm">Ajouter</button>
                </form>

                <?php if (empty($referrers_list)): ?>
                    <p class="text-sm text-gray-400 italic">Aucun apporteur enregistré.</p>
                <?php else: ?>
                    <div class="divide-y divide-gray-100 border border-gray-100 rounded-xl overflow-hidden">
                        <?php foreach ($referrers_list as $ref): ?>
                            <div class="flex items-center justify-between px-4 py-3 bg-gray-50/50 hover:bg-gray-50">
                                <div>
                                    <span class="font-bold text-gray-800"><?= htmlspecialchars($ref['name']) ?></span>
                                    <span class="ml-2 text-xs font-bold bg-purple-100 text-purple-700 px-2 py-0.5 rounded-full"><?= rtrim(rtrim(number_format((float)$ref['default_commission'], 2, '.', ''), '0'), '.') ?>%</span>
                                </div>
                                <form action="actions/manage_referrer.php" method="POST" onsubmit="return confirm('Supprimer cet apporteur de la liste ?')">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$ref['id'] ?>">
                                    <button type="submit" class="text-red-500 hover:text-red-700 text-sm p-1.5" title="Supprimer"><i class="fa-solid fa-trash"></i></button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php
$early_adopters_list = $pdo->query("SELECT id, nom, slug, is_early_adopter FROM restaurants ORDER BY nom ASC")->fetchAll();
$early_adopters_count = count(array_filter($early_adopters_list, fn($item) => !empty($item['is_early_adopter'])));
?>

<div class="bg-white rounded-2xl p-6 shadow-sm border border-gray-100 max-w-2xl mt-6">
    <div class="flex items-center justify-between gap-2 mb-1">
        <h3 class="text-lg font-bold text-gray-800">
            <i class="fa-solid fa-crown text-amber-500 mr-2"></i> Offre 10 premiers clients
        </h3>
        <span class="text-xs font-bold bg-amber-100 text-amber-800 px-3 py-1 rounded-full">
            <?= (int)$early_adopters_count ?> / 10 sélectionnés
        </span>
    </div>
    <p class="text-xs text-gray-500 mb-4">
        Réductions automatiques : <strong>-25 %</strong> (Mensuel), <strong>-20 %</strong> (3 Mois), <strong>-16 %</strong> (Annuel).
    </p>

    <?php if (isset($_GET['error']) && $_GET['error'] === 'early_adopter_limit'): ?>
        <div class="mb-4 p-3 rounded-lg bg-red-50 border border-red-200 text-xs font-bold text-red-700">
            Limite atteinte : maximum 10 restaurants peuvent bénéficier de cette offre.
        </div>
    <?php elseif (isset($_GET['success']) && $_GET['success'] === 'early_adopter_updated'): ?>
        <div class="mb-4 p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-xs font-bold text-emerald-700">
            Liste des 10 premiers clients mise à jour.
        </div>
    <?php endif; ?>

    <form action="actions/toggle_early_adopter.php" method="POST" class="flex flex-col sm:flex-row gap-3 mb-5">
        <select name="restaurant_id" required class="flex-1 border border-gray-300 rounded-lg p-2.5 text-sm bg-white focus:border-amber-500 outline-none">
            <option value="">-- Choisir un restaurant à ajouter --</option>
            <?php foreach ($early_adopters_list as $ea): ?>
                <?php if (empty($ea['is_early_adopter'])): ?>
                    <option value="<?= (int)$ea['id'] ?>">
                        <?= htmlspecialchars($ea['nom']) ?> (/<?= htmlspecialchars($ea['slug']) ?>)
                    </option>
                <?php endif; ?>
            <?php endforeach; ?>
        </select>
        <input type="hidden" name="is_early_adopter" value="1">
        <button type="submit" class="bg-amber-600 hover:bg-amber-700 text-white px-5 py-2.5 rounded-lg font-bold text-sm">
            Ajouter à la liste
        </button>
    </form>

    <div class="divide-y divide-gray-100 border border-gray-100 rounded-xl overflow-hidden">
        <?php
        $activeEarly = array_filter($early_adopters_list, fn($item) => !empty($item['is_early_adopter']));
        if (empty($activeEarly)):
        ?>
            <p class="text-sm text-gray-400 italic p-4">Aucun restaurant dans la liste des 10 premiers clients.</p>
        <?php else: ?>
            <?php foreach ($activeEarly as $ea): ?>
                <div class="flex items-center justify-between px-4 py-3 bg-amber-50/40">
                    <div>
                        <span class="font-bold text-gray-800"><?= htmlspecialchars($ea['nom']) ?></span>
                        <span class="ml-2 text-xs text-gray-500">/<?= htmlspecialchars($ea['slug']) ?></span>
                    </div>
                    <form action="actions/toggle_early_adopter.php" method="POST" onsubmit="return confirm('Retirer ce restaurant de la liste des 10 premiers clients ?')">
                        <input type="hidden" name="restaurant_id" value="<?= (int)$ea['id'] ?>">
                        <input type="hidden" name="is_early_adopter" value="0">
                        <button type="submit" class="text-xs font-bold text-red-600 hover:text-red-800 bg-white border border-red-200 px-3 py-1.5 rounded-lg">
                            Retirer
                        </button>
                    </form>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>
        </div>

        <!-- TAB: SUGGESTIONS -->
        <div id="tab-suggestions" class="p-4 md:p-8 hidden">
            <h2 class="text-xl font-bold text-gray-800 mb-6">Boîte à idées des restaurateurs</h2>
            <div class="grid gap-4">
                <?php if (empty($suggestions)): ?>
                    <p class="text-gray-500">Aucune suggestion pour le moment.</p>
                <?php endif; ?>
                <?php foreach ($suggestions as $s): ?>
                    <div class="bg-white rounded-xl p-5 shadow-sm border border-gray-100">
                        <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 mb-2">
                            <div>
                                <span class="font-bold text-gray-800"><?= htmlspecialchars($s['resto_nom']) ?></span>
                                <span class="text-xs text-gray-500 ml-2"><?= date('d/m/Y à H:i', strtotime($s['created_at'])) ?></span>
                            </div>
                            <span class="bg-yellow-100 text-yellow-700 px-2 py-1 rounded text-xs font-bold uppercase"><?= htmlspecialchars($s['statut']) ?></span>
                        </div>
                        <p class="text-gray-700 whitespace-pre-line text-sm mt-3"><?= htmlspecialchars($s['message']) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </main>

    <!-- MODALES -->
    <div id="add-resto-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-lg p-6 shadow-2xl overflow-y-auto max-h-[90vh]">
            <h2 class="text-xl font-bold text-gray-800 mb-4">Créer un compte Restaurant</h2>
            <form action="actions/super_admin_actions.php" method="POST" class="flex flex-col gap-4">
                <input type="hidden" name="action" value="add_resto">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Nom du restaurant</label><input type="text" name="nom" required class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none"></div>
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Slug (URL)</label><input type="text" name="slug" required class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none" placeholder="ex: chez-paul"></div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Email du gérant</label><input type="email" name="email" required class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none"></div>
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Téléphone</label><input type="tel" name="telephone" class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-orange-500 outline-none"></div>
                </div>
                <div>
                    <label class="block text-sm font-bold text-gray-700 mb-1">Mot de passe initial</label>
                    <div class="relative">
                        <input type="password" name="password" id="admin-add-pass" required class="w-full border border-gray-300 rounded-lg p-2.5 pr-10 focus:border-orange-500 outline-none">
                        <button type="button" onclick="togglePassword('admin-add-pass', this)" class="absolute right-3 top-1/2 transform -translate-y-1/2 text-gray-400 hover:text-orange-500"><i class="fa-solid fa-eye"></i></button>
                    </div>
                </div>
<div class="grid grid-cols-1 sm:grid-cols-2 gap-4 bg-gray-50 p-3 rounded-lg border border-gray-200 mt-2">
                    <div>
                        <label class="block text-sm font-bold text-purple-700 mb-1">Apporteur</label>
                        <select name="referrer_name" onchange="syncReferrerCommission(this, 'add-commission-input')" class="w-full border border-gray-300 rounded-lg p-2 bg-white focus:border-purple-500 outline-none">
                            <option value="" data-commission="0">-- Aucun apporteur --</option>
                            <?php foreach ($referrers_list as $ref): ?>
                                <option value="<?= htmlspecialchars($ref['name']) ?>" data-commission="<?= htmlspecialchars((string)$ref['default_commission']) ?>">
                                    <?= htmlspecialchars($ref['name']) ?> (<?= rtrim(rtrim(number_format((float)$ref['default_commission'], 2, '.', ''), '0'), '.') ?>%)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-bold text-purple-700 mb-1">Commission (%)</label>
                        <input type="number" name="commission_percentage" id="add-commission-input" value="0" class="w-full border border-gray-300 rounded-lg p-2 focus:border-purple-500 outline-none" step="0.01" min="0" max="100">
                    </div>
                </div>
                <div class="flex items-center gap-2 mt-2">
                    <input type="checkbox" name="is_test" id="add_is_test" value="1" class="w-4 h-4 text-orange-600 rounded">
                    <label for="add_is_test" class="text-sm font-bold text-gray-700">Restaurant de test</label>
                </div>
                <div class="flex gap-2 mt-4">
                    <button type="button" onclick="closeModal('add-resto-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button>
                    <button type="submit" class="flex-1 bg-orange-600 text-white py-2.5 rounded-lg font-bold">Créer</button>
                </div>
            </form>
        </div>
    </div>

    <div id="edit-resto-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-md p-6 shadow-2xl">
            <h2 class="text-xl font-bold text-gray-800 mb-4">Modifier le restaurant</h2>
            <form action="actions/super_admin_actions.php" method="POST" class="flex flex-col gap-4">
                <input type="hidden" name="action" value="update_resto">
                <input type="hidden" name="resto_id" id="edit-resto-id">
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Nom</label><input type="text" name="nom" id="edit-resto-nom" required class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Plan</label><select name="plan" id="edit-resto-plan" class="w-full border border-gray-300 rounded-lg p-2.5"><option value="trial">Essai</option><option value="monthly">Mensuel</option><option value="3_months">3 Mois</option><option value="yearly">Annuel</option><option value="lifetime">À vie</option></select></div>
<div class="grid grid-cols-1 sm:grid-cols-2 gap-4 bg-gray-50 p-3 rounded-lg border border-gray-200">
                    <div>
                        <label class="block text-sm font-bold text-purple-700 mb-1">Apporteur</label>
                        <select name="referrer_name" id="edit-referrer" onchange="syncReferrerCommission(this, 'edit-commission')" class="w-full border border-gray-300 rounded-lg p-2 bg-white focus:border-purple-500 outline-none">
                            <option value="" data-commission="0">-- Aucun apporteur --</option>
                            <?php foreach ($referrers_list as $ref): ?>
                                <option value="<?= htmlspecialchars($ref['name']) ?>" data-commission="<?= htmlspecialchars((string)$ref['default_commission']) ?>">
                                    <?= htmlspecialchars($ref['name']) ?> (<?= rtrim(rtrim(number_format((float)$ref['default_commission'], 2, '.', ''), '0'), '.') ?>%)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-sm font-bold text-purple-700 mb-1">Commission (%)</label>
                        <input type="number" name="commission_percentage" id="edit-commission" class="w-full border border-gray-300 rounded-lg p-2 focus:border-purple-500 outline-none" step="0.01" min="0" max="100">
                    </div>
                </div>
                <div class="flex items-center gap-2 mt-2">
                    <input type="checkbox" name="is_test" id="edit_is_test" value="1" class="w-4 h-4 text-orange-600 rounded">
                    <label for="edit_is_test" class="text-sm font-bold text-gray-700">Mode Test</label>
                </div>
                <div class="flex gap-2 mt-4"><button type="button" onclick="closeModal('edit-resto-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button><button type="submit" class="flex-1 bg-blue-600 text-white py-2.5 rounded-lg font-bold">Mettre à jour</button></div>
            </form>
        </div>
    </div>

    <div id="manual-payment-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-md p-6 shadow-2xl">
            <h2 class="text-xl font-bold text-gray-800 mb-4">Ajouter un paiement</h2>
            <form action="actions/add_manual_payment.php" method="POST" class="flex flex-col gap-4" onsubmit="return confirmManualPayment()">
                <input type="hidden" name="form_token" value="<?= bin2hex(random_bytes(16)) ?>">
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Restaurant</label><select name="resto_id" id="manual-resto" required onchange="updateManualAmount()" class="w-full border border-gray-300 rounded-lg p-2.5"><?php foreach ($all_restos_for_select as $ar): ?><option value="<?= (int)$ar['id'] ?>" data-early="<?= !empty($ar['is_early_adopter']) ? '1' : '0' ?>" data-plan="<?= htmlspecialchars((string)($ar['plan'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-expires="<?= !empty($ar['expires_at']) ? substr((string)$ar['expires_at'], 0, 10) : '' ?>" data-pending="<?= (int)($ar['pending_count'] ?? 0) ?>"><?= htmlspecialchars($ar['nom'], ENT_QUOTES, 'UTF-8') ?><?= !empty($ar['gerant_email']) ? ' — ' . htmlspecialchars($ar['gerant_email'], ENT_QUOTES, 'UTF-8') : (!empty($ar['slug']) ? ' (/' . htmlspecialchars($ar['slug'], ENT_QUOTES, 'UTF-8') . ')' : '') ?></option><?php endforeach; ?></select>
                <div id="manual-resto-info" class="text-xs text-gray-500 mt-1"></div></div>
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Formule</label><select name="plan" id="manual-plan" onchange="updateManualAmount()" class="w-full border border-gray-300 rounded-lg p-2.5">
                    <option value="monthly" data-price="<?= $price_monthly ?>" data-months="1">Mensuel (<?= $price_monthly ?> DZD)</option>
                    <option value="3_months" data-price="<?= $price_3_months ?>" data-months="3">3 Mois (<?= $price_3_months ?> DZD)</option>
                    <option value="yearly" data-price="<?= $price_yearly ?>" data-months="12">Annuel (<?= $price_yearly ?> DZD)</option>
                    <option value="lifetime" data-price="<?= $price_lifetime ?>" data-months="0">À vie (<?= $price_lifetime ?> DZD)</option>
                </select></div>
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Moyen de paiement</label><select name="payment_method" id="manual-method" required class="w-full border border-gray-300 rounded-lg p-2.5">
                    <option value="especes" selected>Espèces</option>
                    <option value="cheque">Chèque</option>
                    <option value="ccp_baridimob">CCP / BaridiMob</option>
                </select></div>
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Montant encaissé (DZD)</label><input type="number" name="montant" id="manual-montant" value="<?= $price_monthly ?>" min="1" step="1" required class="w-full border border-gray-300 rounded-lg p-2.5">
                <div id="manual-pricing" class="text-xs text-gray-600 bg-gray-50 border border-gray-200 rounded-lg px-3 py-2 mt-1"></div></div>
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Motif si montant différent du tarif attendu</label><input type="text" name="motif_ecart" id="manual-motif" maxlength="500" placeholder="Ex : remise négociée, paiement partiel…" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                <div class="flex gap-3">
                    <div class="flex-1"><label class="block text-sm font-bold text-gray-700 mb-1">Date d'encaissement</label><input type="date" name="payment_date" id="manual-date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                    <div class="flex-1"><label class="block text-sm font-bold text-gray-700 mb-1">Référence libre (chèque, virement…)</label><input type="text" name="reference_libre" maxlength="100" placeholder="Optionnel" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                </div>
                <div class="flex gap-2 mt-4"><button type="button" onclick="closeModal('manual-payment-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button><button type="submit" id="manual-submit" class="flex-1 bg-green-600 text-white py-2.5 rounded-lg font-bold">Valider</button></div>
            </form>
        </div>
    </div>

    <div id="create-invoice-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-2xl max-h-[92vh] overflow-y-auto p-6 shadow-2xl">
            <h2 class="text-xl font-bold text-gray-800 mb-1">Créer une facture (manuelle)</h2>
            <p class="text-xs text-gray-500 mb-4">Choisissez un paiement validé pour pré-remplir, ou remplissez tout à la main (facture libre, sans paiement). Les champs client vides reprennent les coordonnées enregistrées de l'établissement. Une fois émise, la facture est figée et numérotée définitivement.</p>
            <form action="actions/create_invoice.php" method="POST" class="flex flex-col gap-4">
                <div class="flex flex-col sm:flex-row gap-2">
                    <label class="flex-1 flex items-center gap-2 border border-gray-300 rounded-lg px-3 py-2.5 text-sm font-bold text-gray-700 cursor-pointer"><input type="radio" name="inv_mode" value="libre" checked onchange="toggleInvoiceMode()"> À partir de rien (libre)</label>
                    <label class="flex-1 flex items-center gap-2 border border-gray-300 rounded-lg px-3 py-2.5 text-sm font-bold text-gray-700 cursor-pointer"><input type="radio" name="inv_mode" value="payment" onchange="toggleInvoiceMode()"> Depuis un paiement existant</label>
                </div>
                <div id="ci-payment-block" style="display:none">
                    <label class="block text-sm font-bold text-gray-700 mb-1">Paiement existant (validé)</label>
                    <select name="payment_id" id="ci-payment" onchange="fillInvoiceFromPayment(this)" class="w-full border border-gray-300 rounded-lg p-2.5">
                        <option value="0">— Choisir un paiement validé —</option>
                        <?php foreach ($invoice_payments as $ip):
                            $ipRef = !empty($ip['reference']) ? $ip['reference'] : ('FNT-' . (!empty($ip['created_at']) ? date('Ymd', strtotime($ip['created_at'])) : date('Ymd')) . '-' . str_pad((string)$ip['id'], 5, '0', STR_PAD_LEFT));
                            $ipPlan = $plans_fr[$ip['plan']] ?? $ip['plan'];
                        ?>
                        <option value="<?= (int)$ip['id'] ?>"
                            data-resto="<?= (int)$ip['resto_id'] ?>"
                            data-plan="<?= htmlspecialchars((string)$ip['plan'], ENT_QUOTES, 'UTF-8') ?>"
                            data-montant="<?= (float)$ip['montant'] ?>"
                            data-method="<?= htmlspecialchars((string)($ip['payment_method'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-start="<?= !empty($ip['bon_start']) ? substr((string)$ip['bon_start'], 0, 10) : '' ?>"
                            data-end="<?= !empty($ip['bon_end']) ? substr((string)$ip['bon_end'], 0, 10) : '' ?>"
                            data-paid="<?= !empty($ip['created_at']) ? substr((string)$ip['created_at'], 0, 10) : '' ?>"
                            data-bname="<?= htmlspecialchars((string)($ip['billing_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-baddress="<?= htmlspecialchars((string)($ip['billing_address'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bactivity="<?= htmlspecialchars((string)($ip['billing_activity'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bnif="<?= htmlspecialchars((string)($ip['billing_nif'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-brc="<?= htmlspecialchars((string)($ip['billing_rc'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bnis="<?= htmlspecialchars((string)($ip['billing_nis'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bemail="<?= htmlspecialchars((string)($ip['gerant_email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bphone="<?= htmlspecialchars((string)($ip['resto_telephone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($ipRef, ENT_QUOTES, 'UTF-8') ?> (#<?= (int)$ip['id'] ?>) — <?= htmlspecialchars($ip['resto_nom'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($ipPlan, ENT_QUOTES, 'UTF-8') ?> · <?= number_format((float)$ip['montant'], 0, ',', ' ') ?> DZD
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Restaurant *</label><select name="resto_id" id="ci-resto" required onchange="invoiceLibreChanged()" class="w-full border border-gray-300 rounded-lg p-2.5"><?php foreach ($all_restos_for_select as $ar): ?><option value="<?= (int)$ar['id'] ?>" data-early="<?= !empty($ar['is_early_adopter']) ? '1' : '0' ?>" data-expires="<?= !empty($ar['expires_at']) ? substr((string)$ar['expires_at'], 0, 10) : '' ?>"><?= htmlspecialchars($ar['nom'], ENT_QUOTES, 'UTF-8') ?><?= !empty($ar['gerant_email']) ? ' — ' . htmlspecialchars($ar['gerant_email'], ENT_QUOTES, 'UTF-8') : (!empty($ar['slug']) ? ' (/' . htmlspecialchars($ar['slug'], ENT_QUOTES, 'UTF-8') . ')' : '') ?></option><?php endforeach; ?></select></div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Formule *</label><select name="plan" id="ci-plan" onchange="invoiceLibreChanged()" class="w-full border border-gray-300 rounded-lg p-2.5">
                        <option value="monthly" data-price="<?= $price_monthly ?>" data-months="1">Mensuel (1 mois)</option>
                        <option value="3_months" data-price="<?= $price_3_months ?>" data-months="3">Trimestrielle (3 mois)</option>
                        <option value="yearly" data-price="<?= $price_yearly ?>" data-months="12">Annuelle (12 mois)</option>
                        <option value="lifetime" data-price="<?= $price_lifetime ?>" data-months="0">À vie</option>
                    </select></div>
                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Montant (DZD) *</label>
                        <input type="number" name="montant" id="ci-montant" step="0.01" min="1" required class="w-full border border-gray-300 rounded-lg p-2.5">
                        <p id="ci-pricing" class="text-xs text-gray-500 mt-1"></p>
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Période du</label><input type="date" name="period_start" id="ci-period-start" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Période au</label><input type="date" name="period_end" id="ci-period-end" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Date de paiement</label><input type="date" name="paid_date" id="ci-paid-date" value="<?= date('Y-m-d') ?>" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Moyen de paiement *</label><select name="payment_method" id="ci-method" required class="w-full border border-gray-300 rounded-lg p-2.5">
                        <option value="ccp_baridimob" selected>CCP / BaridiMob</option>
                        <option value="chargily">Carte CIB / Edahabia (Chargily)</option>
                        <option value="cheque">Chèque</option>
                        <option value="especes">Espèces</option>
                    </select></div>
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Désignation (optionnel)</label><input type="text" name="designation" maxlength="200" placeholder="Libellé auto si vide" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                </div>
                <div class="border-t border-gray-100 pt-3">
                    <h3 class="text-sm font-bold text-gray-800 mb-2">Informations du client <span class="font-normal text-gray-400">(données transmises par le gérant — vides = coordonnées enregistrées)</span></h3>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Raison sociale / Nom</label><input type="text" name="buyer_name" id="ci-buyer-name" maxlength="160" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Activité</label><input type="text" name="buyer_activity" id="ci-buyer-activity" maxlength="160" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div class="sm:col-span-2"><label class="block text-sm font-bold text-gray-700 mb-1">Adresse</label><input type="text" name="buyer_address" id="ci-buyer-address" maxlength="300" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">E-mail</label><input type="email" name="buyer_email" id="ci-buyer-email" maxlength="150" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Téléphone</label><input type="text" name="buyer_phone" id="ci-buyer-phone" maxlength="30" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">NIF</label><input type="text" name="buyer_nif" id="ci-buyer-nif" maxlength="40" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">RC / Carte auto-entrepreneur</label><input type="text" name="buyer_rc" id="ci-buyer-rc" maxlength="60" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">NIS</label><input type="text" name="buyer_nis" id="ci-buyer-nis" maxlength="40" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                    </div>
                </div>
                <div class="flex gap-2 mt-2"><button type="button" onclick="closeModal('create-invoice-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button><button type="submit" class="flex-1 bg-green-600 text-white py-2.5 rounded-lg font-bold hover:bg-green-700" onclick="return confirmAmount('ci')">Émettre la facture</button></div>
            </form>
        </div>
    </div>

    <div id="create-bon-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-2xl max-h-[92vh] overflow-y-auto p-6 shadow-2xl">
            <h2 class="text-xl font-bold text-gray-800 mb-1">Créer un bon (à partir de rien)</h2>
            <p class="text-xs text-gray-500 mb-4">Bon de paiement simple, sans moyen de paiement. Choisissez le restaurant et la formule : le montant tient compte de la remise « premiers clients » le cas échéant, et la période est suggérée à partir de l'expiration actuelle — modifiez-la librement avant d'émettre. Une fois émis, le bon est figé et numéroté définitivement.</p>
            <form action="actions/create_bon.php" method="POST" onsubmit="return confirmAmount('cb')" class="flex flex-col gap-4">
                <div>
                    <label class="block text-sm font-bold text-gray-700 mb-1">Restaurant *</label>
                    <select name="resto_id" id="cb-resto" required onchange="fillBonForm()" class="w-full border border-gray-300 rounded-lg p-2.5">
                        <?php foreach ($all_restos_for_select as $ar): ?>
                        <option value="<?= (int)$ar['id'] ?>"
                            data-early="<?= !empty($ar['is_early_adopter']) ? '1' : '0' ?>"
                            data-expires="<?= !empty($ar['expires_at']) ? substr((string)$ar['expires_at'], 0, 10) : '' ?>"
                            data-bname="<?= htmlspecialchars((string)($ar['billing_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-baddress="<?= htmlspecialchars((string)($ar['billing_address'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bactivity="<?= htmlspecialchars((string)($ar['billing_activity'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bnif="<?= htmlspecialchars((string)($ar['billing_nif'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-brc="<?= htmlspecialchars((string)($ar['billing_rc'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bnis="<?= htmlspecialchars((string)($ar['billing_nis'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bemail="<?= htmlspecialchars((string)($ar['gerant_email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                            data-bphone="<?= htmlspecialchars((string)($ar['telephone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($ar['nom'], ENT_QUOTES, 'UTF-8') ?><?= !empty($ar['gerant_email']) ? ' — ' . htmlspecialchars($ar['gerant_email'], ENT_QUOTES, 'UTF-8') : (!empty($ar['slug']) ? ' (/' . htmlspecialchars($ar['slug'], ENT_QUOTES, 'UTF-8') . ')' : '') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Formule *</label><select name="plan" id="cb-plan" onchange="fillBonForm()" class="w-full border border-gray-300 rounded-lg p-2.5">
                        <option value="monthly" data-price="<?= $price_monthly ?>" data-months="1">Mensuel (1 mois)</option>
                        <option value="3_months" data-price="<?= $price_3_months ?>" data-months="3">Trimestrielle (3 mois)</option>
                        <option value="yearly" data-price="<?= $price_yearly ?>" data-months="12">Annuelle (12 mois)</option>
                        <option value="lifetime" data-price="<?= $price_lifetime ?>" data-months="0">À vie</option>
                    </select></div>
                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-1">Montant reçu (DZD) *</label>
                        <input type="number" name="montant" id="cb-montant" step="0.01" min="1" required class="w-full border border-gray-300 rounded-lg p-2.5">
                        <p id="cb-pricing" class="text-xs text-gray-500 mt-1"></p>
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Période du</label><input type="date" name="period_start" id="cb-period-start" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Période au</label><input type="date" name="period_end" id="cb-period-end" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                    <div><label class="block text-sm font-bold text-gray-700 mb-1">Date du paiement</label><input type="date" name="paid_date" id="cb-paid-date" value="<?= date('Y-m-d') ?>" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                </div>
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Désignation (optionnel)</label><input type="text" name="designation" maxlength="200" placeholder="Libellé auto si vide" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                <div class="border-t border-gray-100 pt-3">
                    <h3 class="text-sm font-bold text-gray-800 mb-2">Informations du client <span class="font-normal text-gray-400">(pré-remplies depuis l'établissement — champs vides = coordonnées enregistrées)</span></h3>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Raison sociale / Nom</label><input type="text" name="buyer_name" id="cb-buyer-name" maxlength="160" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Activité</label><input type="text" name="buyer_activity" id="cb-buyer-activity" maxlength="160" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div class="sm:col-span-2"><label class="block text-sm font-bold text-gray-700 mb-1">Adresse</label><input type="text" name="buyer_address" id="cb-buyer-address" maxlength="300" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">E-mail</label><input type="email" name="buyer_email" id="cb-buyer-email" maxlength="150" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">Téléphone</label><input type="text" name="buyer_phone" id="cb-buyer-phone" maxlength="30" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">NIF</label><input type="text" name="buyer_nif" id="cb-buyer-nif" maxlength="40" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">RC / Carte auto-entrepreneur</label><input type="text" name="buyer_rc" id="cb-buyer-rc" maxlength="60" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                        <div><label class="block text-sm font-bold text-gray-700 mb-1">NIS</label><input type="text" name="buyer_nis" id="cb-buyer-nis" maxlength="40" class="w-full border border-gray-300 rounded-lg p-2.5"></div>
                    </div>
                </div>
                <div class="flex gap-2 mt-2"><button type="button" onclick="closeModal('create-bon-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button><button type="submit" class="flex-1 bg-green-600 text-white py-2.5 rounded-lg font-bold hover:bg-green-700">Émettre le bon</button></div>
            </form>
        </div>
    </div>

    <div id="qr-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-md p-6 shadow-2xl text-center max-h-[90vh] overflow-y-auto">
            <h2 class="text-xl font-bold text-gray-800 mb-4">QR Code : <span id="sa-qr-title"></span></h2>
            <div id="sa-qr-export-zone" class="sa-qr-card">
                <svg class="qr-bg" xmlns="http://www.w3.org/2000/svg" width="300" height="640" viewBox="0 0 300 640"><defs><pattern id="saQrDots" x="0" y="0" width="14" height="14" patternUnits="userSpaceOnUse"><circle cx="7" cy="7" r="1.2" fill="#cfcfd4"/></pattern></defs><rect width="300" height="640" fill="#fafafa"/><rect width="300" height="640" fill="url(#saQrDots)"/></svg>
                <div class="qr-inner">
                    <div class="qr-orn"><span class="qr-orn-line"></span><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#18181b" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"/></svg><span class="qr-orn-line"></span></div>
                    <h3 id="sa-qr-name"></h3>
                    <div class="qr-banner"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><path d="M7 12h10"/></svg><span>Scannez pour voir le menu</span></div>
                    <div class="qr-frame">
                        <span class="qr-c qr-c-tl"></span><span class="qr-c qr-c-tr"></span><span class="qr-c qr-c-bl"></span><span class="qr-c qr-c-br"></span>
                        <div id="sa-qr-container" style="width: 240px; height: 240px; margin: 0 auto;"></div>
                    </div>
                </div>
            </div>
            <div class="grid grid-cols-2 gap-2 mt-5 text-sm font-bold">
                <button type="button" id="sa-qr-png" class="bg-orange-600 hover:bg-orange-700 text-white py-2.5 rounded-lg">PNG (carte)</button>
                <button type="button" id="sa-qr-pdf" class="bg-orange-600 hover:bg-orange-700 text-white py-2.5 rounded-lg">PDF (carte)</button>
                <button type="button" id="sa-qr-only" class="bg-gray-800 hover:bg-gray-900 text-white py-2.5 rounded-lg">QR seul (PNG)</button>
                <button type="button" id="sa-qr-a4" class="bg-gray-800 hover:bg-gray-900 text-white py-2.5 rounded-lg">PDF A4 — 9 exemplaires</button>
            </div>
            <p id="sa-qr-status" class="text-xs text-gray-400 mt-3"></p>
            <button type="button" onclick="closeModal('qr-modal')" class="w-full bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold mt-2">Fermer</button>
        </div>
    </div>

    <div id="stats-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-sm p-6 shadow-2xl text-center">
            <h2 class="text-lg font-bold text-gray-800 mb-4">Stats : <span id="stats-resto-name"></span></h2>
            <div class="text-4xl font-extrabold text-blue-600 mb-2" id="stats-scans">0</div>
            <p class="text-sm text-gray-500 mb-6">Scans du QR Code au total</p>
            <button type="button" onclick="closeModal('stats-modal')" class="w-full bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Fermer</button>
        </div>
    </div>

    <div id="email-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-md p-6 shadow-2xl">
            <h2 class="text-xl font-bold text-gray-800 mb-4">Envoyer un email</h2>
            <form action="actions/send_manual_email.php" method="POST" class="flex flex-col gap-4">
                <input type="hidden" name="resto_id" id="email-resto-id">
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Sujet</label><input type="text" name="subject" required class="w-full border border-gray-300 rounded-lg p-2.5" value="Information importante de FenneTech"></div>
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Message</label><textarea name="message" required class="w-full border border-gray-300 rounded-lg p-2.5 h-32"></textarea></div>
                <div class="flex gap-2"><button type="button" onclick="closeModal('email-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button><button type="submit" class="flex-1 bg-blue-600 text-white py-2.5 rounded-lg font-bold">Envoyer</button></div>
            </form>
        </div>
    </div>

    <div id="delete-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-md p-6 shadow-2xl">
            <div class="text-center mb-4 text-red-500 text-4xl"><i class="fa-solid fa-triangle-exclamation"></i></div>
            <h2 class="text-xl font-bold text-center text-gray-800 mb-2">Supprimer <span id="delete-resto-name"></span> ?</h2>
            <form action="actions/delete_resto.php" method="POST" class="flex flex-col gap-4">
                <input type="hidden" name="resto_id" id="delete-resto-id">
                <p class="text-sm text-gray-500">Cette action est **irréversible** (restaurant, plats, paiements et factures supprimés). Tapez <strong>SUPPRIMER</strong> pour confirmer :</p>
                <input type="text" name="confirm_text" required autocomplete="off" placeholder="SUPPRIMER" class="w-full border border-gray-300 rounded-lg p-2.5">
                <div class="flex gap-2"><button type="button" onclick="closeModal('delete-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button><button type="submit" class="flex-1 bg-red-600 text-white py-2.5 rounded-lg font-bold">Oui, supprimer</button></div>
            </form>
        </div>
    </div>

    <div id="reject-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-md p-6 shadow-2xl">
            <h2 class="text-xl font-bold text-red-600 mb-2">Refuser le paiement</h2>
            <p class="text-sm text-gray-500 mb-4">Expliquez la raison au gérant.</p>
            <form action="actions/reject_payment.php" method="POST" class="flex flex-col gap-4">
                <input type="hidden" name="payment_id" id="reject-payment-id">
                <textarea name="reason" required class="w-full border border-gray-300 rounded-lg p-2.5 h-24" placeholder="Ex: La référence est introuvable..."></textarea>
                <div class="flex gap-2">
                    <button type="button" onclick="closeModal('reject-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button>
                    <button type="submit" class="flex-1 bg-red-600 text-white py-2.5 rounded-lg font-bold">Confirmer le refus</button>
                </div>
            </form>
        </div>
    </div>

    <div id="add-days-modal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden items-center justify-center z-50 p-4">
        <div class="bg-white rounded-2xl w-full max-w-sm p-6 shadow-2xl">
            <h2 class="text-xl font-bold text-gray-800 mb-2">Ajouter des jours</h2>
            <p class="text-sm text-gray-500 mb-4">Restaurant : <strong id="days-resto-name" class="text-gray-800"></strong></p>
            <div class="bg-blue-50 text-blue-800 p-3 rounded-lg mb-4 text-sm" id="current-expiry-box">
                Expire actuellement le : <strong id="current-expiry-date">-</strong>
            </div>
            <form action="actions/add_days.php" method="POST" class="flex flex-col gap-4">
                <input type="hidden" name="resto_id" id="days-resto-id">
                <div><label class="block text-sm font-bold text-gray-700 mb-1">Nombre de jours</label><input type="number" name="days" min="1" value="7" required class="w-full border border-gray-300 rounded-lg p-2.5 focus:border-green-500 outline-none"></div>
                <div class="flex gap-2 text-xs">
                    <button type="button" onclick="document.querySelector('#add-days-modal input[name=\'days\']').value = 7" class="bg-gray-100 hover:bg-gray-200 px-3 py-1.5 rounded-lg font-bold text-gray-600">+7 jours</button>
                    <button type="button" onclick="document.querySelector('#add-days-modal input[name=\'days\']').value = 15" class="bg-gray-100 hover:bg-gray-200 px-3 py-1.5 rounded-lg font-bold text-gray-600">+15 jours</button>
                    <button type="button" onclick="document.querySelector('#add-days-modal input[name=\'days\']').value = 30" class="bg-gray-100 hover:bg-gray-200 px-3 py-1.5 rounded-lg font-bold text-gray-600">+30 jours</button>
                </div>
                <div class="flex gap-2 mt-2">
                    <button type="button" onclick="closeModal('add-days-modal')" class="flex-1 bg-gray-100 text-gray-700 py-2.5 rounded-lg font-bold">Annuler</button>
                    <button type="submit" class="flex-1 bg-green-600 text-white py-2.5 rounded-lg font-bold hover:bg-green-700">Confirmer</button>
                </div>
            </form>
        </div>
    </div>

<script>
        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('mobile-overlay');
            sidebar.classList.toggle('-translate-x-full');
            overlay.classList.toggle('hidden');
        }

function showTab(tabName) {
            ['dashboard', 'restaurants', 'payments', 'bons', 'factures', 'refunds', 'settings', 'suggestions'].forEach(tab => {
                document.getElementById('tab-' + tab).classList.add('hidden');
                document.getElementById('nav-' + tab).classList.remove('bg-orange-600', 'text-white');
                document.getElementById('nav-' + tab).classList.add('text-gray-400');
            });
            document.getElementById('tab-' + tabName).classList.remove('hidden');
            document.getElementById('nav-' + tabName).classList.remove('text-gray-400');
            document.getElementById('nav-' + tabName).classList.add('bg-orange-600', 'text-white');

            const titles = {
                'dashboard': 'Tableau de Bord',
                'restaurants': 'Gestion des Restaurants',
                'payments': 'Historique des Paiements',
                'bons': 'Bons',
                'factures': 'Factures',
                'refunds': 'Remboursements',
                'settings': 'Paramètres',
                'suggestions': 'Boîte à Idées'
            };
            document.getElementById('page-title').innerText = titles[tabName] || 'Super Admin';
            sessionStorage.setItem('super_admin_active_tab', tabName);

            if (window.innerWidth < 768) {
                const sidebar = document.getElementById('sidebar');
                if (!sidebar.classList.contains('-translate-x-full')) {
                    toggleSidebar();
                }
            }
        }

        let searchTimeout;
        function searchRestos(query) {
            clearTimeout(searchTimeout);
            const tbody = document.getElementById('restos-tbody');
            const clearBtn = document.getElementById('clearSearchBtn');
            const pagination = document.getElementById('pagination-container');

            clearBtn.style.display = query.length > 0 ? 'flex' : 'none';
            pagination.style.display = query.length > 0 ? 'none' : 'block';

            searchTimeout = setTimeout(() => {
                if (query.length === 0) {
                    window.location.href = 'super_admin.php';
                    return;
                }

                tbody.innerHTML = '<tr><td colspan="6" class="text-center py-6 text-gray-500"><i class="fa-solid fa-spinner fa-spin mr-2"></i>Recherche...</td></tr>';

                fetch('?ajax_search=1&search=' + encodeURIComponent(query))
                    .then(res => res.text())
                    .then(html => {
                        tbody.innerHTML = html;
                    })
                    .catch(() => {
                        tbody.innerHTML = '<tr><td colspan="6" class="text-center py-6 text-red-500">Erreur lors de la recherche.</td></tr>';
                    });
            }, 300);
        }

        function clearSearch() {
            document.getElementById('searchInput').value = '';
            window.location.href = 'super_admin.php';
        }

        function openModal(id) {
            const el = document.getElementById(id);
            el.classList.remove('hidden');
            el.classList.add('flex');
        }

        function closeModal(id) {
            const el = document.getElementById(id);
            el.classList.add('hidden');
            el.classList.remove('flex');
        }

        // --- QR Code par établissement : bouton .sa-qr-btn (liste + recherche AJAX,
// donc délégation sur document), modale #qr-modal, génération côté client ---
        let saQr = null;
        let saQrData = { nom: '', slug: '' };

        function saQrSafeName() {
            return (saQrData.nom || 'resto').replace(/[^a-zA-Z0-9]/g, '_');
        }

        document.addEventListener('click', function (e) {
            const btn = e.target.closest('.sa-qr-btn');
            if (!btn) return;
            saQrData = { nom: btn.dataset.nom || '', slug: btn.dataset.slug || '' };
            document.getElementById('sa-qr-title').textContent = saQrData.nom;
            document.getElementById('sa-qr-name').textContent = saQrData.nom;
            const status = document.getElementById('sa-qr-status');
            openModal('qr-modal');
            if (!window.FennecQR || typeof QRCodeStyling === 'undefined') {
                status.textContent = 'Chargement en cours, réessayez dans un instant.';
                return;
            }
            status.textContent = 'Génération du QR…';
            const menuUrl = 'https://menu.fennetech.com/menu.php?slug=' + encodeURIComponent(saQrData.slug);
            saQr = FennecQR.createQr({
                container: document.getElementById('sa-qr-container'),
                menuUrl: menuUrl,
                logoUrl: btn.dataset.logo || '',
                canvasSize: 240
            });
            saQr.ready.then(function () {
                status.textContent = 'Prêt à télécharger.';
            }).catch(function () {
                status.textContent = 'Le QR code n’a pas pu être généré.';
            });
        });

        document.getElementById('sa-qr-png').addEventListener('click', function () {
            if (!saQr) return;
            FennecQR.exportCardPng(document.getElementById('sa-qr-export-zone'), 'QR_Menu_' + saQrSafeName() + '.png');
        });
        document.getElementById('sa-qr-pdf').addEventListener('click', function () {
            if (!saQr) return;
            FennecQR.exportCardPdf(document.getElementById('sa-qr-export-zone'), 'QR_Menu_' + saQrSafeName() + '.pdf');
        });
        document.getElementById('sa-qr-only').addEventListener('click', function () {
            if (!saQr) return;
            saQr.downloadQrOnly('QR_seul_' + saQrSafeName());
        });
        document.getElementById('sa-qr-a4').addEventListener('click', function () {
            if (!saQr) return;
            saQr.getDataUrl().then(function (url) {
                if (!url) { alert('Le QR code n’est pas encore prêt, réessayez dans un instant.'); return; }
                FennecQR.exportA4Pdf({
                    nom: saQrData.nom, slug: saQrData.slug, qrDataUrl: url,
                    filename: 'QR_Menu_' + saQrSafeName() + '_A4x9.pdf'
                });
            });
        });

        function closeAllKebabs() {
            document.querySelectorAll('.kebab-dropdown.show').forEach(el => {
                el.classList.remove('show');
            });
        }

        function toggleKebab(e, btn) {
            e.preventDefault();
            e.stopPropagation();

            let dropdown = btn._kebabMenu;
            if (!dropdown) {
                dropdown = btn.nextElementSibling;
                if (!dropdown) return;
                btn._kebabMenu = dropdown;
                document.body.appendChild(dropdown);
            }

            const isAlreadyOpen = dropdown.classList.contains('show');
            closeAllKebabs();

            if (isAlreadyOpen) return;

            const rect = btn.getBoundingClientRect();
            const menuWidth = 192;
            const leftPos = Math.max(8, Math.min(window.innerWidth - menuWidth - 8, rect.right - menuWidth));

            dropdown.style.position = 'fixed';
            dropdown.style.left = leftPos + 'px';
            dropdown.style.zIndex = '9999';
            dropdown.classList.add('show');

            const dropdownHeight = dropdown.offsetHeight;
            if (rect.bottom + dropdownHeight + 10 > window.innerHeight) {
                dropdown.style.top = Math.max(8, rect.top - dropdownHeight - 5) + 'px';
            } else {
                dropdown.style.top = (rect.bottom + 5) + 'px';
            }
        }

        document.addEventListener('click', (e) => {
            if (e.target.closest('.kebab-dropdown') || e.target.closest('[onclick*="toggleKebab"]')) {
                return;
            }
            closeAllKebabs();
        });

        window.addEventListener('scroll', closeAllKebabs, true);
        window.addEventListener('resize', closeAllKebabs);

        document.addEventListener('DOMContentLoaded', () => {
            const searchInput = document.getElementById('searchInput');
            if (searchInput) {
                searchInput.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        e.stopPropagation();
                    }
                });
            }

            const savedTab = sessionStorage.getItem('super_admin_active_tab');
            <?php if (isset($_GET['tab']) && in_array($_GET['tab'], ['dashboard', 'restaurants', 'payments', 'bons', 'factures', 'refunds', 'settings', 'suggestions'], true)): ?>
                showTab('<?= htmlspecialchars($_GET['tab'], ENT_QUOTES, 'UTF-8') ?>');
            <?php elseif (isset($_GET['search']) || isset($_GET['page'])): ?>
                showTab('restaurants');
            <?php else: ?>
                if (savedTab && document.getElementById('tab-' + savedTab)) {
                    showTab(savedTab);
                }
            <?php endif; ?>
        });

function openEditModal(resto) {
            document.getElementById('edit-resto-id').value = resto.id;
            document.getElementById('edit-resto-nom').value = resto.nom;
            document.getElementById('edit-resto-plan').value = resto.plan;
            document.getElementById('edit_is_test').checked = Boolean(resto.is_test);

            const refSelect = document.getElementById('edit-referrer');
            if (refSelect) {
                const refVal = (resto.referrer_name || '').trim();
                if (refVal !== '' && !Array.from(refSelect.options).some(opt => opt.value === refVal)) {
                    const opt = new Option(refVal, refVal, true, true);
                    opt.setAttribute('data-commission', resto.commission_percentage || 0);
                    refSelect.add(opt);
                }
                refSelect.value = refVal;
            }
            document.getElementById('edit-commission').value = resto.commission_percentage || 0;
            openModal('edit-resto-modal');
        }

        function openRejectModal(id) {
            document.getElementById('reject-payment-id').value = id;
            openModal('reject-modal');
        }

        function openEmailModal(id) {
            document.getElementById('email-resto-id').value = id;
            openModal('email-modal');
        }

        function openDeleteModal(id, name) {
            document.getElementById('delete-resto-id').value = id;
            document.getElementById('delete-resto-name').innerText = name;
            openModal('delete-modal');
        }

        function openStatsModal(id, name) {
            document.getElementById('stats-resto-name').innerText = name;
            document.getElementById('stats-scans').innerText = '...';
            openModal('stats-modal');
            fetch('actions/get_resto_stats.php?id=' + encodeURIComponent(id))
                .then(res => res.json())
                .then(data => {
                    document.getElementById('stats-scans').innerText = data.scans ?? 0;
                })
                .catch(() => {
                    document.getElementById('stats-scans').innerText = '0';
                });
        }

        const PLAN_DISCOUNTS = { monthly: 0.25, '3_months': 0.20, yearly: 0.16, lifetime: 0 };

        function updateManualAmount() {
            const pr = updatePricing('manual', true);
            updateManualInfo(pr);
        }

        function fmtDateFr(s) { return s ? s.split('-').reverse().join('/') : ''; }

        function updateManualInfo(pr) {
            const box = document.getElementById('manual-resto-info');
            const resto = document.getElementById('manual-resto');
            if (!box || !resto) return;
            const ro = resto.options[resto.selectedIndex];
            if (!ro) { box.textContent = ''; return; }
            const planNames = { trial: 'Essai gratuit', monthly: 'Mensuel', '3_months': '3 Mois', yearly: 'Annuel', lifetime: 'À vie' };
            const exp = (ro.getAttribute('data-expires') || '').slice(0, 10);
            let txt = "Abonnement actuel : " + (planNames[ro.getAttribute('data-plan')] || '—');
            if (exp) txt += ' — expire le ' + fmtDateFr(exp);
            const pending = parseInt(ro.getAttribute('data-pending') || '0', 10);
            if (pending > 0) txt += ' — ⚠️ ' + pending + ' paiement(s) en attente (seront clos si vous encaissez manuellement)';
            if (ro.getAttribute('data-plan') === 'lifetime') {
                txt += ' — déjà à vie : aucun changement de formule';
            } else if (pr && pr.months) {
                const today = todayStr();
                let start = today;
                if (exp && exp > today) start = addDaysStr(exp, 1);
                txt += ' — nouvelle période : ' + fmtDateFr(start) + ' → ' + fmtDateFr(addDaysStr(addMonthsClamped(start, pr.months), -1));
            }
            box.textContent = txt;
        }

        function confirmManualPayment() {
            const pr = pricingFor('manual');
            const el = document.getElementById('manual-montant');
            const val = el ? parseFloat(el.value) : NaN;
            if (!pr || isNaN(val) || val <= 0) { alert('Montant invalide.'); return false; }
            const motifEl = document.getElementById('manual-motif');
            const motif = motifEl ? motifEl.value.trim() : '';
            const ecart = Math.abs(val - pr.payable) > 0.01;
            if (ecart && !motif) {
                alert("Le montant (" + fmtAmount(val) + " DZD) diffère du tarif attendu (" + fmtAmount(pr.payable) + " DZD). Précisez le motif de l'écart dans le champ prévu.");
                if (motifEl) motifEl.focus();
                return false;
            }
            const resto = document.getElementById('manual-resto');
            const planSel = document.getElementById('manual-plan');
            const methSel = document.getElementById('manual-method');
            const ro = resto && resto.selectedIndex >= 0 ? resto.options[resto.selectedIndex] : null;
            const po = planSel && planSel.selectedIndex >= 0 ? planSel.options[planSel.selectedIndex] : null;
            let msg = "Enregistrer ce paiement ?\n\nRestaurant : " + (ro ? ro.textContent.trim() : '—')
                + "\nFormule : " + (po ? po.textContent.trim() : planSel.value)
                + "\nMoyen : " + (methSel ? methSel.options[methSel.selectedIndex].textContent.trim() : '')
                + "\nMontant encaissé : " + fmtAmount(val) + " DZD"
                + "\nTarif attendu : " + fmtAmount(pr.payable) + " DZD (catalogue " + fmtAmount(pr.catalogue) + (pr.discount > 0 ? ", remise premiers clients incluse" : ", sans remise") + ")";
            if (ecart) msg += "\nMotif de l'écart : " + motif;
            if (ro && ro.getAttribute('data-plan') === 'lifetime') msg += "\n\nAttention : établissement déjà à vie — aucun changement de formule.";
            const pending = ro ? parseInt(ro.getAttribute('data-pending') || '0', 10) : 0;
            if (pending > 0) msg += "\n\n" + pending + " paiement(s) en attente seront clos (remplacés par cet encaissement).";
            msg += "\n\nUn bon de paiement sera généré et l'abonnement prolongé (ou inchangé si déjà à vie).";
            if (!confirm(msg)) return false;
            const btn = document.getElementById('manual-submit');
            if (btn) { btn.disabled = true; btn.textContent = 'Enregistrement…'; }
            return true;
        }

        function fmtDateParts(y, m, d) { return y + '-' + String(m).padStart(2, '0') + '-' + String(d).padStart(2, '0'); }
        function todayStr() { const t = new Date(); return fmtDateParts(t.getFullYear(), t.getMonth() + 1, t.getDate()); }
        function addDaysStr(s, n) { const p = s.split('-').map(Number); const d = new Date(p[0], p[1] - 1, p[2] + n); return fmtDateParts(d.getFullYear(), d.getMonth() + 1, d.getDate()); }
        function addMonthsClamped(s, n) {
            const p = s.split('-').map(Number);
            const total = p[0] * 12 + (p[1] - 1) + n;
            const ny = Math.floor(total / 12);
            const nm = (total % 12) + 1;
            const last = new Date(ny, nm, 0).getDate();
            return fmtDateParts(ny, nm, Math.min(p[2], last));
        }
        function fmtAmount(v) { return (Math.round(v * 100) / 100).toLocaleString('fr-FR', { maximumFractionDigits: 2 }); }

        function pricingFor(prefix) {
            const resto = document.getElementById(prefix + '-resto');
            const plan = document.getElementById(prefix + '-plan');
            if (!resto || !plan) return null;
            const ro = resto.options[resto.selectedIndex];
            const po = plan.options[plan.selectedIndex];
            if (!ro || !po) return null;
            const catalogue = parseFloat(po.getAttribute('data-price')) || 0;
            const early = ro.getAttribute('data-early') === '1';
            const rate = early ? (PLAN_DISCOUNTS[plan.value] || 0) : 0;
            const discount = Math.round(catalogue * rate * 100) / 100;
            return {
                catalogue: catalogue, rate: rate, discount: discount,
                payable: Math.round((catalogue - discount) * 100) / 100,
                early: early, months: parseInt(po.getAttribute('data-months') || '0', 10),
                ro: ro, po: po
            };
        }

        function updatePricing(prefix, overwriteAmount) {
            const pr = pricingFor(prefix);
            const box = document.getElementById(prefix + '-pricing');
            if (!pr || !box) return pr;
            if (overwriteAmount) {
                const el = document.getElementById(prefix + '-montant');
                if (el) el.value = Number.isInteger(pr.payable) ? pr.payable : pr.payable.toFixed(2);
            }
            if (pr.discount > 0) {
                box.textContent = 'Prix catalogue ' + fmtAmount(pr.catalogue) + ' DZD — Remise premiers clients −' + Math.round(pr.rate * 100) + ' % (−' + fmtAmount(pr.discount) + ' DZD) = ' + fmtAmount(pr.payable) + ' DZD';
            } else {
                box.textContent = 'Prix catalogue : ' + fmtAmount(pr.catalogue) + ' DZD (sans remise pour cet établissement).';
            }
            return pr;
        }

        function suggestPeriod(prefix) {
            const pr = pricingFor(prefix);
            const startEl = document.getElementById(prefix + '-period-start');
            const endEl = document.getElementById(prefix + '-period-end');
            if (!pr || !startEl || !endEl) return;
            if (!pr.months) { startEl.value = ''; endEl.value = ''; return; }
            const exp = (pr.ro.getAttribute('data-expires') || '').slice(0, 10);
            const today = todayStr();
            let start = today;
            if (exp && exp > today) start = addDaysStr(exp, 1);
            startEl.value = start;
            endEl.value = addDaysStr(addMonthsClamped(start, pr.months), -1);
        }

        function fillClientFromResto(prefix) {
            const resto = document.getElementById(prefix + '-resto');
            if (!resto) return;
            const d = resto.options[resto.selectedIndex].dataset;
            const map = { 'buyer-name': 'bname', 'buyer-address': 'baddress', 'buyer-activity': 'bactivity', 'buyer-nif': 'bnif', 'buyer-rc': 'brc', 'buyer-nis': 'bnis', 'buyer-email': 'bemail', 'buyer-phone': 'bphone' };
            Object.keys(map).forEach(function (id) {
                const el = document.getElementById(prefix + '-' + id);
                if (el) el.value = d[map[id]] || '';
            });
        }

        function fillBonForm() {
            fillClientFromResto('cb');
            updatePricing('cb', true);
            suggestPeriod('cb');
        }

        function toggleInvoiceMode() {
            const mode = document.querySelector('input[name="inv_mode"]:checked');
            const block = document.getElementById('ci-payment-block');
            if (block) block.style.display = (mode && mode.value === 'payment') ? 'block' : 'none';
            if (mode && mode.value === 'libre') invoiceLibreChanged();
        }

        function invoiceLibreChanged() {
            const mode = document.querySelector('input[name="inv_mode"]:checked');
            if (!mode || mode.value !== 'libre') return;
            updatePricing('ci', true);
            suggestPeriod('ci');
        }

        function confirmAmount(prefix) {
            if (prefix === 'ci') {
                const mode = document.querySelector('input[name="inv_mode"]:checked');
                if (mode && mode.value === 'payment') {
                    const pay = document.getElementById('ci-payment');
                    if (!pay || !pay.value || pay.value === '0') {
                        alert('Choisissez un paiement validé, ou passez en mode « À partir de rien ».');
                        return false;
                    }
                }
            }
            const pr = pricingFor(prefix);
            const el = document.getElementById(prefix + '-montant');
            if (pr && el) {
                const val = parseFloat(el.value);
                if (isNaN(val) || Math.abs(val - pr.payable) > 0.01) {
                    if (!confirm('Le montant saisi (' + fmtAmount(isNaN(val) ? 0 : val) + ' DZD) diffère du tarif attendu (' + fmtAmount(pr.payable) + ' DZD' + (pr.discount > 0 ? ', remise « premiers clients » incluse' : '') + '). Émettre quand même avec ce montant ?')) return false;
                }
            }
            return confirm(prefix === 'cb' ? 'Émettre ce bon ? Il sera figé et numéroté définitivement.' : 'Émettre cette facture ? Elle sera figée et numérotée définitivement.');
        }

        function fillInvoiceFromPayment(select) {
            const opt = select.options[select.selectedIndex];
            if (!opt || !opt.value || opt.value === '0') return;
            const d = opt.dataset;
            const setVal = (id, val) => { const el = document.getElementById(id); if (el && val !== undefined) el.value = val; };
            setVal('ci-resto', d.resto || '');
            setVal('ci-plan', d.plan || 'monthly');
            setVal('ci-montant', d.montant || '');
            setVal('ci-period-start', d.start || '');
            setVal('ci-period-end', d.end || '');
            setVal('ci-paid-date', d.paid || '');
            setVal('ci-buyer-name', d.bname || '');
            setVal('ci-buyer-address', d.baddress || '');
            setVal('ci-buyer-activity', d.bactivity || '');
            setVal('ci-buyer-nif', d.bnif || '');
            setVal('ci-buyer-rc', d.brc || '');
            setVal('ci-buyer-nis', d.bnis || '');
            setVal('ci-buyer-email', d.bemail || '');
            setVal('ci-buyer-phone', d.bphone || '');
            if (d.method) {
                const methodSelect = document.getElementById('ci-method');
                if (methodSelect && Array.from(methodSelect.options).some(o => o.value === d.method)) {
                    methodSelect.value = d.method;
                }
            }
            updatePricing('ci', false);
        }

        function openAddDaysModal(id, name, currentExpiry) {
            document.getElementById('days-resto-id').value = id;
            document.getElementById('days-resto-name').innerText = name;
            const expiryBox = document.getElementById('current-expiry-box');
            const expiryDate = document.getElementById('current-expiry-date');
            if (currentExpiry && currentExpiry !== '') {
                const dateObj = new Date(currentExpiry);
                if (!Number.isNaN(dateObj.getTime())) {
                    expiryDate.innerText = dateObj.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' });
                    expiryBox.style.display = 'block';
                } else {
                    expiryBox.style.display = 'none';
                }
            } else {
                expiryBox.style.display = 'none';
            }
            openModal('add-days-modal');
        }

        function togglePassword(inputId, iconElement) {
            const input = document.getElementById(inputId);
            if (input.type === "password") {
                input.type = "text";
                iconElement.innerHTML = '<i class="fa-solid fa-eye-slash"></i>';
            } else {
                input.type = "password";
                iconElement.innerHTML = '<i class="fa-solid fa-eye"></i>';
            }
        }

        async function toggleTestMode(restoId, btn) {
            const isCurrentlyTest = btn.innerText.trim() === 'TEST';
            const newIsTest = !isCurrentlyTest;
            btn.innerText = newIsTest ? 'TEST' : 'RÉEL';
            btn.className = newIsTest
                ? 'px-3 py-1 rounded-full text-xs font-bold transition-colors bg-gray-800 text-white'
                : 'px-3 py-1 rounded-full text-xs font-bold transition-colors bg-gray-200 text-gray-600 hover:bg-gray-300';

            const formData = new FormData();
            formData.append('resto_id', restoId);
            formData.append('is_test', newIsTest ? 'true' : 'false');

            try {
                const res = await fetch('actions/toggle_test_mode.php', { method: 'POST', body: formData });
                if (!res.ok) throw new Error('HTTP error');
            } catch (e) {
                alert('Erreur de connexion.');
                btn.innerText = isCurrentlyTest ? 'TEST' : 'RÉEL';
                btn.className = isCurrentlyTest
                    ? 'px-3 py-1 rounded-full text-xs font-bold transition-colors bg-gray-800 text-white'
                    : 'px-3 py-1 rounded-full text-xs font-bold transition-colors bg-gray-200 text-gray-600 hover:bg-gray-300';
            }
        }

        const ctx1 = document.getElementById('revenueChart').getContext('2d');
        const gradient1 = ctx1.createLinearGradient(0, 0, 0, 400);
        gradient1.addColorStop(0, 'rgba(234, 88, 12, 0.5)');
        gradient1.addColorStop(1, 'rgba(234, 88, 12, 0.0)');
        new Chart(ctx1, {
            type: 'line',
            data: {
                labels: <?= json_encode($chart_labels) ?>,
                datasets: [{
                    label: 'Revenus',
                    data: <?= json_encode($chart_values) ?>,
                    borderColor: '#ea580c',
                    backgroundColor: gradient1,
                    borderWidth: 3,
                    fill: true,
                    tension: 0.4
                }]
            },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } } }
        });

        const ctx2 = document.getElementById('clientsChart').getContext('2d');
        new Chart(ctx2, {
            type: 'bar',
            data: {
                labels: <?= json_encode($new_clients_labels) ?>,
                datasets: [{
                    label: 'Nouveaux Clients',
                    data: <?= json_encode($new_clients_values) ?>,
                    backgroundColor: '#3b82f6',
                    borderRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } }
            }
        });

        function syncReferrerCommission(selectEl, targetInputId) {
            const selectedOption = selectEl.options[selectEl.selectedIndex];
            const comm = selectedOption ? selectedOption.getAttribute('data-commission') : '0';
            const inputEl = document.getElementById(targetInputId);
            if (inputEl && comm !== null) {
                inputEl.value = comm;
            }
        }

function filterRefundPayments() {
            const restoQuery = (document.getElementById('refund-resto-search')?.value || '').trim().toLowerCase();
            const restoSelect = document.getElementById('refund-resto-select');
            const paySearch = (document.getElementById('refund-payment-search')?.value || '').trim().toLowerCase();
            const paySelect = document.getElementById('refund-payment-select');

            if (!restoSelect || !paySelect) return;

            // 1. Filtrer la liste des restaurants selon la saisie texte
            let visibleRestoCount = 0;
            let firstMatchingRestoValue = '';

            Array.from(restoSelect.options).forEach((opt, idx) => {
                if (idx === 0) {
                    opt.hidden = false;
                    return;
                }
                const rName = (opt.getAttribute('data-name') || opt.textContent || '').toLowerCase();
                const matches = restoQuery === '' || rName.includes(restoQuery);
                opt.hidden = !matches;
                if (matches) {
                    visibleRestoCount++;
                    if (!firstMatchingRestoValue) {
                        firstMatchingRestoValue = opt.value;
                    }
                }
            });

            if (restoQuery !== '') {
                if (visibleRestoCount === 1 && firstMatchingRestoValue) {
                    restoSelect.value = firstMatchingRestoValue;
                } else if (restoSelect.value !== '') {
                    const currentRestoOpt = restoSelect.options[restoSelect.selectedIndex];
                    if (!currentRestoOpt || currentRestoOpt.hidden) {
                        restoSelect.value = '';
                    }
                }
            }

            const selectedResto = restoSelect.value || '';
            let matchingPaymentsCount = 0;

            // 2. Filtrer les paiements selon le restaurant sélectionné/recherché + mot-clé paiement
            Array.from(paySelect.options).forEach((opt, idx) => {
                if (idx === 0) {
                    opt.hidden = false;
                    return;
                }
                const optResto = opt.getAttribute('data-resto') || '';
                const optRestoName = (opt.getAttribute('data-resto-name') || '').toLowerCase();
                const optSearch = (opt.getAttribute('data-search') || '').toLowerCase();

                const matchesResto = selectedResto !== ''
                    ? optResto === selectedResto
                    : (restoQuery === '' || optRestoName.includes(restoQuery));

                const matchesPay = paySearch === '' || optSearch.includes(paySearch);
                const isVisible = matchesResto && matchesPay;

                opt.hidden = !isVisible;
                if (isVisible) {
                    matchingPaymentsCount++;
                }
            });

            // 3. Si le paiement sélectionné n'est plus visible, le désélectionner
            const selectedOption = paySelect.options[paySelect.selectedIndex];
            if (selectedOption && selectedOption.value !== '' && selectedOption.hidden) {
                paySelect.value = '';
            }

            // 4. Mettre à jour le libellé de la première option pour refléter le résultat
            const placeholderOpt = paySelect.options[0];
            if (placeholderOpt) {
                if (matchingPaymentsCount === 0) {
                    placeholderOpt.text = '— Aucun paiement trouvé —';
                } else if (selectedResto !== '' || paySearch !== '' || restoQuery !== '') {
                    placeholderOpt.text = `— Choisir un paiement (${matchingPaymentsCount} trouvé${matchingPaymentsCount > 1 ? 's' : ''}) —`;
                } else {
                    placeholderOpt.text = '— Choisir un paiement —';
                }
            }
        }
        function filterPaymentsTable(query) {
    const q = (query || '').trim().toLowerCase();
    const rows = document.querySelectorAll('#payments-tbody tr.payment-row');
    let visibleCount = 0;

    rows.forEach(row => {
        const blob = (row.getAttribute('data-search') || '').toLowerCase();
        const show = q === '' || blob.includes(q);
        row.style.display = show ? '' : 'none';
        if (show) visibleCount++;
    });

    let emptyRow = document.getElementById('payments-empty-filter');
    if (visibleCount === 0) {
        if (!emptyRow) {
            emptyRow = document.createElement('tr');
            emptyRow.id = 'payments-empty-filter';
            emptyRow.innerHTML = '<td colspan="9" class="text-center py-6 text-gray-500">Aucun paiement correspondant.</td>';
            document.getElementById('payments-tbody').appendChild(emptyRow);
        }
        emptyRow.style.display = '';
    } else if (emptyRow) {
        emptyRow.style.display = 'none';
    }
}
function toggleCustomDates(val) {
    const row = document.getElementById('custom-dates-row');
    if (!row) return;
    if (val === 'custom') {
        row.classList.remove('hidden');
    } else {
        row.classList.add('hidden');
    }
}
    </script>

</body>
</html>
