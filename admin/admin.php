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

// ==========================================
// BIBLIOTHÈQUE DE CATÉGORIES PRÉDÉFINIES
// ==========================================
$stmtPre = $pdo->query("SELECT * FROM predefined_categories WHERE is_active = true");
$predefined_all = $stmtPre->fetchAll();

// Map slug → image_url
$predefined_map = [];
foreach ($predefined_all as $pc) {
    $predefined_map[$pc['slug']] = $pc['image_url'];
}

// Résoudre l'image de chaque catégorie du gérant
foreach ($categories as &$cat) {
    $img = $cat['image_url'];
    if (empty($img) && !empty($cat['predefined_slug']) && isset($predefined_map[$cat['predefined_slug']])) {
        $img = $predefined_map[$cat['predefined_slug']];
    }
    $cat['resolved_image'] = $img;
}
unset($cat);

// Tri global par ordre
usort($predefined_all, function($a, $b) {
    return (int)$a['ordre'] <=> (int)$b['ordre'];
});

$stmtAllItems = $pdo->prepare("
    SELECT items.*, categories.id as cat_id,
           (SELECT COUNT(*) FROM item_supplements s WHERE s.item_id = items.id) AS supp_count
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
$menu_url = $base_url . "/menu.php?slug=" . ($resto['slug'] ?? '') . "&preview=1";
$wa_menu_creation_url = fennec_whatsapp_url("Bonjour FenneTech, je suis " . ($resto['nom'] ?? '') . ". Je souhaite que vous saisissiez mon menu à ma place. Je vous envoie les photos / le texte de mon menu ci-dessous. Mon menu : " . $base_url . "/menu.php?slug=" . ($resto['slug'] ?? ''));
$wa_help_url = fennec_whatsapp_url("Bonjour FenneTech, je suis " . ($resto['nom'] ?? '') . ". J'ai besoin d'aide concernant mon menu FenneTech (mon lien : " . $base_url . "/menu.php?slug=" . ($resto['slug'] ?? '') . ") : ");
$insta_dm_url = fennec_instagram_url();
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
    <title>Gérer le Menu — <?= htmlspecialchars($resto['nom']) ?></title>
    <meta name="theme-color" content="#c2410c">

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

    <header class="admin-header smart-header" id="smartHeader">
        <div class="header-brand">
            <span class="header-eyebrow"><?= htmlspecialchars($resto['nom']) ?></span>
            <h1>Menu</h1>
        </div>
        <div class="header-actions">
            <?php if (isset($_SESSION['impersonated_by'])): ?>
                <a href="../actions/stop_impersonate.php" class="btn-impersonate">Retour Admin</a>
            <?php endif; ?>
            <a class="contact-icon-btn contact-icon-btn--wa" href="<?= htmlspecialchars($wa_help_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Nous écrire sur WhatsApp" aria-label="Nous écrire sur WhatsApp"><i class="fa-brands fa-whatsapp"></i></a>
            <a class="contact-icon-btn contact-icon-btn--insta" href="<?= htmlspecialchars($insta_dm_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" title="Nous écrire sur Instagram" aria-label="Nous écrire sur Instagram"><i class="fa-brands fa-instagram"></i></a>
            <button type="button" class="theme-toggle-btn" onclick="toggleDarkMode()" id="theme-toggle-btn"></button>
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

    <div class="app-layout">
        <main class="menu-editor-col">

            <div class="admin-sticky-container smart-sticky" id="smartSticky">

                <div class="search-bar-container">
                    <i class="fa-solid fa-magnifying-glass search-icon"></i>
                    <input type="text" id="searchInput" placeholder="Rechercher un plat..." oninput="filterItems()" autocomplete="off">
                    <button type="button" id="clearSearchBtn" class="clear-search-btn" onclick="clearSearch()" style="display:none;">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </div>

                <div class="menu-filters-row">
                    <div class="menu-filters" role="group" aria-label="Filtrer les plats">
                        <button type="button" class="menu-filter-chip active" data-filter="tous" onclick="setItemFilter('tous')">Tous</button>
                        <button type="button" class="menu-filter-chip" data-filter="disponibles" onclick="setItemFilter('disponibles')">Disponibles</button>
                        <button type="button" class="menu-filter-chip" data-filter="epuises" onclick="setItemFilter('epuises')">Épuisés <span class="filter-count" id="outOfStockCount" style="display: <?= $items_out_of_stock > 0 ? 'inline-flex' : 'none' ?>;"><span id="outOfStockCountValue"><?= (int)$items_out_of_stock ?></span></span></button>
                        <button type="button" class="menu-filter-chip" data-filter="promos" onclick="setItemFilter('promos')">Promos</button>
                    </div>
                </div>

                <div class="admin-tabs-wrapper" id="adminTabsWrapper">
                    <div class="admin-category-tabs">
                        <?php foreach ($categories as $cat): ?>
                            <button type="button" class="admin-tab-btn <?= $first_category_id == $cat['id'] ? 'active' : '' ?>" data-id="<?= $cat['id'] ?>" onclick="switchTab(<?= $cat['id'] ?>)">

                                <?php if (!empty($cat['resolved_image'])): ?>
                                    <div class="admin-tab-img-wrapper">
                                        <img src="<?= htmlspecialchars($cat['resolved_image']) ?>" alt="<?= htmlspecialchars($cat['nom']) ?>" loading="lazy">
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
                        <i class="fa-solid fa-plus"></i> <span class="btn-label">Catégorie</span>
                    </button>
                    <a href="reorder.php" class="toolbar-btn toolbar-btn-secondary">
                        <i class="fa-solid fa-arrows-up-down"></i> <span class="btn-label">Ordre</span>
                    </a>
                    <button type="button" class="toolbar-btn toolbar-btn-secondary" id="selectionModeBtn" onclick="toggleSelectionMode()">
                        <i class="fa-solid fa-check-square"></i> <span class="btn-label" id="selectionModeLabel">Sélect.</span>
                    </button>
                    <button type="button" class="toolbar-btn toolbar-btn-secondary" onclick="openImportModal()">
                        <i class="fa-solid fa-file-import"></i> <span class="btn-label">Importer</span>
                    </button>
                </div>
            </div>

            <div id="noResultsMsg" class="no-results" style="display:none;">
                <p>Aucun plat trouvé.</p>
            </div>

            <div class="menu-list-container">
                <?php if (empty($categories)): ?>
                    <div class="empty-state-card">
                        <h2>Votre carte est vide</h2>
                        <p>Créez votre première catégorie pour commencer — ou envoyez-nous votre menu en photo ou en texte sur WhatsApp ou Instagram, on l'insère pour vous.</p>
                        <div style="display:flex; flex-wrap:wrap; justify-content:center; gap:0.5rem;">
                            <button type="button" class="btn-primary" onclick="openAddCategoryModal()">Créer une catégorie</button>
                            <button type="button" class="btn-secondary" onclick="openImportModal()" style="min-height:48px; padding:0.65rem 1.1rem; border-radius:0.7rem; font-weight:700; cursor:pointer;"><i class="fa-solid fa-file-import"></i> Importer mon menu</button>
                            <a href="<?= htmlspecialchars($wa_menu_creation_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="display:inline-flex; align-items:center; gap:0.5rem; background:#25D366; color:#fff; font-weight:700; font-size:0.9rem; padding:0.65rem 1.1rem; border-radius:0.7rem; text-decoration:none;">
                                <i class="fa-brands fa-whatsapp" style="font-size:1.1rem;"></i> WhatsApp : insérer mon menu
                            </a>
                            <a href="<?= htmlspecialchars($insta_dm_url, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" style="display:inline-flex; align-items:center; gap:0.5rem; background:linear-gradient(45deg,#f5a623,#e6683c,#dc2743,#cc2366,#bc1888); color:#fff; font-weight:700; font-size:0.9rem; padding:0.65rem 1.1rem; border-radius:0.7rem; text-decoration:none;">
                                <i class="fa-brands fa-instagram" style="font-size:1.1rem;"></i> Instagram @fennetech_
                            </a>
                        </div>
                        <p style="font-size:0.78rem; margin-top:0.75rem;">Sur Instagram, écrivez en DM le nom de votre établissement et joignez les photos de votre menu.</p>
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
                                        data-id="<?= $cat['id'] ?>" data-nom="<?= htmlspecialchars($cat['nom'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-nom-ar="<?= htmlspecialchars($cat['nom_ar'] ?? '', ENT_QUOTES, 'UTF-8') ?>" data-nom-en="<?= htmlspecialchars($cat['nom_en'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                        data-image-url="<?= htmlspecialchars($cat['image_url'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                        data-predefined-slug="<?= htmlspecialchars($cat['predefined_slug'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                        <?php
                                            $emoji_for_cat = '🍽️';
                                            if (!empty($cat['predefined_slug'])) {
                                                foreach ($predefined_all as $pc) {
                                                    if ($pc['slug'] === $cat['predefined_slug']) { $emoji_for_cat = $pc['emoji_fallback']; break; }
                                                }
                                            }
                                        ?>
                                        data-predefined-emoji="<?= htmlspecialchars($emoji_for_cat, ENT_QUOTES, 'UTF-8') ?>"
                                        title="Modifier la catégorie">
                                    <i class="fa-solid fa-pen"></i>
                                </button>
<button type="button" class="icon-btn delete"
        data-delete-url="../actions/delete_category.php?id=<?= (int)$cat['id'] ?>"
        data-delete-label="<?= htmlspecialchars($cat['nom'], ENT_QUOTES, 'UTF-8') ?>"
        data-item-count="<?= count($items) ?>"
        onclick="triggerDeleteCategory(this)" title="Supprimer la catégorie">
                                    <i class="fa-solid fa-trash"></i>
                                </button>
                            </div>
                        </div>

                        <div class="items-list-container">
                            <?php if (empty($items)): ?>
                                <div class="empty-category-box"><p>Aucun plat dans cette catégorie.</p></div>
                            <?php endif; ?>

                            <?php foreach ($items as $item):
                                // Si le plat a une image, on la prend. Sinon, on prend celle de la catégorie.
                                $img_url = !empty($item['image_url']) ? $item['image_url'] : ($cat['resolved_image'] ?? '');
                                $img_url = htmlspecialchars($img_url);
                            ?>
                                <?php
                                    $has_promo = !empty($item['ancien_prix']) && (float)$item['ancien_prix'] > (float)$item['prix'];
                                    $supp_count = (int)($item['supp_count'] ?? 0);
                                ?>
                                <div class="item-compact-row searchable-item <?= !$item['disponible'] ? 'is-out-stock' : '' ?>" data-id="<?= $item['id'] ?>"
                                     data-disponible="<?= $item['disponible'] ? '1' : '0' ?>"
                                     data-promo="<?= $has_promo ? '1' : '0' ?>"
                                     data-has-photo="<?= !empty($item['image_url']) ? '1' : '0' ?>">

                                    <label class="item-select-check" title="Sélectionner ce plat">
                                        <input type="checkbox" class="item-select-input" data-id="<?= $item['id'] ?>" onchange="updateSelectionBar()">
                                    </label>

                                    <div class="item-thumb" onclick="openItemEdit(event)" title="Modifier le plat">
                                        <?php if($img_url): ?>
                                            <img src="<?= $img_url ?>" alt="Photo" loading="lazy">
                                        <?php else: ?>
                                            <div class="thumb-placeholder"><i class="fa-solid fa-utensils"></i></div>
                                        <?php endif; ?>
                                    </div>

                                    <div class="item-info" onclick="openItemEdit(event)" title="Modifier le plat">
                                        <h3 class="item-name item-search-name"><?= htmlspecialchars($item['nom']) ?></h3>
                                        <div class="item-status-text"><?= $item['disponible'] ? 'Disponible' : 'Épuisé' ?> <span class="item-edit-hint"><i class="fa-solid fa-pen"></i> Modifier</span></div>
                                        <div class="item-badges">
                                            <?php if ($has_promo): ?>
                                                <span class="promo-badge">Promo (<?= (int)$item['ancien_prix'] ?> DA)</span>
                                            <?php endif; ?>
                                            <?php if ($supp_count > 0): ?>
                                                <span class="supp-count-badge"><?= $supp_count ?> supplément<?= $supp_count > 1 ? 's' : '' ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <div class="item-controls">
                                        <div class="item-price-wrap">
                                            <input type="number" class="price-input-compact" value="<?= (int)$item['prix'] ?>" data-old-price="<?= (int)$item['prix'] ?>"
                                                   onchange="autoSavePrice(<?= $item['id'] ?>, this)" onblur="autoSavePrice(<?= $item['id'] ?>, this)" step="50" inputmode="numeric">
                                            <span class="currency">DA</span>
                                        </div>

                                        <label class="switch">
                                            <input type="checkbox" <?= $item['disponible'] ? 'checked' : '' ?> onchange="toggleDispoSwitch(<?= $item['id'] ?>, this)">
                                            <span class="slider"></span>
                                        </label>
                                    </div>

                                    <div class="item-actions-menu">
                                        <button type="button" class="btn-kebab" onclick="toggleKebab(event, this)" aria-label="Actions du plat"><i class="fa-solid fa-ellipsis-vertical"></i></button>
                                        <div class="kebab-dropdown">
                                            <a href="item_form.php?id=<?= $item['id'] ?>" data-turbo-frame="item-form-frame"><i class="fa-solid fa-pen"></i> Modifier</a>
                                            <?php if (!empty($item['ancien_prix']) && (float)$item['ancien_prix'] > (float)$item['prix']): ?>
                                                <a href="#" onclick="clearPromo(<?= $item['id'] ?>, this); return false;"><i class="fa-solid fa-tag"></i> Retirer la promo</a>
                                            <?php endif; ?>
                                            <a href="#" onclick="openDuplicateModal('../actions/duplicate_item.php?id=<?= $item['id'] ?>', 'Dupliquer le plat <strong><?= htmlspecialchars(addslashes($item['nom'])) ?></strong> ?')"><i class="fa-solid fa-copy"></i> Dupliquer</a>
                                            <a href="#" class="text-danger" onclick="openDeleteModal('../actions/delete_item.php?id=<?= $item['id'] ?>', 'Supprimer <?= htmlspecialchars(addslashes($item['nom'])) ?> ?')"><i class="fa-solid fa-trash"></i> Supprimer</a>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="add-zone add-zone-stack">
                            <a href="item_form.php?cat_id=<?= $cat['id'] ?>" data-turbo-frame="item-form-frame" class="btn-add-item-bottom">
                                <i class="fa-solid fa-plus"></i> Ajouter dans <?= htmlspecialchars($cat['nom']) ?>
                            </a>
                            <button type="button" class="quick-add-link" onclick="openQuickAddModal(<?= $cat['id'] ?>, <?= htmlspecialchars(json_encode($cat['nom']), ENT_QUOTES, 'UTF-8') ?>)">
                                <i class="fa-solid fa-bolt"></i> Ajout rapide (nom + prix)
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </main>
    </div>

    <!-- ========================================== -->
    <!-- MODAL : AJOUTER UNE CATÉGORIE              -->
    <!-- ========================================== -->
    <div id="add-category-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box" style="max-width: 32rem; text-align: left;">
            <div class="sheet-handle"></div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                <h2 class="modal-title" style="margin: 0;">Nouvelle catégorie</h2>
                <button type="button" onclick="closeAddCategoryModal()" style="background: var(--surface-muted); border: none; width: 32px; height: 32px; border-radius: 50%; font-size: 1.2rem; cursor: pointer; display: flex; align-items: center; justify-content: center; color: var(--text-gray);">&times;</button>
            </div>

            <div class="picker-tabs">
                <button type="button" class="picker-tab active" data-tab="library" onclick="switchPickerTab('library')">
                    <i class="fa-solid fa-layer-group"></i> Bibliothèque
                </button>
                <button type="button" class="picker-tab" data-tab="custom" onclick="switchPickerTab('custom')">
                    <i class="fa-solid fa-pen"></i> Personnaliser
                </button>
            </div>

            <!-- ONGLET 1 : BIBLIOTHÈQUE -->
            <div class="picker-panel active" data-panel="library">
                <div class="picker-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="pickerSearchInput" placeholder="Rechercher (Burgers, Couscous, Café...)" oninput="filterPredefined(this.value)" autocomplete="off">
                </div>

                <div class="picker-groups" id="pickerGroups">
                    <div class="picker-grid">
                        <?php foreach ($predefined_all as $pcat):
                            $search_str = mb_strtolower($pcat['nom_fr'] . ' ' . $pcat['nom_ar'] . ' ' . $pcat['nom_en'], 'UTF-8');
                        ?>
                            <button type="button" class="picker-card"
                                    data-search="<?= htmlspecialchars($search_str) ?>"
                                    data-slug="<?= htmlspecialchars($pcat['slug']) ?>"
                                    data-nom-fr="<?= htmlspecialchars($pcat['nom_fr']) ?>"
                                    data-nom-ar="<?= htmlspecialchars($pcat['nom_ar']) ?>"
                                    data-nom-en="<?= htmlspecialchars($pcat['nom_en']) ?>"
                                    data-image="<?= htmlspecialchars($pcat['image_url'] ?? '') ?>"
                                    data-emoji="<?= htmlspecialchars($pcat['emoji_fallback']) ?>"
                                    onclick="selectPredefined(this)">
                                <div class="picker-card-img">
                                    <?php if (!empty($pcat['image_url'])): ?>
                                        <img src="<?= htmlspecialchars($pcat['image_url']) ?>" alt="" loading="lazy" onerror="this.parentElement.innerHTML='<span class=&quot;picker-emoji&quot;><?= htmlspecialchars($pcat['emoji_fallback']) ?></span>';">
                                    <?php else: ?>
                                        <span class="picker-emoji"><?= htmlspecialchars($pcat['emoji_fallback']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <span class="picker-card-name"><?= htmlspecialchars($pcat['nom_fr']) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <div class="picker-empty" id="pickerEmpty" style="display:none;">
                        <i class="fa-solid fa-magnifying-glass" style="font-size:2rem; margin-bottom:0.5rem; opacity:0.4;"></i>
                        <p>Aucune catégorie ne correspond à votre recherche.</p>
                    </div>
                </div>

                <div class="picker-bottom">
                    <button type="button" class="btn-cancel" onclick="switchPickerTab('custom')" style="width:100%;">
                        <i class="fa-solid fa-plus"></i> Créer ma propre catégorie
                    </button>
                </div>
            </div>

            <!-- ONGLET 2 : PERSONNALISER -->
            <div class="picker-panel" data-panel="custom">
                <form action="../actions/add_category.php" method="POST" enctype="multipart/form-data" data-turbo="false">
                    <input type="hidden" name="predefined_slug" id="add-cat-predefined-slug" value="">

                    <div id="add-cat-predefined-preview" style="display:none; align-items:center; gap:0.75rem; padding:0.75rem; background:var(--surface-muted); border-radius:0.75rem; margin-bottom:1rem;">
                        <div id="add-cat-predefined-thumb" style="width:50px; height:50px; border-radius:0.5rem; overflow:hidden; background:var(--surface); display:flex; align-items:center; justify-content:center; font-size:1.5rem; flex-shrink:0;"></div>
                        <div style="flex:1; min-width:0;">
                            <div style="font-size:0.72rem; color:var(--text-gray); font-weight:700; text-transform:uppercase; letter-spacing:0.03em;">Basé sur la bibliothèque</div>
                            <div style="font-size:0.85rem; color:var(--text-dark); font-weight:700;">Vous pouvez modifier ci-dessous</div>
                        </div>
                    </div>

                    <div class="field-group" style="margin-bottom:1rem;">
                        <label class="field-label">Nom en Français <span class="req-star">*</span></label>
                        <input type="text" name="nom" id="add-cat-nom-fr" class="form-control" placeholder="Ex: Burgers" required>
                    </div>

                    <div style="display:flex; gap:0.5rem; margin-bottom:1rem;">
                        <div class="field-group" style="flex:1;">
                            <label class="field-label">Nom en Arabe</label>
                            <input type="text" name="nom_ar" id="add-cat-nom-ar" class="form-control" placeholder="اختياري">
                        </div>
                        <div class="field-group" style="flex:1;">
                            <label class="field-label">Nom en Anglais</label>
                            <input type="text" name="nom_en" id="add-cat-nom-en" class="form-control" placeholder="Optional">
                        </div>
                    </div>

                    <div class="field-group" style="margin-bottom:1rem;">
                        <label class="field-label">Image (Optionnel)</label>

                        <label for="add-cat-image" class="upload-zone-btn">
                            <div id="add-cat-placeholder" style="display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.3rem;">
                                <i class="fa-solid fa-cloud-arrow-up" style="font-size: 1.5rem; color: var(--brand-color); margin-bottom: 0.2rem;"></i>
                                <span style="font-weight: 700; font-size: 0.85rem; color: var(--text-dark);">Choisir une image</span>
                                <span style="font-size: 0.7rem; color: var(--text-gray);">JPG, PNG, WEBP</span>
                            </div>
                            <img id="add-cat-preview" class="upload-preview-img" style="display:none; width: 100%; max-height: 120px; object-fit: contain; border-radius: 0.5rem;" alt="Aperçu">
                        </label>

                        <input type="file" id="add-cat-image" name="image_cat" accept="image/*" style="display:none;" onchange="previewCategoryImage(this, 'add-cat-placeholder', 'add-cat-preview')">
                    </div>

                    <div class="modal-actions">
                        <button type="button" class="btn-cancel" onclick="switchPickerTab('library')">Retour</button>
                        <button type="submit" class="btn-primary sheet-submit">Ajouter</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- MODAL : MODIFIER UNE CATÉGORIE             -->
    <!-- ========================================== -->
    <div id="edit-category-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box" style="max-width: 32rem; text-align: left;">
            <div class="sheet-handle"></div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                <h2 class="modal-title" style="margin: 0;">Modifier la catégorie</h2>
                <button type="button" onclick="closeEditModal()" style="background: var(--surface-muted); border: none; width: 32px; height: 32px; border-radius: 50%; font-size: 1.2rem; cursor: pointer; display: flex; align-items: center; justify-content: center; color: var(--text-gray);">&times;</button>
            </div>

            <div class="picker-tabs">
                <button type="button" class="picker-tab" data-tab="edit-custom" onclick="switchEditTab('edit-custom')">
                    <i class="fa-solid fa-pen"></i> Personnaliser
                </button>
                <button type="button" class="picker-tab" data-tab="edit-library" onclick="switchEditTab('edit-library')">
                    <i class="fa-solid fa-layer-group"></i> Changer via bibliothèque
                </button>
            </div>

            <!-- ONGLET 1 : PERSONNALISER -->
            <div class="picker-panel active" data-panel="edit-custom">
                <form action="../actions/update_category.php" method="POST" enctype="multipart/form-data" data-turbo="false">
                    <input type="hidden" name="category_id" id="edit-cat-id">
                    <input type="hidden" name="predefined_slug" id="edit-cat-predefined-slug" value="">
                    <input type="hidden" name="unlink_predefined" id="edit-cat-unlink" value="0">

                    <div id="edit-cat-link-info" style="display:none; align-items:center; gap:0.75rem; padding:0.75rem; background:var(--brand-light); border:1px solid rgba(194,65,12,0.2); border-radius:0.75rem; margin-bottom:1rem;">
                        <div id="edit-cat-link-thumb" style="width:50px; height:50px; border-radius:0.5rem; overflow:hidden; background:var(--surface); display:flex; align-items: center; justify-content: center; font-size:1.5rem; flex-shrink:0;"></div>
                        <div style="flex:1; min-width:0;">
                            <div style="font-size:0.72rem; color:var(--brand-color); font-weight:800; text-transform:uppercase; letter-spacing:0.03em;">Liée à la bibliothèque</div>
                            <div style="font-size:0.82rem; color:var(--text-dark); font-weight:600; margin-top:0.1rem;">Image héritée automatiquement</div>
                        </div>
                        <button type="button" onclick="unlinkFromLibrary()" style="background:transparent; border:none; color:var(--text-gray); font-size:0.75rem; font-weight:700; text-decoration:underline; cursor:pointer; padding:0.25rem;">Délier</button>
                    </div>

                    <div class="field-group" style="margin-bottom:1rem;">
                        <label class="field-label">Nom en Français <span class="req-star">*</span></label>
                        <input type="text" name="nom" id="edit-cat-name" class="form-control" required>
                    </div>

                    <div style="display:flex; gap:0.5rem; margin-bottom:1rem;">
                        <div class="field-group" style="flex:1;">
                            <label class="field-label">Nom en Arabe</label>
                            <input type="text" name="nom_ar" id="edit-cat-name-ar" class="form-control">
                        </div>
                        <div class="field-group" style="flex:1;">
                            <label class="field-label">Nom en Anglais</label>
                            <input type="text" name="nom_en" id="edit-cat-name-en" class="form-control">
                        </div>
                    </div>

                    <div class="field-group" style="margin-bottom:1rem;">
                        <label class="field-label">Image (Optionnel)</label>

                        <div id="edit-cat-existing-img-box" style="display:none; position:relative; margin-bottom:0.5rem; width:fit-content;">
                            <img id="edit-cat-existing-img" src="" style="width: 80px; height: 80px; border-radius:0.5rem; object-fit:cover; border: 1px solid var(--border-light);">
                            <button type="button" onclick="deleteCatImage()" style="position:absolute; top:-5px; right:-5px; background:#ef4444; color:#fff; border:none; width:24px; height:24px; border-radius:50%; cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:12px; box-shadow:0 2px 5px rgba(0,0,0,0.3);"><i class="fa-solid fa-xmark"></i></button>
                        </div>

                        <label for="edit-cat-image" class="upload-zone-btn">
                            <div id="edit-cat-placeholder" style="display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.3rem;">
                                <i class="fa-solid fa-arrow-up-from-bracket" style="font-size: 1.5rem; color: var(--brand-color); margin-bottom: 0.2rem;"></i>
                                <span style="font-weight: 700; font-size: 0.85rem; color: var(--text-dark);">Changer l'image</span>
                                <span style="font-size: 0.7rem; color: var(--text-gray);">JPG, PNG, WEBP</span>
                            </div>
                            <img id="edit-cat-preview" class="upload-preview-img" style="display:none; width: 100%; max-height: 120px; object-fit: contain; border-radius: 0.5rem;" alt="Aperçu">
                        </label>

                        <input type="file" id="edit-cat-image" name="image_cat" accept="image/*" style="display:none;" onchange="previewCategoryImage(this, 'edit-cat-placeholder', 'edit-cat-preview')">
                        <input type="hidden" name="delete_image" id="edit-cat-delete-flag" value="0">
                    </div>

                    <div class="modal-actions">
                        <button type="button" class="btn-cancel" onclick="closeEditModal()">Annuler</button>
                        <button type="submit" class="btn-primary sheet-submit">Enregistrer</button>
                    </div>
                </form>
            </div>

            <!-- ONGLET 2 : BIBLIOTHÈQUE (changer de source) -->
            <div class="picker-panel" data-panel="edit-library">
                <div class="picker-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="editPickerSearchInput" placeholder="Rechercher (Burgers, Couscous, Café...)" oninput="filterEditPredefined(this.value)" autocomplete="off">
                </div>

                <div class="picker-groups" id="editPickerGroups">
                    <div class="picker-grid">
                        <?php foreach ($predefined_all as $pcat):
                            $search_str = mb_strtolower($pcat['nom_fr'] . ' ' . $pcat['nom_ar'] . ' ' . $pcat['nom_en'], 'UTF-8');
                        ?>
                            <button type="button" class="picker-card"
                                    data-search="<?= htmlspecialchars($search_str) ?>"
                                    data-slug="<?= htmlspecialchars($pcat['slug']) ?>"
                                    data-nom-fr="<?= htmlspecialchars($pcat['nom_fr']) ?>"
                                    data-nom-ar="<?= htmlspecialchars($pcat['nom_ar']) ?>"
                                    data-nom-en="<?= htmlspecialchars($pcat['nom_en']) ?>"
                                    data-image="<?= htmlspecialchars($pcat['image_url'] ?? '') ?>"
                                    data-emoji="<?= htmlspecialchars($pcat['emoji_fallback']) ?>"
                                    onclick="applyPredefinedToEdit(this)">
                                <div class="picker-card-img">
                                    <?php if (!empty($pcat['image_url'])): ?>
                                        <img src="<?= htmlspecialchars($pcat['image_url']) ?>" alt="" loading="lazy">
                                    <?php else: ?>
                                        <span class="picker-emoji"><?= $pcat['emoji_fallback'] ?></span>
                                    <?php endif; ?>
                                </div>
                                <span class="picker-card-name"><?= htmlspecialchars($pcat['nom_fr']) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <div class="picker-empty" id="editPickerEmpty" style="display:none;">
                        <p>Aucune catégorie ne correspond.</p>
                    </div>
                </div>

                <div class="picker-bottom">
                    <button type="button" class="btn-cancel" onclick="switchEditTab('edit-custom')" style="width:100%;">
                        <i class="fa-solid fa-arrow-left"></i> Retour
                    </button>
                </div>
            </div>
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
                        <?php foreach ($categories as $cat): ?>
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
                    <input type="file" id="importFile" accept=".csv,text/csv,.txt" class="form-control">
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

    <!-- MODAL : AJOUT RAPIDE -->
    <div id="quick-add-modal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-box sheet-box" style="max-width: 30rem; text-align: left;">
            <div class="sheet-handle"></div>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <div>
                    <h2 class="modal-title" style="margin:0;">Ajout rapide</h2>
                    <p id="quickAddCatName" style="margin:0.25rem 0 0; font-size:0.85rem; color:var(--text-gray);"></p>
                </div>
                <button type="button" onclick="closeQuickAddModal()" style="background:var(--surface-muted); border:none; width:40px; height:40px; border-radius:50%; font-size:1.3rem; cursor:pointer; color:var(--text-gray);">&times;</button>
            </div>
            <form id="quickAddForm" onsubmit="submitQuickAdd(event)">
                <input type="hidden" name="category_id" id="quickAddCategoryId" value="">
                <div class="field-group" style="margin-bottom:0.9rem;">
                    <label class="field-label" for="quickAddNom">Nom du plat</label>
                    <input type="text" id="quickAddNom" name="nom" class="form-control" placeholder="Ex. : Pizza Margherita" autocomplete="off">
                </div>
                <div class="field-group" style="margin-bottom:1rem;">
                    <label class="field-label" for="quickAddPrix">Prix (DA)</label>
                    <input type="number" id="quickAddPrix" name="prix" class="form-control" placeholder="800" min="0" step="1" inputmode="numeric">
                </div>
                <p style="font-size:0.8rem; color:var(--text-gray); margin:-0.25rem 0 1rem;">La photo et la description se font après, en touchant le plat.</p>
                <div class="modal-actions">
                    <button type="button" class="btn-cancel" onclick="closeQuickAddModal()">Annuler</button>
                    <button type="submit" class="btn-confirm" id="quickAddSubmitBtn" style="background:var(--brand-color);"><i class="fa-solid fa-plus"></i> Ajouter</button>
                </div>
            </form>
        </div>
    </div>

    <!-- BARRE D'ACTIONS GROUPÉES (mode sélection) -->
    <div id="selectionBar" class="selection-bar" style="display:none;">
        <span class="selection-bar-count" id="selectionBarCount">0 plat sélectionné</span>
        <div class="selection-bar-actions">
            <button type="button" class="selection-btn selection-btn-ok" id="bulkAvailableBtn" onclick="doBulkAction('available')" disabled><i class="fa-solid fa-circle-check"></i> Mettre en vente</button>
            <button type="button" class="selection-btn" id="bulkOutBtn" onclick="doBulkAction('out')" disabled><i class="fa-solid fa-ban"></i> Épuiser</button>
            <button type="button" class="selection-btn selection-btn-danger" id="bulkDeleteBtn" onclick="confirmBulkDelete()" disabled><i class="fa-solid fa-trash"></i> Supprimer</button>
            <button type="button" class="selection-btn" onclick="toggleSelectionMode()"><i class="fa-solid fa-xmark"></i> Quitter</button>
        </div>
    </div>

    <!-- TOAST -->
    <div id="toast" class="toast" role="status" aria-live="polite">
        <span id="toastMessage">Action réussie</span>
        <button type="button" id="toastUndoBtn" onclick="undoPriceChange()" style="display:none; margin-left:1rem; background:none; border:none; color:#60a5fa; font-weight:bold; cursor:pointer;">Annuler</button>
    </div>

    <!-- MODAL : FORMULAIRE PLAT (Turbo Frame) -->
    <div id="item-modal" class="modal-overlay" role="dialog" aria-modal="true" onclick="closeItemModal(event)">
        <div class="modal-box sheet-box" style="padding: 0; background: transparent; box-shadow: none; overflow-y: auto; max-height: 90vh;" onclick="event.stopPropagation()">
            <turbo-frame id="item-form-frame"></turbo-frame>
        </div>
    </div>

<script>
    let currentCategoryId = <?= $first_category_id ?? 'null' ?>;
    let priceSaveTimeouts = {};
    let currentItemFilter = 'tous';
    let lastUndoData = null;

    // 1. CHANGEMENT DE CATÉGORIE
    function switchTab(catId) {
        currentCategoryId = catId;
        document.getElementById('searchInput').value = '';
        document.getElementById('clearSearchBtn').style.display = 'none';
        currentItemFilter = 'tous';
        document.querySelectorAll('.menu-filter-chip').forEach(chip => {
            chip.classList.toggle('active', chip.dataset.filter === 'tous');
        });
        if (document.body.classList.contains('selection-mode')) toggleSelectionMode();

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

        setTimeout(() => {
            if (targetElement) {
                const stickyContainer = document.getElementById('smartSticky');
                const stickyHeight = stickyContainer ? stickyContainer.offsetHeight : 0;
                const elementPosition = targetElement.getBoundingClientRect().top + window.scrollY;

                window.scrollTo({
                    top: elementPosition - stickyHeight - 10,
                    behavior: 'smooth'
                });
            }
        }, 50);
    }

    // 2. AUTO-SAVE DU PRIX
    function autoSavePrice(itemId, inputEl) {
        const newPrice = inputEl.value;
        const oldPrice = inputEl.getAttribute('data-old-price');
        if (newPrice === oldPrice) return;

        clearTimeout(priceSaveTimeouts[itemId]);
        priceSaveTimeouts[itemId] = setTimeout(() => {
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
                            autoSavePrice(itemId, inputEl);
                        });
                    } else {
                        inputEl.value = oldPrice;
                        showToast(data.message || 'Erreur de sauvegarde');
                    }
                })
                .catch(() => {
                    inputEl.value = oldPrice;
                    showToast('Erreur réseau : le prix n’a pas été enregistré');
                });
        }, 800);
    }

    // 2b. RETIRER LA PROMO
    function clearPromo(itemId, el) {
        const formData = new FormData();
        formData.append('action', 'clear_promo');
        formData.append('item_id', itemId);
        fetch('../actions/update_item.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    const row = el.closest('.item-compact-row');
                    if (row) {
                        row.dataset.promo = '0';
                        const badge = row.querySelector('.promo-badge');
                        if (badge) badge.remove();
                    }
                    closeKebab();
                    showToast('Promotion retirée');
                } else {
                    showToast('Erreur de sauvegarde');
                }
            })
            .catch(() => showToast('Erreur réseau'));
    }

    // 3. TOGGLE DISPO
    function toggleDispoSwitch(itemId, checkboxEl) {
        const previousChecked = !checkboxEl.checked;
        const formData = new FormData();
        formData.append('action', 'toggle_dispo');
        formData.append('item_id', itemId);

        fetch('../actions/update_item.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                const row = checkboxEl.closest('.item-compact-row');
                if (data.success) {
                    const isAvailable = !!data.new_status;
                    checkboxEl.checked = isAvailable;
                    if (row) {
                        row.dataset.disponible = isAvailable ? '1' : '0';
                        const statusText = row.querySelector('.item-status-text');
                        if (isAvailable) {
                            row.classList.remove('is-out-stock');
                            if (statusText) statusText.textContent = 'Disponible';
                            showToast('Plat marqué disponible');
                        } else {
                            row.classList.add('is-out-stock');
                            if (statusText) statusText.textContent = 'Épuisé';
                            showToast('Plat marqué épuisé');
                        }
                        if (isAvailable !== previousChecked) {
                            updateOutOfStockBadge(isAvailable ? -1 : 1);
                        }
                    }
                } else {
                    checkboxEl.checked = previousChecked;
                    showToast(data.message || 'Erreur : le statut n’a pas été enregistré');
                }
            })
            .catch(() => {
                checkboxEl.checked = previousChecked;
                showToast('Erreur réseau : le statut n’a pas été enregistré');
            });
    }

    function updateOutOfStockBadge(delta) {
        const badge = document.getElementById('outOfStockCount');
        const valueEl = document.getElementById('outOfStockCountValue');
        if (!badge || !valueEl) return;
        const next = Math.max(0, (parseInt(valueEl.textContent, 10) || 0) + delta);
        valueEl.textContent = next;
        badge.style.display = next > 0 ? 'inline-flex' : 'none';
    }

    // 4. MENU KEBAB
    function toggleKebab(e, btn) {
        e.stopPropagation();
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

    // ==========================================
    // CLAVIER MOBILE : les fenêtres restent visibles au-dessus du clavier
    // ==========================================
    (function () {
        var vv = window.visualViewport;
        if (!vv) return;
        var root = document.documentElement;
        function updateViewport() {
            var kb = Math.max(0, window.innerHeight - vv.height - vv.offsetTop);
            root.style.setProperty('--kb-height', kb + 'px');
            root.style.setProperty('--vv-height', vv.height + 'px');
        }
        if (window.__fennecVV) {
            vv.removeEventListener('resize', window.__fennecVV);
            vv.removeEventListener('scroll', window.__fennecVV);
        }
        window.__fennecVV = updateViewport;
        vv.addEventListener('resize', updateViewport);
        vv.addEventListener('scroll', updateViewport);
        updateViewport();

        // Quand on touche un champ de recherche de la bibliothèque, on le garde dans la zone visible
        ['pickerSearchInput', 'editPickerSearchInput'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) {
                el.addEventListener('focus', function () {
                    setTimeout(function () { el.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }, 350);
                });
            }
        });
    })();

    // ==========================================
    // 6. AJOUT DE CATÉGORIE
    // ==========================================
    function openAddCategoryModal() {
        document.getElementById('add-cat-predefined-slug').value = '';
        document.getElementById('add-cat-nom-fr').value = '';
        document.getElementById('add-cat-nom-ar').value = '';
        document.getElementById('add-cat-nom-en').value = '';
        document.getElementById('add-cat-preview').style.display = 'none';
        document.getElementById('add-cat-placeholder').style.display = 'flex';
        document.getElementById('add-cat-predefined-preview').style.display = 'none';
        document.getElementById('add-cat-image').value = '';

        const searchInput = document.getElementById('pickerSearchInput');
        if (searchInput) { searchInput.value = ''; filterPredefined(''); }

        switchPickerTab('library');
        document.getElementById('add-category-modal').classList.add('active');
    }

    function closeAddCategoryModal() {
        document.getElementById('add-category-modal').classList.remove('active');
    }

    function switchPickerTab(tab) {
        document.querySelectorAll('#add-category-modal .picker-tab').forEach(t => t.classList.toggle('active', t.dataset.tab === tab));
        document.querySelectorAll('#add-category-modal .picker-panel').forEach(p => p.classList.toggle('active', p.dataset.panel === tab));
    }

    function selectPredefined(card) {
        const slug = card.dataset.slug;
        const nomFr = card.dataset.nomFr;
        const nomAr = card.dataset.nomAr;
        const nomEn = card.dataset.nomEn;
        let image = card.dataset.image;
        const emoji = card.dataset.emoji;
        
        // Fallback : si pas d'URL en base, construire depuis le slug
        if (!image) {
            image = '/assets/predefined/categories/' + slug + '.webp';
        }

        document.getElementById('add-cat-predefined-slug').value = slug;
        document.getElementById('add-cat-nom-fr').value = nomFr;
        document.getElementById('add-cat-nom-ar').value = nomAr;
        document.getElementById('add-cat-nom-en').value = nomEn;

        const preview = document.getElementById('add-cat-predefined-preview');
        const thumb = document.getElementById('add-cat-predefined-thumb');
        if (image) {
            thumb.innerHTML = '<img src="' + image + '" style="width:100%; height:100%; object-fit:cover;">';
        } else {
            thumb.innerHTML = '<span style="font-size:1.5rem;">' + emoji + '</span>';
        }
        preview.style.display = 'flex';

        switchPickerTab('custom');
    }

    function filterPredefined(query) {
        query = query.toLowerCase().trim();
        let totalVisible = 0;

        document.querySelectorAll('#pickerGroups .picker-card').forEach(card => {
            const match = !query || (card.dataset.search || '').includes(query);
            card.style.display = match ? '' : 'none';
            if (match) totalVisible++;
        });

        document.getElementById('pickerEmpty').style.display = totalVisible === 0 ? 'block' : 'none';
    }

    // ==========================================
    // 7. MODIFICATION DE CATÉGORIE
    // ==========================================
    function openEditCategory(element) {
        document.getElementById('edit-cat-id').value = element.getAttribute('data-id');
        document.getElementById('edit-cat-name').value = element.getAttribute('data-nom');
        document.getElementById('edit-cat-name-ar').value = element.getAttribute('data-nom-ar') || '';
        document.getElementById('edit-cat-name-en').value = element.getAttribute('data-nom-en') || '';

        const slug = element.getAttribute('data-predefined-slug') || '';
        const imgUrl = element.getAttribute('data-image-url') || '';

        document.getElementById('edit-cat-predefined-slug').value = slug;
        document.getElementById('edit-cat-unlink').value = '0';

        const existingBox = document.getElementById('edit-cat-existing-img-box');
        if (imgUrl && imgUrl !== '') {
            document.getElementById('edit-cat-existing-img').src = imgUrl;
            existingBox.style.display = 'block';
        } else {
            existingBox.style.display = 'none';
        }

        const linkInfo = document.getElementById('edit-cat-link-info');
        if (slug) {
            const thumb = document.getElementById('edit-cat-link-thumb');
            const emoji = element.getAttribute('data-predefined-emoji') || '🍽️';
            if (imgUrl) {
                thumb.innerHTML = '<img src="' + imgUrl + '" style="width:100%;height:100%;object-fit:cover;">';
            } else {
                thumb.innerHTML = '<span style="font-size:1.5rem;">' + emoji + '</span>';
            }
            linkInfo.style.display = 'flex';
        } else {
            linkInfo.style.display = 'none';
        }

        document.getElementById('edit-cat-delete-flag').value = '0';
        document.getElementById('edit-cat-preview').style.display = 'none';
        document.getElementById('edit-cat-placeholder').style.display = 'flex';
        document.getElementById('edit-cat-image').value = '';

        const searchInput = document.getElementById('editPickerSearchInput');
        if (searchInput) { searchInput.value = ''; filterEditPredefined(''); }

        switchEditTab('edit-custom');
        document.getElementById('edit-category-modal').classList.add('active');
    }

    function closeEditModal() {
        document.getElementById('edit-category-modal').classList.remove('active');
    }

    function switchEditTab(tab) {
        document.querySelectorAll('#edit-category-modal .picker-tab').forEach(t => t.classList.toggle('active', t.dataset.tab === tab));
        document.querySelectorAll('#edit-category-modal .picker-panel').forEach(p => p.classList.toggle('active', p.dataset.panel === tab));
    }

    function applyPredefinedToEdit(card) {
        const slug = card.dataset.slug;
        const nomFr = card.dataset.nomFr;
        const nomAr = card.dataset.nomAr;
        const nomEn = card.dataset.nomEn;
        let image = card.dataset.image;
        const emoji = card.dataset.emoji;
        
        if (!image) {
            image = '/assets/predefined/categories/' + slug + '.webp';
        }

        document.getElementById('edit-cat-predefined-slug').value = slug;
        document.getElementById('edit-cat-unlink').value = '0';
        document.getElementById('edit-cat-name').value = nomFr;
        document.getElementById('edit-cat-name-ar').value = nomAr;
        document.getElementById('edit-cat-name-en').value = nomEn;

        const thumb = document.getElementById('edit-cat-link-thumb');
        if (image) {
            thumb.innerHTML = '<img src="' + image + '" style="width:100%;height:100%;object-fit:cover;">';
        } else {
            thumb.innerHTML = '<span style="font-size:1.5rem;">' + emoji + '</span>';
        }
        document.getElementById('edit-cat-link-info').style.display = 'flex';

        document.getElementById('edit-cat-delete-flag').value = '1';
        document.getElementById('edit-cat-existing-img-box').style.display = 'none';
        document.getElementById('edit-cat-preview').style.display = 'none';
        document.getElementById('edit-cat-placeholder').style.display = 'flex';
        document.getElementById('edit-cat-image').value = '';

        switchEditTab('edit-custom');
    }

    function unlinkFromLibrary() {
        document.getElementById('edit-cat-predefined-slug').value = '';
        document.getElementById('edit-cat-unlink').value = '1';
        document.getElementById('edit-cat-link-info').style.display = 'none';
    }

    function filterEditPredefined(query) {
        query = query.toLowerCase().trim();
        let totalVisible = 0;

        document.querySelectorAll('#editPickerGroups .picker-card').forEach(card => {
            const match = !query || (card.dataset.search || '').includes(query);
            card.style.display = match ? '' : 'none';
            if (match) totalVisible++;
        });

        document.getElementById('editPickerEmpty').style.display = totalVisible === 0 ? 'block' : 'none';
    }

    function deleteCatImage() {
        document.getElementById('edit-cat-existing-img-box').style.display = 'none';
        document.getElementById('edit-cat-delete-flag').value = '1';
    }

    // 8. MODALES SUPPRESSION/DUPLICATION
    function openDeleteModal(url, message) {
        document.getElementById('modal-message').innerHTML = message;
        const confirmBtn = document.getElementById('modal-confirm-btn');
        confirmBtn.href = url;
        confirmBtn.onclick = null;
        document.getElementById('delete-modal').classList.add('active');
    }
    function closeModal() { document.getElementById('delete-modal').classList.remove('active'); }

    function openDuplicateModal(url, message) {
        document.getElementById('duplicate-modal-message').innerHTML = message;
        document.getElementById('duplicate-confirm-btn').href = url;
        document.getElementById('duplicate-modal').classList.add('active');
    }
    function closeDuplicateModal() { document.getElementById('duplicate-modal').classList.remove('active'); }

    function triggerDeleteCategory(btn) {
        const url   = btn.getAttribute('data-delete-url');
        const name  = btn.getAttribute('data-delete-label') || 'cette catégorie';
        const count = parseInt(btn.getAttribute('data-item-count') || '0', 10);

        let message = 'Supprimer la catégorie « ' + name + ' » ?';

        if (count > 0) {
            message += '<br><br><span style="color:#dc2626; font-weight:700; font-size:0.9rem;">⚠️ Attention : ' 
                     + count + ' plat' + (count > 1 ? 's' : '') 
                     + ' ser' + (count > 1 ? 'ont' : 'a') 
                     + ' également supprimé' + (count > 1 ? 's' : '') 
                     + '.</span>';
        }

        openDeleteModal(url, message);
    }

    // 9. PREVIEW IMAGE CATÉGORIE
    function previewCategoryImage(input, placeholderId, previewId) {
        if (input.files && input.files[0]) {
            const file = input.files[0];
            const reader = new FileReader();

            reader.onload = function(e) {
                const img = new Image();
                img.onload = function() {
                    const canvas = document.createElement('canvas');
                    const MAX_WIDTH = 800;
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

                    const compressedBase64 = canvas.toDataURL('image/jpeg', 0.8);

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

                    fetch(compressedBase64)
                        .then(res => res.blob())
                        .then(blob => {
                            const compressedFile = new File([blob], "image.jpg", { type: "image/jpeg" });
                            const dataTransfer = new DataTransfer();
                            dataTransfer.items.add(compressedFile);
                            input.files = dataTransfer.files;
                        });
                };
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        }
    }

    // 10. RECHERCHE PLATS + FILTRES
    function normalizeSearchText(text) {
        return String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
    }

    function itemMatchesFilter(itemEl, filter) {
        switch (filter) {
            case 'disponibles': return itemEl.dataset.disponible === '1';
            case 'epuises': return itemEl.dataset.disponible === '0';
            case 'promos': return itemEl.dataset.promo === '1';
            default: return true;
        }
    }

    function setItemFilter(filter) {
        if (document.body.classList.contains('selection-mode')) toggleSelectionMode();
        currentItemFilter = filter;
        document.querySelectorAll('.menu-filter-chip').forEach(chip => {
            chip.classList.toggle('active', chip.dataset.filter === filter);
        });
        filterItems();
    }

    function openItemEdit(event) {
        if (event.target.closest('input, button, label, a, .switch, .item-actions-menu, .item-price-wrap')) return;
        const row = event.currentTarget.closest('.item-compact-row');
        if (!row) return;
        if (document.body.classList.contains('selection-mode')) {
            const checkbox = row.querySelector('.item-select-input');
            if (checkbox) { checkbox.checked = !checkbox.checked; updateSelectionBar(); }
            return;
        }
        const link = row.querySelector('.kebab-dropdown a[href^="item_form.php?id="]');
        if (link) link.click();
    }

    // 10b. MODE SÉLECTION / ACTIONS GROUPÉES
    function toggleSelectionMode() {
        const turningOn = !document.body.classList.contains('selection-mode');
        document.body.classList.toggle('selection-mode', turningOn);
        const btn = document.getElementById('selectionModeBtn');
        if (btn) {
            btn.classList.toggle('active', turningOn);
            btn.innerHTML = turningOn
                ? '<i class="fa-solid fa-xmark"></i> <span class="btn-label">Quitter</span>'
                : '<i class="fa-solid fa-check-square"></i> <span class="btn-label">Sélect.</span>';
        }
        if (!turningOn) {
            document.querySelectorAll('.item-select-input:checked').forEach(cb => { cb.checked = false; });
        }
        updateSelectionBar();
    }

    function getSelectedRows() {
        return Array.from(document.querySelectorAll('.item-select-input:checked'))
            .map(cb => cb.closest('.item-compact-row'))
            .filter(row => row);
    }

    function updateSelectionBar() {
        const bar = document.getElementById('selectionBar');
        const countEl = document.getElementById('selectionBarCount');
        if (!bar || !countEl) return;
        const modeOn = document.body.classList.contains('selection-mode');
        bar.style.display = modeOn ? 'flex' : 'none';
        const count = document.querySelectorAll('.item-select-input:checked').length;
        countEl.textContent = count === 0 ? 'Aucun plat sélectionné' : (count + ' plat' + (count > 1 ? 's' : '') + ' sélectionné' + (count > 1 ? 's' : ''));
        ['bulkAvailableBtn', 'bulkOutBtn', 'bulkDeleteBtn'].forEach(id => {
            const b = document.getElementById(id);
            if (b) b.disabled = count === 0;
        });
    }

    function doBulkAction(kind) {
        const rows = getSelectedRows();
        if (rows.length === 0) { showToast('Sélectionnez au moins un plat'); return; }

        const ids = rows.map(row => row.dataset.id);
        const formData = new FormData();
        if (kind === 'delete') {
            formData.append('action', 'delete');
        } else {
            formData.append('action', 'set_dispo');
            formData.append('disponible', kind === 'available' ? '1' : '0');
        }
        ids.forEach(id => formData.append('ids[]', id));

        const wasOutOfStock = rows.filter(row => row.dataset.disponible === '0').length;

        fetch('../actions/bulk_items.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (!data.success) {
                    showToast(data.message || 'Erreur : rien n’a été enregistré');
                    return;
                }
                if (kind === 'available' || kind === 'out') {
                    const available = kind === 'available';
                    rows.forEach(row => {
                        row.dataset.disponible = available ? '1' : '0';
                        const statusText = row.querySelector('.item-status-text');
                        if (available) {
                            row.classList.remove('is-out-stock');
                            if (statusText) statusText.textContent = 'Disponible';
                        } else {
                            row.classList.add('is-out-stock');
                            if (statusText) statusText.textContent = 'Épuisé';
                        }
                    });
                    const delta = available ? -wasOutOfStock : (rows.length - wasOutOfStock);
                    if (delta !== 0) updateOutOfStockBadge(delta);
                    showToast(rows.length + ' plat' + (rows.length > 1 ? 's' : '') + (available ? ' mis en vente' : ' marqué(s) épuisé(s)'));
                } else {
                    rows.forEach(row => {
                        const sec = row.closest('.category-block');
                        row.remove();
                        if (sec) {
                            const counter = sec.querySelector('.category-count');
                            if (counter) counter.textContent = Math.max(0, (parseInt(counter.textContent, 10) || 0) - 1);
                            const list = sec.querySelector('.items-list-container');
                            if (list && !list.querySelector('.searchable-item')) {
                                list.insertAdjacentHTML('afterbegin', '<div class="empty-category-box"><p>Aucun plat dans cette catégorie.</p></div>');
                            }
                        }
                    });
                    if (wasOutOfStock > 0) updateOutOfStockBadge(-wasOutOfStock);
                    showToast(rows.length + ' plat' + (rows.length > 1 ? 's supprimés' : ' supprimé'));
                }
                toggleSelectionMode();
            })
            .catch(() => showToast('Erreur réseau : rien n’a été enregistré'));
    }

    function confirmBulkDelete() {
        const rows = getSelectedRows();
        if (rows.length === 0) { showToast('Sélectionnez au moins un plat'); return; }
        const confirmBtn = document.getElementById('modal-confirm-btn');
        confirmBtn.setAttribute('href', '#');
        confirmBtn.onclick = (e) => { e.preventDefault(); closeModal(); doBulkAction('delete'); };
        openDeleteModal('#', 'Supprimer <strong>' + rows.length + ' plat' + (rows.length > 1 ? 's' : '') + '</strong> ?<br>Cette action est définitive.');
        // openDeleteModal réécrit href/onclick : on réimpose notre confirmation
        confirmBtn.setAttribute('href', '#');
        confirmBtn.onclick = (e) => { e.preventDefault(); closeModal(); doBulkAction('delete'); };
    }

    // 10c. AJOUT RAPIDE (modal)
    function openQuickAddModal(catId, catName) {
        const modal = document.getElementById('quick-add-modal');
        const idInput = document.getElementById('quickAddCategoryId');
        const nameEl = document.getElementById('quickAddCatName');
        const form = document.getElementById('quickAddForm');
        if (idInput) idInput.value = String(catId || '');
        if (nameEl) nameEl.textContent = catName ? ('Dans : ' + catName) : '';
        if (form) form.reset();
        if (idInput) idInput.value = String(catId || '');
        if (modal) modal.classList.add('active');
        setTimeout(() => { const n = document.getElementById('quickAddNom'); if (n) n.focus(); }, 80);
    }
    function closeQuickAddModal() {
        const modal = document.getElementById('quick-add-modal');
        if (modal) modal.classList.remove('active');
    }
    const _quickAddModal = document.getElementById('quick-add-modal');
    if (_quickAddModal) _quickAddModal.addEventListener('click', function(e) { if (e.target === this) closeQuickAddModal(); });

    function submitQuickAdd(event, categoryId) {
        event.preventDefault();
        const form = event.currentTarget;
        const idInput = form.querySelector('input[name="category_id"]');
        const nomInput = form.querySelector('input[name="nom"]');
        const prixInput = form.querySelector('input[name="prix"]');
        const submitBtn = form.querySelector('#quickAddSubmitBtn') || form.querySelector('button[type="submit"]');
        const catId = categoryId || (idInput ? idInput.value : '');
        if (submitBtn) submitBtn.disabled = true;

        fetch('../actions/quick_add_item.php', { method: 'POST', body: new FormData(form) })
            .then(res => res.json())
            .then(data => {
                if (!data.success) {
                    showToast(data.message || 'Erreur : le plat n’a pas été ajouté');
                    return;
                }
                const sec = document.getElementById('cat-' + catId);
                if (sec) {
                    const list = sec.querySelector('.items-list-container');
                    const emptyBox = list ? list.querySelector('.empty-category-box') : null;
                    if (emptyBox) emptyBox.remove();
                    if (list) list.insertAdjacentHTML('beforeend', data.row_html);
                    const counter = sec.querySelector('.category-count');
                    if (counter) counter.textContent = (parseInt(counter.textContent, 10) || 0) + 1;
                }
                showToast('Plat ajouté');
                closeQuickAddModal();
            })
            .catch(() => showToast('Erreur réseau : le plat n’a pas été ajouté'))
            .finally(() => { if (submitBtn) submitBtn.disabled = false; });
    }

    function filterItems() {
        const rawQuery = document.getElementById('searchInput').value;
        const query = normalizeSearchText(rawQuery);
        document.getElementById('clearSearchBtn').style.display = rawQuery.length > 0 ? 'flex' : 'none';

        const hasSearch = query !== '';
        const hasFilter = currentItemFilter !== 'tous';

        if (!hasSearch && !hasFilter) {
            document.querySelectorAll('.category-block').forEach(sec => {
                sec.style.display = '';
                sec.querySelectorAll('.searchable-item').forEach(item => {
                    item.style.display = 'flex';
                });
                if (sec.id === 'cat-' + currentCategoryId) sec.classList.add('active-category');
                else sec.classList.remove('active-category');
            });
            document.getElementById('noResultsMsg').style.display = 'none';
            return;
        }

        document.querySelectorAll('.category-block').forEach(sec => sec.classList.add('active-category'));
        let hasResults = false;

        document.querySelectorAll('.category-block').forEach(sec => {
            let hasCatResults = false;
            sec.querySelectorAll('.searchable-item').forEach(item => {
                const nameEl = item.querySelector('.item-search-name');
                const name = normalizeSearchText(nameEl ? nameEl.textContent : '');
                const matchesSearch = !hasSearch || name.includes(query);
                const matchesFilter = itemMatchesFilter(item, currentItemFilter);
                if (matchesSearch && matchesFilter) {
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

    // 11. THEME SOMBRE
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

    // 12. MODALE PLAT (Turbo Frame)
    document.addEventListener("turbo:frame-load", (e) => {
        if (e.target.id === "item-form-frame") {
            document.getElementById("item-modal").classList.add("active");
            document.body.style.overflow = 'hidden';
        }
    });

    function closeItemModal(e) {
        if (e && e.target !== e.currentTarget) return;
        document.getElementById("item-modal").classList.remove("active");
        document.getElementById("item-form-frame").innerHTML = "";
        document.body.style.overflow = '';
    }
    // 14. IMPORT MENU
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
            if (!data.success) { showToast(data.message || 'Erreur : import impossible.'); return; }
            showToast((data.imported || 0) + ' plat(s) ajouté(s).');
            closeImportModal();
            setTimeout(() => window.location.reload(), 700);
        } catch (err) {
            showToast('Erreur réseau : import impossible.');
        } finally {
            if (btn) btn.disabled = false;
        }
    }

    document.addEventListener("turbo:before-cache", () => {
        closeItemModal();
        closeQuickAddModal();
        closeImportModal();
    });
</script>
</body>
</html>