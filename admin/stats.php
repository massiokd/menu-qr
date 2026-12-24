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

$stmtResto = $pdo->prepare("SELECT nom, slug FROM restaurants WHERE id = ?");
$stmtResto->execute([$resto_id]);
$resto = $stmtResto->fetch();
$wa_help_url = fennec_whatsapp_url("Bonjour FenneTech, je suis " . ($resto['nom'] ?? '') . ". J'ai besoin d'aide concernant mon menu FenneTech (mon lien : https://menu.fennetech.com/menu.php?slug=" . ($resto['slug'] ?? '') . ") : ");
$insta_dm_url = fennec_instagram_url();

// 1. Total des scans
$stmtTotal = $pdo->prepare("SELECT COUNT(*) FROM menu_scans WHERE restaurant_id = ?");
$stmtTotal->execute([$resto_id]);
$total_scans = $stmtTotal->fetchColumn();

// 2. Scans aujourd'hui
$stmtToday = $pdo->prepare("SELECT COUNT(*) FROM menu_scans WHERE restaurant_id = ? AND scanned_at >= (((NOW() AT TIME ZONE 'Africa/Algiers')::date - 0)::timestamp AT TIME ZONE 'Africa/Algiers' AT TIME ZONE 'UTC')");
$stmtToday->execute([$resto_id]);
$scans_today = $stmtToday->fetchColumn();

// 3. Scans des 7 derniers jours (OPTIMISÉ : 1 seule requête au lieu de 7)
$stmtWeek = $pdo->prepare("SELECT COUNT(*) FROM menu_scans WHERE restaurant_id = ? AND scanned_at >= (((NOW() AT TIME ZONE 'Africa/Algiers')::date - 6)::timestamp AT TIME ZONE 'Africa/Algiers' AT TIME ZONE 'UTC')");
$stmtWeek->execute([$resto_id]);
$scans_week = $stmtWeek->fetchColumn();

// 3bis. Scans des 7 jours précédents (tendance) + répartition par heure (30 derniers jours)
$stmtPrevWeek = $pdo->prepare("SELECT COUNT(*) FROM menu_scans WHERE restaurant_id = ? AND scanned_at >= (((NOW() AT TIME ZONE 'Africa/Algiers')::date - 13)::timestamp AT TIME ZONE 'Africa/Algiers' AT TIME ZONE 'UTC') AND scanned_at < (((NOW() AT TIME ZONE 'Africa/Algiers')::date - 6)::timestamp AT TIME ZONE 'Africa/Algiers' AT TIME ZONE 'UTC')");
$stmtPrevWeek->execute([$resto_id]);
$scans_prev_week = (int)$stmtPrevWeek->fetchColumn();
$trend_pct = null;
if ($scans_prev_week > 0) {
    $trend_pct = (int)round((($scans_week - $scans_prev_week) / $scans_prev_week) * 100);
}

$stmtHours = $pdo->prepare("SELECT EXTRACT(HOUR FROM (scanned_at AT TIME ZONE 'UTC' AT TIME ZONE 'Africa/Algiers'))::int AS h, COUNT(*) AS c FROM menu_scans WHERE restaurant_id = ? AND scanned_at >= (((NOW() AT TIME ZONE 'Africa/Algiers')::date - 29)::timestamp AT TIME ZONE 'Africa/Algiers' AT TIME ZONE 'UTC') GROUP BY 1 ORDER BY 1");
$stmtHours->execute([$resto_id]);
$hourLabels = [];
$hourData = array_fill(0, 24, 0);
foreach ($stmtHours->fetchAll() as $hr) {
    $hourData[(int)$hr['h']] = (int)$hr['c'];
}
for ($hh = 0; $hh < 24; $hh++) { $hourLabels[] = ($hh < 10 ? '0' : '') . $hh . 'h'; }
$peak_hour = null;
$peak_count = 0;
foreach ($hourData as $hh => $cc) {
    if ($cc > $peak_count) { $peak_count = $cc; $peak_hour = $hh; }
}

