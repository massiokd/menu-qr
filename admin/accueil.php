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
</head>
<body data-turbo="true">

    <header class="admin-header">
        <div class="header-brand">
            <span class="header-eyebrow">Bienvenue</span>
            <h1><?= htmlspecialchars($resto['nom'] ?? '') ?></h1>
        </div>
        <div class="header-actions">
            <a href="<?= htmlspecialchars($menu_url) ?>" target="_blank" rel="noopener noreferrer" class="btn-ghost-icon" title="Voir le menu client" aria-label="Voir le menu client">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
            </a>
            <a href="../logout.php" class="btn-logout">Déconnexion</a>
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

        <!-- Carte de bienvenue et d'annonce -->
        <div class="app-card" style="background: linear-gradient(135deg, #fff 0%, #ffedd5 100%); border: 1px solid var(--brand-light);">
            <div class="app-card-header" style="margin-bottom:0.5rem;">
                <span class="header-eyebrow" style="margin-bottom:0.5rem; display:block;">Bientôt disponible 🚀</span>
                <h2 style="font-size:1.6rem; color:var(--brand-color);">Les commandes à table arrivent !</h2>
            </div>
            <p style="color:var(--text-dark); font-size:0.95rem; line-height:1.5; margin-bottom:1.5rem;">
                Très bientôt, vos clients pourront passer commande directement depuis leur téléphone en scannant le QR code. Fini les attentes et les erreurs, tout arrive directement en cuisine !
            </p>
            <a href="<?= htmlspecialchars($menu_url) ?>" target="_blank" rel="noopener noreferrer" class="btn-primary" style="display:inline-flex; text-decoration:none;">
                Voir mon menu actuel
            </a>
        </div>

        <!-- Résumé rapide -->
        <div class="kpi-grid" style="margin-top:1.5rem;">
            <div class="kpi-card">
                <p class="kpi-label">Formule actuelle</p>
                <p class="kpi-value kpi-brand" style="font-size:1.3rem; margin-top:0.2rem;"><?= htmlspecialchars($plans_fr[$resto['plan'] ?? ''] ?? ($resto['plan'] ?? '')) ?></p>
            </div>
            <div class="kpi-card">
                <p class="kpi-label">Scans (3 derniers jours)</p>
                <p class="kpi-value kpi-blue"><?= number_format($recent_scans, 0, ',', ' ') ?></p>
            </div>
        </div>

        <!-- Alerte abonnement -->
        <?php if (($resto['plan'] ?? '') !== 'lifetime' && $days_left !== null): ?>
            <div class="app-card" style="margin-top:1.5rem; border-left: 4px solid <?= $days_left <= 0 ? 'var(--danger)' : 'var(--brand-color)' ?>;">
                <div class="app-card-header" style="margin-bottom:0.5rem;">
                    <h2>Abonnement</h2>
                </div>
                <?php if ($days_left <= 0): ?>
                    <p style="color:var(--danger); font-weight:700;">Votre abonnement est expiré.</p>
                    <a href="subscription.php" class="btn-primary" style="display:inline-block; margin-top:0.8rem; text-decoration:none;">Réactiver</a>
                <?php else: ?>
                    <p style="color:var(--text-gray);">Il vous reste <strong><?= $days_left ?> jours</strong> d'abonnement.</p>
                    <a href="subscription.php" class="btn-secondary-sm" style="display:inline-block; margin-top:0.8rem; text-decoration:none;">Gérer mon abonnement</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </main>

    <script>
        document.addEventListener("turbo:load", function () {
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.register('service-worker.js').catch(err => console.log(err));
            }
        });
    </script>
</body>
</html>