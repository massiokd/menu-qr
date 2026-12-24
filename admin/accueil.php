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

$stmtResto = $pdo->prepare("SELECT * FROM restaurants WHERE id = ?");
$stmtResto->execute([$resto_id]);
$resto = $stmtResto->fetch();

if (!$resto) {
    header('Location: ../logout.php');
    exit;
}

$days_left = null;
if (($resto['plan'] ?? '') !== 'lifetime' && !empty($resto['expires_at'])) {
    $days_left = (int)ceil((strtotime($resto['expires_at']) - time()) / 86400);
}

$stmtScans = $pdo->prepare("SELECT COUNT(*) FROM menu_scans WHERE restaurant_id = ? AND scanned_at >= (((NOW() AT TIME ZONE 'Africa/Algiers')::date - 3)::timestamp AT TIME ZONE 'Africa/Algiers' AT TIME ZONE 'UTC')");
$stmtScans->execute([$resto_id]);
$recent_scans = (int)$stmtScans->fetchColumn();

$stmtCountItems = $pdo->prepare("SELECT COUNT(*) FROM items i JOIN categories c ON i.category_id = c.id WHERE c.restaurant_id = ?");
$stmtCountItems->execute([$resto_id]);
$total_menu_items = $stmtCountItems->fetchColumn();

$stmtCountPhotos = $pdo->prepare("SELECT COUNT(*) FROM items i JOIN categories c ON i.category_id = c.id WHERE c.restaurant_id = ? AND i.image_url IS NOT NULL AND i.image_url <> ''");
$stmtCountPhotos->execute([$resto_id]);
$total_menu_photos = (int)$stmtCountPhotos->fetchColumn();

$hoursData = json_decode($resto['opening_hours'] ?? '{}', true) ?: [];
$hasHours = false;
foreach ($hoursData as $dh) { if (!empty($dh['open']) && !empty($dh['close'])) { $hasHours = true; break; } }

$stmtQr = $pdo->prepare("SELECT value FROM app_settings WHERE key = ?");
$stmtQr->execute(['qr_downloaded_' . $resto_id]);
$qrDownloaded = (bool)$stmtQr->fetchColumn();

$setupSteps = [
    ['label' => 'Ajouter votre logo', 'href' => 'settings.php?tab=branding', 'done' => !empty($resto['logo_url'])],
    ['label' => 'Définir vos horaires d\'ouverture', 'href' => 'settings.php?tab=profil', 'done' => $hasHours],
    ['label' => 'Ajouter au moins 5 plats', 'href' => 'admin.php', 'done' => $total_menu_items >= 5],
    ['label' => 'Ajouter des photos de plats', 'href' => 'admin.php', 'done' => $total_menu_photos > 0],
    ['label' => 'Télécharger ou imprimer le QR Code', 'href' => 'settings.php?tab=qrcode', 'done' => $qrDownloaded],
];
$setupDoneCount = count(array_filter($setupSteps, fn($s) => $s['done']));

$plans_fr = [
    'trial' => 'Essai',
    'monthly' => 'Mensuel',
    '3_months' => '3 Mois',
    'yearly' => 'Annuel',
    'lifetime' => 'À vie'
];

