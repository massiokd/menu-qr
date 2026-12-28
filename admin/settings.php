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

$stmtUser = $pdo->prepare("SELECT email FROM users WHERE id = ?");
$stmtUser->execute([$_SESSION['user_id']]);
$user_data = $stmtUser->fetch();
$user_email = $user_data['email'];

// Calcul des jours restants
$days_left = null;
$is_lifetime = ($resto['plan'] === 'lifetime');
if (!$is_lifetime && !empty($resto['expires_at'])) {
    $days_left = (int)ceil((strtotime($resto['expires_at']) - time()) / 86400);
}

$base_url = "https://menu.fennetech.com";
$menu_url = $base_url . "/menu.php?slug=" . $resto['slug'];
$wa_menu_change_url = fennec_whatsapp_url("Bonjour FenneTech, je suis " . ($resto['nom'] ?? '') . ". Je souhaite modifier mon menu (mon lien : " . $menu_url . ") : ");
$wa_help_url = fennec_whatsapp_url("Bonjour FenneTech, je suis " . ($resto['nom'] ?? '') . ". J'ai besoin d'aide concernant mon menu FenneTech (mon lien : " . $menu_url . ") : ");
$insta_dm_url = fennec_instagram_url();

// Onglet actif (index par défaut)
$tab = $_GET['tab'] ?? 'index';

$themes = [
    'classique' => ['nom' => 'Classique', 'couleur' => '#c2410c'],
    'minuit' => ['nom' => 'Minuit', 'couleur' => '#fbbf24'],
    'ocean' => ['nom' => 'Océan', 'couleur' => '#0284c7'],
    'jardin' => ['nom' => 'Jardin', 'couleur' => '#059669'],
    'tokyo' => ['nom' => 'Néo-Tokyo', 'couleur' => '#ef4444'],
    'rustique' => ['nom' => 'Rustique', 'couleur' => '#92400e'],
    'rose' => ['nom' => 'Rose Poudré', 'couleur' => '#db2777'],
    'fastfood' => ['nom' => 'Fast Food', 'couleur' => '#dc2626'],
    'minimaliste' => ['nom' => 'Minimaliste', 'couleur' => '#171717'],
    'royal' => ['nom' => 'Royal', 'couleur' => '#7e22ce'],
    'toscane' => ['nom' => 'Toscane', 'couleur' => '#b45309'],
    'hiver' => ['nom' => 'Hiver', 'couleur' => '#3b82f6']
];
$fonts = [
    'Plus Jakarta Sans' => 'Moderne',
    'Poppins' => 'Arrondi',
    'Montserrat' => 'Élégant',
    'Lora' => 'Classique'
];

$initiales = strtoupper(substr($resto['nom'], 0, 2));

