<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require_once '../config/cache.php';
require_once '../config/subscription.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'super_admin' || empty($_SESSION['super_admin_2fa_verified'])) {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../super_admin.php?tab=payments');
    exit;
}

$payment_id = (int)($_POST['payment_id'] ?? 0);
$pdo = getDB();

$fail = function ($code = 'delete_payment_failed') {
    header('Location: ../super_admin.php?tab=payments&error=' . $code);
    exit;
};

if ($payment_id <= 0) $fail('delete_payment_not_found');

$pdo->beginTransaction();
try {
    // Verrouillage paiement puis restaurant : même ordre que le webhook/delete, pas de double traitement.
    $stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? FOR UPDATE");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch();
    if (!$payment) {
        $pdo->rollBack();
        $fail('delete_payment_not_found');
    }

    $method = (string)($payment['payment_method'] ?? '');
    $isManual = $method === '' || in_array($method, ['especes', 'cheque', 'ccp_baridimob'], true);
    $status = (string)($payment['statut'] ?? '');
    // Seuls les paiements manuels validés/en attente sont supprimables.
    // Un paiement partiellement remboursé a déjà vu son expiration réduite au prorata
    // (refund_payment.php) : le blocage évite un double recul. Chargily : jamais (argent réel).
    if (!$isManual || !empty($payment['chargily_checkout_id']) || !in_array($status, ['valide', 'en_attente'], true) || (float)($payment['refunded_amount'] ?? 0) > 0) {
        error_log(sprintf(
            'Suppression paiement #%d refusée (non éligible) : méthode=%s, statut=%s, refunded_amount=%s, chargily_checkout_id=%s.',
            $payment_id,
            $method !== '' ? $method : '(vide)',
            $status !== '' ? $status : '(vide)',
            (string)($payment['refunded_amount'] ?? ''),
            !empty($payment['chargily_checkout_id']) ? 'présent' : 'absent'
        ));
        $pdo->rollBack();
        $fail('delete_payment_not_eligible');
    }

    // Facture émise ou avoir lié à ce paiement (directement ou via son bon) : documents légaux, on refuse.
    $stmtDoc = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE payment_id = ? AND doc_type IN ('facture', 'avoir')");
    $stmtDoc->execute([$payment_id]);
    $hasLegalDoc = (int)$stmtDoc->fetchColumn() > 0;
    if (!$hasLegalDoc) {
        $stmtDoc = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE credit_of IN (SELECT id FROM invoices WHERE payment_id = ?)");
        $stmtDoc->execute([$payment_id]);
        $hasLegalDoc = (int)$stmtDoc->fetchColumn() > 0;
    }
    if ($hasLegalDoc) {
        $pdo->rollBack();
        $fail('delete_payment_has_invoice');
    }

    // La suppression du bon (`invoices`) exige la migration sql/payment_delete_invoice.sql,
    // sinon le trigger d'immutabilité lève une exception en pleine transaction.
    $stmtMig = $pdo->query("SELECT 1 FROM pg_proc WHERE proname = 'invoices_immutable' AND prosrc LIKE '%fennec.allow_invoice_delete%'");
    if (!$stmtMig->fetchColumn()) {
        $pdo->rollBack();
        error_log('Suppression paiement #' . $payment_id . ' refusée : migration sql/payment_delete_invoice.sql non appliquée.');
        $fail('delete_payment_migration_missing');
    }

    $resto_id = (int)($payment['restaurant_id'] ?? 0);
    $resto = null;
    if ($resto_id > 0) {
        $stmtResto = $pdo->prepare("SELECT id, plan, expires_at, is_active, subscription_status FROM restaurants WHERE id = ? FOR UPDATE");
        $stmtResto->execute([$resto_id]);
        $resto = $stmtResto->fetch() ?: null;
    }

    $oldPlan = $resto['plan'] ?? null;
    $oldExpires = $resto['expires_at'] ?? null;
    $currentStatus = (string)($resto['subscription_status'] ?? '');
    $currentIsActive = !empty($resto['is_active']);

    $newPlan = $oldPlan;
    $newExpires = $oldExpires;
    $newStatus = $currentStatus;
    $newIsActive = $currentIsActive;
    $restoChanged = false;

    // Autre demande en attente (hors celle supprimée) : détermine si pending_verification doit rester.
    $hasPendingOther = false;
    if ($resto) {
        $stmtPend = $pdo->prepare("SELECT 1 FROM payments WHERE restaurant_id = ? AND statut = 'en_attente' AND COALESCE(payment_method, '') <> 'chargily' AND id <> ? LIMIT 1");
        $stmtPend->execute([$resto_id, $payment_id]);
        $hasPendingOther = (bool)$stmtPend->fetchColumn();
    }

    if ($resto && $status === 'valide') {
        // Un autre paiement lifetime valide (toute méthode) : ce paiement n'a rien prolongé
        // ou la formule à vie demeure — aucun recul.
        $stmtLife = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE restaurant_id = ? AND statut = 'valide' AND plan = 'lifetime' AND id <> ?");
        $stmtLife->execute([$resto_id, $payment_id]);
        $otherLifetime = (int)$stmtLife->fetchColumn() > 0;

        if (!$otherLifetime) {
            // Reconstruction depuis les snapshots period_end des bons des paiements restants :
            // soustraire la durée du plan à l'échéance courante serait faux dès qu'il y a un « trou »
            // (paiement expiré avant le suivant) ou un clamp de fin de mois. Les périodes étant
            // empilées par sub_period(), l'échéance due est le MAX(period_end) restant, corrigé du
            // delta inexpliqué (prolongations manuelles sans paiement, remboursements partiels
            // d'autres paiements) entre échéance courante et MAX(period_end) tous paiements valides.
            $stmtRem = $pdo->prepare("SELECT p.id, p.plan, p.created_at, i.period_start AS bon_start, i.period_end AS bon_end
                FROM payments p LEFT JOIN invoices i ON i.payment_id = p.id AND i.doc_type = 'bon'
                WHERE p.restaurant_id = ? AND p.statut = 'valide' AND p.id <> ?");
            $stmtRem->execute([$resto_id, $payment_id]);
            $remaining = $stmtRem->fetchAll() ?: [];

            $stmtBon = $pdo->prepare("SELECT period_start, period_end FROM invoices WHERE payment_id = ? AND doc_type = 'bon'");
            $stmtBon->execute([$payment_id]);
            $deletedBon = $stmtBon->fetch() ?: null;

            $maxEndTs = null;
            $maxRow = null;
            foreach ($remaining as $row) {
                if (!empty($row['bon_end'])) {
                    $ts = strtotime($row['bon_end']);
                    if ($maxEndTs === null || $ts > $maxEndTs) {
                        $maxEndTs = $ts;
                        $maxRow = $row;
                    }
                }
            }

            $deltaSec = 0;
            if (!empty($oldExpires)) {
                $allMaxTs = $maxEndTs;
                if ($deletedBon && !empty($deletedBon['period_end'])) {
                    $allMaxTs = max($allMaxTs ?? 0, strtotime($deletedBon['period_end']));
                }
                if ($allMaxTs) $deltaSec = strtotime($oldExpires) - $allMaxTs;
            }

            if ($maxRow) {
                $newExpires = date('Y-m-d H:i:s', $maxEndTs + $deltaSec);
                $newPlan = $maxRow['plan'];
            } elseif (($payment['plan'] ?? '') === 'lifetime') {
                // Aucun paiement restant à période réelle (les paiements enregistrés sous lifetime
                // ont un bon sans période : ils n'ont jamais rien prolongé).
                $newPlan = 'trial';
                $newExpires = null;
            } elseif ($remaining) {
                // Aucun snapshot disponible : repli sur le recul de la durée du plan supprimé.
                $months = sub_plan_months((string)$payment['plan']);
                if ($months !== null && !empty($oldExpires)) {
                    $dt = new DateTime($oldExpires);
                    $day = (int)$dt->format('j');
                    $dt->modify('first day of this month');
                    $dt->modify('-' . $months . ' months');
                    $last = (int)$dt->format('t');
                    $dt->setDate((int)$dt->format('Y'), (int)$dt->format('n'), min($day, $last));
                    $newExpires = $dt->format('Y-m-d H:i:s');
                }
                usort($remaining, function ($a, $b) {
                    return strcmp((string)$b['created_at'], (string)$a['created_at']) ?: ((int)$b['id'] <=> (int)$a['id']);
                });
                $newPlan = $remaining[0]['plan'];
            } else {
                // Plus aucun paiement valide : retour à l'échéance d'avant ce paiement
                // (period_start - 1 jour, exact si empilé, déjà passée si trou), sinon repli soustraction.
                if ($deletedBon && !empty($deletedBon['period_start'])) {
                    $dt = new DateTime($deletedBon['period_start']);
                    $dt->modify('-1 day');
                    $dt->setTime(23, 59, 59);
                    $newExpires = $dt->format('Y-m-d H:i:s');
                } else {
                    $months = sub_plan_months((string)$payment['plan']);
                    if ($months !== null && !empty($oldExpires)) {
                        $dt = new DateTime($oldExpires);
                        $day = (int)$dt->format('j');
                        $dt->modify('first day of this month');
                        $dt->modify('-' . $months . ' months');
                        $last = (int)$dt->format('t');
                        $dt->setDate((int)$dt->format('Y'), (int)$dt->format('n'), min($day, $last));
                        $newExpires = $dt->format('Y-m-d H:i:s');
                    } else {
                        $newExpires = null;
                    }
                }
                $newPlan = 'trial';
            }
            $restoChanged = true;

            $stillValid = (($newPlan ?? '') === 'lifetime') || (!empty($newExpires) && strtotime($newExpires) > time());
            if ($currentStatus === 'pending_verification' && $hasPendingOther) {
                // Une autre demande est en cours de vérification : ne pas écraser son statut.
                $newStatus = 'pending_verification';
                $newIsActive = $currentIsActive;
            } elseif (!$stillValid) {
                $newStatus = 'suspended';
                $newIsActive = false;
            } else {
                $newStatus = 'active';
                $newIsActive = $currentIsActive; // ne pas réactiver un resto désactivé manuellement
            }
        }
    } elseif ($resto && $status === 'en_attente' && $currentStatus === 'pending_verification' && !$hasPendingOther) {
        // Même logique que reject_payment.php : sans demande restante, recalculer actif/suspendu.
        $stillValid = (($oldPlan ?? '') === 'lifetime') || (!empty($oldExpires) && strtotime($oldExpires) > time());
        $newStatus = $stillValid ? 'active' : 'suspended';
        $newIsActive = $stillValid ? $currentIsActive : false;
        $restoChanged = true;
    }

    // Demandes closes en « refuse » parce que ce paiement les avait remplacées (add_manual_payment.php) :
    // elles ne sont pas rouvertes, mais la suppression les laisse tracées dans le log ci-dessous.
    $closedCount = 0;
    if ($resto_id > 0) {
        $stmtClosed = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE restaurant_id = ? AND statut = 'refuse' AND admin_note LIKE ?");
        $stmtClosed->execute([$resto_id, '%paiement #' . $payment_id . '%']);
        $closedCount = (int)$stmtClosed->fetchColumn();
    }

    $logLine = sprintf(
        'Suppression paiement #%d (réf %s, %s %s DZD, statut %s) par admin #%d pour restaurant #%d : plan %s -> %s, expiration %s -> %s, statut %s -> %s. Demandes remplacées closes par ce paiement : %d.',
        $payment_id,
        (string)($payment['reference'] ?? ''),
        (string)($payment['plan'] ?? ''),
        number_format((float)($payment['montant'] ?? 0), 0, ',', ' '),
        $status,
        (int)$_SESSION['user_id'],
        $resto_id,
        (string)$oldPlan,
        $resto ? (string)$newPlan : '-',
        (string)$oldExpires,
        $resto ? (string)$newExpires : '-',
        $currentStatus,
        $resto ? $newStatus : '-',
        $closedCount
    );

    if ($resto && $restoChanged) {
        $stmtUpd = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = ?, subscription_status = ? WHERE id = ?");
        $stmtUpd->bindValue(1, $newPlan);
        if ($newExpires === null) {
            $stmtUpd->bindValue(2, null, PDO::PARAM_NULL);
        } else {
            $stmtUpd->bindValue(2, $newExpires);
        }
        $stmtUpd->bindValue(3, $newIsActive, PDO::PARAM_BOOL);
        $stmtUpd->bindValue(4, $newStatus);
        $stmtUpd->bindValue(5, $resto_id, PDO::PARAM_INT);
        $stmtUpd->execute();
    }

    // Bon généré par ce paiement (obligatoire en manuel ; facture/avoir déjà refusés ci-dessus).
    $pdo->prepare("SELECT set_config('fennec.allow_invoice_delete', '1', true)")->execute();
    $pdo->prepare("DELETE FROM invoices WHERE payment_id = ? AND doc_type = 'bon'")->execute([$payment_id]);
    $pdo->prepare("DELETE FROM payments WHERE id = ?")->execute([$payment_id]);

    $pdo->commit();
    error_log($logLine); // seulement après commit réussi : la trace ne doit pas annoncer un rollback
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("Erreur suppression paiement #$payment_id : " . $e->getMessage());
    $fail();
}

if ($resto_id > 0) clearMenuCacheByRestaurant($pdo, $resto_id);

header('Location: ../super_admin.php?tab=payments&success=payment_deleted');
exit;
