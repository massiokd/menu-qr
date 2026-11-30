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

$base_url = "https://menu.fennetech.com";
$menu_url = $base_url . "/menu.php?slug=" . $resto['slug'];

$tab = $_GET['tab'] ?? 'profil';

$themes = [
    'classique'   => ['nom' => 'Classique',    'couleur' => '#c2410c'],
    'minuit'      => ['nom' => 'Minuit',       'couleur' => '#fbbf24'],
    'ocean'       => ['nom' => 'Océan',        'couleur' => '#0284c7'],
    'jardin'      => ['nom' => 'Jardin',       'couleur' => '#059669'],
    'tokyo'       => ['nom' => 'Néo-Tokyo',    'couleur' => '#ef4444'],
    'rustique'    => ['nom' => 'Rustique',     'couleur' => '#92400e'],
    'rose'        => ['nom' => 'Rose Poudré',  'couleur' => '#db2777'],
    'fastfood'    => ['nom' => 'Fast Food',    'couleur' => '#dc2626'],
    'minimaliste' => ['nom' => 'Minimaliste',  'couleur' => '#171717'],
    'royal'       => ['nom' => 'Royal',        'couleur' => '#7e22ce'],
    'toscane'     => ['nom' => 'Toscane',      'couleur' => '#b45309'],
    'hiver'       => ['nom' => 'Hiver',        'couleur' => '#3b82f6']
];