$base_url = "https://menu.fennetech.com";
$menu_url = $base_url . "/menu.php?slug=" . urlencode($resto['slug'] ?? '') . "&preview=1";
$wa_menu_creation_url = fennec_whatsapp_url("Bonjour FenneTech, je suis " . ($resto['nom'] ?? '') . ". Je souhaite que vous saisissiez mon menu à ma place. Je vous envoie les photos / le texte de mon menu ci-dessous. Mon menu : " . $base_url . "/menu.php?slug=" . ($resto['slug'] ?? ''));
$wa_help_url = fennec_whatsapp_url("Bonjour FenneTech, je suis " . ($resto['nom'] ?? '') . ". J'ai besoin d'aide concernant mon menu FenneTech (mon lien : " . $base_url . "/menu.php?slug=" . ($resto['slug'] ?? '') . ") : ");
$insta_dm_url = fennec_instagram_url();
$resto_initials = mb_strtoupper(mb_substr(trim((string)($resto['nom'] ?? '')), 0, 2, 'UTF-8'), 'UTF-8') ?: 'F';
$abo_expired = ($days_left !== null && $days_left <= 0);
$abo_urgent = ($days_left !== null && !$abo_expired && $days_left <= 7);
$abo_progress = $days_left !== null ? max(0, min(100, (int)round(($days_left / 30) * 100))) : 0;
$setup_progress = count($setupSteps) > 0 ? (int)round(($setupDoneCount / count($setupSteps)) * 100) : 0;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Accueil — <?= htmlspecialchars($resto['nom'] ?? '') ?></title>

    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">

    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/@hotwired/turbo@7.3.0/dist/turbo.es2017-umd.js" data-turbo-track="reload"></script>

    <style>
        .home-hero {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
        }
        .home-hero-title {
            font-family: 'Playfair Display', serif;
            font-size: clamp(1.2rem, 5.2vw, 1.6rem);
            font-weight: 700;
            line-height: 1.2;
            margin: 0.15rem 0 0;
        }
        @media (max-width: 420px) {
            .home-hero { gap: 0.7rem !important; margin-bottom: 0.85rem !important; }
            .home-avatar { width: 46px; height: 46px; border-radius: 14px; font-size: 0.95rem; }
        }

        .info-bubble-trigger {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            background: var(--surface-muted);
            border: 1px solid var(--border-light);
            border-radius: 999px;
            padding: 0.35rem 0.7rem;
            font-family: inherit;
            font-size: 0.75rem;
            font-weight: 700;
            color: var(--text-dark);
            cursor: pointer;
            transition: background 0.2s, border-color 0.2s;
        }
        .info-bubble-trigger:hover {
            background: var(--brand-light);
            border-color: rgba(194, 65, 12, 0.25);
            color: var(--brand-color);
        }
        .info-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: var(--brand-color);
            flex-shrink: 0;
        }
        .info-popover {
            display: none;
            margin-top: 0.75rem;
            padding: 0.9rem 1rem;
            border-radius: 1rem;
            background: var(--bg-color);
            border: 1px solid var(--border-light);
            font-size: 0.86rem;
            line-height: 1.5;
            color: var(--text-dark);
        }
        .info-popover.open {
            display: block;
            animation: fadeUp 0.2s ease;
        }
        .info-popover p {
            color: var(--text-gray);
            margin-bottom: 0.65rem;
        }
        .info-popover-actions {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.5rem;
        }
        .info-close-btn {
            background: transparent;
            border: none;
            font-family: inherit;
            font-size: 0.8rem;
            font-weight: 700;
            color: var(--text-gray);
            cursor: pointer;
            padding: 0.25rem 0.4rem;
        }

        .subscription-bar-card {
            display: flex;
            align-items: center;
            gap: 1rem;
            background: var(--surface);
            padding: 0.85rem 1rem;
            border-radius: 1rem;
            border: 1px solid var(--border-light);
            margin-top: 1rem;
            box-shadow: var(--shadow-sm);
        }
        .sub-info {
            display: flex;
            flex-direction: column;
            min-width: 85px;
        }
        .sub-label {
            font-size: 0.65rem;
            text-transform: uppercase;
            font-weight: 800;
            color: var(--text-gray);
            letter-spacing: 0.5px;
        }
        .sub-value {
            font-size: 0.95rem;
            font-weight: 800;
            color: var(--text-dark);
        }
        .sub-progress-wrap {
            flex: 1;
            height: 8px;
            background: var(--surface-muted);
            border-radius: 999px;
            overflow: hidden;
        }
        .sub-progress-fill {
            height: 100%;
            border-radius: 999px;
            transition: width 0.5s ease, background 0.3s ease;
        }
        .home-avatar {
            width: 52px; height: 52px; border-radius: 16px; flex-shrink: 0;
            display: flex; align-items: center; justify-content: center;
            background: var(--brand-light); color: var(--brand-color);
            font-weight: 800; font-size: 1.05rem;
            border: 1px solid var(--border-light); overflow: hidden;
        }
        .home-avatar img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .home-soon-trigger {
            display: inline-flex; align-items: center; gap: 0.4rem;
            margin-top: 0.65rem; padding: 0.2rem 0;
            background: none; border: none; cursor: pointer;
            font-size: 0.8rem; font-weight: 700; color: var(--brand-color);
            font-family: inherit; line-height: 1.3;
        }
        .home-kpi-card {
            display: grid; grid-template-columns: repeat(3, 1fr);
            background: var(--surface); border: 1px solid var(--border-light);
            border-radius: 1.1rem; box-shadow: var(--shadow-sm);
            margin-bottom: 1rem; overflow: hidden;
        }
        .home-kpi-seg { padding: 0.9rem 0.4rem; text-align: center; min-width: 0; }
        .home-kpi-seg + .home-kpi-seg { border-left: 1px solid var(--border-light); }
        .home-kpi-seg i { color: var(--brand-color); font-size: 0.95rem; }
        .home-kpi-label {
            font-size: 0.65rem; text-transform: uppercase; font-weight: 700;
            letter-spacing: 0.5px; color: var(--text-gray); margin-top: 0.35rem;
        }
        .home-kpi-value { font-size: 1.25rem; font-weight: 800; color: var(--text-dark); margin-top: 0.15rem; }
        .home-kpi-value.is-brand { color: var(--brand-color); }
        @media (max-width: 420px) {
            .home-kpi-seg { padding: 0.75rem 0.2rem; }
            .home-kpi-label { font-size: 0.6rem; letter-spacing: 0.2px; }
            .home-kpi-value { font-size: 1.1rem; }
        }
        .home-progress {
            height: 8px; background: var(--surface-muted);
            border-radius: 999px; overflow: hidden; margin: 0.35rem 0 1rem;
        }
        .home-progress-fill {
            height: 100%; background: var(--brand-color);
            border-radius: 999px; transition: width 0.5s ease;
        }
        .home-cta-box {
            margin-top: 1rem; padding: 1rem; border-radius: 1rem;
            border: 1px solid var(--border-light);
            background: linear-gradient(135deg, rgba(37,211,102,0.10), rgba(220,39,98,0.07));
        }
        .home-step-chevron { margin-left: auto; font-size: 0.65rem; color: var(--text-gray); flex-shrink: 0; }
        .home-abo-icon {
            width: 44px; height: 44px; border-radius: 50%; flex-shrink: 0;
            display: flex; align-items: center; justify-content: center; font-size: 1.05rem;
        }
        @media (max-width: 520px) {
            .home-renew-btn { width: 100%; }
            .app-card { padding: 1rem; }
            .container { padding-left: 0.85rem; padding-right: 0.85rem; }
        }
    </style>
    <script>
        if (localStorage.getItem('admin_theme') === 'dark') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    </script>
        <script>
        // Capture de l'événement PWA le plus tôt possible
        window.deferredPrompt = null;
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            window.deferredPrompt = e;
        });
    </script>
