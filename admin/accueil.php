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

// Calcul des jours restants
$days_left = null;
if (($resto['plan'] ?? '') !== 'lifetime' && !empty($resto['expires_at'])) {
    $days_left = (int)ceil((strtotime($resto['expires_at']) - time()) / 86400);
}

// Récupérer les 3 derniers jours de scans pour le résumé
$stmtScans = $pdo->prepare("SELECT COUNT(*) FROM menu_scans WHERE restaurant_id = ? AND scanned_at >= CURRENT_DATE - INTERVAL '3 days'");
$stmtScans->execute([$resto_id]);
$recent_scans = (int)$stmtScans->fetchColumn();

$plans_fr = [
    'trial' => 'Essai gratuit',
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
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="apple-touch-icon" href="icons/1apple-touch-icon.png">
    <link rel="stylesheet" href="../assets/css/admin.css">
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
            font-size: 1.4rem;
            font-weight: 700;
            line-height: 1.2;
            margin: 0.2rem 0;
        }
        .info-pill-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            position: relative;
        }
        .info-bubble-trigger {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            background: var(--surface-muted);
            border: 1px solid var(--border-light);
            border-radius: 999px;
            padding: 0.45rem 0.85rem;
            font-family: inherit;
            font-size: 0.82rem;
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
            width: 8px;
            height: 8px;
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
        .alert-inline-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            flex-wrap: wrap;
        }
    </style>
    <!-- Script anti-flash (à mettre dans le <head>) -->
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
            <a href="<?= htmlspecialchars($menu_url) ?>" target="_blank" rel="noopener noreferrer" class="btn-ghost-icon" title="Voir le menu client" aria-label="Voir le menu client">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
            </a>
                        <!-- Bouton Mode Sombre -->
            <button type="button" class="theme-toggle-btn" onclick="toggleDarkMode()" title="Activer/Désactiver le mode sombre" id="theme-toggle-btn">
                <!-- L'icône changera automatiquement via le JS -->
            </button>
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

        <!-- Bloc principal épuré + bulle info cliquable -->
        <section class="app-card">
            <div class="home-hero" style="margin-bottom: 1rem;">
                <div>
                    <span class="header-eyebrow">Bonjour</span>
                    <h2 class="home-hero-title">Tableau de bord</h2>
                </div>
                <button type="button" class="info-bubble-trigger" id="tableOrderBubbleBtn" aria-expanded="false" aria-controls="tableOrderPopover">
                    <span class="info-dot"></span>
                    <span>Commande à table · Bientôt</span>
                </button>
            </div>

            <div class="qr-actions-row">
                <a href="admin.php" class="btn-primary" style="display:inline-flex; align-items:center; justify-content:center; text-decoration:none;">
                    Gérer le menu
                </a>
                <a href="<?= htmlspecialchars($menu_url) ?>" target="_blank" rel="noopener noreferrer" class="btn-outline-card">
                    Voir le menu client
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

        <!-- Résumé rapide -->
        <section class="kpi-grid" aria-label="Résumé rapide">
            <div class="kpi-card">
                <p class="kpi-label">Formule actuelle</p>
                <p class="kpi-value kpi-brand" style="font-size:1.25rem; margin-top:0.35rem;"><?= htmlspecialchars($plans_fr[$resto['plan'] ?? ''] ?? ($resto['plan'] ?? '')) ?></p>
            </div>
            <div class="kpi-card">
                <p class="kpi-label">Scans (3 jours)</p>
                <p class="kpi-value kpi-blue"><?= number_format($recent_scans, 0, ',', ' ') ?></p>
            </div>
        </section>

        <!-- Alerte abonnement -->
        <?php if (($resto['plan'] ?? '') !== 'lifetime' && $days_left !== null): ?>
            <section class="app-card" style="border-left: 4px solid <?= $days_left <= 0 ? 'var(--danger)' : 'var(--brand-color)' ?>;">
                <div class="alert-inline-row">
                    <div>
                        <span class="header-eyebrow" style="color: <?= $days_left <= 0 ? 'var(--danger)' : 'var(--text-gray)' ?>;">Abonnement</span>
                        <?php if ($days_left <= 0): ?>
                            <p style="font-weight:700; color:var(--danger); margin-top:0.15rem;">Votre abonnement est expiré.</p>
                        <?php else: ?>
                            <p style="font-weight:700; color:var(--text-dark); margin-top:0.15rem;"><?= $days_left ?> jours restants</p>
                        <?php endif; ?>
                    </div>
                    <a href="subscription.php" class="<?= $days_left <= 0 ? 'btn-primary' : 'btn-secondary-sm' ?>" style="margin-top:0; text-decoration:none; display:inline-flex; align-items:center;">
                        <?= $days_left <= 0 ? 'Réactiver' : 'Gérer' ?>
                    </a>
                </div>
            </section>
        <?php endif; ?>

    </main>

    <script>
        document.addEventListener("turbo:load", function () {
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.register('service-worker.js').catch(err => console.log(err));
            }

            // Gestion du Popover (Commande à table) - Correction pour Turbo
            const btn = document.getElementById('tableOrderBubbleBtn');
            const popover = document.getElementById('tableOrderPopover');
            const closeBtn = document.getElementById('closeTableOrderPopover');

            if (btn && popover) {
                // On clone le bouton pour retirer les anciens écouteurs d'événements (Bug Turbo)
                const newBtn = btn.cloneNode(true);
                btn.replaceWith(newBtn);

                newBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    const isOpen = popover.classList.toggle('open');
                    newBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                });
            }

            if (closeBtn && popover && btn) {
                closeBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    popover.classList.remove('open');
                    document.getElementById('tableOrderBubbleBtn').setAttribute('aria-expanded', 'false');
                });
            }
        });

       // ==========================================
        // GESTION DU MODE SOMBRE (Standardisée)
        // ==========================================
        function applyTheme() {
            const isDark = localStorage.getItem('admin_theme') === 'dark';
            const btn = document.getElementById('theme-toggle-btn');
            
            if (isDark) {
                // On applique sur <html>, la page change INSTANTANÉMENT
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
            if (isDark) {
                localStorage.setItem('admin_theme', 'light');
            } else {
                localStorage.setItem('admin_theme', 'dark');
            }
            applyTheme(); // Met à jour l'écran actuel en direct
        }

        // Appliquer le thème au chargement
        document.addEventListener("DOMContentLoaded", applyTheme);
        document.addEventListener("turbo:load", applyTheme);
    </script>
</body>
</html>