$fonts = [
    'Plus Jakarta Sans' => 'Moderne',
    'Poppins'           => 'Arrondi',
    'Montserrat'        => 'Élégant',
    'Lora'              => 'Classique'
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23c2410c' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><rect x='3' y='3' width='18' height='18' rx='2' ry='2'></rect><path d='M8 8h.01M16 8h.01M8 16h.01M16 16h.01M12 12h.01'></path></svg>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Paramètres — <?= htmlspecialchars($resto['nom']) ?></title>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="apple-touch-icon" href="icons/1apple-touch-icon.png">
    <link rel="stylesheet" href="../assets/css/admin.css">
    <script src="https://cdn.jsdelivr.net/npm/qr-code-styling@1.5.0/lib/qr-code-styling.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/@hotwired/turbo@7.3.0/dist/turbo.es2017-umd.js" data-turbo-track="reload"></script>
</head>
<body data-turbo="true">

    <header class="admin-header">
        <div class="header-brand">
            <span class="header-eyebrow"><?= htmlspecialchars($resto['nom']) ?></span>
            <h1>Paramètres</h1>
        </div>
        <div class="header-actions">
                        <!-- Bouton Mode Sombre -->
            <button type="button" class="theme-toggle-btn" onclick="toggleDarkMode()" title="Activer/Désactiver le mode sombre" id="theme-toggle-btn">
                <!-- L'icône changera automatiquement via le JS -->
            </button>
            <a href="../logout.php" class="btn-logout">Déconnexion</a>
        </div>
    </header>

    <nav class="admin-tabs" aria-label="Navigation principale">
        <a href="accueil.php">Accueil</a>
        <a href="admin.php">Gérer le Menu</a>
        <a href="stats.php">Statistiques</a>
        <a href="settings.php" class="active">Paramètres</a>
        <a href="subscription.php">Abonnement</a>
    </nav>

    <main class="container">

        <div class="settings-nav-pills">
            <a href="?tab=profil" class="settings-pill <?= $tab === 'profil' ? 'active' : '' ?>">Profil</a>
            <a href="?tab=branding" class="settings-pill <?= $tab === 'branding' ? 'active' : '' ?>">Apparence</a>
            <a href="?tab=qrcode" class="settings-pill <?= $tab === 'qrcode' ? 'active' : '' ?>">QR Code</a>
            <a href="?tab=securite" class="settings-pill <?= $tab === 'securite' ? 'active' : '' ?>">Sécurité</a>
            <a href="?tab=suggestions" class="settings-pill <?= $tab === 'suggestions' ? 'active' : '' ?>">Idées</a>
        </div>

        <?php if (isset($_GET['success']) && !in_array($_GET['success'], ['email', 'password', 'suggestion'], true)): ?>
            <div class="feedback-banner feedback-success">Modifications enregistrées.</div>
        <?php endif; ?>

        <?php if (isset($_GET['success']) && $_GET['success'] === 'suggestion'): ?>
            <div class="feedback-banner feedback-success">Merci ! Votre suggestion a bien été envoyée.</div>
        <?php endif; ?>

        <!-- PROFIL -->
        <?php if ($tab === 'profil'): ?>
            <div class="app-card">
                <div class="app-card-header">
                    <h2>Profil de l'établissement</h2>
                    <p>Modifiez vos informations en ouvrant les sections ci-dessous.</p>
                </div>

                <form action="../actions/update_profile.php" method="POST" class="stack-form">
                    
                    <!-- SECTION 1 : INFOS GÉNÉRALES -->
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
                            
                            <!-- TRADUCTIONS RESTAURANT -->
                            <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.5rem; background:var(--surface-muted); padding:0.75rem; border-radius:0.5rem;">
                                <div class="field-group" style="margin-bottom:0;">
                                    <label class="field-label" style="font-size:0.75rem;">Nom (AR)</label>
                                    <input type="text" name="nom_ar" value="<?= htmlspecialchars($resto['nom_ar'] ?? '') ?>" class="form-control" placeholder="الاسم بالعربية">
                                </div>
                                <div class="field-group" style="margin-bottom:0;">
                                    <label class="field-label" style="font-size:0.75rem;">Nom (EN)</label>
                                    <input type="text" name="nom_en" value="<?= htmlspecialchars($resto['nom_en'] ?? '') ?>" class="form-control" placeholder="Name in English">
                                </div>
                                <div class="field-group" style="margin-bottom:0;">
                                    <label class="field-label" style="font-size:0.75rem;">Slogan (AR)</label>
                                    <input type="text" name="slogan_ar" value="<?= htmlspecialchars($resto['slogan_ar'] ?? '') ?>" class="form-control" placeholder="شعار المطعم">
                                </div>
                                <div class="field-group" style="margin-bottom:0;">
                                    <label class="field-label" style="font-size:0.75rem;">Slogan (EN)</label>
                                    <input type="text" name="slogan_en" value="<?= htmlspecialchars($resto['slogan_en'] ?? '') ?>" class="form-control" placeholder="Slogan in English">
                                </div>
                            </div>
                        </div>
                    </details>

                    <!-- SECTION 2 : CONTACT & LOCALISATION -->
                    <details class="form-section">
                        <summary>Contact & Localisation</summary>
                        <div class="section-content">
                            <div class="field-group"><label class="field-label">Téléphone 1</label><input type="tel" name="telephone" value="<?= htmlspecialchars($resto['telephone'] ?? '') ?>" class="form-control"></div>
                            <div class="field-group"><label class="field-label">Téléphone 2 (Optionnel)</label><input type="tel" name="telephone_2" value="<?= htmlspecialchars($resto['telephone_2'] ?? '') ?>" class="form-control"></div>
                            <div class="field-group"><label class="field-label">Téléphone 3 (Optionnel)</label><input type="tel" name="telephone_3" value="<?= htmlspecialchars($resto['telephone_3'] ?? '') ?>" class="form-control"></div>
                            
                            <div class="field-group" style="background:var(--surface-muted); padding:1rem; border-radius:0.5rem; margin-top:0.5rem;">
                                <label class="field-label">Lien Google Maps</label>
                                <p style="font-size:0.75rem; color:var(--text-gray); margin-bottom:0.5rem;">
                                    1. Ouvrez Google Maps.<br>
                                    2. Cherchez votre restaurant.<br>
                                    3. Cliquez sur "Partager" puis "Copier le lien".<br>
                                    4. Collez le lien ici.
                                </p>
                                <input type="url" name="google_maps_url" value="<?= htmlspecialchars($resto['google_maps_url'] ?? '') ?>" class="form-control" placeholder="https://maps.app.goo.gl/...">
                            </div>
                        </div>
                    </details>

                    <!-- SECTION 3 : RÉSEAUX SOCIAUX -->
                    <details class="form-section">
                        <summary>Réseaux Sociaux</summary>
                        <div class="section-content">
                            <div class="field-group"><label class="field-label">Instagram</label><input type="url" name="instagram_url" value="<?= htmlspecialchars($resto['instagram_url'] ?? '') ?>" class="form-control" placeholder="https://instagram.com/..."></div>
                            <div class="field-group"><label class="field-label">Facebook</label><input type="url" name="facebook_url" value="<?= htmlspecialchars($resto['facebook_url'] ?? '') ?>" class="form-control" placeholder="https://facebook.com/..."></div>
                            <div class="field-group"><label class="field-label">TikTok</label><input type="url" name="tiktok_url" value="<?= htmlspecialchars($resto['tiktok_url'] ?? '') ?>" class="form-control" placeholder="https://tiktok.com/@..."></div>
                        </div>
                    </details>

                    <!-- SECTION 4 : HORAIRES -->
                    <details class="form-section">
                        <summary>Horaires d'ouverture</summary>
                        <div class="section-content">
                            <p style="font-size:0.85rem; color:var(--text-gray); margin-bottom:1rem;">
                                Laissez vide si vous ne voulez pas afficher le statut "Ouvert/Fermé". Cochez "Fermé" pour vos jours de repos.
                            </p>
                            
                            <button type="button" onclick="copyMondayHours()" class="btn-secondary-sm" style="margin-bottom:1rem; width:100%;">Copier l'horaire du Lundi sur toute la semaine</button>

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
                                
                                <label class="day-off-label">
                                    <input type="checkbox" name="hours[<?= $key ?>][closed]" value="1" <?= $is_closed ? 'checked' : '' ?> onchange="toggleDayOff('<?= $key ?>', this.checked)"> 
                                    Fermé
                                </label>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </details>

                    <button type="submit" class="btn-primary" style="margin-top:1rem;">Enregistrer toutes les modifications</button>
                </form>
            </div>

            <script>
                function copyMondayHours() {
                    const monOpen = document.getElementById('open-mon').value;
                    const monClose = document.getElementById('close-mon').value;
                    
                    const days = ['tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
                    days.forEach(day => {
                        const openInput = document.getElementById('open-' + day);
                        const closeInput = document.getElementById('close-' + day);
                        if (!openInput.disabled) {
                            openInput.value = monOpen;
                            closeInput.value = monClose;
                        }
                    });
                }

                function toggleDayOff(dayKey, isClosed) {
                    const openInput = document.getElementById('open-' + dayKey);
                    const closeInput = document.getElementById('close-' + dayKey);
                    
                    if (isClosed) {
                        openInput.value = '';
                        closeInput.value = '';
                        openInput.disabled = true;
                        closeInput.disabled = true;
                    } else {
                        openInput.disabled = false;
                        closeInput.disabled = false;
                    }
                }
            </script>
        <?php endif; ?>

        <!-- APPARENCE -->
        <?php if ($tab === 'branding'): ?>
            <div class="app-card">
                <div class="logo-row">
                    <div style="flex: 1;">
                        <div class="app-card-header" style="margin-bottom:0.75rem;">
                            <h2>Logo</h2>
                            <p>Affiché en tête de votre menu client.</p>
                        </div>
                        
                        <!-- Conteneur des boutons d'action -->
                        <div style="display: flex; gap: 0.5rem; flex-wrap: wrap; align-items: center;">
                            
                            <!-- Formulaire d'upload -->
                            <form action="../actions/update_logo.php" method="POST" enctype="multipart/form-data">
                                <label class="btn-upload-pill" style="margin-top:0;">
                                    Changer le logo
                                    <input type="file" name="logo" accept="image/*" style="display:none;" onchange="this.form.submit()">
                                </label>
                            </form>

                            <!-- Formulaire caché de suppression -->
                            <form id="delete-logo-form" action="../actions/delete_logo.php" method="POST" style="display:none;"></form>
                            
                            <!-- Bouton qui ouvre la modale -->
                            <?php if (!empty($resto['logo_url'])): ?>
                                <button type="button" class="btn-delete-pill" onclick="openDeleteLogoModal()">
                                    Supprimer le logo
                                </button>
                            <?php endif; ?>
                            
                        </div>
                    </div>
                    
                    <?php if (!empty($resto['logo_url'])): ?>
                        <img src="<?= htmlspecialchars($resto['logo_url']) ?>" alt="Logo" class="logo-preview-circle">
                    <?php endif; ?>
                </div>
            </div>

            <div class="app-card">
                <div class="app-card-header">
                    <h2>Thème de couleurs</h2>
                    <p>Choisissez l'ambiance visuelle de votre carte.</p>
                </div>
                <div class="theme-grid">
                    <?php foreach ($themes as $key => $t): $isActive = ($resto['theme'] ?? 'classique') === $key; ?>
                        <div class="theme-option <?= $isActive ? 'active' : '' ?>" onclick="selectTheme('<?= $key ?>', this)">
                            <div class="color-circle" style="background: <?= $t['couleur'] ?>;"></div>
                            <span><?= $t['nom'] ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="app-card">
                <div class="app-card-header">
                    <h2>Police d'écriture</h2>
                    <p>Typographie utilisée sur le menu client.</p>
                </div>
                <div class="theme-grid">
                    <?php foreach ($fonts as $key => $nom): $isActive = ($resto['font_family'] ?? 'Plus Jakarta Sans') === $key; ?>
                        <div class="theme-option <?= $isActive ? 'active' : '' ?>" onclick="selectFont('<?= $key ?>', this)" style="font-family: '<?= $key ?>', sans-serif;">
                            <span style="font-size:1.15rem; font-weight:800;">Aa</span>
                            <span><?= $nom ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- QR CODE -->
        <?php if ($tab === 'qrcode'): ?>
            <div class="app-card" style="text-align:center;">
                <div class="app-card-header">
                    <h2>Votre QR Code</h2>
                    <p>Téléchargez la fiche prête à imprimer pour vos tables.</p>
                </div>

                <div class="qr-preview-wrap">
                    <div id="qr-export-zone" class="qr-card-export">
                        <h3><?= htmlspecialchars($resto['nom']) ?></h3>
                        <p>Scannez pour voir le menu</p>
                        <div id="qr-container" style="width: 240px; height: 240px; margin: 0 auto;"></div>
                    </div>
                </div>

                <div class="qr-actions-row">
                    <a href="<?= htmlspecialchars($menu_url) ?>" target="_blank" rel="noopener" class="btn-outline-card">
                        Voir le menu
                    </a>
                    <button type="button" id="download-pdf-btn" class="btn-primary">
                        Télécharger PDF
                    </button>
                </div>
            </div>

            <script>
                document.addEventListener("turbo:load", function () {
                    const qrContainer = document.getElementById("qr-container");
                    if (!qrContainer) return;

                    const menuUrl = "<?= htmlspecialchars($menu_url) ?>";
                    const logoUrl = "<?= !empty($resto['logo_url']) ? htmlspecialchars($resto['logo_url']) : '' ?>";
                    const brandColor = "#c2410c";

                    qrContainer.innerHTML = '';

                    const qrCode = new QRCodeStyling({
                        width: 600,
                        height: 600,
                        data: menuUrl,
                        image: logoUrl,
                        margin: 10,
                        qrOptions: { typeNumber: 0, mode: "Byte", errorCorrectionLevel: "H" },
                        imageOptions: { hideBackgroundDots: true, imageSize: 0.4, margin: 4, crossOrigin: "anonymous" },
                        dotsOptions: { color: "#18181b", type: "rounded" },
                        backgroundOptions: { color: "#ffffff" },
                        cornersSquareOptions: { color: brandColor, type: "extra-rounded" },
                        cornersDotOptions: { color: brandColor, type: "dot" }
                    });

                    qrCode.append(qrContainer);

                    const canvas = qrContainer.querySelector('canvas');
                    if (canvas) {
                        canvas.style.width = '240px';
                        canvas.style.height = '240px';
                    }

                    const dlBtn = document.getElementById("download-pdf-btn");
                    if (dlBtn) {
                        dlBtn.onclick = function () {
                            const element = document.getElementById("qr-export-zone");
                            setTimeout(() => {
                                const width = element.offsetWidth;
                                const height = element.offsetHeight;
                                const opt = {
                                    margin: 0,
                                    filename: 'QR_Menu_<?= preg_replace('/[^a-zA-Z0-9]/', '_', $resto['nom']) ?>.pdf',
                                    image: { type: 'jpeg', quality: 1 },
                                    html2canvas: { scale: 3, useCORS: true, letterRendering: true, scrollX: 0, scrollY: 0 },
                                    jsPDF: { unit: 'px', format: [width, height], orientation: 'portrait' }
                                };
                                html2pdf().set(opt).from(element).save();
                            }, 100);
                        };
                    }
                });
            </script>
        <?php endif; ?>

        <!-- SÉCURITÉ -->
        <?php if ($tab === 'securite'): ?>
            <?php if (isset($_GET['error'])): ?>
                <div class="feedback-banner feedback-danger">
                    <?php
                        if ($_GET['error'] === 'wrong_password') echo "Le mot de passe actuel est incorrect.";
                        if ($_GET['error'] === 'email_taken') echo "Cet email est déjà utilisé.";
                        if ($_GET['error'] === 'mismatch') echo "Les nouveaux mots de passe ne correspondent pas.";
                        if ($_GET['error'] === 'short') echo "Le mot de passe doit contenir au moins 6 caractères.";
                    ?>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['success']) && ($_GET['success'] === 'email' || $_GET['success'] === 'password')): ?>
                <div class="feedback-banner feedback-success">
                    <?= $_GET['success'] === 'email' ? "Adresse email mise à jour." : "Mot de passe mis à jour." ?>
                </div>
            <?php endif; ?>

            <div class="app-card">
                <div class="app-card-header">
                    <h2>Adresse email</h2>
                </div>
                <form action="../actions/update_email.php" method="POST" class="stack-form">
                    <input type="email" name="new_email" placeholder="Nouvel email" required class="form-control" value="<?= htmlspecialchars($user_email) ?>">
                    <div class="password-wrapper">
                        <input type="password" name="current_password" id="pass-email" placeholder="Mot de passe actuel" required class="form-control">
                        <button type="button" class="toggle-password" onclick="togglePassword('pass-email', this)" aria-label="Afficher le mot de passe">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                    <button type="submit" class="btn-primary">Mettre à jour l'email</button>
                </form>
            </div>

            <div class="app-card">
                <div class="app-card-header">
                    <h2>Mot de passe</h2>
                </div>
                <form action="../actions/update_password.php" method="POST" class="stack-form">
                    <div class="password-wrapper">
                        <input type="password" name="current_password" id="pass-actuel" placeholder="Mot de passe actuel" required class="form-control">
                        <button type="button" class="toggle-password" onclick="togglePassword('pass-actuel', this)" aria-label="Afficher le mot de passe">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                    <div class="password-wrapper">
                        <input type="password" name="new_password" id="pass-new" placeholder="Nouveau mot de passe" required class="form-control">
                        <button type="button" class="toggle-password" onclick="togglePassword('pass-new', this)" aria-label="Afficher le mot de passe">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                    <div class="password-wrapper">
                        <input type="password" name="confirm_password" id="pass-conf" placeholder="Confirmer le mot de passe" required class="form-control">
                        <button type="button" class="toggle-password" onclick="togglePassword('pass-conf', this)" aria-label="Afficher le mot de passe">
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                        </button>
                    </div>
                    <button type="submit" class="btn-primary">Mettre à jour le mot de passe</button>
                </form>
            </div>
        <?php endif; ?>

        <!-- SUGGESTIONS -->
        <?php if ($tab === 'suggestions'): ?>
            <div class="app-card">
                <div class="app-card-header">
                    <h2>Boîte à idées</h2>
                    <p>Une fonctionnalité vous manque ? Écrivez-nous directement.</p>
                </div>

                <?php if (isset($_GET['error']) && $_GET['error'] === 'limit_reached'): ?>
                    <div class="feedback-banner feedback-danger">Limite de 3 suggestions par 24h atteinte.</div>
                <?php endif; ?>

                <form action="../actions/save_suggestion.php" method="POST" class="stack-form">
                    <textarea name="message" class="form-control" placeholder="Ex. : Ajouter des suppléments ou variantes sur un plat..." required maxlength="500"></textarea>
                    <button type="submit" class="btn-primary">Envoyer ma suggestion</button>
                </form>
            </div>
        <?php endif; ?>

    </main>

    <!-- MODALE DE CONFIRMATION : SUPPRESSION DU LOGO -->
    <div id="delete-logo-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box">
            <div class="sheet-handle" aria-hidden="true"></div>
            
            <div class="modal-icon" style="background: #fee2e2; color: #ef4444;">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
            </div>
            
            <h2 class="modal-title">Supprimer le logo ?</h2>
            <p class="modal-message">Cette action supprimera votre logo.</p>
            
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeDeleteLogoModal()">Annuler</button>
                <button type="button" class="btn-confirm" onclick="submitDeleteLogo()">Oui, supprimer</button>
            </div>
        </div>
    </div>

    <div id="toast" class="toast" role="status" aria-live="polite">Mis à jour</div>

    <script>
        function showToast(message) {
            const toast = document.getElementById('toast');
            toast.textContent = message;
            toast.classList.add('show');
            clearTimeout(window._toastTimer);
            window._toastTimer = setTimeout(() => toast.classList.remove('show'), 2500);
        }

        async function selectTheme(theme, element) {
            element.parentElement.querySelectorAll('.theme-option').forEach(el => el.classList.remove('active'));
            element.classList.add('active');
            const formData = new FormData();
            formData.append('theme', theme);
            await fetch('../actions/update_theme.php', { method: 'POST', body: formData });
            showToast('Thème mis à jour');
        }

        async function selectFont(font, element) {
            element.parentElement.querySelectorAll('.theme-option').forEach(el => el.classList.remove('active'));
            element.classList.add('active');
            const formData = new FormData();
            formData.append('font_family', font);
            await fetch('../actions/update_font.php', { method: 'POST', body: formData });
            showToast('Police mise à jour');
        }

        function togglePassword(inputId, iconElement) {
            const input = document.getElementById(inputId);
            if (input.type === "password") {
                input.type = "text";
                iconElement.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>';
            } else {
                input.type = "password";
                iconElement.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
            }
        }

        // GESTION DE LA MODALE DE SUPPRESSION DU LOGO
        function openDeleteLogoModal() {
            document.getElementById('delete-logo-modal').classList.add('active');
        }

        function closeDeleteLogoModal() {
            document.getElementById('delete-logo-modal').classList.remove('active');
        }

        function submitDeleteLogo() {
            document.getElementById('delete-logo-form').submit();
        }

        // Fermer la modale si on clique en dehors de la boîte
        document.addEventListener("turbo:load", function () {
            const modal = document.getElementById('delete-logo-modal');
            if (modal) {
                modal.addEventListener('click', function (e) {
                    if (e.target === this) closeDeleteLogoModal();
                });
            }
        });
                function applyTheme() {
            const isDark = localStorage.getItem('admin_theme') === 'dark';
            const btn = document.getElementById('theme-toggle-btn');
            
            if (isDark) {
                document.body.setAttribute('data-mode', 'dark');
                if (btn) {
                    btn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="5"></circle><line x1="12" y1="1" x2="12" y2="3"></line><line x1="12" y1="21" x2="12" y2="23"></line><line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line><line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line><line x1="1" y1="12" x2="3" y2="12"></line><line x1="21" y1="12" x2="23" y2="12"></line><line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line><line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line></svg>'; // Icône Soleil
                }
            } else {
                document.body.removeAttribute('data-mode');
                if (btn) {
                    btn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>'; // Icône Lune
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
            applyTheme();
        }

        // Appliquer le thème au chargement et à chaque navigation Turbo
        document.addEventListener("DOMContentLoaded", applyTheme);
        document.addEventListener("turbo:load", applyTheme);
    </script>
</body>
</html>