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

$pending_payment = ($last_payment && $last_payment['statut'] === 'en_attente') ? $last_payment : null;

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

$finalPrices = [];
foreach ($prices as $key => $baseVal) {
    if ($hasEarlyDiscount && isset($discounts[$key])) {
        $finalPrices[$key] = (int)round($baseVal * (1 - $discounts[$key]));
    } else {
        $finalPrices[$key] = (int)round($baseVal);
    }
}

$plans_fr = [
    'trial'    => 'Essai gratuit',
    'monthly'  => 'Mensuel',
    '3_months' => '3 Mois',
    'yearly'   => 'Annuel',
    'lifetime' => 'À vie'
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Abonnement — <?= htmlspecialchars($resto['nom']) ?></title>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="apple-touch-icon" href="icons/1apple-touch-icon.png">
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23c2410c' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><rect x='3' y='3' width='18' height='18' rx='2' ry='2'></rect><path d='M8 8h.01M16 8h.01M8 16h.01M16 16h.01M12 12h.01'></path></svg>">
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

    <main class="container">

        <div class="plan-hero-card">
            <p class="plan-hero-eyebrow">Formule actuelle</p>
            <p class="plan-hero-title"><?= htmlspecialchars($plans_fr[$resto['plan']] ?? $resto['plan']) ?></p>
            <?php if ($resto['plan'] !== 'lifetime'): ?>
                <p class="plan-hero-meta">Expire le <strong><?= !empty($resto['expires_at']) ? date('d/m/Y', strtotime($resto['expires_at'])) : 'Non définie'?></strong></p>
            <?php else: ?>
                <p class="plan-hero-meta" style="color:#34d399; font-weight:700;">Accès illimité actif</p>
            <?php endif; ?>
        </div>

        <?php if ($hasEarlyDiscount): ?>
            <div class="feedback-banner feedback-success">
                Vous bénéficiez de réductions (-25 % sur l'abonnement du mois, -20 % sur l'abonnement de 3 mois et -16 % sur l'abonnement de l'année) car vous faites partie des 10 premiers clients.
            </div>
        <?php endif; ?>

        <?php if ($resto['plan'] === 'lifetime'): ?>
            <div class="app-card" style="text-align:center;">
                <div class="app-card-header" style="margin-bottom:0;">
                    <h2>Compte à vie actif</h2>
                    <p>Vous disposez de toutes les fonctionnalités FenneTech sans renouvellement requis.</p>
                </div>
            </div>
        <?php else: ?>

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
                ];
                $err_msg = $error_messages[$_GET['error']] ?? 'Une erreur est survenue lors de l\'envoi.';
            ?>
                <div class="feedback-banner feedback-danger">
                    <?= htmlspecialchars($err_msg) ?>
                </div>
            <?php endif; ?>

            <div class="app-card">
                <div class="app-card-header">
                    <h2>Renouveler mon abonnement</h2>
                    <p>Sélectionnez une durée, effectuez le virement puis envoyez votre justificatif.</p>
                </div>

                <?php if ($pending_payment): ?>
                    <div class="feedback-banner feedback-warning" style="margin-bottom:0;">
                        Vérification en cours pour la formule <strong><?= htmlspecialchars($plans_fr[$pending_payment['plan']] ?? $pending_payment['plan']) ?></strong>. Votre menu reste actif.
                    </div>
                <?php else: ?>
                    <form action="../actions/request_payment.php" method="POST" enctype="multipart/form-data" class="stack-form">
                        <div class="field-group">
                            <label class="field-label">1. Durée de renouvellement</label>
                            <select name="plan" class="form-control" required>
                                <option value="monthly">Mensuel — <?= number_format($finalPrices['monthly'], 0, ',', ' ') ?> DZD<?= $hasEarlyDiscount ? ' (-25 %)' : '' ?></option>
                                <option value="3_months">3 Mois — <?= number_format($finalPrices['3_months'], 0, ',', ' ') ?> DZD<?= $hasEarlyDiscount ? ' (-20 %)' : '' ?></option>
                                <option value="yearly">Annuel — <?= number_format($finalPrices['yearly'], 0, ',', ' ') ?> DZD<?= $hasEarlyDiscount ? ' (-16 %)' : '' ?></option>
                            </select>
                        </div>

                        <div class="payment-box">
                            <p class="field-label">2. Coordonnées de virement (Ouaked Massinissa)</p>

                            <div class="payment-account-card">
                                <span class="payment-account-label">Compte CCP (Algérie Poste)</span>
                                <span class="payment-account-value">00413557550 — Clé 62</span>
                                <button type="button" class="btn-copy-full" onclick="copyText('00413557550 Clé 62', this)">Copier le CCP</button>
                            </div>

                            <div class="payment-account-card">
                                <span class="payment-account-label">Baridimob (RIP)</span>
                                <span class="payment-account-value">00799999004135755062</span>
                                <button type="button" class="btn-copy-full" onclick="copyText('00799999004135755062', this)">Copier le RIP</button>
                            </div>

                            <a href="intent://#Intent;package=ru.bpc.mobilebank.bpc;S.browser_fallback_url=https%3A%2F%2Fplay.google.com%2Fstore%2Fapps%2Fdetails%3Fid%3Dru.bpc.mobilebank.bpc;end" class="btn-baridimob">
                                Ouvrir Baridimob
                            </a>
                        </div>

                        <div class="field-group">
                            <label class="field-label">3. Preuve de paiement</label>
                            <div class="feedback-banner feedback-info" style="margin-bottom:0.4rem; font-weight:500;">
                                <strong>Baridimob :</strong> capture de l'email de confirmation.<br>
                                <strong>Guichet CCP :</strong> photo du reçu cacheté.
                            </div>
                            <div class="upload-dropzone" onclick="document.getElementById('receipt-upload').click()">
                                <p style="font-weight:700; margin-bottom:0.2rem;" id="file-name-display">Ajouter une capture ou photo</p>
                                <p style="font-size:0.78rem; color:var(--text-gray);">Appuyez ici pour sélectionner l'image</p>
                                <input type="file" id="receipt-upload" name="receipt" accept="image/*" required style="display:none;" onchange="if(this.files[0]) document.getElementById('file-name-display').innerText = this.files[0].name;">
                            </div>
                        </div>

                        <div class="field-group">
                            <label class="field-label">4. Référence (optionnel)</label>
                            <input type="text" name="reference" class="form-control" placeholder="Numéro de transaction ou versement">
                        </div>

                        <button type="submit" class="btn-primary">Envoyer pour validation</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </main>

    <script>
        function copyText(textToCopy, btnElement) {
            navigator.clipboard.writeText(textToCopy).then(() => {
                const originalText = btnElement.innerText;
                btnElement.innerText = "Copié";
                btnElement.style.background = "#10b981";
                setTimeout(() => {
                    btnElement.innerText = originalText;
                    btnElement.style.background = "var(--brand-color)";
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
```[cite: 13]

#### 2. `actions/request_payment.php`

```php
<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require 'upload_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'gerant') {
    die("Non autorisé");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo = getDB();
    $resto_id = (int)($_SESSION['restaurant_id'] ?? 0);

    if ($resto_id <= 0) {
        header('Location: ../admin/subscription.php?error=invalid_session');
        exit;
    }

    $stmtCheck = $pdo->prepare("SELECT id FROM payments WHERE restaurant_id = ? AND statut = 'en_attente'");
    $stmtCheck->execute([$resto_id]);
    if ($stmtCheck->fetch()) {
        header('Location: ../admin/subscription.php?error=already_pending');
        exit;
    }

    $stmtResto = $pdo->prepare("SELECT is_early_adopter FROM restaurants WHERE id = ? LIMIT 1");
    $stmtResto->execute([$resto_id]);
    $hasEarlyDiscount = (bool)$stmtResto->fetchColumn();

    $plan = $_POST['plan'] ?? '';
    $reference = trim($_POST['reference'] ?? '');

    $stmtSettings = $pdo->query("SELECT key, value FROM app_settings");
    $settings = [];
    while ($row = $stmtSettings->fetch()) {
        $settings[$row['key']] = (float)$row['value'];
    }

    $prix = [
        'monthly'  => $settings['price_monthly'] ?? 900,
        '3_months' => $settings['price_3_months'] ?? 2400,
        'yearly'   => $settings['price_yearly'] ?? 8400,
    ];

    if (!array_key_exists($plan, $prix)) {
        header('Location: ../admin/subscription.php?error=invalid_plan');
        exit;
    }

    $discounts = [
        'monthly'  => 0.25,
        '3_months' => 0.20,
        'yearly'   => 0.16,
    ];

    $montant = (int)round($prix[$plan]);
    if ($hasEarlyDiscount && isset($discounts[$plan])) {
        $montant = (int)round($prix[$plan] * (1 - $discounts[$plan]));
    }

    $receipt_url = '';
    if (isset($_FILES['receipt']) && $_FILES['receipt']['size'] > 0) {
        $new_url = uploadToSupabase($_FILES['receipt'], 'recu');
        if ($new_url) {
            $receipt_url = $new_url;
        } else {
            header('Location: ../admin/subscription.php?error=upload_failed');
            exit;
        }
    } else {
        header('Location: ../admin/subscription.php?error=no_receipt');
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO payments (restaurant_id, plan, montant, reference, receipt_url, statut) VALUES (?, ?, ?, ?, ?, 'en_attente')");
    $stmt->execute([$resto_id, $plan, $montant, $reference, $receipt_url]);

    $stmtUpdate = $pdo->prepare("UPDATE restaurants SET subscription_status = 'pending_verification', is_active = true WHERE id = ?");
    $stmtUpdate->execute([$resto_id]);

    header('Location: ../admin/subscription.php?success=1');
    exit;
}

header('Location: ../admin/subscription.php');
exit;
```[cite: 12]

#### 3. `actions/validate_payment.php`

```php
<?php
session_name('FENNEC_ADMIN');
session_start();
require '../config/db.php';
require 'email_helper.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'super_admin') {
    die("Non autorisé");
}

$payment_id = (int)($_GET['id'] ?? 0);
$pdo = getDB();

$stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND statut = 'en_attente'");
$stmt->execute([$payment_id]);
$payment = $stmt->fetch();

if ($payment) {
    $resto_id = (int)$payment['restaurant_id'];

    $stmtRestoFlags = $pdo->prepare("SELECT expires_at, is_early_adopter FROM restaurants WHERE id = ?");
    $stmtRestoFlags->execute([$resto_id]);
    $restoRow = $stmtRestoFlags->fetch();
    $current_expiry = $restoRow['expires_at'] ?? null;
    $hasEarlyDiscount = !empty($restoRow['is_early_adopter']);

    $stmtSettings = $pdo->query("SELECT key, value FROM app_settings");
    $settings = [];
    while ($row = $stmtSettings->fetch()) {
        $settings[$row['key']] = (float)$row['value'];
    }

    $prix = [
        'monthly'  => $settings['price_monthly'] ?? 900,
        '3_months' => $settings['price_3_months'] ?? 2400,
        'yearly'   => $settings['price_yearly'] ?? 8400,
        'lifetime' => $settings['price_lifetime'] ?? 14900,
    ];

    $discounts = [
        'monthly'  => 0.25,
        '3_months' => 0.20,
        'yearly'   => 0.16,
    ];

    $plan = $payment['plan'];
    if (!isset($prix[$plan])) {
        die("Erreur critique : Plan invalide.");
    }

    $expectedAmount = (float)round($prix[$plan]);
    if ($hasEarlyDiscount && isset($discounts[$plan])) {
        $expectedAmount = (float)round($prix[$plan] * (1 - $discounts[$plan]));
    }

    if ((float)$payment['montant'] != $expectedAmount) {
        die("Erreur critique : Le montant du paiement ne correspond pas au plan sélectionné. Paiement bloqué.");
    }

    $requestDate = !empty($payment['created_at']) ? new DateTime($payment['created_at']) : new DateTime();
    $baseDate = clone $requestDate;

    if (!empty($current_expiry) && strtotime($current_expiry) > $baseDate->getTimestamp()) {
        $baseDate = new DateTime($current_expiry);
    }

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

    $stmtUpdate = $pdo->prepare("UPDATE restaurants SET plan = ?, expires_at = ?, is_active = true, subscription_status = 'active' WHERE id = ?");
    $stmtUpdate->execute([$plan, $expires_at, $resto_id]);

    $note_admin = "Votre paiement a été vérifié et validé avec succès. Merci !";
    $stmtPay = $pdo->prepare("UPDATE payments SET statut = 'valide', admin_note = ? WHERE id = ?");
    $stmtPay->execute([$note_admin, $payment_id]);

    $stmtInfo = $pdo->prepare("SELECT u.email, r.nom as resto_nom, r.expires_at, r.plan FROM users u JOIN restaurants r ON u.restaurant_id = r.id WHERE u.restaurant_id = ? AND u.role = 'gerant'");
    $stmtInfo->execute([$resto_id]);
    $info = $stmtInfo->fetch();

    if ($info) {
        $expiry_date_fr = ($info['plan'] === 'lifetime' || empty($info['expires_at'])) ? 'À vie' : date('d/m/Y', strtotime($info['expires_at']));
        $plan_noms = ['trial' => 'Essai gratuit', 'monthly' => 'Mensuel', '3_months' => '3 Mois', 'yearly' => 'Annuel', 'lifetime' => 'À vie'];
        $plan_affichage = $plan_noms[$info['plan']] ?? $info['plan'];

        sendPaymentConfirmedEmail($info['email'], $info['resto_nom'], $plan_affichage, $expiry_date_fr);
    }
}

header('Location: ../super_admin.php');
exit;
```[cite: 11]