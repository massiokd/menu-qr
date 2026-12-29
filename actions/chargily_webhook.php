<?php
use Chargily\ChargilyPay\Auth\Credentials;
use Chargily\ChargilyPay\ChargilyPay;

require '../config/db.php';
require 'email_helper.php';
require_once __DIR__ . '/../config/invoice.php';
require_once __DIR__ . '/../config/subscription.php';

$autoloadId = __DIR__ . '/../vendor/autoload.php';
if (!file_exists($autoloadId)) {
    error_log('Chargily webhook : vendor/autoload.php manquant, traitement impossible');
    http_response_code(500);
    exit('Erreur interne');
}
require_once $autoloadId;

$publicKey  = getenv('CHARGILY_PUBLIC_KEY') ?: '';
$secretKey  = getenv('CHARGILY_SECRET_KEY') ?: '';
$secretSign = getenv('RECEIPT_SIGN_SECRET') ?: '';

// Mode explicitement configuré (null si absent : aucun contrôle livemode dans ce cas)
$modeEnv      = getenv('CHARGILY_MODE');
$expectedLive = ($modeEnv === 'live') ? true : (($modeEnv === 'test') ? false : null);

$rawPayload = file_get_contents('php://input');
$signature  = $_SERVER['HTTP_SIGNATURE'] ?? '';

if (empty($rawPayload) || empty($signature) || empty($secretKey) || empty($publicKey)) {
    error_log('Chargily webhook : requête invalide (payload, signature ou clé manquant)');
    http_response_code(400);
    exit('Requête invalide');
}

// Signature vérifiée manuellement AVANT tout parsing (même algorithme que le SDK : HMAC-SHA256 du payload brut avec la clé secrète)
$computedSignature = hash_hmac('sha256', $rawPayload, $secretKey);
if (!hash_equals($computedSignature, $signature)) {
    error_log('Chargily webhook : signature invalide');
    http_response_code(403);
    exit('Signature invalide');
}

// RECEIPT_SIGN_SECRET ne sert qu'au lien de reçu dans l'e-mail de confirmation :
// son absence ne doit JAMAIS bloquer l'activation d'un paiement déjà encaissé.

$rawEvent = json_decode($rawPayload, true);
if (!is_array($rawEvent)) {
    error_log('Chargily webhook : payload JSON invalide');
    http_response_code(400);
    exit('Payload invalide');
}
$rawEventType = (string)($rawEvent['type'] ?? '');
$rawCheckout  = (isset($rawEvent['data']) && is_array($rawEvent['data'])) ? $rawEvent['data'] : [];

// Parsing principal via le SDK officiel ; repli sur le payload brut déjà vérifié
// si le SDK ne peut pas construire son élément (il suppose certaines clés documentées).
$eventType = $rawEventType;
$checkout  = $rawCheckout;
try {
    $credentials = new Credentials([
        'mode'   => ($modeEnv === 'live' || $modeEnv === 'test') ? $modeEnv : 'test',
        'public' => $publicKey,
        'secret' => $secretKey,
    ]);
    $client = new ChargilyPay($credentials);
    $webhookElement = $client->webhook()->get();
    if ($webhookElement) {
        $eventType = (string)($webhookElement->getType() ?? $rawEventType);
        $dataElement = $webhookElement->getData();
        if ($dataElement) {
            // Fusion : les champs du SDK priment, ceux qu'il n'expose pas (ex. checkout_url)
            // restent ceux du payload signé. Les null du SDK n'écrasent jamais une valeur signée.
            $sdkData = array_filter($dataElement->toArray(), static fn($v) => $v !== null);
            $checkout = array_merge($rawCheckout, $sdkData);
        }
    }
} catch (Throwable $e) {
    error_log('Chargily webhook : parsing SDK en échec, repli payload brut : ' . mb_substr($e->getMessage(), 0, 300));
    $eventType = $rawEventType;
    $checkout  = $rawCheckout;
}

