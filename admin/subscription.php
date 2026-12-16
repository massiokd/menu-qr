<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') {
    header('Location: ../login.php');
    exit;
}

$pdo = getDB();
$resto_id = $_SESSION['restaurant_id'];

$stmt = $pdo->prepare("SELECT * FROM restaurants WHERE id = ?");
$stmt->execute([$resto_id]);
$resto = $stmt->fetch();

$stmtP = $pdo->prepare("SELECT * FROM payments WHERE restaurant_id = ? ORDER BY created_at DESC LIMIT 1");
$stmtP->execute([$resto_id]);
$last_payment = $stmtP->fetch();

$pending_payment = ($last_payment && $last_payment['statut'] === 'en_attente' && ($last_payment['payment_method'] ?? '') !== 'chargily') ? $last_payment : null;

$stmtSettings = $pdo->query("SELECT key, value FROM app_settings WHERE key IN ('price_monthly', 'price_3_months', 'price_yearly')");
$settings = [];
while ($row = $stmtSettings->fetch()) {
    $settings[$row['key']] = (float)$row['value'];
}

$prices = [
    'monthly'  => $settings['price_monthly'] ?? 900,
    '3_months' => $settings['price_3_months'] ?? 2400,
    'yearly'   => $settings['price_yearly'] ?? 8400,
];

$hasEarlyDiscount = !empty($resto['is_early_adopter']);
$discounts = [
    'monthly'  => 0.25,
    '3_months' => 0.20,
    'yearly'   => 0.16,
];

$basePrices = [];
$finalPrices = [];
foreach ($prices as $key => $baseVal) {
    $baseInt = (int)round($baseVal);
    $basePrices[$key] = $baseInt;
    if ($hasEarlyDiscount && isset($discounts[$key])) {
        $finalPrices[$key] = (int)round($baseVal * (1 - $discounts[$key]));
    } else {
        $finalPrices[$key] = $baseInt;
    }
}

$plans_fr = [
    'trial'    => 'Essai gratuit',
    'monthly'  => 'Mensuel',
    '3_months' => '3 Mois',
    'yearly'   => 'Annuel',
    'lifetime' => 'À vie'
];

$plan_labels_short = [
    'monthly'  => '1 Mois',
    '3_months' => '3 Mois',
    'yearly'   => '1 An',
];

$plan_badges = [
    'monthly'  => '-25%',
    '3_months' => '-20%',
    'yearly'   => '-16%',
];

