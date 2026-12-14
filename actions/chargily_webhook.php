<?php
require '../config/db.php';
require 'email_helper.php';
require_once __DIR__ . '/../config/invoice.php';

$secretKey  = getenv('CHARGILY_SECRET_KEY') ?: '';
$secretSign = getenv('RECEIPT_SIGN_SECRET') ?: '';

$rawPayload = file_get_contents('php://input');
$signature  = $_SERVER['HTTP_SIGNATURE'] ?? '';

if (empty($rawPayload) || empty($signature) || empty($secretKey)) {
    http_response_code(400);
    exit('Requête invalide');
}

$computedSignature = hash_hmac('sha256', $rawPayload, $secretKey);
if (!hash_equals($computedSignature, $signature)) {
    http_response_code(403);
    exit('Signature invalide');
}

// Vérifié AVANT tout traitement : on ne doit jamais valider un paiement puis échouer ensuite
if (empty($secretSign)) {
    error_log('Chargily webhook : RECEIPT_SIGN_SECRET manquant');
    http_response_code(500);
    exit('Erreur de configuration de sécurité.');
}

$event = json_decode($rawPayload, true);
$eventType = $event['type'] ?? '';
$checkout  = $event['data'] ?? [];

if ($eventType === 'checkout.paid' && !empty($checkout['id'])) {
    $pdo = getDB();
    $checkoutId = (string)$checkout['id'];
    $done = null; // données pour l'e-mail, remplies seulement si CE appel a validé le paiement

    try {
        $pdo->beginTransaction();

        // Verrou sur la ligne du paiement : deux webhooks simultanés ne peuvent plus prolonger deux fois
        $stmt = $pdo->prepare("SELECT * FROM payments WHERE chargily_checkout_id = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$checkoutId]);
        $payment = $stmt->fetch();

        if (!$payment || $payment['statut'] !== 'en_attente') {
            // Inconnu ou déjà traité : rien à faire, on répond OK pour que Chargily n'insiste pas
            $pdo->rollBack();
        } else {
            $resto_id   = (int)$payment['restaurant_id'];
            $plan       = $payment['plan'];
            $payment_id = (int)$payment['id'];

            // Contrôle du montant : pour l'instant on journalise seulement (aucun blocage)
            if (isset($checkout['amount']) && (int)round((float)$checkout['amount']) !== (int)$payment['montant']) {
                error_log("Chargily webhook : montant différent (reçu " . $checkout['amount'] . ", attendu " . $payment['montant'] . ") pour le paiement #" . $payment_id);
            }

            $stmtResto = $pdo->prepare("SELECT expires_at FROM restaurants WHERE id = ? FOR UPDATE");
            $stmtResto->execute([$resto_id]);
            $current_expiry = $stmtResto->fetchColumn();

            $baseDate = new DateTime();
            if (!empty($current_expiry) && strtotime($current_expiry) > $baseDate->getTimestamp()) {
                $baseDate = new DateTime($current_expiry);
            }

            $period_start = $baseDate->format('Y-m-d H:i:s');
            $expires_at = null;
            if ($plan === 'monthly') {
                $baseDate->modify('+1 month');
                $expires_at = $baseDate->format('Y-m-d H:i:s');
            } elseif ($plan === '3_months') {
                $baseDate->modify('+3 months');
                $expires_at = $baseDate->format('Y-m-d H:i:s');
            } elseif ($plan === 'yearly') {
                $baseDate->modify('+1 year');
                $expires_at = $baseDate->format('Y-m-d H:i:s');
            }

            if ($expires_at === null) {
                // Ne jamais effacer la date d'expiration d'un restaurant à cause d'un plan inattendu
                throw new Exception("Plan inconnu : " . $plan);
            }

            $stmtUpdate = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
            $stmtUpdate->execute([$plan, $expires_at, $resto_id]);

            // Référence interne propre (ex: FNT-20261203-00024)
            $datePart = !empty($payment['created_at']) ? date('Ymd', strtotime($payment['created_at'])) : date('Ymd');
            $cleanRef = !empty($payment['reference'])
                ? $payment['reference']
                : ('FNT-' . $datePart . '-' . str_pad((string)$payment_id, 5, '0', STR_PAD_LEFT));

            $note = "Paiement électronique CIB/Edahabia validé automatiquement (Chargily ID: " . $checkoutId . ").";
            $stmtPay = $pdo->prepare("UPDATE payments SET statut = 'valide', reference = ?, admin_note = ? WHERE id = ?");
            $stmtPay->execute([$cleanRef, $note, $payment_id]);

            // Facture : émise dans la même transaction, mais sans jamais empêcher l'activation de l'abonnement
            $invoice_number = null;
            try {
                $pdo->exec('SAVEPOINT invoice_sp');
                $invoice_number = invoice_issue($pdo, $payment_id, $resto_id, $plan, $period_start, $expires_at, (float)$payment['montant'], 'chargily');
                $pdo->exec('RELEASE SAVEPOINT invoice_sp');
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT invoice_sp');
                error_log('Facture non émise (paiement #' . $payment_id . ') : ' . $e->getMessage());
            }

            $pdo->commit();

            $done = [
                'resto_id'   => $resto_id,
                'payment_id' => $payment_id,
                'cleanRef'   => $cleanRef,
                'montant'    => $payment['montant'] ?? null,
                'invoice_number' => $invoice_number,
            ];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log("Chargily webhook erreur : " . $e->getMessage());
        http_response_code(500); // Chargily réessaiera plus tard
        exit('Erreur interne');
    }

    // E-mail de confirmation : après la validation, une erreur ici ne doit jamais annuler le paiement
    if ($done) {
        try {
            $stmtInfo = $pdo->prepare("SELECT u.email, r.nom as resto_nom, r.expires_at, r.plan FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.restaurant_id = ? AND u.role = 'gerant'");
            $stmtInfo->execute([$done['resto_id']]);
            $info = $stmtInfo->fetch();

            if ($info) {
                $expiry_date_fr = ($info['plan'] === 'lifetime' || empty($info['expires_at'])) ? 'À vie' : date('d/m/Y', strtotime($info['expires_at']));
                $plan_noms = ['trial' => 'Essai gratuit', 'monthly' => 'Mensuel', '3_months' => '3 Mois', 'yearly' => 'Annuel', 'lifetime' => 'À vie'];
                $plan_affichage = $plan_noms[$info['plan']] ?? $info['plan'];

                $sig = hash_hmac('sha256', (string)$done['payment_id'], $secretSign);
                $receiptUrl = "https://menu.fennetech.com/receipt.php?id=" . $done['payment_id'] . "&sig=" . $sig;

                sendPaymentConfirmedEmail(
                    $info['email'],
                    $info['resto_nom'],
                    $plan_affichage,
                    $expiry_date_fr,
                    $done['montant'],
                    $done['cleanRef'],
                    date('d/m/Y'),
                    $receiptUrl,
                    $done['invoice_number']
                );
            }
        } catch (Throwable $e) {
            error_log("Chargily webhook : e-mail de confirmation non envoyé : " . $e->getMessage());
        }
    }
} elseif ($eventType === 'checkout.failed' && !empty($checkout['id'])) {
    $pdo = getDB();
    $stmt = $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = 'Paiement CIB/Edahabia échoué ou annulé.' WHERE chargily_checkout_id = ? AND statut = 'en_attente'");
    $stmt->execute([$checkout['id']]);
}

http_response_code(200);
echo json_encode(['status' => 'ok']);
