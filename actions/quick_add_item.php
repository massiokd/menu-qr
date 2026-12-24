<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'gerant') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Non autorisé']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Méthode non autorisée']);
    exit;
}

$pdo = getDB();
$resto_id = (int)$_SESSION['restaurant_id'];
$category_id = (int)($_POST['category_id'] ?? 0);
$nom = trim((string)($_POST['nom'] ?? ''));
$prix_raw = trim((string)($_POST['prix'] ?? ''));

if ($nom === '') {
    echo json_encode(['success' => false, 'message' => 'Indiquez le nom du plat.']);
    exit;
}
if ($prix_raw === '' || !is_numeric($prix_raw) || (float)$prix_raw < 0) {
    echo json_encode(['success' => false, 'message' => 'Prix invalide : indiquez un prix de 0 DA ou plus.']);
    exit;
}
$prix = (float)$prix_raw;

// Vérifier que la catégorie appartient bien au restaurant connecté
$stmtCat = $pdo->prepare("SELECT * FROM categories WHERE id = ? AND restaurant_id = ?");
$stmtCat->execute([$category_id, $resto_id]);
$cat = $stmtCat->fetch();
if (!$cat) {
    echo json_encode(['success' => false, 'message' => 'Catégorie introuvable']);
    exit;
}

$stmtOrder = $pdo->prepare("SELECT COALESCE(MAX(ordre), -1) + 1 FROM items WHERE category_id = ?");
$stmtOrder->execute([$category_id]);
$new_ordre = (int)$stmtOrder->fetchColumn();

$stmt = $pdo->prepare("INSERT INTO items (category_id, nom, description, prix, disponible, ordre) VALUES (?, ?, '', ?, true, ?) RETURNING id");
$stmt->execute([$category_id, $nom, $prix, $new_ordre]);
$new_id = (int)$stmt->fetchColumn();

clearMenuCacheByRestaurant($pdo, $resto_id);

// Image résolue de la catégorie (repli si le plat n'a pas de photo propre)
$resolved_image = $cat['image_url'] ?? '';
if (empty($resolved_image) && !empty($cat['predefined_slug'])) {
    $stmtPre = $pdo->prepare("SELECT image_url FROM predefined_categories WHERE slug = ?");
    $stmtPre->execute([$cat['predefined_slug']]);
    $resolved_image = (string)($stmtPre->fetchColumn() ?: '');
}

$item_name_js = htmlspecialchars(addslashes($nom), ENT_QUOTES, 'UTF-8');
ob_start();
?>
<div class="item-compact-row searchable-item" data-id="<?= $new_id ?>"
     data-disponible="1" data-promo="0" data-has-photo="0">
    <label class="item-select-check" title="Sélectionner ce plat">
        <input type="checkbox" class="item-select-input" data-id="<?= $new_id ?>" onchange="updateSelectionBar()">
    </label>
    <div class="item-thumb" onclick="openItemEdit(event)" title="Modifier le plat">
        <?php if (!empty($resolved_image)): ?>
            <img src="<?= htmlspecialchars($resolved_image, ENT_QUOTES, 'UTF-8') ?>" alt="Photo" loading="lazy">
        <?php else: ?>
            <div class="thumb-placeholder"><i class="fa-solid fa-utensils"></i></div>
        <?php endif; ?>
    </div>
    <div class="item-info" onclick="openItemEdit(event)" title="Modifier le plat">
        <h3 class="item-name item-search-name"><?= htmlspecialchars($nom, ENT_QUOTES, 'UTF-8') ?></h3>
        <div class="item-status-text">Disponible <span class="item-edit-hint"><i class="fa-solid fa-pen"></i> Modifier</span></div>
        <div class="item-badges"></div>
    </div>
    <div class="item-controls">
        <div class="item-price-wrap">
            <input type="number" class="price-input-compact" value="<?= (int)$prix ?>" data-old-price="<?= (int)$prix ?>"
                   onchange="autoSavePrice(<?= $new_id ?>, this)" onblur="autoSavePrice(<?= $new_id ?>, this)" step="50" inputmode="numeric">
            <span class="currency">DA</span>
        </div>
        <label class="switch">
            <input type="checkbox" checked onchange="toggleDispoSwitch(<?= $new_id ?>, this)">
            <span class="slider"></span>
        </label>
    </div>
    <div class="item-actions-menu">
        <button type="button" class="btn-kebab" onclick="toggleKebab(event, this)" aria-label="Actions du plat"><i class="fa-solid fa-ellipsis-vertical"></i></button>
        <div class="kebab-dropdown">
            <a href="item_form.php?id=<?= $new_id ?>" data-turbo-frame="item-form-frame"><i class="fa-solid fa-pen"></i> Modifier</a>
            <a href="#" onclick="openDuplicateModal('../actions/duplicate_item.php?id=<?= $new_id ?>', 'Dupliquer le plat <strong><?= $item_name_js ?></strong> ?')"><i class="fa-solid fa-copy"></i> Dupliquer</a>
            <a href="#" class="text-danger" onclick="openDeleteModal('../actions/delete_item.php?id=<?= $new_id ?>', 'Supprimer <?= $item_name_js ?> ?')"><i class="fa-solid fa-trash"></i> Supprimer</a>
        </div>
    </div>
</div>
<?php
$row_html = ob_get_clean();

echo json_encode(['success' => true, 'id' => $new_id, 'row_html' => $row_html]);