$defaultPlan = '3_months';
$defaultAmount = $finalPrices[$defaultPlan] ?? $finalPrices['monthly'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Abonnement — <?= htmlspecialchars($resto['nom']) ?></title>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <script src="https://cdn.jsdelivr.net/npm/@hotwired/turbo@7.3.0/dist/turbo.es2017-umd.js" data-turbo-track="reload"></script>
    <script>
        if (localStorage.getItem('admin_theme') === 'dark') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    </script>
</head>
<body data-turbo="true">

    <header class="admin-header">
        <div class="header-brand">
            <span class="header-eyebrow"><?= htmlspecialchars($resto['nom']) ?></span>
            <h1>Abonnement</h1>
        </div>
        <div class="header-actions">
            <button type="button" class="theme-toggle-btn" onclick="toggleDarkMode()" title="Activer/Désactiver le mode sombre" id="theme-toggle-btn"></button>
        </div>
    </header>

    <nav class="admin-tabs" aria-label="Navigation principale">
        <a href="accueil.php">Accueil</a>
        <a href="admin.php">Gérer le Menu</a>
        <a href="stats.php">Statistiques</a>
        <a href="settings.php">Paramètres</a>
        <a href="subscription.php" class="active">Abonnement</a>
    </nav>

    <main class="container sub-page-container">

        <div class="plan-hero-card">
            <div class="plan-hero-top">
                <span class="plan-hero-eyebrow">FORMULE ACTUELLE</span>
                <?php if ($hasEarlyDiscount): ?>
                    <span class="early-badge"><i class="fa-solid fa-sparkles"></i> Offre 10 premiers clients active</span>
                <?php endif; ?>
            </div>
            <div class="plan-hero-bottom">
                <p class="plan-hero-title"><?= htmlspecialchars($plans_fr[$resto['plan']] ?? $resto['plan']) ?></p>
                <?php if ($resto['plan'] !== 'lifetime'): ?>
                    <p class="plan-hero-meta">Expire le <strong><?= !empty($resto['expires_at']) ? date('d/m/Y', strtotime($resto['expires_at'])) : 'Non définie' ?></strong></p>
                    <?php if (!empty($resto['expires_at']) && strtotime($resto['expires_at']) > time()): ?>
                        <?php require_once __DIR__ . '/../config/subscription.php'; $next_period = sub_period($resto['expires_at'], 'monthly'); ?>
                        <p class="plan-hero-meta" style="font-size: 0.8rem; opacity: 0.85;">Un nouvel achat s'ajoute à la suite de l'abonnement en cours : rien n'est perdu (la nouvelle période commence le <strong><?= date('d/m/Y', strtotime($next_period['start'])) ?></strong>).</p>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="plan-hero-meta" style="color:#34d399; font-weight:700;">Accès illimité actif</p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($resto['plan'] === 'lifetime'): ?>
            <div class="app-card" style="text-align:center;">
                <div class="app-card-header" style="margin-bottom:0;">
                    <h2>Compte à vie actif</h2>
                    <p>Vous disposez de toutes les fonctionnalités FenneTech sans renouvellement requis.</p>
                </div>
            </div>
        <?php else: ?>

            <?php if (isset($_GET['chargily']) && $_GET['chargily'] === 'success'): ?>
                <div class="feedback-banner feedback-success">
                    Paiement par carte CIB / Edahabia reçu ! Votre abonnement est mis à jour automatiquement.
                </div>
            <?php elseif (isset($_GET['chargily']) && $_GET['chargily'] === 'failed'): ?>
                <div class="feedback-banner feedback-danger">
                    Le paiement par carte CIB / Edahabia a été annulé ou refusé. Vous pouvez réessayer.
                </div>
            <?php endif; ?>

            <?php if ($last_payment && $last_payment['statut'] === 'refuse' && !$pending_payment): ?>
                <div class="feedback-banner feedback-danger">
                    Paiement refusé : <?= htmlspecialchars($last_payment['admin_note'] ?? 'Aucune raison précisée.') ?>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['success']) && $_GET['success'] === '1'): ?>
                <div class="feedback-banner feedback-success">
                    Votre justificatif a bien été envoyé. Il est en cours de vérification.
                </div>
            <?php endif; ?>

            <?php if (!empty($_GET['error'])):
                $error_messages = [
                    'already_pending' => 'Une demande de paiement est déjà en attente de validation.',
                    'upload_failed'   => 'Échec de l\'envoi du justificatif. Veuillez réessayer avec une image valide.',
                    'no_receipt'      => 'Veuillez ajouter une capture ou photo du reçu avant d\'envoyer.',
                    'invalid_plan'    => 'La formule sélectionnée est invalide.',
                    'chargily_init'   => 'Impossible d\'initialiser le paiement CIB / Edahabia pour le moment.',
                ];
                $err_msg = $error_messages[$_GET['error']] ?? 'Une erreur est survenue lors de l\'envoi.';
            ?>
                <div class="feedback-banner feedback-danger">
                    <?= htmlspecialchars($err_msg) ?>
                </div>
            <?php endif; ?>

            <div class="app-card sub-checkout-card">
                <?php if ($pending_payment): ?>
                    <div class="app-card-header">
                        <h2>Renouveler mon abonnement</h2>
                        <p>Payez par carte CIB / Edahabia ou effectuez un virement puis envoyez votre justificatif.</p>
                    </div>
                    <div class="feedback-banner feedback-warning" style="margin-bottom:0;">
                        Vérification en cours pour la formule <strong><?= htmlspecialchars($plans_fr[$pending_payment['plan']] ?? $pending_payment['plan']) ?></strong>. Votre menu reste actif.
                    </div>
                <?php else: ?>

                    <!-- ÉTAPE 1 : CHOISISSEZ LA DURÉE -->
                    <div class="sub-step-header">
                        <div class="sub-step-left">
                            <span class="sub-step-num">1</span>
                            <h2 class="sub-step-title">Choisissez la durée</h2>
                        </div>
                        <?php if ($hasEarlyDiscount): ?>
                            <span class="sub-step-hint">Tarifs remisés appliqués</span>
                        <?php endif; ?>
                    </div>

                    <div class="duration-grid" role="radiogroup" aria-label="Durée de l'abonnement">
                        <?php foreach (['monthly', '3_months', 'yearly'] as $planKey):
                            $isSelected = ($planKey === $defaultPlan);
                            $finalVal = $finalPrices[$planKey];
                            $baseVal = $basePrices[$planKey];
                            $showStrike = ($hasEarlyDiscount && $baseVal > $finalVal);
                        ?>
                            <button
                                type="button"
                                class="duration-card <?= $isSelected ? 'selected' : '' ?>"
                                data-plan="<?= htmlspecialchars($planKey) ?>"
                                data-label="<?= htmlspecialchars($plan_labels_short[$planKey]) ?>"
                                data-price="<?= (int)$finalVal ?>"
                                onclick="selectDurationCard(this)"
                                aria-pressed="<?= $isSelected ? 'true' : 'false' ?>"
                            >
                                <div class="duration-top">
                                    <span class="duration-name"><?= htmlspecialchars($plan_labels_short[$planKey]) ?></span>
                                    <?php if ($hasEarlyDiscount && isset($plan_badges[$planKey])): ?>
                                        <span class="duration-badge"><?= htmlspecialchars($plan_badges[$planKey]) ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($showStrike): ?>
                                    <div class="duration-old-price"><?= number_format($baseVal, 0, ',', ' ') ?> DZD</div>
                                <?php else: ?>
                                    <div class="duration-old-price duration-old-placeholder">&nbsp;</div>
                                <?php endif; ?>
                                <div class="duration-price-row">
                                    <span class="duration-amount"><?= number_format($finalVal, 0, ',', ' ') ?></span>
                                    <span class="duration-currency">DZD</span>
                                </div>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <hr class="sub-divider">

                    <!-- ÉTAPE 2 : CHOISISSEZ COMMENT PAYER -->
                    <div class="sub-step-header">
                        <div class="sub-step-left">
                            <span class="sub-step-num">2</span>
                            <h2 class="sub-step-title">Choisissez comment payer</h2>
                        </div>
                    </div>

                    <div class="method-segmented" role="tablist" aria-label="Mode de paiement">
                        <button
                            type="button"
                            id="method-tab-chargily"
                            class="method-tab active"
                            data-method="chargily"
                            onclick="selectPaymentMethod('chargily')"
                        >
                            <span class="method-icon-box method-icon-teal">
                                <i class="fa-regular fa-credit-card"></i>
                            </span>
                            <span class="method-text-col">
                                <span class="method-title">CIB / Edahabia</span>
                                <span class="method-sub">Activation immédiate</span>
                            </span>
                        </button>

                        <button
                            type="button"
                            id="method-tab-manual"
                            class="method-tab"
                            data-method="manual"
                            onclick="selectPaymentMethod('manual')"
                        >
                            <span class="method-icon-box method-icon-orange">
                                <i class="fa-solid fa-mobile-screen-button"></i>
                            </span>
                            <span class="method-text-col">
                                <span class="method-title">BaridiMob / CCP</span>
                                <span class="method-sub">Virement + Reçu</span>
                            </span>
                        </button>
                    </div>

                    <!-- PANNEAU 1 : CIB / EDAHABIA (CHARGILY) -->
                    <div id="panel-chargily" class="payment-panel active">
                        <form action="../actions/chargily_checkout.php" method="POST" data-turbo="false" id="form-chargily">
                            <input type="hidden" name="plan" id="chargily-plan-input" value="<?= htmlspecialchars($defaultPlan) ?>">

                            <div class="total-summary-box">
                                <div class="total-summary-left">
                                    <span class="total-summary-label">Total à régler (<span id="summary-duration-chargily"><?= htmlspecialchars($plan_labels_short[$defaultPlan]) ?></span>)</span>
                                    <div class="total-summary-value"><span id="summary-amount-chargily"><?= number_format($defaultAmount, 0, ',', ' ') ?></span> DZD</div>
                                </div>
                                <div class="card-network-badges">
                                    <span class="badge-cib">CIB</span>
                                    <span class="badge-edahabia">EDAHABIA</span>
                                </div>
                            </div>

                            <button type="submit" class="btn-pay-chargily" id="btn-submit-chargily">
                                <i class="fa-solid fa-shield-halved"></i>
                                <span>Payer <span id="btn-amount-chargily"><?= number_format($defaultAmount, 0, ',', ' ') ?></span> DZD par carte CIB / Edahabia</span>
                            </button>

                            <p class="chargily-footer-note">
                                Redirection sécurisée vers Chargily Pay • Votre abonnement est prolongé automatiquement.
                            </p>
                        </form>
                        <style>
                            .btn-pay-chargily.is-loading { cursor: wait; opacity: 0.92; }
                            .btn-pay-chargily:disabled { cursor: wait; }
                            .pay-loading-hint { display: none; margin: 0.6rem 0 0; font-size: 0.82rem; font-weight: 600; text-align: center; color: var(--text-gray); }
                            .pay-loading-hint.show { display: block; }
                        </style>
                        <p class="pay-loading-hint" id="pay-loading-hint" role="status" aria-live="polite"></p>
                        <script>
                            (function () {
                                var form = document.getElementById('form-chargily');
                                var btn = document.getElementById('btn-submit-chargily');
                                var hint = document.getElementById('pay-loading-hint');
                                if (!form || !btn) return;
                                var originalHtml = btn.innerHTML;
                                var submitting = false;
                                var timers = [];

                                function clearTimers() { timers.forEach(clearTimeout); timers = []; }
                                function setHint(text) { hint.textContent = text; hint.classList.add('show'); }
                                function reset() {
                                    clearTimers();
                                    submitting = false;
                                    btn.disabled = false;
                                    btn.classList.remove('is-loading');
                                    btn.removeAttribute('aria-busy');
                                    btn.innerHTML = originalHtml;
                                    hint.classList.remove('show');
                                    hint.textContent = '';
                                }

                                form.addEventListener('submit', function (e) {
                                    if (submitting) { e.preventDefault(); return; } // évite le double clic (et un double paiement)
                                    submitting = true;
                                    originalHtml = btn.innerHTML; // garde le montant actuellement affiché
                                    btn.classList.add('is-loading');
                                    btn.setAttribute('aria-busy', 'true');
                                    btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i><span>Connexion sécurisée à Chargily Pay…</span>';
                                    setHint('Merci de patienter, ne fermez pas cette page.');
                                    // Désactivation après l'envoi du formulaire
                                    setTimeout(function () { btn.disabled = true; }, 0);
                                    timers.push(setTimeout(function () { setHint('Toujours en cours… la redirection peut prendre quelques secondes.'); }, 6000));
                                    timers.push(setTimeout(function () { setHint('Un peu plus long que d\'habitude. Merci de patienter encore un instant.'); }, 15000));
                                    timers.push(setTimeout(function () {
                                        reset();
                                        setHint('La connexion est lente. Vous pouvez réessayer.');
                                    }, 35000));
                                });

                                // Retour arrière depuis la page de paiement : on remet le bouton à l'état normal
                                if (window.__payPageShow) window.removeEventListener('pageshow', window.__payPageShow);
                                window.__payPageShow = function (ev) { if (ev.persisted) reset(); };
                                window.addEventListener('pageshow', window.__payPageShow);
                            })();
                        </script>
                    </div>

                    <!-- PANNEAU 2 : BARIDIMOB / CCP -->
                    <div id="panel-manual" class="payment-panel">
                        <form action="../actions/request_payment.php" method="POST" enctype="multipart/form-data" class="stack-form">
                            <input type="hidden" name="plan" id="manual-plan-input" value="<?= htmlspecialchars($defaultPlan) ?>">

                            <div class="ccp-transfer-card">
                                <div class="ccp-transfer-top">
                                    <span class="ccp-beneficiary">Bénéficiaire : <strong>Ouaked Massinissa</strong></span>
                                    <span class="ccp-amount-pill"><span id="summary-amount-manual"><?= number_format($defaultAmount, 0, ',', ' ') ?></span> DZD</span>
                                </div>

                                <div class="ccp-detail-row">
                                    <div class="ccp-detail-info">
                                        <span class="ccp-detail-label">COMPTE CCP</span>
                                        <span class="ccp-detail-value">00413557550 — Clé 62</span>
                                    </div>
                                    <button type="button" class="btn-copy-sm" onclick="copyText('00413557550 Clé 62', this)">
                                        <i class="fa-regular fa-copy"></i> <span>Copier</span>
                                    </button>
                                </div>

                                <div class="ccp-detail-row">
                                    <div class="ccp-detail-info">
                                        <span class="ccp-detail-label">RIP BARIDIMOB</span>
                                        <span class="ccp-detail-value">00799999004135755062</span>
                                    </div>
                                    <button type="button" class="btn-copy-sm" onclick="copyText('00799999004135755062', this)">
                                        <i class="fa-regular fa-copy"></i> <span>Copier</span>
                                    </button>
                                </div>

                                <a href="intent://#Intent;package=ru.bpc.mobilebank.bpc;S.browser_fallback_url=https%3A%2F%2Fplay.google.com%2Fstore%2Fapps%2Fdetails%3Fid%3Dru.bpc.mobilebank.bpc;end" class="btn-open-baridimob">
                                    <i class="fa-solid fa-arrow-up-right-from-square"></i> Ouvrir BaridiMob
                                </a>
                            </div>

                            <div class="field-group">
                                <label class="field-label">Preuve de paiement <span class="req-star">*</span></label>
                                <p class="field-subhint">Capture d'écran BaridiMob ou photo du reçu guichet CCP</p>
                                <div class="upload-dropzone-v2" onclick="document.getElementById('receipt-upload').click()">
                                    <div class="upload-icon-circle">
                                        <i class="fa-solid fa-image"></i>
                                        <i class="fa-solid fa-plus upload-plus-badge"></i>
                                    </div>
                                    <p class="upload-main-text" id="file-name-display">Ajouter une capture ou photo</p>
                                    <p class="upload-sub-text">Appuyez ici pour sélectionner l'image</p>
                                    <input type="file" id="receipt-upload" name="receipt" accept="image/*" required style="display:none;" onchange="handleReceiptChange(this)">
                                </div>
                            </div>

                            <div class="field-group">
                                <label class="field-label">Référence (optionnel)</label>
                                <input type="text" name="reference" class="form-control" placeholder="Numéro de transaction ou versement">
                            </div>

                            <button type="submit" class="btn-send-proof">
                                <i class="fa-regular fa-paper-plane"></i>
                                <span>Envoyer le justificatif (<span id="btn-amount-manual"><?= number_format($defaultAmount, 0, ',', ' ') ?></span> DZD)</span>
                            </button>
                        </form>
                    </div>

                <?php endif; ?>
            </div>

        <?php
            // --- Coordonnées de facturation + liste des factures ---
            $my_invoices = [];
            try {
                $stmtInv = $pdo->prepare("SELECT number, issued_at, total_ttc, payment_id FROM invoices WHERE restaurant_id = ? AND doc_type = 'facture' ORDER BY id DESC LIMIT 24");
                $stmtInv->execute([(int)$resto_id]);
                $my_invoices = $stmtInv->fetchAll();
            } catch (Throwable $e) {
                error_log('Liste des factures indisponible : ' . $e->getMessage()); // table pas encore créée : la page reste utilisable
            }
            $sign_secret = getenv('RECEIPT_SIGN_SECRET');
        ?>
        <div class="app-card" style="margin-top: 1.25rem;">
            <div class="app-card-header">
                <h2>Mes factures</h2>
                <p>Vos factures d'abonnement, à télécharger ou imprimer à tout moment.</p>
            </div>
            <?php if (empty($my_invoices)): ?>
                <p style="color: var(--text-gray); font-size: 0.9rem; margin: 0;">Aucune facture pour le moment. Elle apparaît ici dès qu'un paiement est validé.</p>
            <?php else: ?>
                <div style="display: flex; flex-direction: column; gap: 0.5rem;">
                    <?php foreach ($my_invoices as $mi): ?>
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; padding: 0.7rem 0.9rem; border: 1px solid var(--border-light); border-radius: 0.7rem;">
                            <div>
                                <strong><?= htmlspecialchars($mi['number']) ?></strong><br>
                                <span style="color: var(--text-gray); font-size: 0.82rem;"><?= date('d/m/Y', strtotime($mi['issued_at'])) ?> — <?= number_format((float)$mi['total_ttc'], 0, ',', ' ') ?> DZD</span>
                            </div>
                            <?php if ($sign_secret): ?>
                                <a href="../receipt.php?id=<?= (int)$mi['payment_id'] ?>&sig=<?= hash_hmac('sha256', (string)$mi['payment_id'], $sign_secret) ?>" target="_blank" rel="noopener" style="white-space: nowrap; font-weight: 700; color: var(--brand-color); text-decoration: none;">Ouvrir <i class="fa-solid fa-arrow-up-right-from-square"></i></a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="app-card" style="margin-top: 1.25rem;">
            <div class="app-card-header">
                <h2>Coordonnées de facturation</h2>
                <p>Ces informations (toutes facultatives) figureront sur vos <strong>prochaines</strong> factures. Une facture déjà émise ne peut plus être modifiée.</p>
            </div>
            <?php if (($_GET['billing'] ?? '') === 'saved'): ?>
                <div class="feedback-banner feedback-success" style="margin-bottom: 0.9rem;">Coordonnées enregistrées.</div>
            <?php endif; ?>
            <form action="../actions/update_billing.php" method="POST" style="display: flex; flex-direction: column; gap: 0.8rem;">
                <div>
                    <label class="field-label">Raison sociale ou nom complet</label>
                    <input type="text" name="billing_name" class="form-control" maxlength="160" value="<?= htmlspecialchars($resto['billing_name'] ?? '') ?>" placeholder="Ex : SARL Le Comptoir ou nom du propriétaire">
                </div>
                <div>
                    <label class="field-label">Adresse</label>
                    <input type="text" name="billing_address" class="form-control" maxlength="300" value="<?= htmlspecialchars($resto['billing_address'] ?? ($resto['adresse'] ?? '')) ?>" placeholder="Adresse complète de l'établissement">
                </div>
                <div>
                    <label class="field-label">Activité</label>
                    <input type="text" name="billing_activity" class="form-control" maxlength="160" value="<?= htmlspecialchars($resto['billing_activity'] ?? '') ?>" placeholder="Ex : Restauration, café, fast-food">
                </div>
                <div>
                    <label class="field-label">NIF</label>
                    <input type="text" name="billing_nif" class="form-control" maxlength="40" value="<?= htmlspecialchars($resto['billing_nif'] ?? '') ?>">
                </div>
                <div>
                    <label class="field-label">Registre du commerce ou n° de carte auto-entrepreneur</label>
                    <input type="text" name="billing_rc" class="form-control" maxlength="60" value="<?= htmlspecialchars($resto['billing_rc'] ?? '') ?>">
                </div>
                <div>
                    <label class="field-label">NIS</label>
                    <input type="text" name="billing_nis" class="form-control" maxlength="40" value="<?= htmlspecialchars($resto['billing_nis'] ?? '') ?>">
                </div>
                <button type="submit" style="background: var(--brand-color); color: #fff; border: none; border-radius: 0.8rem; padding: 0.85rem 1.2rem; font-weight: 800; cursor: pointer;">Enregistrer mes coordonnées</button>
            </form>
        </div>
        <?php endif; ?>
    </main>

    <script>
        function formatDzdNumber(num) {
            return Number(num || 0).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
        }

        function selectDurationCard(cardEl) {
            if (!cardEl) return;
            const plan = cardEl.getAttribute('data-plan');
            const label = cardEl.getAttribute('data-label');
            const price = parseInt(cardEl.getAttribute('data-price') || '0', 10);
            const formatted = formatDzdNumber(price);

            document.querySelectorAll('.duration-card').forEach(btn => {
                btn.classList.remove('selected');
                btn.setAttribute('aria-pressed', 'false');
            });
            cardEl.classList.add('selected');
            cardEl.setAttribute('aria-pressed', 'true');

            const chargilyInput = document.getElementById('chargily-plan-input');
            const manualInput = document.getElementById('manual-plan-input');
            if (chargilyInput) chargilyInput.value = plan;
            if (manualInput) manualInput.value = plan;

            const sumDurChargily = document.getElementById('summary-duration-chargily');
            const sumAmtChargily = document.getElementById('summary-amount-chargily');
            const btnAmtChargily = document.getElementById('btn-amount-chargily');
            if (sumDurChargily) sumDurChargily.textContent = label;
            if (sumAmtChargily) sumAmtChargily.textContent = formatted;
            if (btnAmtChargily) btnAmtChargily.textContent = formatted;

            const sumAmtManual = document.getElementById('summary-amount-manual');
            const btnAmtManual = document.getElementById('btn-amount-manual');
            if (sumAmtManual) sumAmtManual.textContent = formatted;
            if (btnAmtManual) btnAmtManual.textContent = formatted;
        }

        function selectPaymentMethod(method) {
            const tabChargily = document.getElementById('method-tab-chargily');
            const tabManual = document.getElementById('method-tab-manual');
            const panelChargily = document.getElementById('panel-chargily');
            const panelManual = document.getElementById('panel-manual');

            if (method === 'manual') {
                if (tabManual) tabManual.classList.add('active');
                if (tabChargily) tabChargily.classList.remove('active');
                if (panelManual) panelManual.classList.add('active');
                if (panelChargily) panelChargily.classList.remove('active');
            } else {
                if (tabChargily) tabChargily.classList.add('active');
                if (tabManual) tabManual.classList.remove('active');
                if (panelChargily) panelChargily.classList.add('active');
                if (panelManual) panelManual.classList.remove('active');
            }
        }

        function handleReceiptChange(input) {
            const display = document.getElementById('file-name-display');
            if (input.files && input.files[0] && display) {
                display.textContent = input.files[0].name;
            }
        }

        function copyText(textToCopy, btnElement) {
            navigator.clipboard.writeText(textToCopy).then(() => {
                const span = btnElement.querySelector('span');
                const prevText = span ? span.innerText : btnElement.innerText;
                const prevBg = btnElement.style.background;
                if (span) span.innerText = "Copié";
                else btnElement.innerText = "Copié";
                btnElement.style.background = "#10b981";
                setTimeout(() => {
                    if (span) span.innerText = prevText;
                    else btnElement.innerText = prevText;
                    btnElement.style.background = prevBg || "";
                }, 1800);
            }).catch(() => alert("Erreur lors de la copie."));
        }

        function applyTheme() {
            const isDark = localStorage.getItem('admin_theme') === 'dark';
            const btn = document.getElementById('theme-toggle-btn');

            if (isDark) {
                document.documentElement.setAttribute('data-theme', 'dark');
                if (btn) {
                    btn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>';
                }
            } else {
                document.documentElement.removeAttribute('data-theme');
                if (btn) {
                    btn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>';
                }
            }
        }

        function toggleDarkMode() {
            const isDark = localStorage.getItem('admin_theme') === 'dark';
            localStorage.setItem('admin_theme', isDark ? 'light' : 'dark');
            applyTheme();
        }

        document.addEventListener("DOMContentLoaded", applyTheme);
        document.addEventListener("turbo:load", applyTheme);
    </script>
</body>
</html>