</head>
<body data-turbo="true">

    <header class="admin-header">
        <div class="header-brand">
            <span class="header-eyebrow">Espace Gérant</span>
            <h1><?= htmlspecialchars($resto['nom'] ?? '') ?></h1>
        </div>
        <div class="header-actions">
            <a class="contact-icon-btn contact-icon-btn--wa" href="<?= htmlspecialchars($wa_help_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Nous écrire sur WhatsApp" aria-label="Nous écrire sur WhatsApp"><i class="fa-brands fa-whatsapp"></i></a>
            <a class="contact-icon-btn contact-icon-btn--insta" href="<?= htmlspecialchars($insta_dm_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Nous écrire sur Instagram" aria-label="Nous écrire sur Instagram"><i class="fa-brands fa-instagram"></i></a>
            <button type="button" class="theme-toggle-btn" onclick="toggleDarkMode()" title="Activer/Désactiver le mode sombre" id="theme-toggle-btn"></button>
        </div>
    </header>

    <nav class="admin-tabs" aria-label="Navigation principale">
        <a href="accueil.php" class="active">Accueil</a>
        <a href="admin.php">Gérer le Menu</a>
        <a href="stats.php">Statistiques</a>
        <a href="settings.php">Paramètres</a>
        <a href="subscription.php">Abonnement</a>
    </nav>

    <main class="container">
        <section class="app-card">
            <div class="home-hero" style="margin-bottom: 1.1rem; justify-content:flex-start; gap:0.9rem;">
                <div class="home-avatar">
                    <?php if (!empty($resto['logo_url'])): ?>
                        <img src="<?= htmlspecialchars($resto['logo_url'], ENT_QUOTES, 'UTF-8') ?>" alt="">
                    <?php else: ?>
                        <?= htmlspecialchars($resto_initials, ENT_QUOTES, 'UTF-8') ?>
                    <?php endif; ?>
                </div>
                <div style="min-width:0;">
                    <span class="header-eyebrow">Bonjour</span>
                    <h2 class="home-hero-title">Tableau de bord</h2>
                </div>
            </div>

            <div class="qr-actions-row">
                <a href="admin.php" class="btn-primary" style="display:flex; align-items:center; justify-content:center; text-decoration:none; gap:0.5rem;">
                    <i class="fa-solid fa-utensils"></i> Gérer le menu
                </a>
                <a href="<?= htmlspecialchars($menu_url) ?>" target="_blank" rel="noopener noreferrer" class="btn-outline-card" style="display:flex; align-items:center; justify-content:center; gap:0.5rem; background:var(--surface); border:1px solid var(--border-light);">
                    <i class="fa-solid fa-eye"></i> Voir le menu
                </a>
            </div>

            <button type="button" class="home-soon-trigger" id="tableOrderBubbleBtn" aria-expanded="false" aria-controls="tableOrderPopover">
                <span class="info-dot"></span>
                <span>Commande à table : bientôt disponible</span>
                <i class="fa-solid fa-chevron-right" style="font-size:0.65rem;"></i>
            </button>

            <div class="info-popover" id="tableOrderPopover" role="region" aria-label="Détails commande à table">
                <strong style="display:block; margin-bottom:0.25rem;">Commande directe à table</strong>
                <p>Vos clients pourront bientôt commander directement depuis leur table en scannant le QR code, avec réception instantanée côté service.</p>
                <div class="info-popover-actions">
                    <a href="settings.php?tab=suggestions" style="font-size:0.82rem; font-weight:700; color:var(--brand-color); text-decoration:underline;">Suggérer une option</a>
                    <button type="button" class="info-close-btn" id="closeTableOrderPopover">Fermer</button>
                </div>
            </div>
        </section>

        <?php if (($resto['plan'] ?? '') !== 'lifetime' && $days_left !== null): ?>
        <section class="app-card">
            <?php if (($resto['subscription_status'] ?? '') === 'pending_verification'): ?>
                <div class="alert-banner alert-info" style="margin-bottom:0.9rem;">
                    <span>⏳ Paiement en vérification — votre menu est actif.</span>
                </div>
            <?php endif; ?>
            <div style="display:flex; align-items:center; gap:0.9rem; flex-wrap:wrap;">
                <span class="home-abo-icon" style="background: <?= $abo_expired ? 'var(--danger-bg)' : ($abo_urgent ? 'var(--warning-bg)' : 'var(--brand-light)') ?>; color: <?= $abo_expired ? '#b91c1c' : ($abo_urgent ? 'var(--warning-text)' : 'var(--brand-color)') ?>;">
                    <i class="fa-solid <?= $abo_expired ? 'fa-triangle-exclamation' : 'fa-calendar-check' ?>"></i>
                </span>
                <div style="flex:1; min-width:170px;">
                    <span class="sub-label">Abonnement</span>
                    <div class="sub-value">
                        <?php if ($abo_expired): ?>
                            Expiré<?= !empty($resto['expires_at']) ? ' le ' . date('d/m/Y', strtotime($resto['expires_at'])) : '' ?> — votre menu n'est plus accessible
                        <?php else: ?>
                            <?= (int)$days_left ?> jour<?= (int)$days_left > 1 ? 's' : '' ?> restant<?= (int)$days_left > 1 ? 's' : '' ?>
                        <?php endif; ?>
                    </div>
                </div>
                <a href="subscription.php" class="home-renew-btn <?= ($abo_expired || $abo_urgent) ? 'btn-primary' : 'btn-secondary-sm' ?>" style="margin:0; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; min-height:44px; padding:0.55rem 1.1rem; border-radius:0.6rem; font-size:0.88rem; white-space:nowrap;">
                    <i class="fa-solid fa-rotate-right" style="margin-right:0.4rem;"></i>Renouveler
                </a>
            </div>
            <?php if (!$abo_expired): ?>
                <div class="sub-progress-wrap" style="margin-top:0.85rem;">
                    <div class="sub-progress-fill" style="width: <?= $abo_progress ?>%; background: <?= $abo_urgent ? 'var(--brand-color)' : 'var(--success)' ?>;"></div>
                </div>
            <?php endif; ?>
        </section>
        <?php elseif (($resto['subscription_status'] ?? '') === 'pending_verification'): ?>
            <div class="alert-banner alert-info" style="margin-bottom: 1rem;">
                <span>⏳ Paiement en vérification — votre menu est actif.</span>
            </div>
        <?php endif; ?>

        <?php if ($setupDoneCount < count($setupSteps)): ?>
        <section class="app-card" style="margin-top: 1rem;">
            <div class="onboarding-card" style="border:none;box-shadow:none;padding:0;margin:0;background:transparent;">
                <h3><i class="fa-solid fa-rocket" style="color:var(--brand-color);"></i> Bien démarrer <span style="font-size:0.8rem;color:var(--text-gray);font-weight:600;">(<?= $setupDoneCount ?>/<?= count($setupSteps) ?>)</span></h3>
                <div class="home-progress" aria-hidden="true"><div class="home-progress-fill" style="width: <?= $setup_progress ?>%;"></div></div>
                <ul class="onboarding-list">
                    <?php foreach ($setupSteps as $step): ?>
                    <?php if ($step['done']) continue; ?>
                    <li>
                        <i class="fa-solid <?= $step['done'] ? 'fa-circle-check' : 'fa-circle' ?>"></i>
                        <?php if ($step['done']): ?><?= htmlspecialchars($step['label']) ?><?php else: ?><a href="<?= htmlspecialchars($step['href']) ?>"><?= htmlspecialchars($step['label']) ?></a><i class="fa-solid fa-chevron-right home-step-chevron"></i><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($total_menu_items < 5): ?>
                <div class="home-cta-box">
                    <p style="font-size:0.9rem; line-height:1.5; margin:0;">
                        <strong>Pas le temps de saisir votre menu ?</strong><br>
                        Envoyez-le-nous sur WhatsApp ou Instagram (photos ou texte), on l'insère pour vous.
                    </p>
                    <div style="display:flex; flex-wrap:wrap; gap:0.5rem; margin-top:0.75rem;">
                        <a href="<?= htmlspecialchars($wa_menu_creation_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="flex:1 1 160px; display:inline-flex; align-items:center; justify-content:center; gap:0.5rem; background:#25D366; color:#fff; font-weight:700; font-size:0.85rem; padding:0.65rem 1rem; border-radius:0.7rem; text-decoration:none;">
                            <i class="fa-brands fa-whatsapp" style="font-size:1.05rem;"></i> WhatsApp
                        </a>
                        <a href="<?= htmlspecialchars($insta_dm_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="flex:1 1 160px; display:inline-flex; align-items:center; justify-content:center; gap:0.5rem; background:linear-gradient(45deg,#f5a623,#e6683c,#dc2743,#cc2366,#bc1888); color:#fff; font-weight:700; font-size:0.85rem; padding:0.65rem 1rem; border-radius:0.7rem; text-decoration:none;">
                            <i class="fa-brands fa-instagram" style="font-size:1.05rem;"></i> Instagram @fennetech_
                        </a>
                    </div>
                    <p style="font-size:0.78rem; color:var(--text-gray); line-height:1.45; margin:0.6rem 0 0;">
                        Sur Instagram, écrivez en DM le nom de votre établissement et joignez les photos de votre menu.
                    </p>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <section class="home-kpi-card" aria-label="Résumé rapide">
            <div class="home-kpi-seg">
                <i class="fa-solid fa-layer-group"></i>
                <p class="home-kpi-label">Formule</p>
                <p class="home-kpi-value is-brand"><?= htmlspecialchars($plans_fr[$resto['plan'] ?? ''] ?? ($resto['plan'] ?? '')) ?></p>
            </div>
            <div class="home-kpi-seg">
                <i class="fa-solid fa-eye"></i>
                <p class="home-kpi-label">Scans (3j)</p>
                <p class="home-kpi-value"><?= number_format($recent_scans, 0, ',', ' ') ?></p>
            </div>
            <div class="home-kpi-seg">
                <i class="fa-solid fa-utensils"></i>
                <p class="home-kpi-label">Plats</p>
                <p class="home-kpi-value"><?= $total_menu_items ?></p>
            </div>
        </section>

    </main>

    <!-- BANNIÈRE PWA -->
    <div id="pwa-install-banner" class="pwa-banner">
        <div class="pwa-content">
            <img src="icons/android-chrome-192x192.png" alt="FenneTech" class="pwa-icon">
            <div>
                <p class="pwa-title">Installer FenneTech</p>
                <p class="pwa-text" id="pwa-install-text">Accès rapide depuis l'écran d'accueil.</p>
            </div>
        </div>
        <div class="pwa-actions">
            <button type="button" onclick="dismissPwa()" class="pwa-btn-later">Plus tard</button>
            <button type="button" id="pwa-install-btn" onclick="installPwa()" class="pwa-btn-install">Installer</button>
        </div>
    </div>

    <script>
        let swRegistered = false;

        window.installPwa = function () {
            if (window.deferredPrompt) {
                window.deferredPrompt.prompt();
                window.deferredPrompt.userChoice.then(() => {
                    window.deferredPrompt = null;
                    const pwaBanner = document.getElementById('pwa-install-banner');
                    if (pwaBanner) pwaBanner.classList.remove('show');
                });
            } else {
                alert("Ouvrez le menu du navigateur (⋮) puis « Installer l'application ».");
            }
        };

        window.dismissPwa = function () {
            const pwaBanner = document.getElementById('pwa-install-banner');
            if (pwaBanner) pwaBanner.classList.remove('show');
            localStorage.setItem('pwa_dismissed', String(Date.now()));
        };

        function initAccueilPage() {
            if ('serviceWorker' in navigator && !swRegistered) {
                swRegistered = true;
                navigator.serviceWorker.register('service-worker.js')
                    .then(registration => {
                        console.log('ServiceWorker enregistré:', registration.scope);
                    })
                    .catch(error => {
                        console.log('Échec PWA:', error);
                    });
            }

            const pwaBanner = document.getElementById('pwa-install-banner');
            if (pwaBanner) {
                const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
                // On vérifie si l'événement a déjà été capturé
                if (!isStandalone && !localStorage.getItem('pwa_dismissed') && window.deferredPrompt) {
                    setTimeout(() => pwaBanner.classList.add('show'), 1000);
                }
            }

            const btn = document.getElementById('tableOrderBubbleBtn');
            const popover = document.getElementById('tableOrderPopover');
            const closeBtn = document.getElementById('closeTableOrderPopover');

            if (btn && popover && !btn.dataset.bound) {
                btn.dataset.bound = '1';
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    const isOpen = popover.classList.toggle('open');
                    btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                });
            }

            if (closeBtn && popover && btn && !closeBtn.dataset.bound) {
                closeBtn.dataset.bound = '1';
                closeBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    popover.classList.remove('open');
                    btn.setAttribute('aria-expanded', 'false');
                });
            }

            applyTheme();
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

        document.addEventListener("DOMContentLoaded", initAccueilPage);
        document.addEventListener("turbo:load", initAccueilPage);
    </script>
</body>
</html>