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

$days_left = null;
if ($resto['plan'] !== 'lifetime' && !empty($resto['expires_at'])) {
    $days_left = ceil((strtotime($resto['expires_at']) - time()) / 86400);
}

$stmtCat = $pdo->prepare("SELECT * FROM categories WHERE restaurant_id = ? ORDER BY ordre ASC");
$stmtCat->execute([$resto_id]);
$categories = $stmtCat->fetchAll();

$stmtAllItems = $pdo->prepare("
    SELECT items.*, categories.id as cat_id
    FROM items
    JOIN categories ON items.category_id = categories.id
    WHERE categories.restaurant_id = ?
    ORDER BY items.ordre ASC, items.id ASC
");
$stmtAllItems->execute([$resto_id]);
$all_items = $stmtAllItems->fetchAll();

$items_by_category = [];
$total_items = 0;
$items_out_of_stock = 0;

foreach ($all_items as $item) {
    $items_by_category[$item['cat_id']][] = $item;
    $total_items++;
    if (!$item['disponible']) $items_out_of_stock++;
}

if (isset($_GET['cat_id']) && !empty($_GET['cat_id'])) {
    $first_category_id = (int)$_GET['cat_id'];
} else {
    $first_category_id = !empty($categories) ? $categories[0]['id'] : null;
}

$base_url = "https://menu.fennetech.com";
$menu_url = $base_url . "/menu.php?slug=" . ($resto['slug'] ?? '');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23c2410c' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><rect x='3' y='3' width='18' height='18' rx='2' ry='2'></rect><path d='M8 8h.01M16 8h.01M8 16h.01M16 16h.01M12 12h.01'></path></svg>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Gérer le Menu — <?= htmlspecialchars($resto['nom']) ?></title>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#c2410c">
    <link rel="apple-touch-icon" href="icons/1apple-touch-icon.png">
    
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/admin.css">
    
    <script src="https://cdn.jsdelivr.net/npm/@hotwired/turbo@7.3.0/dist/turbo.es2017-umd.js" data-turbo-track="reload"></script>
    <script>
        if (localStorage.getItem('admin_theme') === 'dark') {
            document.documentElement.setAttribute('data-theme', 'dark');
        }
    </script>
</head>
<body data-turbo="true" class="app-shell">

    <!-- HEADER INTELLIGENT (Se cache au scroll) -->
    <header class="admin-header smart-header" id="smartHeader">
        <div class="header-brand">
            <span class="header-eyebrow"><?= htmlspecialchars($resto['nom']) ?></span>
            <h1>Menu</h1>
        </div>
        <div class="header-actions">
            <?php if (isset($_SESSION['impersonated_by'])): ?>
                <a href="../actions/stop_impersonate.php" class="btn-impersonate">Retour Admin</a>
            <?php endif; ?>
            <button type="button" class="theme-toggle-btn" onclick="toggleDarkMode()" id="theme-toggle-btn"></button>
            
            <!-- Bouton Voir le menu (avec texte) -->
            <a href="<?= htmlspecialchars($menu_url) ?>" target="_blank" class="btn-header-action" title="Voir le menu">
                <i class="fa-solid fa-arrow-up-right-from-square"></i> <span>Voir le menu</span>
            </a>
        </div>
    </header>

    <nav class="admin-tabs" aria-label="Navigation principale">
        <a href="accueil.php">Accueil</a>
        <a href="admin.php" class="active">Gérer le Menu</a>
        <a href="stats.php">Statistiques</a>
        <a href="settings.php">Paramètres</a>
        <a href="subscription.php">Abonnement</a>
    </nav>

    <!-- LAYOUT (Une seule colonne centrée) -->
    <div class="app-layout">
        
        <!-- COLONNE PRINCIPALE : GESTION DU MENU -->
        <main class="menu-editor-col">
            
            <!-- CHECKLIST ONBOARDING -->
            <?php if ($total_items < 5): ?>
            <div class="onboarding-card">
                <h3><i class="fa-solid fa-rocket" style="color:var(--brand-color);"></i> Bien démarrer</h3>
                <ul class="onboarding-list">
                    <li class="<?= $total_items > 0 ? 'done' : '' ?>"><i class="fa-solid fa-check-circle"></i> Ajouter 5 plats</li>
                    <li class="<?= count(array_filter($all_items, fn($i) => !empty($i['image_url']))) > 0 ? 'done' : '' ?>"><i class="fa-solid fa-check-circle"></i> Ajouter des photos</li>
                    <li><i class="fa-solid fa-circle"></i> Imprimer le QR Code</li>
                </ul>
            </div>
            <?php endif; ?>

            <!-- ZONE STICKY (Recherche + Catégories + Actions) -->
            <div class="admin-sticky-container smart-sticky" id="smartSticky">
                
                <?php if ($resto['subscription_status'] === 'pending_verification' || ($days_left !== null && $days_left <= 7)): ?>
                    <div class="admin-alerts">
                        <?php if ($resto['subscription_status'] === 'pending_verification'): ?>
                            <div class="alert-banner alert-info"><span>⏳ Paiement en vérification — menu actif.</span></div>
                        <?php elseif ($days_left !== null && $days_left > 0 && $days_left <= 7): ?>
                            <div class="alert-banner alert-warning"><span>⚠️ Expire dans <strong><?= $days_left ?> j</strong>.</span><a href="subscription.php">Renouveler</a></div>
                        <?php elseif ($days_left !== null && $days_left <= 0): ?>
                            <div class="alert-banner alert-danger"><span>🚨 Abonnement expiré.</span><a href="subscription.php">Réactiver</a></div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="search-bar-container">
                    <i class="fa-solid fa-magnifying-glass search-icon"></i>
                    <input type="text" id="searchInput" placeholder="Rechercher un plat..." oninput="filterItems()" autocomplete="off">
                    <button type="button" id="clearSearchBtn" class="clear-search-btn" onclick="clearSearch()" style="display:none;">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>

<div class="admin-tabs-wrapper" id="adminTabsWrapper">
    <div class="admin-category-tabs">
        <?php foreach ($categories as $cat): ?>
            <button type="button" class="admin-tab-btn <?= $first_category_id == $cat['id'] ? 'active' : '' ?>" data-id="<?= $cat['id'] ?>" onclick="switchTab(<?= $cat['id'] ?>)">
                
                <?php if (!empty($cat['image_url'])): ?>
                    <div class="admin-tab-img-wrapper">
                        <img src="<?= htmlspecialchars($cat['image_url']) ?>" alt="<?= htmlspecialchars($cat['nom']) ?>" loading="lazy">
                    </div>
                <?php else: ?>
                    <div class="admin-tab-img-wrapper" style="background:var(--surface-muted); color:var(--text-gray);">
                        <i class="fa-solid fa-utensils"></i>
                    </div>
                <?php endif; ?>
                
                <span class="admin-tab-name"><?= htmlspecialchars($cat['nom']) ?></span>
            </button>
        <?php endforeach; ?>
    </div>
</div>

                <div class="catalog-toolbar">
                    <button type="button" class="toolbar-btn toolbar-btn-primary" onclick="openAddCategoryModal()">
                        <i class="fa-solid fa-plus"></i> Catégorie
                    </button>
                    <a href="reorder.php" class="toolbar-btn toolbar-btn-secondary">
                        <i class="fa-solid fa-arrows-up-down"></i> Réorganiser
                    </a>
                </div>
            </div>

            <!-- LISTE DES PLATS -->
            <div id="noResultsMsg" class="no-results" style="display:none;">
                <p>Aucun plat trouvé.</p>
            </div>

            <div class="menu-list-container">
                <?php if (empty($categories)): ?>
                    <div class="empty-state-card">
                        <h2>Votre carte est vide</h2>
                        <p>Créez votre première catégorie pour commencer.</p>
                        <button type="button" class="btn-primary" onclick="openAddCategoryModal()">Créer une catégorie</button>
                    </div>
                <?php endif; ?>

                <?php foreach ($categories as $cat):
                    $items = $items_by_category[$cat['id']] ?? [];
                ?>
                    <div id="cat-<?= $cat['id'] ?>" class="category-block <?= $first_category_id == $cat['id'] ? 'active-category' : '' ?>">
                        
                        <div class="category-header-row">
<div class="category-title-wrap">
    <h2 class="category-header"><?= htmlspecialchars($cat['nom']) ?></h2>
    <span class="category-count"><?= count($items) ?></span>
</div>
                            <div class="category-actions">
                                <button type="button" class="icon-btn edit" onclick="openEditCategory(this)" 
                                        data-id="<?= $cat['id'] ?>" data-nom="<?= htmlspecialchars($cat['nom']) ?>" 
                                        data-nom-ar="<?= htmlspecialchars($cat['nom_ar'] ?? '') ?>" data-nom-en="<?= htmlspecialchars($cat['nom_en'] ?? '') ?>" 
                                        data-image-url="<?= htmlspecialchars($cat['image_url'] ?? '') ?>" title="Modifier la catégorie">
                                    <i class="fa-solid fa-pen"></i>
                                </button>
                               <a href="item_form.php?cat_id=<?= $cat['id'] ?>" data-turbo-frame="item-form-frame" class="btn-add-compact"><i class="fa-solid fa-plus"></i> Plat</a>
                            </div>
                        </div>

                        <div class="items-list-container">
                            <?php if (empty($items)): ?>
                                <div class="empty-category-box"><p>Aucun plat dans cette catégorie.</p></div>
                            <?php endif; ?>

<?php foreach ($items as $item): 
    $img_url = !empty($item['image_url']) ? htmlspecialchars($item['image_url']) : '';
?>
                                <div class="item-compact-row searchable-item <?= !$item['disponible'] ? 'is-out-stock' : '' ?>" data-id="<?= $item['id'] ?>">
                                    
                                    <div class="item-thumb">
                                        <?php if($img_url): ?>
                                            <img src="<?= $img_url ?>" alt="Photo" loading="lazy">
                                        <?php else: ?>
                                            <div class="thumb-placeholder"><i class="fa-solid fa-utensils"></i></div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="item-info">
                                        <h3 class="item-name item-search-name"><?= htmlspecialchars($item['nom']) ?></h3>
                                        <div class="item-status-text"><?= $item['disponible'] ? 'Disponible' : 'Épuisé' ?></div>
                                    </div>

                                    <div class="item-price-wrap">
                                        <input type="number" class="price-input-compact" value="<?= (int)$item['prix'] ?>" data-old-price="<?= (int)$item['prix'] ?>"
                                               onchange="autoSavePrice(<?= $item['id'] ?>, this)" onblur="autoSavePrice(<?= $item['id'] ?>, this)" step="50" inputmode="numeric">
                                        <span class="currency">DA</span>
                                    </div>

                                    <label class="switch">
                                        <input type="checkbox" <?= $item['disponible'] ? 'checked' : '' ?> onchange="toggleDispoSwitch(<?= $item['id'] ?>, this)">
                                        <span class="slider"></span>
                                    </label>

                                   <div class="item-actions-menu">
                                        <button class="btn-kebab" onclick="toggleKebab(event, this)"><i class="fa-solid fa-ellipsis-vertical"></i></button>
                                        <div class="kebab-dropdown">
                                            <a href="item_form.php?id=<?= $item['id'] ?>" data-turbo-frame="item-form-frame"><i class="fa-solid fa-pen"></i> Modifier</a>
                                            <a href="#" onclick="openDuplicateModal('../actions/duplicate_item.php?id=<?= $item['id'] ?>', 'Dupliquer le plat <strong><?= htmlspecialchars(addslashes($item['nom'])) ?></strong> ?')"><i class="fa-solid fa-copy"></i> Dupliquer</a>
                                            <a href="#" class="text-danger" onclick="openDeleteModal('../actions/delete_item.php?id=<?= $item['id'] ?>', 'Supprimer <?= htmlspecialchars(addslashes($item['nom'])) ?> ?')"><i class="fa-solid fa-trash"></i> Supprimer</a>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        
                       <a href="item_form.php?cat_id=<?= $cat['id'] ?>" data-turbo-frame="item-form-frame" class="btn-add-item-bottom">
                            <i class="fa-solid fa-plus"></i> Ajouter dans <?= htmlspecialchars($cat['nom']) ?>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </main>
    </div>

    <!-- ========================================== -->
    <!-- MODALES (AJOUT, EDITION, SUPPRESSION)      -->
    <!-- ========================================== -->

    <!-- MODAL : AJOUTER UNE CATÉGORIE -->
    <div id="add-category-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box">
            <div class="sheet-handle"></div>
            <h2 class="modal-title">Nouvelle catégorie</h2>
            <p class="sheet-subtitle">Organisez votre carte par famille de produits.</p>
            
            <form action="../actions/add_category.php" method="POST" enctype="multipart/form-data" data-turbo="false">
                <input type="text" name="nom" class="form-control sheet-input" placeholder="Nom en Français (ex: Burgers...)" required>
                
                <div style="display:flex; gap:0.5rem; margin-bottom:1rem;">
                    <input type="text" name="nom_ar" class="form-control" placeholder="Nom en Arabe (Optionnel)">
                    <input type="text" name="nom_en" class="form-control" placeholder="Nom en Anglais (Optionnel)">
                </div>

                <div class="field-group" style="text-align:left; margin-bottom:1rem;">
                    <label class="field-label">Image de la catégorie (Optionnel)</label>
                    <div class="pro-upload-zone" onclick="document.getElementById('add-cat-image').click()">
                        <div id="add-cat-placeholder">
                            <i class="fa-solid fa-camera" style="margin-bottom:0.5rem; color:var(--text-gray);"></i>
                            <span>Cliquez pour choisir une image</span>
                        </div>
                        <img id="add-cat-preview" class="upload-preview-img" style="display:none;" alt="Aperçu">
                        <input type="file" id="add-cat-image" name="image_cat" accept="image/*,.jpg,.jpeg,.png,.webp,.gif,.bmp,.svg" style="display:none;" onchange="previewCategoryImage(this, 'add-cat-placeholder', 'add-cat-preview')">
                    </div>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn-cancel" onclick="closeAddCategoryModal()">Annuler</button>
                    <button type="submit" class="btn-primary sheet-submit">Ajouter</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL : MODIFIER UNE CATÉGORIE -->
    <div id="edit-category-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box">
            <div class="sheet-handle"></div>
            <h2 class="modal-title">Modifier la catégorie</h2>
            
            <form action="../actions/update_category.php" method="POST" enctype="multipart/form-data" data-turbo="false">
                <input type="hidden" name="category_id" id="edit-cat-id">
                <input type="text" name="nom" id="edit-cat-name" class="form-control sheet-input" placeholder="Nom en Français" required>
                
                <div style="display:flex; gap:0.5rem; margin-bottom:1rem;">
                    <input type="text" name="nom_ar" id="edit-cat-name-ar" class="form-control" placeholder="Nom en Arabe">
                    <input type="text" name="nom_en" id="edit-cat-name-en" class="form-control" placeholder="Nom en Anglais">
                </div>
                
                <div class="field-group" style="text-align:left; margin-bottom:1rem;">
                    <label class="field-label">Image (Optionnel)</label>
                    <div id="edit-cat-existing-img-box" style="display:none; position:relative; margin-bottom:0.5rem; width:fit-content;">
                        <img id="edit-cat-existing-img" src="" style="width: 80px; height: 80px; border-radius:0.5rem; object-fit:cover;">
                        <button type="button" onclick="deleteCatImage()" style="position:absolute; top:-5px; right:-5px; background:#ef4444; color:#fff; border:none; width:24px; height:24px; border-radius:50%; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:12px; box-shadow:0 2px 5px rgba(0,0,0,0.3);"><i class="fa-solid fa-xmark"></i></button>
                    </div>

                    <div class="pro-upload-zone" onclick="document.getElementById('edit-cat-image').click()">
                        <div id="edit-cat-placeholder">
                            <i class="fa-solid fa-camera" style="margin-bottom:0.5rem; color:var(--text-gray);"></i>
                            <span>Choisir une nouvelle image</span>
                        </div>
                        <img id="edit-cat-preview" class="upload-preview-img" style="display:none; width: 100%; max-height: 150px; object-fit: contain; border-radius: 0.5rem; background: var(--surface-muted);" alt="Aperçu">

                        <input type="file" id="edit-cat-image" name="image_cat" accept="image/*,.jpg,.jpeg,.png,.webp,.gif,.bmp,.svg" style="display:none;" onchange="previewCategoryImage(this, 'edit-cat-placeholder', 'edit-cat-preview')">
                    </div>
                    <input type="hidden" name="delete_image" id="edit-cat-delete-flag" value="0">
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn-cancel" onclick="closeEditModal()">Annuler</button>
                    <button type="submit" class="btn-primary sheet-submit">Enregistrer</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL : SUPPRESSION -->
    <div id="delete-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box">
            <div class="sheet-handle"></div>
            <div class="modal-icon" style="background:#fee2e2; color:#ef4444;"><i class="fa-solid fa-triangle-exclamation" style="font-size:1.5rem;"></i></div>
            <h2 class="modal-title">Confirmer la suppression</h2>
            <p class="modal-message" id="modal-message">Êtes-vous sûr ?</p>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeModal()">Annuler</button>
                <a href="#" id="modal-confirm-btn" class="btn-confirm">Supprimer</a>
            </div>
        </div>
    </div>

    <!-- MODAL : DUPLICATION -->
    <div id="duplicate-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box">
            <div class="sheet-handle"></div>
            <div class="modal-icon" style="background:#e0f2fe; color:#0284c7;"><i class="fa-solid fa-copy" style="font-size:1.5rem;"></i></div>
            <h2 class="modal-title">Dupliquer l'élément</h2>
            <p class="modal-message" id="duplicate-modal-message">Voulez-vous créer une copie ?</p>
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeDuplicateModal()">Annuler</button>
                <a href="#" id="duplicate-confirm-btn" class="btn-primary" style="text-decoration:none; display:inline-flex; align-items:center; justify-content:center;">Dupliquer</a>
            </div>
        </div>
    </div>

    <!-- MODAL : ONBOARDING -->
    <div id="onboarding-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box">
            <div class="sheet-handle"></div>
            <h2 class="modal-title">Guide de démarrage</h2>
            <div class="guide-step" style="padding:1rem 0;">
                <div class="guide-icon"><i class="fa-solid fa-utensils"></i></div>
                <div><h3>1. Créez vos catégories</h3><p>Séparez vos entrées, plats et boissons.</p></div>
            </div>
            <div class="guide-step" style="padding:1rem 0;">
                <div class="guide-icon"><i class="fa-solid fa-camera"></i></div>
                <div><h3>2. Ajoutez des photos</h3><p>Des photos de qualité augmentent les ventes.</p></div>
            </div>
            <div class="guide-step" style="padding:1rem 0;">
                <div class="guide-icon"><i class="fa-solid fa-qrcode"></i></div>
                <div><h3>3. Imprimez le QR Code</h3><p>Paramètres > QR Code > Télécharger PDF.</p></div>
            </div>
            <div class="modal-actions" style="margin-top:1rem;">
                <button type="button" class="btn-primary" onclick="document.getElementById('onboarding-modal').classList.remove('active')">J'ai compris</button>
            </div>
        </div>
    </div>

    <!-- TOAST -->
    <div id="toast" class="toast" role="status" aria-live="polite">
        <span id="toastMessage">Action réussie</span>
        <button type="button" id="toastUndoBtn" onclick="undoPriceChange()" style="display:none; margin-left:1rem; background:none; border:none; color:#60a5fa; font-weight:bold; cursor:pointer;">Annuler</button>
    </div>

    <!-- BANNIÈRE PWA -->
    <div id="pwa-install-banner" class="pwa-banner">
        <div class="pwa-content">
            <img src="icons/1android-chrome-192x192.png" alt="FenneTech" class="pwa-icon">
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
    <!-- MODAL : FORMULAIRE PLAT (Géré par Turbo) -->
    <div id="item-modal" class="modal-overlay" role="dialog" aria-modal="true" onclick="closeItemModal(event)">
        <div class="modal-box sheet-box" style="padding: 0; background: transparent; box-shadow: none; overflow-y: auto; max-height: 90vh;" onclick="event.stopPropagation()">
            <!-- C'est ici que Turbo va injecter le contenu de item_form.php -->
            <turbo-frame id="item-form-frame"></turbo-frame>
        </div>
    </div>
<script>
    let currentCategoryId = <?= $first_category_id ?? 'null' ?>;
    let deferredPrompt;
    let priceSaveTimeout;
    let lastUndoData = null;

    // 1. HEADER INTELLIGENT (LOGIQUE EXACTE DU MENU)
    let lastScrollState = false;
    let isProgrammaticScroll = false; // Le verrou

    window.addEventListener('scroll', function() {
        if (isProgrammaticScroll) return;

        const stickyHeader = document.getElementById('smartSticky');
        const mainHeader = document.getElementById('smartHeader'); 
        
        if (!mainHeader || !stickyHeader) return;

        // On calcule la hauteur du header (logo, nom, boutons)
        const headerHeight = mainHeader.offsetHeight;
        
        // On active le mode texte SEULEMENT quand le header est complètement sorti de l'écran
        const isScrolled = window.scrollY >= (headerHeight - 20); 
        
        if (isScrolled !== lastScrollState) {
            if (isScrolled) { 
                stickyHeader.classList.add('is-scrolled'); 
            } else { 
                stickyHeader.classList.remove('is-scrolled'); 
            }
            lastScrollState = isScrolled;
        }
    });

    // 2. CHANGEMENT DE CATÉGORIE (Avec le verrou anti-mode texte)
    function switchTab(catId) {
        currentCategoryId = catId;
        document.getElementById('searchInput').value = '';
        document.getElementById('clearSearchBtn').style.display = 'none';
        
        document.querySelectorAll('.category-block').forEach(sec => sec.classList.remove('active-category'));
        const targetElement = document.getElementById('cat-' + catId);
        if (targetElement) targetElement.classList.add('active-category');
        
        document.querySelectorAll('.admin-tab-btn').forEach(b => {
            b.classList.remove('active');
            if (b.getAttribute('data-id') == catId) {
                b.classList.add('active');
                b.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
            }
        });

        // --- LE VERROU ---
        isProgrammaticScroll = true;
        const stickyHeader = document.getElementById('smartSticky');
        
        // On force le mode image pendant l'animation
        if (stickyHeader) stickyHeader.classList.remove('is-scrolled');
        lastScrollState = false;

        setTimeout(() => {
            if (targetElement) {
                const stickyHeight = stickyHeader ? stickyHeader.offsetHeight : 0;
                const elementPosition = targetElement.getBoundingClientRect().top + window.scrollY;
                
                window.scrollTo({
                    top: elementPosition - stickyHeight - 20,
                    behavior: 'smooth'
                });
            }

            // On libère le verrou après 800ms
            clearTimeout(window._adminScrollLockTimer);
            window._adminScrollLockTimer = setTimeout(() => {
                isProgrammaticScroll = false;
            }, 800);
        }, 50);
    }

    // 2. AUTO-SAVE DU PRIX
    function autoSavePrice(itemId, inputEl) {
        const newPrice = inputEl.value;
        const oldPrice = inputEl.getAttribute('data-old-price');
        if (newPrice === oldPrice) return; 

        clearTimeout(priceSaveTimeout);
        priceSaveTimeout = setTimeout(() => {
            const formData = new FormData();
            formData.append('action', 'update_prix');
            formData.append('item_id', itemId);
            formData.append('prix', newPrice);

            fetch('../actions/update_item.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        inputEl.setAttribute('data-old-price', newPrice);
                        showToast('Prix enregistré', true, () => {
                            inputEl.value = oldPrice;
                            inputEl.setAttribute('data-old-price', oldPrice);
                            autoSavePrice(itemId, inputEl);
                        });
                    } else {
                        showToast('Erreur de sauvegarde');
                    }
                })
                .catch(() => showToast('Erreur réseau'));
        }, 800);
    }

    // 3. TOGGLE DISPO (Switch)
    function toggleDispoSwitch(itemId, checkboxEl) {
        const formData = new FormData();
        formData.append('action', 'toggle_dispo');
        formData.append('item_id', itemId);

        fetch('../actions/update_item.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    const row = checkboxEl.closest('.item-compact-row');
                    const statusText = row.querySelector('.item-status-text');
                    if (data.new_status) {
                        row.classList.remove('is-out-stock');
                        statusText.textContent = 'Disponible';
                        showToast('Plat marqué disponible');
                    } else {
                        row.classList.add('is-out-stock');
                        statusText.textContent = 'Épuisé';
                        showToast('Plat marqué épuisé');
                    }
                }
            });
    }

    // 4. MENU KEBAB (...)
    function toggleKebab(e, btn) {
        e.stopPropagation(); // Empêche la fermeture immédiate
        const dropdown = btn.nextElementSibling;
        document.querySelectorAll('.kebab-dropdown').forEach(el => {
            if (el !== dropdown) el.classList.remove('show');
        });
        dropdown.classList.toggle('show');
    }
    document.addEventListener('click', (e) => {
        if (!e.target.closest('.item-actions-menu')) {
            document.querySelectorAll('.kebab-dropdown').forEach(el => el.classList.remove('show'));
        }
    });

    // 5. TOAST
    function showToast(message, allowUndo = false, undoCallback = null) {
        const toast = document.getElementById('toast');
        const msgSpan = document.getElementById('toastMessage');
        const undoBtn = document.getElementById('toastUndoBtn');
        
        msgSpan.textContent = message;
        toast.classList.add('show');

        if (allowUndo && undoCallback) {
            undoBtn.style.display = 'inline-block';
            lastUndoData = undoCallback;
        } else {
            undoBtn.style.display = 'none';
            lastUndoData = null;
        }

        clearTimeout(window._toastTimer);
        window._toastTimer = setTimeout(() => {
            toast.classList.remove('show');
            undoBtn.style.display = 'none';
            lastUndoData = null;
        }, 4000);
    }
    function undoPriceChange() {
        if (lastUndoData) { lastUndoData(); showToast('Annulé'); }
    }

    // 6. GESTION DES CATÉGORIES & MODALES
    function openAddCategoryModal() {
        document.getElementById('add-category-modal').classList.add('active');
        document.getElementById('add-cat-image').value = '';
        document.getElementById('add-cat-preview').style.display = 'none';
        document.getElementById('add-cat-placeholder').style.display = 'block';
    }
    function closeAddCategoryModal() { document.getElementById('add-category-modal').classList.remove('active'); }

    function openEditCategory(element) {
        document.getElementById('edit-cat-id').value = element.getAttribute('data-id');
        document.getElementById('edit-cat-name').value = element.getAttribute('data-nom');
        document.getElementById('edit-cat-name-ar').value = element.getAttribute('data-nom-ar') || '';
        document.getElementById('edit-cat-name-en').value = element.getAttribute('data-nom-en') || '';
        
        const imgUrl = element.getAttribute('data-image-url');
        const existingBox = document.getElementById('edit-cat-existing-img-box');
        if (imgUrl && imgUrl !== '') {
            document.getElementById('edit-cat-existing-img').src = imgUrl;
            existingBox.style.display = 'block';
        } else {
            existingBox.style.display = 'none';
        }
        document.getElementById('edit-cat-delete-flag').value = '0';
        document.getElementById('edit-cat-preview').style.display = 'none';
        document.getElementById('edit-cat-placeholder').style.display = 'block';
        document.getElementById('edit-category-modal').classList.add('active');
    }
    function closeEditModal() { document.getElementById('edit-category-modal').classList.remove('active'); }
    function deleteCatImage() {
        document.getElementById('edit-cat-existing-img-box').style.display = 'none';
        document.getElementById('edit-cat-delete-flag').value = '1';
    }

    function openDeleteModal(url, message) {
        document.getElementById('modal-message').innerHTML = message;
        document.getElementById('modal-confirm-btn').href = url;
        document.getElementById('delete-modal').classList.add('active');
    }
    function closeModal() { document.getElementById('delete-modal').classList.remove('active'); }

    function openDuplicateModal(url, message) {
        document.getElementById('duplicate-modal-message').innerHTML = message;
        document.getElementById('duplicate-confirm-btn').href = url;
        document.getElementById('duplicate-modal').classList.add('active');
    }
    function closeDuplicateModal() { document.getElementById('duplicate-modal').classList.remove('active'); }

    function previewCategoryImage(input, placeholderId, previewId) {
        if (input.files && input.files[0]) {
            const file = input.files[0];
            const reader = new FileReader();
            
            reader.onload = function(e) {
                const img = new Image();
                img.onload = function() {
                    // 1. Création du canvas pour compresser
                    const canvas = document.createElement('canvas');
                    const MAX_WIDTH = 800; // On réduit pour alléger
                    let width = img.width;
                    let height = img.height;

                    if (width > MAX_WIDTH) {
                        height *= MAX_WIDTH / width;
                        width = MAX_WIDTH;
                    }

                    canvas.width = width;
                    canvas.height = height;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(img, 0, 0, width, height);

                    // 2. On convertit tout en JPEG (qualité 80%)
                    const compressedBase64 = canvas.toDataURL('image/jpeg', 0.8);

                    // 3. Affichage de l'aperçu
                    const imgPreview = document.getElementById(previewId);
                    imgPreview.src = compressedBase64;
                    imgPreview.style.display = 'block';
                    imgPreview.style.width = '100%';         
                    imgPreview.style.maxHeight = '150px';    
                    imgPreview.style.objectFit = 'contain';  
                    imgPreview.style.borderRadius = '0.5rem';
                    imgPreview.style.background = 'var(--surface-muted)';
                    imgPreview.style.border = '1px solid var(--border-light)';
                    imgPreview.style.padding = '0.5rem';
                    
                    document.getElementById(placeholderId).style.display = 'none';
                    const existingBox = document.getElementById('edit-cat-existing-img-box');
                    if (existingBox) existingBox.style.display = 'none';

                    // 4. ON REMPLACE LE FICHIER DANS L'INPUT PAR LE JPEG COMPRESSÉ
                    fetch(compressedBase64)
                        .then(res => res.blob())
                        .then(blob => {
                            const compressedFile = new File([blob], "image.jpg", { type: "image/jpeg" });
                            const dataTransfer = new DataTransfer();
                            dataTransfer.items.add(compressedFile);
                            input.files = dataTransfer.files; // Le serveur recevra ce JPEG !
                        });
                };
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        }
    }

    // 7. RECHERCHE & FILTRES
    function switchTab(catId) {
        currentCategoryId = catId;
        document.getElementById('searchInput').value = '';
        document.getElementById('clearSearchBtn').style.display = 'none';
        
        // 1. On change les classes pour afficher la bonne catégorie
        document.querySelectorAll('.category-block').forEach(sec => sec.classList.remove('active-category'));
        const targetElement = document.getElementById('cat-' + catId);
        if (targetElement) targetElement.classList.add('active-category');
        
        // 2. On met à jour le bouton de l'onglet actif
        document.querySelectorAll('.admin-tab-btn').forEach(b => {
            b.classList.remove('active');
            if (b.getAttribute('data-id') == catId) {
                b.classList.add('active');
                b.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
            }
        });

        // --- NOUVEAU : LE VERROU ANTI-FERMETURE DU HEADER ---
        isProgrammaticScroll = true;
        
        // On force le header à rester visible pendant l'animation
        if (header) header.classList.remove('header-hidden');

        // 3. On scrolle vers le haut de la catégorie
        setTimeout(() => {
            if (targetElement) {
                const stickyHeader = document.getElementById('smartSticky');
                const stickyHeight = stickyHeader ? stickyHeader.offsetHeight : 0;
                const elementPosition = targetElement.getBoundingClientRect().top + window.scrollY;
                
                window.scrollTo({
                    top: elementPosition - stickyHeight - 20,
                    behavior: 'smooth'
                });
            }

            // On libère le verrou après 800ms (le temps que l'animation se termine)
            clearTimeout(window._adminScrollLockTimer);
            window._adminScrollLockTimer = setTimeout(() => {
                isProgrammaticScroll = false;
                // On synchronise lastScrollTop pour éviter que le header ne disparaisse d'un coup
                lastScrollTop = window.pageYOffset || document.documentElement.scrollTop;
            }, 800);
        }, 50);
    }

    function filterItems() {
        const query = document.getElementById('searchInput').value.toLowerCase().trim();
        document.getElementById('clearSearchBtn').style.display = query.length > 0 ? 'flex' : 'none';
        
        // SI LA RECHERCHE EST VIDE : On réinitialise TOUT
        if (query === '') {
            document.querySelectorAll('.category-block').forEach(sec => {
                // 1. On réaffiche la section de catégorie
                sec.style.display = '';
                
                // 2. LE FIX EST ICI : On réaffiche TOUS les plats à l'intérieur
                sec.querySelectorAll('.searchable-item').forEach(item => {
                    item.style.display = 'flex';
                });

                // 3. On gère l'onglet actif
                if (sec.id === 'cat-' + currentCategoryId) sec.classList.add('active-category');
                else sec.classList.remove('active-category');
            });
            document.getElementById('noResultsMsg').style.display = 'none';
            return;
        }

        // SI ON CHERCHE QUELQUE CHOSE : On filtre
        document.querySelectorAll('.category-block').forEach(sec => sec.classList.add('active-category'));
        let hasResults = false;

        document.querySelectorAll('.category-block').forEach(sec => {
            let hasCatResults = false;
            sec.querySelectorAll('.searchable-item').forEach(item => {
                const name = item.querySelector('.item-search-name').textContent.toLowerCase();
                if (name.includes(query)) {
                    item.style.display = 'flex';
                    hasCatResults = true;
                    hasResults = true;
                } else {
                    item.style.display = 'none';
                }
            });
            sec.style.display = hasCatResults ? 'block' : 'none';
        });

        document.getElementById('noResultsMsg').style.display = hasResults ? 'none' : 'block';
    }

    function clearSearch() {
        document.getElementById('searchInput').value = '';
        filterItems();
    }

    function showOnboarding() { document.getElementById('onboarding-modal').classList.add('active'); }

    // 8. PWA
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferredPrompt = e;
    });
    
    document.addEventListener("turbo:load", function () {
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.register('service-worker.js').catch(error => console.log(error));
        }
        const pwaBanner = document.getElementById('pwa-install-banner');
        if (!pwaBanner) return;
        const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone;
        if (!isStandalone && !localStorage.getItem('pwa_dismissed')) {
            setTimeout(() => pwaBanner.classList.add('show'), 3000);
        }
    });
    
    window.installPwa = function () {
        if (deferredPrompt) {
            deferredPrompt.prompt();
            deferredPrompt.userChoice.then(() => { deferredPrompt = null; document.getElementById('pwa-install-banner').classList.remove('show'); });
        } else {
            alert("Ouvrez le menu du navigateur (⋮) puis « Installer l'application ».");
        }
    };
    window.dismissPwa = function () {
        document.getElementById('pwa-install-banner').classList.remove('show');
        localStorage.setItem('pwa_dismissed', Date.now());
    };

    // 9. THEME (Dark Mode)
    function applyTheme() {
        const isDark = localStorage.getItem('admin_theme') === 'dark';
        const btn = document.getElementById('theme-toggle-btn');
        if (isDark) {
            document.documentElement.setAttribute('data-theme', 'dark');
            if (btn) btn.innerHTML = '<i class="fa-solid fa-sun"></i>';
        } else {
            document.documentElement.removeAttribute('data-theme');
            if (btn) btn.innerHTML = '<i class="fa-solid fa-moon"></i>';
        }
    }
    function toggleDarkMode() {
        const isDark = localStorage.getItem('admin_theme') === 'dark';
        localStorage.setItem('admin_theme', isDark ? 'light' : 'dark');
        applyTheme();
    }
    
    document.addEventListener("turbo:load", applyTheme);
        // 10. GESTION DE LA MODALE PLAT (TURBO FRAME)
    document.addEventListener("turbo:frame-load", (e) => {
        if (e.target.id === "item-form-frame") {
            // Quand le formulaire est chargé, on ouvre la modale
            document.getElementById("item-modal").classList.add("active");
            document.body.style.overflow = 'hidden'; // Bloque le scroll en arrière-plan
        }
    });

    function closeItemModal(e) {
        // Si on clique sur le fond noir, on ferme
        if (e && e.target !== e.currentTarget) return;
        document.getElementById("item-modal").classList.remove("active");
        document.getElementById("item-form-frame").innerHTML = ""; // Vide le formulaire
        document.body.style.overflow = ''; // Réactive le scroll
    }
        // Fermer la modale avant que Turbo ne sauvegarde la page en cache
    document.addEventListener("turbo:before-cache", () => {
        closeItemModal();
    });
</script>
</body>
</html>