// 4. Données du graphique (OPTIMISÉ : 1 seule requête groupée)
$stmtChart = $pdo->prepare("
    SELECT (scanned_at AT TIME ZONE 'UTC' AT TIME ZONE 'Africa/Algiers')::date as scan_date, COUNT(*) as count 
    FROM menu_scans 
    WHERE restaurant_id = ? AND scanned_at >= (((NOW() AT TIME ZONE 'Africa/Algiers')::date - 6)::timestamp AT TIME ZONE 'Africa/Algiers' AT TIME ZONE 'UTC') 
    GROUP BY 1
");
$stmtChart->execute([$resto_id]);
$scans_raw = $stmtChart->fetchAll(PDO::FETCH_KEY_PAIR); // Renvoie un tableau [date => count]

$labels = [];
$data = [];
for ($i = 6; $i >= 0; $i--) {
    $date = date('Y-m-d', strtotime("-$i days"));
    $labels[] = date('d/m', strtotime($date));
    // On prend le chiffre depuis le tableau, ou 0 s'il n'y a eu aucun scan ce jour-là
    $data[] = $scans_raw[$date] ?? 0;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Statistiques — <?= htmlspecialchars($resto['nom']) ?></title>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <!-- Ajout de "defer" pour ne pas bloquer le chargement de la page -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js" defer></script>
    <script src="https://cdn.jsdelivr.net/npm/@hotwired/turbo@7.3.0/dist/turbo.es2017-umd.js" data-turbo-track="reload"></script>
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
            <span class="header-eyebrow"><?= htmlspecialchars($resto['nom']) ?></span>
            <h1>Statistiques</h1>
        </div>
        <div class="header-actions">
            <a class="contact-icon-btn contact-icon-btn--wa" href="<?= htmlspecialchars($wa_help_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Nous écrire sur WhatsApp" aria-label="Nous écrire sur WhatsApp"><i class="fa-brands fa-whatsapp"></i></a>
            <a class="contact-icon-btn contact-icon-btn--insta" href="<?= htmlspecialchars($insta_dm_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Nous écrire sur Instagram" aria-label="Nous écrire sur Instagram"><i class="fa-brands fa-instagram"></i></a>
                        <!-- Bouton Mode Sombre -->
            <button type="button" class="theme-toggle-btn" onclick="toggleDarkMode()" title="Activer/Désactiver le mode sombre" id="theme-toggle-btn">
                <!-- L'icône changera automatiquement via le JS -->
            </button>
            
        </div>
    </header>

    <nav class="admin-tabs" aria-label="Navigation principale">
        <a href="accueil.php">Accueil</a>
        <a href="admin.php">Gérer le Menu</a>
        <a href="stats.php" class="active">Statistiques</a>
        <a href="settings.php">Paramètres</a>
        <a href="subscription.php">Abonnement</a>
    </nav>

    <main class="container">
        <div class="kpi-grid">
            <div class="kpi-card">
                <p class="kpi-label">Total</p>
                <p class="kpi-value kpi-brand"><?= number_format($total_scans, 0, ',', ' ') ?></p>
            </div>
            <div class="kpi-card">
                <p class="kpi-label">Aujourd'hui</p>
                <p class="kpi-value kpi-success"><?= number_format($scans_today, 0, ',', ' ') ?></p>
            </div>
            <div class="kpi-card">
                <p class="kpi-label">7 jours</p>
                <p class="kpi-value kpi-blue"><?= number_format($scans_week, 0, ',', ' ') ?></p>
                <?php if ($trend_pct !== null): ?>
                <p style="font-size:0.78rem;font-weight:700;margin-top:0.25rem;color:<?= $trend_pct >= 0 ? '#16a34a' : '#dc2626' ?>;"><?= $trend_pct >= 0 ? '▲ +' : '▼ ' ?><?= $trend_pct ?> % <span style="color:var(--text-gray);font-weight:600;">vs sem. précédente</span></p>
                <?php elseif ($scans_week > 0): ?>
                <p style="font-size:0.78rem;font-weight:700;margin-top:0.25rem;color:var(--text-gray);">Premiers scans cette semaine</p>
                <?php endif; ?>
            </div>
        </div>

        <div class="app-card">
            <div class="app-card-header">
                <h2>Scans des 7 derniers jours</h2>
                <p>Consultations du menu via votre QR Code.</p>
            </div>

            <div class="chart-box">
                <div id="chart-loader" class="chart-loader">
                    <div class="spinner spinner-dark" style="width:26px; height:26px; border-width:3px;"></div>
                    <span>Chargement...</span>
                </div>
                <canvas id="scansChart"></canvas>
            </div>
        </div>

        <div class="app-card" style="margin-top:1rem;">
            <div class="app-card-header">
                <h2>Heures de pointe</h2>
                <p>Répartition des scans par heure (30 derniers jours)<?php if ($peak_hour !== null && $peak_count > 0): ?> — pic à <strong><?= ($peak_hour < 10 ? '0' : '') . $peak_hour ?>h</strong> (<?= number_format($peak_count, 0, ',', ' ') ?> scans)<?php endif; ?>.</p>
            </div>
            <div class="chart-box">
                <canvas id="hoursChart"></canvas>
            </div>
        </div>
    </main>

    <script>
        document.addEventListener("turbo:load", function () {
            const chartElement = document.getElementById('scansChart');
            const loader = document.getElementById('chart-loader');
            if (!chartElement) return;

            if (loader) loader.style.display = 'flex';

            function waitForChart() {
                if (typeof Chart === 'undefined') {
                    setTimeout(waitForChart, 50);
                    return;
                }
                if (window.myScansChart) {
                    window.myScansChart.destroy();
                }

                const ctx = chartElement.getContext('2d');
                window.myScansChart = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: <?= json_encode($labels) ?>,
                        datasets: [{
                            label: 'Scans',
                            data: <?= json_encode($data) ?>,
                            borderColor: '#c2410c',
                            backgroundColor: 'rgba(194, 65, 12, 0.12)',
                            borderWidth: 3,
                            pointBackgroundColor: '#ffffff',
                            pointBorderColor: '#c2410c',
                            pointBorderWidth: 2,
                            pointRadius: 4,
                            fill: true,
                            tension: 0.35
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: {
                            onComplete: function () {
                                if (loader) loader.style.display = 'none';
                            }
                        },
                        plugins: { legend: { display: false } },
                        scales: {
                            y: { beginAtZero: true, ticks: { stepSize: 1, precision: 0 } },
                            x: { grid: { display: false } }
                        }
                    }
                });

                const hoursElement = document.getElementById('hoursChart');
                if (hoursElement) {
                    if (window.myHoursChart) {
                        window.myHoursChart.destroy();
                    }
                    window.myHoursChart = new Chart(hoursElement.getContext('2d'), {
                        type: 'bar',
                        data: {
                            labels: <?= json_encode($hourLabels) ?>,
                            datasets: [{
                                label: 'Scans',
                                data: <?= json_encode(array_values($hourData)) ?>,
                                backgroundColor: 'rgba(194, 65, 12, 0.75)',
                                hoverBackgroundColor: '#c2410c',
                                borderRadius: 4
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: { legend: { display: false } },
                            scales: {
                                y: { beginAtZero: true, ticks: { stepSize: 1, precision: 0 } },
                                x: { grid: { display: false }, ticks: { maxTicksLimit: 12 } }
                            }
                        }
                    });
                }
            }
            // Nettoyage avant de quitter la page pour libérer la mémoire
            document.addEventListener("turbo:before-cache", function () {
                if (window.myScansChart) {
                    window.myScansChart.destroy();
                    window.myScansChart = null;
                }
                if (window.myHoursChart) {
                    window.myHoursChart.destroy();
                    window.myHoursChart = null;
                }
            });
            
            waitForChart();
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