// livemode peut arriver en booléen OU en chaîne ("true"/"false") au niveau événement : normalisation explicite (le SDK ne l'expose pas sur l'élément checkout)
$liveFlag = null;
$rawLive = $rawEvent['livemode'] ?? $rawCheckout['livemode'] ?? null;
if (is_bool($rawLive)) {
    $liveFlag = $rawLive;
} elseif (is_string($rawLive)) {
    $v = strtolower(trim($rawLive));
    if (in_array($v, ['true', '1'], true)) $liveFlag = true;
    elseif (in_array($v, ['false', '0'], true)) $liveFlag = false;
} elseif (is_int($rawLive)) {
    $liveFlag = $rawLive !== 0;
}

// Extrait payment_id/restaurant_id des metadata, formats tableau d'objets (actuel) et objet associatif (historique)
$metaPaymentId = null;
$metaRestoId = null;
$meta = $checkout['metadata'] ?? ($rawCheckout['metadata'] ?? null);
if (is_array($meta)) {
    if (isset($meta['payment_id'])) {
        $metaPaymentId = (int)$meta['payment_id'];
        $metaRestoId = isset($meta['restaurant_id']) ? (int)$meta['restaurant_id'] : null;
    } else {
        foreach ($meta as $item) {
            if (is_array($item) && isset($item['payment_id'])) {
                $metaPaymentId = (int)$item['payment_id'];
                $metaRestoId = isset($item['restaurant_id']) ? (int)$item['restaurant_id'] : null;
                break;
            }
        }
    }
    if ($metaPaymentId !== null && $metaPaymentId <= 0) $metaPaymentId = null;
}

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

        // Filet de sécurité : si l'id du checkout n'a jamais été rattaché au paiement, retrouver le paiement via metadata signées par Chargily
        if (!$payment && $metaPaymentId !== null) {
            $stmtMeta = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND payment_method = 'chargily' LIMIT 1 FOR UPDATE");
            $stmtMeta->execute([$metaPaymentId]);
            $candidate = $stmtMeta->fetch();
            if ($candidate
                && (empty($candidate['chargily_checkout_id']) || (string)$candidate['chargily_checkout_id'] === $checkoutId)
                && ($metaRestoId === null || $metaRestoId === (int)$candidate['restaurant_id'])) {
                $payment = $candidate;
                if (empty($candidate['chargily_checkout_id'])) {
                    $pdo->prepare("UPDATE payments SET chargily_checkout_id = ? WHERE id = ?")
                        ->execute([$checkoutId, (int)$candidate['id']]);
                }
            } else {
                error_log("Chargily webhook : metadata incohérentes pour checkout.paid checkout_id=$checkoutId metadata_payment_id=$metaPaymentId");
            }
        }

        if (!$payment || $payment['statut'] !== 'en_attente') {
            // Inconnu ou déjà traité : rien à faire, on répond OK pour que Chargily n'insiste pas
            if (!$payment) {
                error_log("Chargily webhook : checkout.paid sans paiement correspondant (checkout_id=$checkoutId, metadata_payment_id=" . ($metaPaymentId ?? 'absent') . ')');
            }
            $pdo->rollBack();
        } else {
            $resto_id   = (int)$payment['restaurant_id'];
            $plan       = $payment['plan'];
            $payment_id = (int)$payment['id'];

            // Contrôles d'intégrité de l'événement : un paiement incohérent n'active rien et est tracé en base.
            // Champ présent mais incohérent = refus. Champ absent = réessai (500) avec
            // paiement laissé en_attente : un payload légitime incomplet ne doit pas
            // être refusé définitivement (le webhook 200 empêcherait tout réessai).
            $rejet = null;
            $retry = null;
            if (isset($checkout['status']) && $checkout['status'] !== 'paid') {
                $rejet = 'statut inattendu (' . (is_scalar($checkout['status']) ? $checkout['status'] : gettype($checkout['status'])) . ')';
            } elseif (isset($checkout['currency']) && $checkout['currency'] !== null && strtolower((string)$checkout['currency']) !== 'dzd') {
                $rejet = 'devise inattendue (' . (is_scalar($checkout['currency']) ? $checkout['currency'] : gettype($checkout['currency'])) . ')';
            } elseif (isset($checkout['amount']) && is_numeric($checkout['amount']) && (int)round((float)$checkout['amount']) !== (int)round((float)$payment['montant'])) {
                $rejet = 'montant différent (reçu ' . $checkout['amount'] . ', attendu ' . $payment['montant'] . ')';
            } elseif ($expectedLive !== null && $liveFlag !== null && $liveFlag !== $expectedLive) {
                $rejet = 'livemode incohérent avec CHARGILY_MODE';
            }

            if ($rejet === null) {
                if (!isset($checkout['status'])) {
                    $retry = 'statut absent';
                } elseif (!isset($checkout['currency']) || $checkout['currency'] === null) {
                    $retry = 'devise absente';
                } elseif (!isset($checkout['amount']) || !is_numeric($checkout['amount'])) {
                    $retry = 'montant absent ou non numérique';
                } elseif ($expectedLive !== null && $liveFlag === null) {
                    $retry = 'livemode absent';
                }
            }

            if ($retry !== null) {
                error_log("Chargily webhook : champs manquants ($retry) pour le paiement #$payment_id, réponse 500 pour réessai");
                $pdo->rollBack();
                http_response_code(500);
                exit('Erreur interne');
            }

            if ($rejet !== null) {
                error_log("Chargily webhook : paiement rejeté pour le paiement #$payment_id (checkout $checkoutId) : $rejet");
                $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = ? WHERE id = ?")
                    ->execute(['Paiement Chargily rejeté par contrôle webhook : ' . $rejet, $payment_id]);
                $pdo->commit();
            } else {
                $stmtResto = $pdo->prepare("SELECT plan, expires_at FROM restaurants WHERE id = ? FOR UPDATE");
                $stmtResto->execute([$resto_id]);
                $restoRow = $stmtResto->fetch();
                $current_expiry = $restoRow['expires_at'] ?? null;
                $current_plan = $restoRow['plan'] ?? null;

                // Référence interne propre (ex: FNT-20261203-00024)
                $datePart = !empty($payment['created_at']) ? date('Ymd', strtotime($payment['created_at'])) : date('Ymd');
                $cleanRef = !empty($payment['reference'])
                    ? $payment['reference']
                    : ('FNT-' . $datePart . '-' . str_pad((string)$payment_id, 5, '0', STR_PAD_LEFT));

                if ($current_plan === 'lifetime') {
                    // Compte déjà à vie (achat redondant ou promotion entre-temps) : ne jamais dégrader la formule.
                    // Le paiement est encaissé : on émet quand même le bon de paiement (sans période).
                    $note = "Paiement électronique CIB/Edahabia reçu (Chargily ID: " . $checkoutId . ") sur un compte déjà à vie : aucun changement de formule.";
                    $pdo->prepare("UPDATE payments SET statut = 'valide', reference = ?, admin_note = ? WHERE id = ?")
                        ->execute([$cleanRef, $note, $payment_id]);

                    $bon_number = null;
                    try {
                        $pdo->exec('SAVEPOINT invoice_sp');
                        $bon_number = invoice_issue($pdo, $payment_id, $resto_id, $plan, null, null, (float)$payment['montant'], 'chargily', 'bon', ['simple_lines' => true]);
                        $pdo->exec('RELEASE SAVEPOINT invoice_sp');
                    } catch (Throwable $e) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT invoice_sp');
                        error_log('Bon non émis (paiement #' . $payment_id . ', déjà lifetime) : ' . $e->getMessage());
                    }
                    $pdo->commit();

                    $done = [
                        'resto_id'   => $resto_id,
                        'payment_id' => $payment_id,
                        'cleanRef'   => $cleanRef,
                        'montant'    => $payment['montant'] ?? null,
                        'invoice_number' => $bon_number,
                    ];
                } else {
                    // Calcul unique des dates : les achats s'additionnent (la nouvelle période suit l'abonnement en cours)
                    $period = sub_period($current_expiry, $plan);
                    if (!$period) {
                        // Ne jamais effacer la date d'expiration d'un restaurant à cause d'un plan inattendu
                        throw new Exception("Plan inconnu : " . $plan);
                    }
                    $period_start = $period['start'];
                    $expires_at = $period['end'];

                    $stmtUpdate = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
                    $stmtUpdate->execute([$plan, $expires_at, $resto_id]);

                    $note = "Paiement électronique CIB/Edahabia validé automatiquement (Chargily ID: " . $checkoutId . ").";
                    $stmtPay = $pdo->prepare("UPDATE payments SET statut = 'valide', reference = ?, admin_note = ? WHERE id = ?");
                    $stmtPay->execute([$cleanRef, $note, $payment_id]);

                    // Bon de paiement (reçu simple, sans moyen de paiement) : émis dans la même transaction,
                    // mais sans jamais empêcher l'activation de l'abonnement. La facture est créée manuellement par le super-admin.
                    $invoice_number = null;
                    try {
                        $pdo->exec('SAVEPOINT invoice_sp');
                        $invoice_number = invoice_issue($pdo, $payment_id, $resto_id, $plan, $period_start, $expires_at, (float)$payment['montant'], 'chargily', 'bon', ['simple_lines' => true]);
                        $pdo->exec('RELEASE SAVEPOINT invoice_sp');
                    } catch (Throwable $e) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT invoice_sp');
                        error_log('Bon non émis (paiement #' . $payment_id . ') : ' . $e->getMessage());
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
            }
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

                // Lien du bon seulement si le secret de signature est configuré ; sinon l'e-mail part sans ce lien
                if ($secretSign !== '') {
                    $receiptUrl = invoice_receipt_url('bon', $done['payment_id'], $secretSign);
                } else {
                    error_log('Chargily webhook : RECEIPT_SIGN_SECRET absent, e-mail envoyé sans lien de reçu (paiement #' . $done['payment_id'] . ')');
                    $receiptUrl = '';
                }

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
} elseif (in_array($eventType, ['checkout.failed', 'checkout.canceled', 'checkout.cancelled', 'checkout.expired'], true) && !empty($checkout['id'])) {
    $pdo = getDB();
    $notes = [
        'checkout.failed'   => 'Paiement CIB/Edahabia échoué ou annulé.',
        'checkout.canceled' => 'Paiement CIB/Edahabia annulé avant completion.',
        'checkout.cancelled' => 'Paiement CIB/Edahabia annulé avant completion.',
        'checkout.expired'  => 'Checkout CIB/Edahabia expiré sans paiement.',
    ];
    $noteEchec = $notes[$eventType] ?? 'Paiement CIB/Edahabia échoué ou annulé.';
    $stmt = $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = ? WHERE chargily_checkout_id = ? AND statut = 'en_attente'");
    $stmt->execute([$noteEchec, $checkout['id']]);
    if ($stmt->rowCount() === 0 && $metaPaymentId !== null) {
        // Même filet que checkout.paid : paiement jamais rattaché à son checkout_id,
        // avec les mêmes concordances (checkout_id compatible + restaurant si metadata le donne)
        $stmtCand = $pdo->prepare("SELECT restaurant_id, chargily_checkout_id FROM payments WHERE id = ? AND payment_method = 'chargily' LIMIT 1");
        $stmtCand->execute([$metaPaymentId]);
        $candidate = $stmtCand->fetch();
        if ($candidate
            && (empty($candidate['chargily_checkout_id']) || (string)$candidate['chargily_checkout_id'] === (string)$checkout['id'])
            && ($metaRestoId === null || $metaRestoId === (int)$candidate['restaurant_id'])) {
            $pdo->prepare("UPDATE payments SET statut = 'refuse', admin_note = ? WHERE id = ? AND payment_method = 'chargily' AND statut = 'en_attente'")
                ->execute([$noteEchec, $metaPaymentId]);
        }
    }
}

http_response_code(200);
echo json_encode(['status' => 'ok']);