// Progression des traductions (etablissement + categories + plats), par langue
$stmtTrCat = $pdo->prepare("SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE BTRIM(nom_ar) <> '') AS ar_done, COUNT(*) FILTER (WHERE BTRIM(nom_en) <> '') AS en_done FROM categories WHERE restaurant_id = ? AND is_active = true");
$stmtTrCat->execute([$resto_id]);
$trCat = $stmtTrCat->fetch();
$stmtTrItems = $pdo->prepare("SELECT COUNT(*) AS total, (COUNT(*) FILTER (WHERE BTRIM(i.nom_ar) <> '') + COUNT(*) FILTER (WHERE BTRIM(i.description_ar) <> '')) AS ar_done, (COUNT(*) FILTER (WHERE BTRIM(i.nom_en) <> '') + COUNT(*) FILTER (WHERE BTRIM(i.description_en) <> '')) AS en_done FROM items i JOIN categories c ON c.id = i.category_id WHERE c.restaurant_id = ? AND c.is_active = true");
$stmtTrItems->execute([$resto_id]);
$trItems = $stmtTrItems->fetch();
$stmtTrSupps = $pdo->prepare("SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE BTRIM(s.nom_ar) <> '') AS ar_done, COUNT(*) FILTER (WHERE BTRIM(s.nom_en) <> '') AS en_done FROM item_supplements s JOIN items i ON i.id = s.item_id JOIN categories c ON c.id = i.category_id WHERE c.restaurant_id = ? AND c.is_active = true");
$stmtTrSupps->execute([$resto_id]);
$trSupps = $stmtTrSupps->fetch();
$trRestoAr = (trim((string)($resto['nom_ar'] ?? '')) !== '' ? 1 : 0) + (trim((string)($resto['slogan_ar'] ?? '')) !== '' ? 1 : 0);
$trRestoEn = (trim((string)($resto['nom_en'] ?? '')) !== '' ? 1 : 0) + (trim((string)($resto['slogan_en'] ?? '')) !== '' ? 1 : 0);
$trTotals = [
    'ar' => ['done' => $trRestoAr + (int)($trCat['ar_done'] ?? 0) + (int)($trItems['ar_done'] ?? 0) + (int)($trSupps['ar_done'] ?? 0),
             'total' => 2 + (int)($trCat['total'] ?? 0) + ((int)($trItems['total'] ?? 0) * 2) + (int)($trSupps['total'] ?? 0),
             'resto' => $trRestoAr, 'cat' => (int)($trCat['ar_done'] ?? 0), 'catTotal' => (int)($trCat['total'] ?? 0),
             'items' => (int)($trItems['ar_done'] ?? 0), 'itemsTotal' => (int)($trItems['total'] ?? 0) * 2,
             'supps' => (int)($trSupps['ar_done'] ?? 0), 'suppsTotal' => (int)($trSupps['total'] ?? 0)],
    'en' => ['done' => $trRestoEn + (int)($trCat['en_done'] ?? 0) + (int)($trItems['en_done'] ?? 0) + (int)($trSupps['en_done'] ?? 0),
             'total' => 2 + (int)($trCat['total'] ?? 0) + ((int)($trItems['total'] ?? 0) * 2) + (int)($trSupps['total'] ?? 0),
             'resto' => $trRestoEn, 'cat' => (int)($trCat['en_done'] ?? 0), 'catTotal' => (int)($trCat['total'] ?? 0),
             'items' => (int)($trItems['en_done'] ?? 0), 'itemsTotal' => (int)($trItems['total'] ?? 0) * 2,
             'supps' => (int)($trSupps['en_done'] ?? 0), 'suppsTotal' => (int)($trSupps['total'] ?? 0)],
];
foreach ($trTotals as $trLang => $trVals) {
    $trTotals[$trLang]['pct'] = $trVals['total'] > 0 ? (int)round(($trVals['done'] / $trVals['total']) * 100) : 0;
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
    <title>Paramètres — <?= htmlspecialchars($resto['nom']) ?></title>
    <link rel="manifest" href="manifest.json">
    <script>
        // Capture l'événement d'installation PWA le plus tôt possible (utilisé par le bouton du guide)
        window.deferredPrompt = window.deferredPrompt || null;
        if (!window.__pwaCaptureBound) {
            window.__pwaCaptureBound = true;
            window.addEventListener('beforeinstallprompt', function (e) {
                e.preventDefault();
                window.deferredPrompt = e;
            });
        }
    </script>
    <meta name="theme-color" content="#c2410c">
    
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <link rel="stylesheet" href="../assets/css/qr-print.css?v=2">
    <script src="https://cdn.jsdelivr.net/npm/@hotwired/turbo@7.3.0/dist/turbo.es2017-umd.js" data-turbo-track="reload"></script>
    <script src="https://cdn.jsdelivr.net/npm/qr-code-styling@1.5.0/lib/qr-code-styling.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="../assets/js/qr-download.js?v=2"></script>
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
            <h1><?= $tab === 'index' ? 'Paramètres' : 'Modifier' ?></h1>
        </div>
        
        <div class="header-actions">
            <!-- Mode Sombre -->
            <a class="contact-icon-btn contact-icon-btn--wa" href="<?= htmlspecialchars($wa_help_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Nous écrire sur WhatsApp" aria-label="Nous écrire sur WhatsApp"><i class="fa-brands fa-whatsapp"></i></a>
            <a class="contact-icon-btn contact-icon-btn--insta" href="<?= htmlspecialchars($insta_dm_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Nous écrire sur Instagram" aria-label="Nous écrire sur Instagram"><i class="fa-brands fa-instagram"></i></a>
            <button type="button" class="theme-toggle-btn" onclick="toggleDarkMode()" title="Mode sombre" id="theme-toggle-btn"></button>
            
            <!-- Bouton Retour (visible uniquement sur les sous-pages) -->
            <?php if ($tab !== 'index'): ?>
                <a href="settings.php" class="btn-ghost-icon" style="background: var(--brand-color); color: #fff; border-radius: 50%; width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; margin-left: 0.5rem;" title="Retour aux paramètres">
                    <i class="fa-solid fa-arrow-left"></i>
                </a>
            <?php endif; ?>
        </div>
    </header>

    <!-- NAVIGATION (Barre supérieure sur desktop, Bottom Nav sur mobile) -->
    <nav class="admin-tabs" aria-label="Navigation principale">
        <a href="accueil.php">Accueil</a>
        <a href="admin.php">Gérer le Menu</a>
        <a href="stats.php">Statistiques</a>
        <a href="settings.php" class="active">Paramètres</a>
        <a href="subscription.php">Abonnement</a>
    </nav>

    <main class="container">

        <!-- ========================================== -->
        <!-- VUE 1 : INDEX DES PARAMÈTRES               -->
        <!-- ========================================== -->
        <?php if ($tab === 'index'): ?>
            
            <!-- CARTE UNIQUE FUSIONNÉE -->
            <div class="settings-profile-card" style="flex-direction: column; align-items: stretch; gap: 0;">
                
                <div style="display: flex; align-items: center; gap: 1rem; margin-bottom: 1rem;">
                    <?php if (!empty($resto['logo_url'])): ?>
                        <img src="<?= htmlspecialchars($resto['logo_url']) ?>" alt="Logo" class="settings-avatar" style="object-fit: cover;">
                    <?php else: ?>
                        <div class="settings-avatar"><?= $initiales ?></div>
                    <?php endif; ?>

                    <div class="settings-profile-info" style="flex: 1;">
                        <div style="display:flex; align-items:flex-start; justify-content:space-between;">
                            <h2><?= htmlspecialchars($resto['nom']) ?></h2>
                            <span class="badge-gerant" style="margin-top: 0.2rem;">Gérant</span>
                        </div>
                        <p style="font-weight: 500;"><?= htmlspecialchars($resto['slogan'] ?? 'Restaurant') ?></p>
                        
                        <div style="margin-top: 0.5rem; display: flex; flex-direction: column; gap: 0.3rem;">
                            <p><i class="fa-solid fa-phone" style="color: var(--brand-color);"></i> <?= htmlspecialchars($resto['telephone'] ?? 'Non renseigné') ?></p>
                            <p><i class="fa-solid fa-envelope" style="color: var(--brand-color);"></i> <?= htmlspecialchars($user_email) ?></p>
                        </div>
                    </div>
                </div>

                <!-- BANDEAU ABONNEMENT -->
                <div class="settings-plan-box <?= ($days_left !== null && $days_left <= 7) ? 'plan-warning' : '' ?>" style="margin-bottom: 0;">
                    <div class="plan-box-left">
                        <i class="fa-solid fa-clock"></i>
                        <span><?= $is_lifetime ? 'Abonnement à vie' : ($days_left > 0 ? "$days_left Jours restants" : 'Expiré') ?></span>
                    </div>
                    <a href="subscription.php" class="btn-plan-action">Renouveler</a>
                </div>
            </div>

            <!-- SECTION PARAMÈTRES -->
            <p class="settings-section-title">PARAMÈTRES</p>
            <div class="settings-list">
                <a href="?tab=profil" class="settings-item">
                    <div class="settings-item-icon"><i class="fa-regular fa-id-card"></i></div>
                    <span class="settings-item-text">Informations personnelles</span>
                    <i class="fa-solid fa-chevron-right settings-arrow"></i>
                </a>
                <a href="?tab=branding" class="settings-item">
                    <div class="settings-item-icon"><i class="fa-solid fa-palette"></i></div>
                    <span class="settings-item-text">Apparence & Logo</span>
                    <i class="fa-solid fa-chevron-right settings-arrow"></i>
                </a>
                <a href="?tab=qrcode" class="settings-item">
                    <div class="settings-item-icon"><i class="fa-solid fa-qrcode"></i></div>
                    <span class="settings-item-text">QR Code du Menu</span>
                    <i class="fa-solid fa-chevron-right settings-arrow"></i>
                </a>
                <a href="?tab=securite" class="settings-item">
                    <div class="settings-item-icon"><i class="fa-solid fa-shield-halved"></i></div>
                    <span class="settings-item-text">Sécurité & Connexion</span>
                    <i class="fa-solid fa-chevron-right settings-arrow"></i>
                </a>
            </div>

            <!-- SECTION INFORMATIONS -->
            <p class="settings-section-title">INFORMATIONS</p>
            <div class="settings-list">
                <a href="?tab=guide" class="settings-item">
                    <div class="settings-item-icon"><i class="fa-solid fa-book-open"></i></div>
                    <span class="settings-item-text">Guide d'utilisation</span>
                    <i class="fa-solid fa-chevron-right settings-arrow"></i>
                </a>
                <a href="?tab=suggestions" class="settings-item">
                    <div class="settings-item-icon"><i class="fa-regular fa-lightbulb"></i></div>
                    <span class="settings-item-text">Boîte à idées (Support)</span>
                    <i class="fa-solid fa-chevron-right settings-arrow"></i>
                </a>
            </div>

            <!-- BOUTON DÉCONNEXION TOUT EN BAS -->
            <div style="margin-top: 2rem; margin-bottom: 2rem; padding: 0 0.5rem;">
                <a href="../logout.php" style="display: flex; align-items: center; justify-content: center; width: 100%; padding: 1rem; border-radius: 1rem; background: #fee2e2; color: #dc2626; font-weight: 700; text-decoration: none; border: 1px solid #fecaca; transition: background 0.2s;">
                    <i class="fa-solid fa-arrow-right-from-bracket" style="margin-right: 0.5rem;"></i> Déconnexion
                </a>
            </div>
        <?php endif; ?>


        <!-- ========================================== -->
        <!-- VUE 2 : PROFIL                             -->
        <!-- ========================================== -->
        <?php if ($tab === 'profil'): ?>
            <?php if (isset($_GET['warn']) && $_GET['warn'] === 'link'): ?><div class="feedback-banner feedback-danger">Un des liens n'a pas pu être enregistré (l'ancien a été conservé). Collez le lien complet de votre page, par exemple https://www.instagram.com/votre_compte</div><?php endif; ?>
            <div class="app-card">
                <div class="app-card-header">
                    <h2>Profil de l'établissement</h2>
                    <p>Modifiez vos informations en ouvrant les sections.</p>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:0.75rem;margin-bottom:1rem;">
                    <?php foreach (['ar' => 'Arabe', 'en' => 'Anglais'] as $trLang => $trLangLabel): $trv = $trTotals[$trLang]; ?>
                    <div style="background:var(--surface-muted);border:1px solid var(--border-light);border-radius:0.75rem;padding:0.85rem 1rem;">
                        <div style="display:flex;justify-content:space-between;align-items:baseline;">
                            <strong style="font-size:0.9rem;">Traduction <?= $trLangLabel ?></strong>
                            <span style="font-size:0.85rem;font-weight:800;color:var(--brand-color);"><?= $trv['pct'] ?> %</span>
                        </div>
                        <div style="height:8px;background:var(--border-light);border-radius:999px;overflow:hidden;margin:0.5rem 0;">
                            <div style="width:<?= $trv['pct'] ?>%;height:100%;background:var(--brand-color);"></div>
                        </div>
                        <p style="font-size:0.78rem;color:var(--text-gray);line-height:1.5;margin:0;">Établissement : <?= $trv['resto'] ?>/2 · Catégories : <?= $trv['cat'] ?>/<?= $trv['catTotal'] ?> · Plats (nom + description) : <?= $trv['items'] ?>/<?= $trv['itemsTotal'] ?> · Suppléments : <?= $trv['supps'] ?>/<?= $trv['suppsTotal'] ?>. Les textes non traduits s'affichent en français sur le menu.</p>
                    </div>
                    <?php endforeach; ?>
                </div>
                <form action="../actions/update_profile.php" method="POST" class="stack-form">
                    
                    <details open class="form-section">
                        <summary>Informations générales</summary>
                        <div class="section-content">
                            <div class="field-group">
                                <label class="field-label">Nom du restaurant (FR)</label>
                                <input type="text" name="nom" value="<?= htmlspecialchars($resto['nom']) ?>" class="form-control" required>
                            </div>
                            <div class="field-group">
                                <label class="field-label">Slogan (FR)</label>
                                <input type="text" name="slogan" value="<?= htmlspecialchars($resto['slogan'] ?? 'Découvrez notre carte') ?>" class="form-control" required>
                            </div>
                            <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.5rem; background:var(--surface-muted); padding:0.75rem; border-radius:0.5rem;">
                                <div class="field-group" style="margin-bottom:0;">
                                    <label class="field-label" style="font-size:0.75rem;">Nom (AR)</label>
                                    <input type="text" name="nom_ar" value="<?= htmlspecialchars($resto['nom_ar'] ?? '') ?>" class="form-control">
                                </div>
                                <div class="field-group" style="margin-bottom:0;">
                                    <label class="field-label" style="font-size:0.75rem;">Nom (EN)</label>
                                    <input type="text" name="nom_en" value="<?= htmlspecialchars($resto['nom_en'] ?? '') ?>" class="form-control">
                                </div>
                                <div class="field-group" style="margin-bottom:0;">
                                    <label class="field-label" style="font-size:0.75rem;">Slogan (AR)</label>
                                    <input type="text" name="slogan_ar" value="<?= htmlspecialchars($resto['slogan_ar'] ?? '') ?>" class="form-control">
                                </div>
                                <div class="field-group" style="margin-bottom:0;">
                                    <label class="field-label" style="font-size:0.75rem;">Slogan (EN)</label>
                                    <input type="text" name="slogan_en" value="<?= htmlspecialchars($resto['slogan_en'] ?? '') ?>" class="form-control">
                                </div>
                            </div>
                        </div>
                    </details>

                    <details class="form-section">
                        <summary>Contact & Localisation</summary>
                        <div class="section-content">
                            <div class="field-group"><label class="field-label">Téléphone 1</label><input type="tel" name="telephone" value="<?= htmlspecialchars($resto['telephone'] ?? '') ?>" class="form-control"></div>
                            <div class="field-group"><label class="field-label">Téléphone 2</label><input type="tel" name="telephone_2" value="<?= htmlspecialchars($resto['telephone_2'] ?? '') ?>" class="form-control"></div>
                            <div class="field-group"><label class="field-label">Téléphone 3</label><input type="tel" name="telephone_3" value="<?= htmlspecialchars($resto['telephone_3'] ?? '') ?>" class="form-control"></div>
                            <div class="field-group" style="background:var(--surface-muted); padding:1rem; border-radius:0.5rem;">
                                <label class="field-label">Lien Google Maps</label>
                                <p style="font-size:0.75rem; color:var(--text-gray); margin-bottom:0.5rem;">1. Ouvrez Google Maps.<br>2. Cherchez votre restaurant.<br>3. Cliquez sur "Partager" -> "Copier le lien".<br>4. Collez le lien ici.</p>
                                <input type="text" name="google_maps_url" value="<?= htmlspecialchars($resto['google_maps_url'] ?? '') ?>" class="form-control" placeholder="https://maps.app.goo.gl/...">
                            </div>
                        </div>
                    </details>

                    <details class="form-section">
                        <summary>Réseaux Sociaux</summary>
                        <div class="section-content">
                            <div class="field-group"><label class="field-label">Instagram</label><input type="text" name="instagram_url" value="<?= htmlspecialchars($resto['instagram_url'] ?? '') ?>" class="form-control"></div>
                            <div class="field-group"><label class="field-label">Facebook</label><input type="text" name="facebook_url" value="<?= htmlspecialchars($resto['facebook_url'] ?? '') ?>" class="form-control"></div>
                            <div class="field-group"><label class="field-label">TikTok</label><input type="text" name="tiktok_url" value="<?= htmlspecialchars($resto['tiktok_url'] ?? '') ?>" class="form-control"></div>
                        </div>
                    </details>

                    <details class="form-section">
                        <summary>Avis Google</summary>
                        <div class="section-content">
                            <div class="field-group">
                                <label class="field-label">Lien pour laisser un avis Google</label>
                                <input type="text" name="google_review_url" value="<?= htmlspecialchars($resto['google_review_url'] ?? '') ?>" class="form-control" placeholder="https://g.page/r/…/review">
                                <p style="margin: 0.45rem 0 0; font-size: 0.8rem; color: var(--text-gray); line-height: 1.5;">Vos clients verront un bouton « Avis Google » sur votre menu. <strong>Comment obtenir ce lien :</strong> ouvrez votre fiche Google (Google Maps ou Google Business Profile), cliquez sur « Demander des avis » (ou « Partager »), copiez le lien et collez-le ici.</p>
                            </div>
                        </div>
                    </details>

                    <details class="form-section">
                        <summary>Wi-Fi de l'établissement</summary>
                        <div class="section-content">
                            <div class="field-group"><label class="field-label">Nom du réseau Wi-Fi</label><input type="text" name="wifi_name" maxlength="64" value="<?= htmlspecialchars($resto['wifi_name'] ?? '') ?>" class="form-control" placeholder="Ex : Comptoir_Clients"></div>
                            <div class="field-group"><label class="field-label">Mot de passe</label><input type="text" name="wifi_password" maxlength="100" value="<?= htmlspecialchars($resto['wifi_password'] ?? '') ?>" class="form-control" autocomplete="off"></div>
                            <p style="margin: 0.2rem 0 0; font-size: 0.8rem; color: var(--text-gray); line-height: 1.5;">Laissez vides pour ne rien afficher. ⚠ <strong>Le mot de passe sera visible par toute personne qui ouvre votre menu</strong>, même hors de votre établissement : utilisez de préférence un Wi-Fi « invités » distinct de celui du personnel.</p>
                        </div>
                    </details>

                    <details class="form-section">
                        <summary>Horaires d'ouverture</summary>
                        <div class="section-content">
                            <p style="font-size:0.85rem; color:var(--text-gray); margin-bottom:1rem;">Laissez vide si vous ne voulez pas afficher "Ouvert/Fermé".</p>
                            <button type="button" onclick="copyMondayHours()" class="btn-secondary-sm" style="margin-bottom:1rem; width:100%;">Copier l'horaire du Lundi</button>
                            <?php 
                            $days_fr = ['mon' => 'Lundi', 'tue' => 'Mardi', 'wed' => 'Mercredi', 'thu' => 'Jeudi', 'fri' => 'Vendredi', 'sat' => 'Samedi', 'sun' => 'Dimanche'];
                            $hours = json_decode($resto['opening_hours'] ?? '{}', true) ?: [];
                            foreach($days_fr as $key => $day): 
                                $open = $hours[$key]['open'] ?? '';
                                $close = $hours[$key]['close'] ?? '';
                                $is_closed = ($open === '' && $close === '');
                            ?>
                            <div class="time-row">
                                <span class="day-label"><?= $day ?></span>
                                <input type="time" id="open-<?= $key ?>" name="hours[<?= $key ?>][open]" value="<?= $open ?>" class="form-control time-input" <?= $is_closed ? 'disabled' : '' ?>>
                                <span class="time-sep">à</span>
                                <input type="time" id="close-<?= $key ?>" name="hours[<?= $key ?>][close]" value="<?= $close ?>" class="form-control time-input" <?= $is_closed ? 'disabled' : '' ?>>
                                <label class="day-off-label"><input type="checkbox" name="hours[<?= $key ?>][closed]" value="1" <?= $is_closed ? 'checked' : '' ?> onchange="toggleDayOff('<?= $key ?>', this.checked)"> Fermé</label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </details>

                    <button type="submit" class="btn-primary" style="margin-top:1rem;">Enregistrer</button>
                </form>
            </div>
            <script>
                function copyMondayHours() {
                    const monOpen = document.getElementById('open-mon').value;
                    const monClose = document.getElementById('close-mon').value;
                    ['tue', 'wed', 'thu', 'fri', 'sat', 'sun'].forEach(day => {
                        const openInput = document.getElementById('open-' + day);
                        if (!openInput.disabled) { openInput.value = monOpen; document.getElementById('close-' + day).value = monClose; }
                    });
                }
                function toggleDayOff(dayKey, isClosed) {
                    const openInput = document.getElementById('open-' + dayKey);
                    const closeInput = document.getElementById('close-' + dayKey);
                    if (isClosed) { openInput.value = ''; closeInput.value = ''; openInput.disabled = true; closeInput.disabled = true; } 
                    else { openInput.disabled = false; closeInput.disabled = false; }
                }
            </script>
        <?php endif; ?>


        <!-- ========================================== -->
        <!-- VUE 3 : APPARENCE                          -->
        <!-- ========================================== -->
        <?php if ($tab === 'branding'): ?>
            <div class="app-card">
                <div class="logo-row">
                    <div style="flex: 1;">
                        <div class="app-card-header" style="margin-bottom:0.75rem;"><h2>Logo</h2><p>Affiché en tête de votre menu.</p></div>
                        <div style="display: flex; gap: 0.5rem; flex-wrap: wrap; align-items: center;">
                            <form action="../actions/update_logo.php" method="POST" enctype="multipart/form-data">
                                <label class="btn-upload-pill" style="margin-top:0;">Changer le logo<input type="file" name="logo" accept="image/*" style="display:none;" onchange="this.form.submit()"></label>
                            </form>
                            <form id="delete-logo-form" action="../actions/delete_logo.php" method="POST" style="display:none;"></form>
                            <?php if (!empty($resto['logo_url'])): ?>
                                <button type="button" class="btn-delete-pill" onclick="openDeleteLogoModal()">Supprimer</button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if (!empty($resto['logo_url'])): ?><img src="<?= htmlspecialchars($resto['logo_url']) ?>" alt="Logo" class="logo-preview-circle"><?php endif; ?>
                </div>
            </div>
            <div class="app-card">
                <div class="app-card-header"><h2>Thème de couleurs</h2></div>
                <div class="theme-grid">
                    <?php foreach ($themes as $key => $t): $isActive = ($resto['theme'] ?? 'classique') === $key; ?>
                        <div class="theme-option <?= $isActive ? 'active' : '' ?>" onclick="selectTheme('<?= $key ?>', this)">
                            <div class="color-circle" style="background: <?= $t['couleur'] ?>;"></div><span><?= $t['nom'] ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="app-card">
                <div class="app-card-header"><h2>Police d'écriture</h2></div>
                <div class="theme-grid">
                    <?php foreach ($fonts as $key => $nom): $isActive = ($resto['font_family'] ?? 'Plus Jakarta Sans') === $key; ?>
                        <div class="theme-option <?= $isActive ? 'active' : '' ?>" onclick="selectFont('<?= $key ?>', this)" style="font-family: '<?= $key ?>', sans-serif;">
                            <span style="font-size:1.15rem; font-weight:800;">Aa</span><span><?= $nom ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <script>
                async function selectTheme(theme, el) { el.parentElement.querySelectorAll('.theme-option').forEach(e => e.classList.remove('active')); el.classList.add('active'); const fd = new FormData(); fd.append('theme', theme); await fetch('../actions/update_theme.php', { method: 'POST', body: fd }); }
                async function selectFont(font, el) { el.parentElement.querySelectorAll('.theme-option').forEach(e => e.classList.remove('active')); el.classList.add('active'); const fd = new FormData(); fd.append('font_family', font); await fetch('../actions/update_font.php', { method: 'POST', body: fd }); }
            </script>
        <?php endif; ?>


        <!-- ========================================== -->
        <!-- VUE 4 : QR CODE                            -->
        <!-- ========================================== -->
        <?php if ($tab === 'qrcode'): ?>
            <div class="app-card" style="text-align:center;">
                <div class="app-card-header"><h2>Votre QR Code</h2><p>Prêt à imprimer pour vos tables.</p></div>
                <div class="qr-preview-wrap">
                    <div id="qr-export-zone" class="qr-card-export">
                        <svg class="qr-bg" xmlns="http://www.w3.org/2000/svg" width="300" height="640" viewBox="0 0 300 640"><defs><pattern id="qrDots" x="0" y="0" width="14" height="14" patternUnits="userSpaceOnUse"><circle cx="7" cy="7" r="1.2" fill="#cfcfd4"/></pattern></defs><rect width="300" height="640" fill="#fafafa"/><rect width="300" height="640" fill="url(#qrDots)"/></svg>
                        <div class="qr-inner">
                            <div class="qr-orn"><span class="qr-orn-line"></span><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#18181b" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"/></svg><span class="qr-orn-line"></span></div>
                            <h3><?= htmlspecialchars($resto['nom']) ?></h3>
                            <div class="qr-banner"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><path d="M7 12h10"/></svg><span>Scannez pour voir le menu</span></div>
                            <div class="qr-frame">
                                <span class="qr-c qr-c-tl"></span><span class="qr-c qr-c-tr"></span><span class="qr-c qr-c-bl"></span><span class="qr-c qr-c-br"></span>
                                <div id="qr-container" style="width: 240px; height: 240px; margin: 0 auto;"></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="qr-actions-row" style="flex-wrap: wrap;">
                    <a href="<?= htmlspecialchars($menu_url . '&preview=1') ?>" target="_blank" class="btn-outline-card">Voir le menu</a>
                    <button type="button" id="download-png-btn" class="btn-primary">Télécharger PNG</button>
                    <button type="button" id="download-pdf-btn" class="btn-primary">Télécharger PDF</button>
                    <button type="button" id="download-a4-btn" class="btn-primary">Télécharger A4 (9 exemplaires)</button>
                </div>
                <p style="margin: 0.9rem 0 0; font-size: 0.85rem;"><a href="#" id="download-qr-only-btn" style="color: var(--text-gray); text-decoration: underline;">Télécharger seulement le QR code (PNG, sans le cadre)</a></p>
            </div>
            <script>
                document.addEventListener("turbo:load", function () {
                    const qrContainer = document.getElementById("qr-container");
                    if (!qrContainer) return;
                    const menuUrl = "<?= htmlspecialchars($menu_url) ?>";
                    const logoUrl = "<?= !empty($resto['logo_url']) ? htmlspecialchars($resto['logo_url']) : '' ?>";

                    function styleQrCanvas() {
                        const canvas = qrContainer.querySelector('canvas');
                        if (canvas) { canvas.style.width = '240px'; canvas.style.height = '240px'; }
                    }

                    function initQr() {
                    qrContainer.innerHTML = '';
                    const qrOptionsBase = {
                        width: 600, height: 600, data: menuUrl, margin: 10,
                        qrOptions: { typeNumber: 0, mode: "Byte", errorCorrectionLevel: "H" },
                        imageOptions: { hideBackgroundDots: true, imageSize: 0.4, margin: 4, crossOrigin: "anonymous" },
                        dotsOptions: { color: "#18181b", type: "rounded" }, backgroundOptions: { color: "#ffffff" },
                        cornersSquareOptions: { color: "#c2410c", type: "extra-rounded" }, cornersDotOptions: { color: "#c2410c", type: "dot" }
                    };
                    const qrCode = new QRCodeStyling(Object.assign({}, qrOptionsBase, { image: logoUrl }));
                    const appendResult = qrCode.append(qrContainer);
                    if (appendResult && typeof appendResult.catch === 'function') {
                        appendResult.catch(function () {
                            if (!logoUrl) return;
                            qrContainer.innerHTML = '';
                            const fallbackQr = new QRCodeStyling(Object.assign({}, qrOptionsBase, { image: '' }));
                            fallbackQr.append(qrContainer);
                            styleQrCanvas();
                        });
                    }
                    styleQrCanvas();
                    const safeName = '<?= preg_replace('/[^a-zA-Z0-9]/', '_', $resto['nom']) ?>';
                    const restoNom = <?= json_encode($resto['nom'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
                    const restoSlug = <?= json_encode($resto['slug'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

                    // PDF A4 : 9 exemplaires sur une feuille, traits de découpe
                    // (réutilise l'image du QR déjà rendu dans l'aperçu, logo inclus).
                    const a4Btn = document.getElementById("download-a4-btn");
                    if (a4Btn) {
                        a4Btn.onclick = function () {
                            if (typeof html2pdf === 'undefined' || !window.FennecQR) { alert('Chargement en cours, réessayez dans un instant.'); return; }
                            const canvas = qrContainer.querySelector('canvas');
                            if (!canvas) { alert('Le QR code n\'est pas encore prêt, réessayez dans un instant.'); return; }
                            FennecQR.exportA4Pdf({
                                nom: restoNom, slug: restoSlug,
                                qrDataUrl: canvas.toDataURL('image/png'),
                                filename: 'QR_Menu_' + safeName + '_A4x9.pdf'
                            }, trackQrDownload);
                        };
                    }
                    const trackQrDownload = function () {
                        try { navigator.sendBeacon('../actions/track_qr_download.php'); } catch (e) {}
                    };

                    // Enregistre un fichier (sur iPhone : feuille de partage « Enregistrer l'image »)
                    function saveBlob(blob, filename) {
                        trackQrDownload();
                        const file = new File([blob], filename, { type: blob.type });
                        if (/iPhone|iPad|iPod/i.test(navigator.userAgent) && navigator.canShare && navigator.canShare({ files: [file] })) {
                            navigator.share({ files: [file] }).catch(function () {});
                            return;
                        }
                        const url = URL.createObjectURL(blob);
                        const a = document.createElement('a');
                        a.href = url; a.download = filename;
                        document.body.appendChild(a); a.click(); a.remove();
                        setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
                    }

                    // PNG haute définition de la carte complète
                    const pngBtn = document.getElementById("download-png-btn");
                    if (pngBtn) {
                        pngBtn.onclick = function () {
                            if (typeof html2pdf === 'undefined') { alert('Chargement en cours, réessayez dans un instant.'); return; }
                            const element = document.getElementById("qr-export-zone");
                            setTimeout(function () {
                                html2pdf().set({
                                    margin: 0,
                                    html2canvas: { scale: 4, useCORS: true, backgroundColor: '#ffffff', scrollX: 0, scrollY: 0 },
                                    jsPDF: { unit: 'px', format: [element.offsetWidth, element.offsetHeight], orientation: 'portrait' }
                                }).from(element).toCanvas().get('canvas').then(function (canvas) {
                                    canvas.toBlob(function (blob) { saveBlob(blob, 'QR_Menu_' + safeName + '.png'); }, 'image/png');
                                });
                            }, 100);
                        };
                    }

                    // QR code seul (utile pour l'intégrer dans un autre visuel)
                    const qrOnlyBtn = document.getElementById("download-qr-only-btn");
                    if (qrOnlyBtn) {
                        qrOnlyBtn.onclick = function (e) {
                            e.preventDefault();
                            trackQrDownload();
                            qrCode.download({ name: 'QR_seul_' + safeName, extension: 'png' });
                        };
                    }

                    const dlBtn = document.getElementById("download-pdf-btn");
                    if (dlBtn) {
                        dlBtn.onclick = function () {
                            if (typeof html2pdf === 'undefined') { alert('Chargement en cours, réessayez dans un instant.'); return; }
                            trackQrDownload();
                            const element = document.getElementById("qr-export-zone");
                            setTimeout(() => {
                                html2pdf().set({
                                    margin: 0, filename: 'QR_Menu_<?= preg_replace('/[^a-zA-Z0-9]/', '_', $resto['nom']) ?>.pdf',
                                    image: { type: 'jpeg', quality: 1 },
                                    html2canvas: { scale: 3, useCORS: true, letterRendering: true, scrollX: 0, scrollY: 0 },
                                    jsPDF: { unit: 'px', format: [element.offsetWidth, element.offsetHeight], orientation: 'portrait' }
                                }).from(element).save();
                            }, 100);
                        };
                    }
                    }

                    let qrLibAttempts = 0;
                    function waitForQrLib() {
                        if (typeof QRCodeStyling !== 'undefined') { initQr(); return; }
                        qrLibAttempts++;
                        if (qrLibAttempts > 100) {
                            qrContainer.innerHTML = '<p style="font-size:0.85rem;color:var(--text-gray);padding:1rem;">Le QR code n\'a pas pu être chargé. Veuillez recharger la page.</p>';
                            return;
                        }
                        setTimeout(waitForQrLib, 50);
                    }
                    waitForQrLib();
                });
            </script>
        <?php endif; ?>


        <!-- ========================================== -->
        <!-- VUE 5 : SÉCURITÉ                           -->
        <!-- ========================================== -->
        <?php if ($tab === 'securite'): ?>
            <?php if (isset($_GET['error'])): ?><div class="feedback-banner feedback-danger"><?php if ($_GET['error'] === 'wrong_password') echo "Mot de passe actuel incorrect."; if ($_GET['error'] === 'email_taken') echo "Email déjà utilisé."; if ($_GET['error'] === 'mismatch') echo "Mots de passe différents."; if ($_GET['error'] === 'short') echo "Mot de passe trop court (6 car. min)."; ?></div><?php endif; ?>
            <?php if (isset($_GET['success']) && ($_GET['success'] === 'email' || $_GET['success'] === 'password')): ?><div class="feedback-banner feedback-success"><?= $_GET['success'] === 'email' ? "Email mis à jour." : "Mot de passe mis à jour." ?></div><?php endif; ?>

            <div class="app-card">
                <div class="app-card-header"><h2>Adresse email</h2></div>
                <form action="../actions/update_email.php" method="POST" class="stack-form">
                    <input type="email" name="new_email" placeholder="Nouvel email" required class="form-control" value="<?= htmlspecialchars($user_email) ?>">
                    <div class="password-wrapper">
                        <input type="password" name="current_password" id="pass-email" placeholder="Mot de passe actuel" required class="form-control">
                        <button type="button" class="toggle-password" onclick="togglePassword('pass-email', this)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg></button>
                    </div>
                    <button type="submit" class="btn-primary">Mettre à jour</button>
                </form>
            </div>

            <div class="app-card">
                <div class="app-card-header"><h2>Mot de passe</h2></div>
                <form action="../actions/update_password.php" method="POST" class="stack-form">
                    <div class="password-wrapper"><input type="password" name="current_password" id="pass-actuel" placeholder="Mot de passe actuel" required class="form-control"><button type="button" class="toggle-password" onclick="togglePassword('pass-actuel', this)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div>
                    <div class="password-wrapper"><input type="password" name="new_password" id="pass-new" placeholder="Nouveau mot de passe" required class="form-control"><button type="button" class="toggle-password" onclick="togglePassword('pass-new', this)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div>
                    <div class="password-wrapper"><input type="password" name="confirm_password" id="pass-conf" placeholder="Confirmer" required class="form-control"><button type="button" class="toggle-password" onclick="togglePassword('pass-conf', this)"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg></button></div>
                    <button type="submit" class="btn-primary">Mettre à jour</button>
                </form>
            </div>
            <script>
                function togglePassword(id, el) {
                    const input = document.getElementById(id);
                    if (input.type === "password") { input.type = "text"; el.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>'; } 
                    else { input.type = "password"; el.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>'; }
                }
            </script>
        <?php endif; ?>


        <!-- ========================================== -->
        <!-- VUE 6 : GUIDE D'UTILISATION                -->
        <!-- ========================================== -->
        <?php if ($tab === 'guide'): ?>
            <div class="app-card">
                <div class="app-card-header">
                    <h2>Bienvenue sur FenneTech !</h2>
                    <p>Voici comment gérer votre restaurant en quelques étapes simples.</p>
                </div>

                <!-- ÉTAPE 1 -->
                <div class="guide-step">
                    <div class="guide-icon"><i class="fa-solid fa-utensils"></i></div>
                    <div>
                        <h3>1. Créer votre carte</h3>
                        <p>Allez dans l'onglet <strong>Gérer le Menu</strong>. Cliquez sur <strong>+ Catégorie</strong>, puis sur <strong>+ Plat</strong> pour ajouter vos produits, photos et prix.</p>
                    </div>
                </div>

                <!-- ÉTAPE 2 -->
                <div class="guide-step">
                    <div class="guide-icon"><i class="fa-solid fa-palette"></i></div>
                    <div>
                        <h3>2. Personnaliser votre menu</h3>
                        <p>Dans l'onglet <strong>Paramètres > Apparence</strong>, ajoutez votre logo et choisissez un thème de couleur qui correspond à votre restaurant.</p>
                    </div>
                </div>

                <!-- ÉTAPE 3 -->
                <div class="guide-step">
                    <div class="guide-icon"><i class="fa-solid fa-qrcode"></i></div>
                    <div>
                        <h3>3. Imprimer votre QR Code</h3>
                        <p>Dans <strong>Paramètres > QR Code</strong>, téléchargez votre QR Code en PDF. Placez-le sur vos tables. Vos clients le scannent et voient votre menu instantanément !</p>
                    </div>
                </div>

                <!-- ÉTAPE 4 -->
                <div class="guide-step">
                    <div class="guide-icon"><i class="fa-solid fa-chart-line"></i></div>
                    <div>
                        <h3>4. Suivre vos performances</h3>
                        <p>Allez dans l'onglet <strong>Statistiques</strong> pour voir combien de personnes ont scanné votre menu aujourd'hui et cette semaine.</p>
                    </div>
                </div>

                <!-- ÉTAPE 5 : PAIEMENT -->
                <div class="guide-step">
                    <div class="guide-icon" style="background: #e0f2fe; color: #0284c7;"><i class="fa-solid fa-credit-card"></i></div>
                    <div>
                        <h3>5. Gérer votre abonnement</h3>
                        <p>Rendez-vous dans l'onglet <strong>Abonnement</strong> pour renouveler votre formule. Deux options s'offrent à vous :</p>
                        <ul style="margin-top: 0.5rem; margin-left: 1.2rem; font-size: 0.9rem; color: var(--text-gray); line-height: 1.6;">
                            <li><strong>Carte CIB / Edahabia</strong> : Paiement en ligne sécurisé via Chargily. L'activation est <strong>immédiate</strong>.</li>
                            <li><strong>CCP / BaridiMob</strong> : Effectuez un virement sur notre compte, puis uploadez la capture d'écran ou la photo du reçu. Un administrateur validera votre paiement manuellement.</li>
                        </ul>
                    </div>
                </div>

                <!-- ÉTAPE 6 : INSTALLATION PWA -->
                <style>
                    .pwa-guide-btn { display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; width: 100%; max-width: 340px; margin-top: 0.9rem; background: var(--brand-color); color: #fff; border: none; border-radius: 0.85rem; padding: 0.85rem 1.2rem; min-height: 48px; font-weight: 800; font-size: 0.95rem; cursor: pointer; transition: background 0.2s, transform 0.1s; }
                    .pwa-guide-btn:hover { background: var(--brand-hover); }
                    .pwa-guide-btn:active { transform: scale(0.98); }
                    .pwa-guide-btn:disabled { background: #16a34a; cursor: default; transform: none; }
                    .pwa-guide-status { margin: 0.6rem 0 0; font-size: 0.82rem; line-height: 1.5; padding: 0.55rem 0.75rem; border-radius: 0.6rem; background: var(--surface-muted); color: var(--text-gray); border: 1px solid var(--border-light); }
                    .pwa-guide-status.ok { background: rgba(34, 197, 94, 0.15); color: #16a34a; border-color: transparent; }
                    .pwa-manual-title { display: block; margin: 1.25rem 0 0.2rem; font-size: 0.9rem; color: var(--text-dark); }
                    .pwa-manual-sub { margin: 0 0 0.6rem; font-size: 0.8rem; color: var(--text-gray); }
                    .pwa-method { background: var(--surface-muted); padding: 0.75rem; border-radius: 0.5rem; border: 1px solid var(--border-light); }
                    .pwa-method strong.pwa-method-title { font-size: 0.85rem; color: var(--text-dark); display: flex; align-items: center; gap: 0.4rem; margin-bottom: 0.4rem; }
                    .pwa-method ol { margin: 0; padding-left: 1.2rem; font-size: 0.82rem; color: var(--text-gray); line-height: 1.6; }
                    .pwa-tip { margin-top: 0.75rem; font-size: 0.8rem; color: var(--text-gray); line-height: 1.5; }
                </style>
                <div class="guide-step" id="pwa-guide">
                    <div class="guide-icon" style="background: #f3e8ff; color: #7e22ce;"><i class="fa-solid fa-mobile-screen-button"></i></div>
                    <div style="min-width: 0; flex: 1;">
                        <h3>6. Installer l'application sur votre téléphone</h3>
                        <p>Installez FenneTech sur votre écran d'accueil : elle s'ouvre en plein écran, comme une vraie application, et vous y accédez en un clic.</p>

                        <button type="button" id="pwa-guide-btn" class="pwa-guide-btn">
                            <i class="fa-solid fa-download" id="pwa-guide-icon"></i> <span id="pwa-guide-label">Installer l'application</span>
                        </button>
                        <p id="pwa-guide-status" class="pwa-guide-status" hidden></p>

                        <div id="pwa-manual">
                            <strong class="pwa-manual-title">Le bouton ne fonctionne pas ? Utilisez la méthode classique</strong>
                            <p class="pwa-manual-sub">Suivez les étapes de votre téléphone :</p>

                            <div style="display: flex; flex-direction: column; gap: 0.75rem;">
                                <!-- Android -->
                                <div class="pwa-method">
                                    <strong class="pwa-method-title"><i class="fa-brands fa-android" style="color: #3ddc84;"></i> Sur Android (Chrome)</strong>
                                    <ol>
                                        <li>Ouvrez ce site dans <strong>Chrome</strong>.</li>
                                        <li>Appuyez sur les <strong>3 petits points ⋮</strong> en haut à droite.</li>
                                        <li>Choisissez <strong>« Installer l'application »</strong> (ou <strong>« Installer et créer un raccourci »</strong> / <strong>« Ajouter à l'écran d'accueil »</strong>), puis confirmez.</li>
                                    </ol>
                                </div>

                                <!-- iPhone -->
                                <div class="pwa-method">
                                    <strong class="pwa-method-title"><i class="fa-brands fa-apple" style="color: #555;"></i> Sur iPhone (Safari uniquement)</strong>
                                    <ol>
                                        <li>Ouvrez ce site dans <strong>Safari</strong>.</li>
                                        <li>Appuyez sur le bouton <strong>Partager</strong> (le carré avec une flèche vers le haut).</li>
                                        <li>Faites défiler et choisissez <strong>« Sur l'écran d'accueil »</strong>, puis <strong>« Ajouter »</strong>.</li>
                                    </ol>
                                </div>
                            </div>

                            <p class="pwa-tip"><i class="fa-solid fa-lightbulb" style="color: #f59e0b;"></i> Si l'option n'apparaît pas, ouvrez le site directement dans Chrome ou Safari (et non dans le navigateur intégré de WhatsApp, Facebook ou Instagram), puis rechargez la page.</p>
                        </div>
                    </div>
                </div>
                <script>
                    (function () {
                        var btn = document.getElementById('pwa-guide-btn');
                        if (!btn) return;
                        var label = document.getElementById('pwa-guide-label');
                        var icon = document.getElementById('pwa-guide-icon');
                        var status = document.getElementById('pwa-guide-status');
                        var isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
                        var isIOS = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

                        function showStatus(msg, type) {
                            status.textContent = msg;
                            status.className = 'pwa-guide-status' + (type ? ' ' + type : '');
                            status.hidden = false;
                        }
                        function setInstalled() {
                            btn.disabled = true;
                            label.textContent = 'Application installée';
                            icon.className = 'fa-solid fa-circle-check';
                        }

                        if (isStandalone) {
                            setInstalled();
                            showStatus("Vous utilisez déjà l'application installée.", 'ok');
                            return;
                        }

                        btn.addEventListener('click', function () {
                            var promptEvent = window.deferredPrompt;
                            if (promptEvent) {
                                promptEvent.prompt();
                                promptEvent.userChoice.then(function (choice) {
                                    window.deferredPrompt = null;
                                    if (choice && choice.outcome === 'accepted') {
                                        setInstalled();
                                        showStatus("Installation lancée ! Retrouvez FenneTech sur votre écran d'accueil.", 'ok');
                                    } else {
                                        showStatus("Installation annulée. Vous pouvez réessayer quand vous voulez.");
                                    }
                                });
                                return;
                            }
                            if (isIOS) {
                                showStatus("Sur iPhone, Apple n'autorise pas l'installation automatique : suivez la méthode « iPhone (Safari) » ci-dessous.");
                            } else {
                                showStatus("Votre navigateur n'a pas proposé l'installation automatique : suivez la méthode classique ci-dessous.");
                            }
                            var manual = document.getElementById('pwa-manual');
                            if (manual) manual.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        });

                        if (window.__pwaGuideInstalled) window.removeEventListener('appinstalled', window.__pwaGuideInstalled);
                        window.__pwaGuideInstalled = setInstalled;
                        window.addEventListener('appinstalled', setInstalled);
                    })();
                </script>

                <?php
                $stmtCats = $pdo->prepare("SELECT id, nom FROM categories WHERE restaurant_id = ? ORDER BY ordre ASC");
                $stmtCats->execute([$resto_id]);
                $import_categories = $stmtCats->fetchAll();
                ?>
                <div style="margin-top: 1.5rem; padding: 1rem; border: 1px solid var(--border-light); border-radius: 1rem; background: var(--surface-muted);">
                    <h3 style="margin:0 0 0.35rem; font-size:1rem; color:var(--text-dark);"><i class="fa-solid fa-file-import" style="color:var(--brand-color); margin-right:0.4rem;"></i>Importer votre menu</h3>
                    <p style="font-size:0.85rem; color:var(--text-gray); margin:0 0 0.85rem; line-height:1.5;">Vous avez déjà votre menu sur papier ou dans un fichier ? Collez-le ou importez un CSV, on vous montre un aperçu avant d’ajouter.</p>
                    <button type="button" class="btn-primary" onclick="openImportModal()" style="min-height:48px;">
                        <i class="fa-solid fa-file-import"></i> Importer mon menu (texte/CSV)
                    </button>
                </div>

                <div style="margin-top: 1.5rem; text-align: center;">
                    <p style="font-size:0.9rem; line-height:1.5; margin:0 0 0.75rem;">
                        <strong>Besoin d'aide, d'un menu inséré pour vous ou d'une modification ?</strong><br>
                        Écrivez-nous sur WhatsApp (le plus rapide) ou en DM sur Instagram.
                    </p>
                    <div style="display:flex; flex-wrap:wrap; justify-content:center; gap:0.5rem;">
                        <a href="<?= htmlspecialchars($wa_menu_change_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="display:inline-flex; align-items:center; gap:0.5rem; background:#25D366; color:#fff; font-weight:700; font-size:0.9rem; padding:0.65rem 1.1rem; border-radius:0.7rem; text-decoration:none;">
                            <i class="fa-brands fa-whatsapp" style="font-size:1.1rem;"></i> WhatsApp : nous écrire
                        </a>
                        <a href="<?= htmlspecialchars($insta_dm_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="display:inline-flex; align-items:center; gap:0.5rem; background:linear-gradient(45deg,#f5a623,#e6683c,#dc2743,#cc2366,#bc1888); color:#fff; font-weight:700; font-size:0.9rem; padding:0.65rem 1.1rem; border-radius:0.7rem; text-decoration:none;">
                            <i class="fa-brands fa-instagram" style="font-size:1.1rem;"></i> Instagram @fennetech_
                        </a>
                    </div>
                    <p style="font-size:0.78rem; color:var(--text-gray); margin:0.6rem 0 0;">
                        Sur Instagram, indiquez en DM le nom de votre établissement et joignez les photos de votre menu.
                    </p>
                </div>
            </div>
        <?php endif; ?>


        <!-- ========================================== -->
        <!-- VUE 7 : BOÎTE À IDÉES                      -->
        <!-- ========================================== -->
        <?php if ($tab === 'suggestions'): ?>
            <div class="app-card">
                <div class="app-card-header"><h2>Boîte à idées</h2><p>Une fonctionnalité vous manque ? Écrivez-nous.</p></div>
                <?php if (isset($_GET['error']) && $_GET['error'] === 'limit_reached'): ?><div class="feedback-banner feedback-danger">Limite de 3 suggestions par 24h atteinte.</div><?php endif; ?>
                <form action="../actions/save_suggestion.php" method="POST" class="stack-form">
                    <textarea name="message" class="form-control" placeholder="Ex. : Ajouter des suppléments..." required maxlength="500"></textarea>
                    <button type="submit" class="btn-primary">Envoyer ma suggestion</button>
                </form>
            </div>
        <?php endif; ?>

    </main>

    <?php
    if (!isset($import_categories)) {
        $stmtCats = $pdo->prepare("SELECT id, nom FROM categories WHERE restaurant_id = ? ORDER BY ordre ASC");
        $stmtCats->execute([$resto_id]);
        $import_categories = $stmtCats->fetchAll();
    }
    ?>
    <!-- MODAL : IMPORT MENU -->
    <div id="import-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box" style="max-width: 36rem; text-align:left;">
            <div class="sheet-handle"></div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem; gap:0.75rem;">
                <div>
                    <h2 class="modal-title" style="margin:0;">Importer mon menu</h2>
                    <p style="margin:0.25rem 0 0; font-size:0.85rem; color:var(--text-gray);">Collez votre liste de plats, on vous montre un aperçu avant d’ajouter.</p>
                </div>
                <button type="button" onclick="closeImportModal()" aria-label="Fermer" style="background:var(--surface-muted); border:none; width:44px; height:44px; border-radius:50%; font-size:1.4rem; cursor:pointer; color:var(--text-gray); flex-shrink:0;">&times;</button>
            </div>

            <div id="importStep1">
                <div class="field-group" style="margin-bottom:0.9rem;">
                    <label class="field-label" for="importCategory">Catégorie (où ajouter les plats)</label>
                    <select id="importCategory" class="form-control">
                        <option value="">Choisir une catégorie…</option>
                        <?php foreach (($import_categories ?? []) as $cat): ?>
                            <option value="<?= (int)$cat['id'] ?>"><?= htmlspecialchars($cat['nom']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p style="font-size:0.75rem; color:var(--text-gray); margin-top:0.35rem;">Si vous ne choisissez pas, les plats seront ajoutés dans la première catégorie (ou “Menu importé”).</p>
                </div>

                <div class="field-group" style="margin-bottom:0.9rem;">
                    <label class="field-label" for="importText">Votre menu (une ligne par plat)</label>
                    <textarea id="importText" rows="7" class="form-control" placeholder="Pizza Margherita | 800 | Tomate, mozzarella
Burger Classic | 1200 | Steak, salade, fromage
Coca Cola | 150"></textarea>
                    <p style="font-size:0.75rem; color:var(--text-gray); margin-top:0.35rem;">Format : <strong>Nom | Prix | Description</strong> (la description est optionnelle).</p>
                </div>

                <div class="field-group" style="margin-bottom:1rem;">
                    <label class="field-label" for="importFile">Ou choisir un fichier CSV</label>
                    <input type="file" id="importFile" accept=".csv,text/csv,.txt" class="form-control file-input-styled">
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn-cancel" onclick="closeImportModal()">Annuler</button>
                    <button type="button" class="btn-confirm" style="background:var(--brand-color);" id="importPreviewBtn" onclick="previewImport()"><i class="fa-solid fa-eye"></i> Voir l’aperçu</button>
                </div>
            </div>

            <div id="importStep2" style="display:none;">
                <div id="importPreviewSummary" style="font-size:0.92rem; font-weight:700; margin-bottom:0.75rem;"></div>
                <div id="importPreviewErrors" style="display:none; margin-bottom:0.75rem; padding:0.75rem; border-radius:0.75rem; background:#fff7ed; color:#9a3412; font-size:0.82rem;"></div>
                <div id="importPreviewList" style="max-height:280px; overflow:auto; border:1px solid var(--border-light); border-radius:0.75rem; background:var(--surface-muted);"></div>
                <div class="modal-actions" style="margin-top:1rem;">
                    <button type="button" class="btn-cancel" onclick="backToImportStep1()">Retour</button>
                    <button type="button" class="btn-confirm" style="background:var(--brand-color);" id="importConfirmBtn" onclick="confirmImport()"><i class="fa-solid fa-file-import"></i> Tout ajouter</button>
                </div>
            </div>
        </div>
    </div>

    <!-- MODALE DE CONFIRMATION : SUPPRESSION DU LOGO -->
    <div id="delete-logo-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box">
            <div class="sheet-handle"></div>
            <div class="modal-icon" style="background: #fee2e2; color: #ef4444;"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg></div>
            <h2 class="modal-title">Supprimer le logo ?</h2>
            <p class="modal-message">Cette action supprimera définitivement votre logo.</p>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="document.getElementById('delete-logo-modal').classList.remove('active')">Annuler</button>
                <button type="button" class="btn-confirm" onclick="document.getElementById('delete-logo-form').submit()">Oui, supprimer</button>
            </div>
        </div>
    </div>
    
    <script>
        function openDeleteLogoModal() { document.getElementById('delete-logo-modal').classList.add('active'); }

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

        // Import menu (modal)
        function showToast(message) {
            let toast = document.getElementById('toast');
            if (!toast) {
                toast = document.createElement('div');
                toast.id = 'toast';
                toast.className = 'toast';
                document.body.appendChild(toast);
            }
            toast.textContent = message;
            toast.classList.add('show');
            clearTimeout(window._toastTimer);
            window._toastTimer = setTimeout(() => toast.classList.remove('show'), 2500);
        }
        function escapeHtml(str) {
            return String(str ?? '').replace(/[&<>"']/g, function(c) {
                return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
            });
        }
        let _importPreviewItems = [];
        let _importPreviewErrors = [];
        function openImportModal() {
            const modal = document.getElementById('import-modal');
            if (!modal) return;
            backToImportStep1();
            const txt = document.getElementById('importText');
            const file = document.getElementById('importFile');
            if (txt) txt.value = '';
            if (file) file.value = '';
            modal.classList.add('active');
        }
        function closeImportModal() {
            const modal = document.getElementById('import-modal');
            if (modal) modal.classList.remove('active');
        }
        function backToImportStep1() {
            document.getElementById('importStep1').style.display = '';
            document.getElementById('importStep2').style.display = 'none';
            _importPreviewItems = [];
            _importPreviewErrors = [];
        }
        const _importModal = document.getElementById('import-modal');
        if (_importModal) _importModal.addEventListener('click', function(e) { if (e.target === this) closeImportModal(); });
        function readImportRaw() {
            const txt = (document.getElementById('importText').value || '').trim();
            const fileInput = document.getElementById('importFile');
            const file = fileInput && fileInput.files ? fileInput.files[0] : null;
            return new Promise((resolve) => {
                if (file) {
                    const reader = new FileReader();
                    reader.onload = () => resolve(String(reader.result || ''));
                    reader.onerror = () => resolve(txt);
                    reader.readAsText(file);
                } else {
                    resolve(txt);
                }
            });
        }
        async function previewImport() {
            const btn = document.getElementById('importPreviewBtn');
            if (btn) btn.disabled = true;
            try {
                const raw = await readImportRaw();
                if (!raw.trim()) { showToast('Collez votre menu ou choisissez un fichier CSV.'); return; }
                const fd = new FormData();
                fd.append('action', 'preview');
                fd.append('data', raw);
                const res = await fetch('../actions/import_menu.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) { showToast(data.message || 'Erreur : aperçu impossible.'); return; }
                _importPreviewItems = Array.isArray(data.items) ? data.items : [];
                _importPreviewErrors = Array.isArray(data.errors) ? data.errors : [];
                const summary = document.getElementById('importPreviewSummary');
                const errorsBox = document.getElementById('importPreviewErrors');
                const list = document.getElementById('importPreviewList');
                if (summary) summary.textContent = _importPreviewItems.length + ' plat(s) prêt(s) à être ajouté(s).';
                if (errorsBox) {
                    if (_importPreviewErrors.length) {
                        errorsBox.style.display = '';
                        errorsBox.innerHTML = '<strong>À vérifier :</strong><br>' + _importPreviewErrors.map(e => escapeHtml(e)).join('<br>');
                    } else {
                        errorsBox.style.display = 'none';
                        errorsBox.innerHTML = '';
                    }
                }
                if (list) {
                    if (_importPreviewItems.length === 0) {
                        list.innerHTML = '<div style="padding:1rem; color:var(--text-gray);">Aucun plat valide trouvé.</div>';
                    } else {
                        list.innerHTML = _importPreviewItems.map(it => (
                            '<div style="display:flex; justify-content:space-between; gap:0.75rem; padding:0.7rem 0.85rem; border-bottom:1px solid var(--border-light);">' +
                                '<div style="min-width:0;"><div style="font-weight:700; color:var(--text-dark);">' + escapeHtml(it.nom) + '</div>' +
                                (it.description ? '<div style="font-size:0.78rem; color:var(--text-gray); margin-top:0.15rem;">' + escapeHtml(it.description) + '</div>' : '') +
                                '</div>' +
                                '<div style="font-weight:800; color:var(--brand-color); white-space:nowrap;">' + Number(it.prix) + ' DA</div>' +
                            '</div>'
                        )).join('');
                    }
                }
                document.getElementById('importStep1').style.display = 'none';
                document.getElementById('importStep2').style.display = '';
            } catch (err) {
                showToast('Erreur réseau : aperçu impossible.');
            } finally {
                if (btn) btn.disabled = false;
            }
        }
        async function confirmImport() {
            if (!_importPreviewItems.length) { showToast('Aucun plat à importer.'); return; }
            const btn = document.getElementById('importConfirmBtn');
            if (btn) btn.disabled = true;
            try {
                const raw = await readImportRaw();
                const cat = document.getElementById('importCategory');
                const fd = new FormData();
                fd.append('action', 'import');
                fd.append('data', raw);
                if (cat && cat.value) fd.append('category_id', cat.value);
                const res = await fetch('../actions/import_menu.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (!data.success) { showToast(data.message || "Erreur : import impossible."); return; }
                showToast((data.imported || 0) + ' plat(s) ajouté(s).');
                closeImportModal();
            } catch (err) {
                showToast('Erreur réseau : import impossible.');
            } finally {
                if (btn) btn.disabled = false;
            }
        }
    </script>
</body>
</html>