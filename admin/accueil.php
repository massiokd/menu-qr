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
    ['label' => 'Ajouter votre logo', 'href' => 'settings.php?tab=profil', 'done' => !empty($resto['logo_url'])],
    ['label' => 'Ajouter un numéro de téléphone', 'href' => 'settings.php?tab=profil', 'done' => !empty(trim((string)($resto['telephone'] ?? '')))],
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
            font-size: 1.6rem;
            font-weight: 700;
            line-height: 1.2;
            margin: 0.2rem 0;
            white-space: nowrap;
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
            <div class="home-hero" style="margin-bottom: 1.25rem;">
                <div>
                    <span class="header-eyebrow">Bonjour</span>
                    <h2 class="home-hero-title">Tableau de bord</h2>
                </div>
                <button type="button" class="info-bubble-trigger" id="tableOrderBubbleBtn" aria-expanded="false" aria-controls="tableOrderPopover">
                    <span class="info-dot"></span>
                    <span>Bientôt</span>
                </button>
            </div>

            <div class="qr-actions-row">
                <a href="admin.php" class="btn-primary" style="display:flex; align-items:center; justify-content:center; text-decoration:none; gap:0.5rem;">
                    <i class="fa-solid fa-utensils"></i> Gérer le menu
                </a>
                <a href="<?= htmlspecialchars($menu_url) ?>" target="_blank" rel="noopener noreferrer" class="btn-outline-card" style="display:flex; align-items:center; justify-content:center; gap:0.5rem;">
                    <i class="fa-solid fa-eye"></i> Voir le menu
                </a>
            </div>

            <div class="info-popover" id="tableOrderPopover" role="region" aria-label="Détails commande à table">
                <strong style="display:block; margin-bottom:0.25rem;">Commande directe à table</strong>
                <p>Vos clients pourront bientôt commander directement depuis leur table en scannant le QR code, avec réception instantanée côté service.</p>
                <div class="info-popover-actions">
                    <a href="settings.php?tab=suggestions" style="font-size:0.82rem; font-weight:700; color:var(--brand-color); text-decoration:underline;">Suggérer une option</a>
                    <button type="button" class="info-close-btn" id="closeTableOrderPopover">Fermer</button>
                </div>
            </div>
        </section>

        <?php if ($setupDoneCount < count($setupSteps)): ?>
        <section class="app-card" style="margin-top: 1rem;">
            <div class="onboarding-card" style="border:none;box-shadow:none;padding:0;margin:0;background:transparent;">
                <h3><i class="fa-solid fa-rocket" style="color:var(--brand-color);"></i> Bien démarrer <span style="font-size:0.8rem;color:var(--text-gray);font-weight:600;">(<?= $setupDoneCount ?>/<?= count($setupSteps) ?>)</span></h3>
                <ul class="onboarding-list">
                    <?php foreach ($setupSteps as $step): ?>
                    <li class="<?= $step['done'] ? 'done' : '' ?>">
                        <i class="fa-solid <?= $step['done'] ? 'fa-check-circle' : 'fa-circle' ?>"></i>
                        <?php if ($step['done']): ?><?= htmlspecialchars($step['label']) ?><?php else: ?><a href="<?= htmlspecialchars($step['href']) ?>"><?= htmlspecialchars($step['label']) ?></a><?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($total_menu_items < 5): ?>
                <div style="margin-top:1rem; padding-top:1rem; border-top:1px dashed rgba(146,64,14,.35);">
                    <p style="font-size:0.9rem; line-height:1.5; margin:0;">
                        <strong>Pas le temps de saisir votre menu ?</strong><br>
                        Envoyez-le-nous sur WhatsApp ou Instagram (photos ou texte), on l'insère pour vous.
                    </p>
                    <div style="display:flex; flex-wrap:wrap; gap:0.5rem; margin-top:0.75rem;">
                        <a href="<?= htmlspecialchars($wa_menu_creation_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="display:inline-flex; align-items:center; gap:0.5rem; background:#25D366; color:#fff; font-weight:700; font-size:0.85rem; padding:0.65rem 1rem; border-radius:0.7rem; text-decoration:none;">
                            <i class="fa-brands fa-whatsapp" style="font-size:1.05rem;"></i> WhatsApp : insérer mon menu
                        </a>
                        <a href="<?= htmlspecialchars($insta_dm_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="display:inline-flex; align-items:center; gap:0.5rem; background:linear-gradient(45deg,#f5a623,#e6683c,#dc2743,#cc2366,#bc1888); color:#fff; font-weight:700; font-size:0.85rem; padding:0.65rem 1rem; border-radius:0.7rem; text-decoration:none;">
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

        <section class="kpi-grid" style="grid-template-columns: repeat(3, 1fr); gap: 0.5rem;" aria-label="Résumé rapide">
            <div class="kpi-card" style="padding: 1rem 0.5rem;">
                <p class="kpi-label">Formule</p>
                <p class="kpi-value kpi-brand" style="font-size:1.1rem; margin-top:0.25rem;"><?= htmlspecialchars($plans_fr[$resto['plan'] ?? ''] ?? ($resto['plan'] ?? '')) ?></p>
            </div>
            <div class="kpi-card" style="padding: 1rem 0.5rem;">
                <p class="kpi-label">Scans (3j)</p>
                <p class="kpi-value kpi-blue" style="font-size:1.4rem; margin-top:0.25rem;"><?= number_format($recent_scans, 0, ',', ' ') ?></p>
            </div>
            <div class="kpi-card" style="padding: 1rem 0.5rem;">
                <p class="kpi-label">Plats</p>
                <p class="kpi-value" style="font-size:1.4rem; margin-top:0.25rem; color: var(--text-dark);"><?= $total_menu_items ?></p>
            </div>
        </section>

        <?php if ($resto['subscription_status'] === 'pending_verification'): ?>
            <div class="alert-banner alert-info" style="margin-bottom: 0.75rem; border-radius: 0.75rem;">
                <span>⏳ Paiement en vérification — votre menu est actif.</span>
            </div>
        <?php elseif ($days_left !== null && $days_left > 0 && $days_left <= 7): ?>
            <div class="alert-banner alert-warning" style="margin-bottom: 0.75rem; border-radius: 0.75rem;">
                <span>⚠️ Votre abonnement expire dans <strong><?= $days_left ?> jours</strong>.</span>
            </div>
        <?php elseif ($days_left !== null && $days_left <= 0): ?>
            <div class="alert-banner alert-danger" style="margin-bottom: 0.75rem; border-radius: 0.75rem;">
                <span>🚨 Votre abonnement est expiré. Votre menu n'est plus accessible.</span>
            </div>
        <?php endif; ?>

        <?php if (($resto['plan'] ?? '') !== 'lifetime' && $days_left !== null): ?>
            <?php
            $max_days = 30;
            $progress = ($days_left / $max_days) * 100;
            if ($progress > 100) $progress = 100;
            if ($progress < 0) $progress = 0;
            $is_urgent = ($days_left <= 7);
            $btn_class = $is_urgent ? 'btn-primary' : 'btn-secondary-sm';
            $bar_color = $is_urgent ? 'var(--brand-color)' : 'var(--success)';
            ?>
            <div class="subscription-bar-card">
                <div class="sub-info">
                    <span class="sub-label">Abonnement</span>
                    <span class="sub-value"><?= $days_left > 0 ? "$days_left jours" : "Expiré" ?></span>
                </div>
                <div class="sub-progress-wrap">
                    <div class="sub-progress-fill" style="width: <?= $progress ?>%; background: <?= $bar_color ?>;"></div>
                </div>
                <a href="subscription.php" class="<?= $btn_class ?>" style="margin:0; min-height:36px; padding:0.5rem 1rem; border-radius:0.5rem; text-decoration:none; font-size:0.8rem; display:inline-flex; align-items:center; white-space:nowrap;">
                    Renouveler
                </a>
            </div>
        <?php endif; ?>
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