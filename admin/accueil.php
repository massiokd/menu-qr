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

$stmtNotifs = $pdo->prepare("
    SELECT n.id, n.title, n.message, n.notif_type, n.created_at
    FROM admin_notifications n
    WHERE (n.target_restaurant_id IS NULL OR n.target_restaurant_id = :resto_id)
      AND NOT EXISTS (
          SELECT 1
          FROM admin_notification_reads r
          WHERE r.notification_id = n.id
            AND r.restaurant_id = :resto_id
      )
    ORDER BY n.created_at DESC
");
$stmtNotifs->execute([':resto_id' => (int)$resto_id]);
$unread_notifications = $stmtNotifs->fetchAll();

$days_left = null;
if (($resto['plan'] ?? '') !== 'lifetime' && !empty($resto['expires_at'])) {
    $days_left = (int)ceil((strtotime($resto['expires_at']) - time()) / 86400);
}

$stmtScans = $pdo->prepare("SELECT COUNT(*) FROM menu_scans WHERE restaurant_id = ? AND scanned_at >= CURRENT_DATE - INTERVAL '3 days'");
$stmtScans->execute([$resto_id]);
$recent_scans = (int)$stmtScans->fetchColumn();

$stmtCountItems = $pdo->prepare("SELECT COUNT(*) FROM items i JOIN categories c ON i.category_id = c.id WHERE c.restaurant_id = ?");
$stmtCountItems->execute([$resto_id]);
$total_menu_items = $stmtCountItems->fetchColumn();

$plans_fr = [
    'trial' => 'Essai',
    'monthly' => 'Mensuel',
    '3_months' => '3 Mois',
    'yearly' => 'Annuel',
    'lifetime' => 'À vie'
];

$base_url = "https://menu.fennetech.com";
$menu_url = $base_url . "/menu.php?slug=" . urlencode($resto['slug'] ?? '');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Accueil — <?= htmlspecialchars($resto['nom'] ?? '') ?></title>

    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23c2410c' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><rect x='3' y='3' width='18' height='18' rx='2' ry='2'></rect><path d='M8 8h.01M16 8h.01M8 16h.01M16 16h.01M12 12h.01'></path></svg>">

    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="apple-touch-icon" href="icons/android-chrome-192x192.png">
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
</head>
<body data-turbo="true">

    <header class="admin-header">
        <div class="header-brand">
            <span class="header-eyebrow">Espace Gérant</span>
            <h1><?= htmlspecialchars($resto['nom'] ?? '') ?></h1>
        </div>
        <div class="header-actions">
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

        <?php if (!empty($unread_notifications)): ?>
            <section id="admin-notifications-section" aria-label="Notifications" style="display:flex; flex-direction:column; gap:0.65rem; margin-bottom:1rem;">
                <?php foreach ($unread_notifications as $n):
                    $palette = [
                        'success' => ['bg' => '#ecfdf5', 'border' => '#10b981', 'text' => '#065f46'],
                        'warning' => ['bg' => '#fffbeb', 'border' => '#f59e0b', 'text' => '#92400e'],
                        'info'    => ['bg' => '#eff6ff', 'border' => '#3b82f6', 'text' => '#1e40af'],
                    ];
                    $colors = $palette[$n['notif_type'] ?? 'info'] ?? $palette['info'];
                ?>
                    <div id="notif-card-<?= (int)$n['id'] ?>"
                         style="background:<?= $colors['bg'] ?>; border-left:4px solid <?= $colors['border'] ?>; color:<?= $colors['text'] ?>; padding:0.9rem 1rem; border-radius:0.85rem; display:flex; align-items:flex-start; justify-content:space-between; gap:0.75rem; box-shadow:var(--shadow-sm);">
                        <div style="min-width:0; flex:1;">
                            <div style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
                                <strong style="font-size:0.92rem;"><?= htmlspecialchars($n['title'] ?? '') ?></strong>
                                <span style="font-size:0.72rem; opacity:0.75;"><?= !empty($n['created_at']) ? date('d/m/Y H:i', strtotime($n['created_at'])) : '' ?></span>
                            </div>
                            <p style="font-size:0.84rem; margin-top:0.25rem; white-space:pre-line; word-break:break-word;"><?= htmlspecialchars($n['message'] ?? '') ?></p>
                        </div>
                        <button type="button"
                                onclick="dismissAdminNotification(<?= (int)$n['id'] ?>)"
                                style="background:#ffffff; color:#1f2937; border:1px solid rgba(0,0,0,0.12); border-radius:0.55rem; padding:0.4rem 0.7rem; font-size:0.75rem; font-weight:700; cursor:pointer; flex-shrink:0;">
                            <i class="fa-solid fa-check"></i> Vu
                        </button>
                    </div>
                <?php endforeach; ?>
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
        let deferredPrompt = null;
        let swRegistered = false;

        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;
            const pwaBanner = document.getElementById('pwa-install-banner');
            const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
            if (pwaBanner && !isStandalone && !localStorage.getItem('pwa_dismissed')) {
                pwaBanner.classList.add('show');
            }
        });

        window.installPwa = function () {
            if (deferredPrompt) {
                deferredPrompt.prompt();
                deferredPrompt.userChoice.then(() => {
                    deferredPrompt = null;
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

        window.dismissAdminNotification = async function (notifId) {
            const card = document.getElementById('notif-card-' + notifId);
            if (card) card.style.opacity = '0.45';

            const formData = new FormData();
            formData.append('notification_id', notifId);

            try {
                const res = await fetch('../actions/mark_notification_read.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await res.json();
                if (res.ok && data.ok && card) {
                    const section = document.getElementById('admin-notifications-section');
                    card.remove();
                    if (section && section.children.length === 0) section.remove();
                } else if (card) {
                    card.style.opacity = '1';
                }
            } catch (err) {
                if (card) card.style.opacity = '1';
            }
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
                if (!isStandalone && !localStorage.getItem('pwa_dismissed') && deferredPrompt) {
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
