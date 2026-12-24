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
$item_id = $_GET['id'] ?? null;
$cat_id = $_GET['cat_id'] ?? null;

$item = [
    'nom' => '',
    'description' => '',
    'prix' => '',
    'ancien_prix' => '',
    'image_url' => '',
    'category_id' => $cat_id,
    'nom_ar' => '',
    'description_ar' => '',
    'nom_en' => '',
    'description_en' => '',
    'tags' => ''
];

if ($item_id) {
    $stmt = $pdo->prepare("SELECT i.* FROM items i JOIN categories c ON i.category_id = c.id WHERE i.id = ? AND c.restaurant_id = ?");
    $stmt->execute([$item_id, $resto_id]);
    $item = $stmt->fetch();
    if (!$item) {
        die("Plat introuvable.");
    }
}

$stmtCat = $pdo->prepare("SELECT * FROM categories WHERE restaurant_id = ? ORDER BY ordre ASC");
$stmtCat->execute([$resto_id]);
$categories = $stmtCat->fetchAll();
// Charger les suppléments existants (si on modifie)
$current_supplements = [];
if ($item_id) {
    $stmtSupp = $pdo->prepare("SELECT * FROM item_supplements WHERE item_id = ? ORDER BY ordre ASC");
    $stmtSupp->execute([$item_id]);
    $current_supplements = $stmtSupp->fetchAll();
}

// Charger la bibliothèque de suppléments
$stmtPreSupp = $pdo->query("SELECT * FROM predefined_supplements WHERE is_active = true ORDER BY ordre ASC");
$predefined_supplements = $stmtPreSupp->fetchAll();

// Petit lookup pour retrouver un supplément prédéfini par son nom FR
$predefined_by_name = [];
foreach ($predefined_supplements as $ps) {
    $predefined_by_name[strtolower($ps['nom_fr'])] = $ps;
}

// Suppléments habituels du restaurant : agrégés depuis item_supplements (sans migration),
// prix le plus fréquent pour chaque nom, triés par fréquence d'utilisation.
$stmtHabitual = $pdo->prepare("
    SELECT s.nom_fr, s.nom_ar, s.nom_en,
           (MODE() WITHIN GROUP (ORDER BY s.prix)) AS prix_habituel,
           COUNT(*) AS nb_usages
    FROM item_supplements s
    JOIN items i ON s.item_id = i.id
    JOIN categories c ON i.category_id = c.id
    WHERE c.restaurant_id = ?
    GROUP BY s.nom_fr, s.nom_ar, s.nom_en
    ORDER BY nb_usages DESC, s.nom_fr ASC
    LIMIT 24
");
$stmtHabitual->execute([$resto_id]);
$habitual_supplements = $stmtHabitual->fetchAll();
?>

<!-- ON ENVELOPPE TOUT DANS LE TURBO FRAME -->
<turbo-frame id="item-form-frame">
    <style>
        #item-form-frame .form-section { border: 1px solid var(--border-light); border-radius: 0.9rem; margin-bottom: 0.85rem; background: var(--surface-muted); overflow: hidden; }
        #item-form-frame .form-section > summary { min-height: 52px; padding: 0.9rem 1rem; font-weight: 700; cursor: pointer; list-style: none; display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; color: var(--text-dark); }
        #item-form-frame .form-section > summary::-webkit-details-marker { display: none; }
        #item-form-frame .form-section > summary::after { content: '+'; font-size: 1.2rem; color: var(--text-gray); line-height: 1; flex-shrink: 0; }
        #item-form-frame .form-section[open] > summary::after { content: '−'; }
        #item-form-frame .form-section .section-content { padding: 0 1rem 1rem; }
        #item-form-frame .form-sticky-save { position: sticky; bottom: 0; background: var(--surface); padding: 0.85rem 0 calc(0.25rem + env(safe-area-inset-bottom)); margin-top: 0.5rem; z-index: 5; border-top: 1px solid var(--border-light); }
        #item-form-frame .btn-block { min-height: 52px; font-size: 1rem; }
        #item-form-frame .supp-chip { min-height: 44px; }
    </style>
    <div style="background: var(--surface); border-radius: 1.5rem; padding: 1.5rem; box-shadow: var(--shadow-md);">
        
        <!-- EN-TÊTE DE LA MODALE -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem; gap: 0.75rem;">
            <h2 class="modal-title" style="margin: 0; font-size: 1.4rem;"><?= $item_id ? 'Modifier le plat' : 'Nouveau plat' ?></h2>
            <button type="button" onclick="closeItemModal()" aria-label="Fermer" style="background: var(--surface-muted); border: none; width: 48px; height: 48px; border-radius: 50%; font-size: 1.5rem; cursor: pointer; display: flex; align-items: center; justify-content: center; color: var(--text-gray); flex-shrink:0;">
                &times;
            </button>
        </div>

        <?php if (isset($_GET['error']) && $_GET['error'] === 'upload_failed'): ?>
            <div class="feedback-banner feedback-danger">
                L'image n'a pas pu être envoyée. Vérifiez votre connexion et réessayez.
            </div>
        <?php endif; ?>

        <!-- LE FORMULAIRE -->
        <form id="item-form" action="../actions/save_item.php" method="POST" enctype="multipart/form-data" class="stack-form" data-turbo-frame="_top">

            <?php if ($item_id): ?>
                <input type="hidden" name="item_id" value="<?= (int)$item_id ?>">
            <?php endif; ?>

            <div class="field-group">
                <label class="field-label" for="category_id">Catégorie</label>
                <select id="category_id" name="category_id" class="form-control" required>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= $c['id'] ?>" <?= (string)$item['category_id'] === (string)$c['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c['nom']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field-group">
                <label class="field-label" for="nom">Nom du plat (FR)</label>
                <input type="text" id="nom" name="nom" class="form-control" value="<?= htmlspecialchars($item['nom']) ?>" required placeholder="Ex. : Pizza Margherita">
            </div>

            <div class="field-group">
                <label class="field-label" for="description">Description (FR)</label>
<textarea id="description" name="description" class="form-control" placeholder="Ingrédients, accompagnement..."><?= htmlspecialchars($item['description'] ?? '') ?></textarea>
            </div>

            <div class="field-group">
                <label class="field-label" for="prix">Prix (DZD)</label>
                <input type="number" id="prix" name="prix" class="form-control" value="<?= htmlspecialchars($item['prix']) ?>" required placeholder="Ex. : 800" min="0" step="1" inputmode="numeric">
            </div>

            <?php $promo_active = !empty($item['ancien_prix']) && (float)$item['ancien_prix'] > (float)$item['prix']; ?>
            <div class="field-group" style="margin-bottom:1.25rem;">
                <label style="display:flex; align-items:center; gap:0.6rem; font-weight:600; cursor:pointer; color:var(--text-dark);">
                    <input type="checkbox" id="promo-active" name="promo_active" value="1" <?= $promo_active ? 'checked' : '' ?> onchange="togglePromoFields()" style="width:18px; height:18px; accent-color:var(--brand-color);">
                    Activer une promotion
                </label>
                <div id="promo-fields" style="display: <?= $promo_active ? 'block' : 'none' ?>; margin-top:0.75rem; padding:0.85rem 1rem; border:1px solid var(--border-light); border-radius:0.75rem; background:var(--surface-muted);">
                    <label class="field-label" for="ancien_prix">Ancien prix barré (DZD)</label>
                    <input type="number" id="ancien_prix" name="ancien_prix" class="form-control" value="<?= htmlspecialchars((string)($item['ancien_prix'] ?? '')) ?>" placeholder="Ex. : 1000" min="0" step="1" inputmode="numeric">
                    <span class="field-subhint">Doit être supérieur au prix actuel. Décochez pour retirer la promotion.</span>
                </div>
            </div>

            <div class="field-group">
                <span class="field-label">Photo</span>

                <div class="image-preview-box" style="position: relative;">
                    <img id="image-preview" src="<?= htmlspecialchars($item['image_url'] ?: '') ?>" alt="Aperçu du plat" style="display: <?= !empty($item['image_url']) ? 'block' : 'none' ?>;">
                    <span id="no-image-text" class="image-preview-text" style="display: <?= !empty($item['image_url']) ? 'none' : 'inline' ?>;">Aucune image sélectionnée</span>
                    
                    <button type="button" id="btn-delete-img" onclick="deleteItemImage()" style="display: <?= !empty($item['image_url']) ? 'flex' : 'none' ?>; position: absolute; top: 10px; right: 10px; background: rgba(239, 68, 68, 0.9); color: white; border: none; width: 44px; height: 44px; border-radius: 50%; align-items: center; justify-content: center; cursor: pointer; box-shadow: 0 4px 10px rgba(0,0,0,0.2); z-index: 10;" title="Supprimer la photo" aria-label="Supprimer la photo">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                    </button>
                </div>

                <input type="hidden" name="delete_image" id="delete_image_flag" value="0">

                <div class="photo-action-center">
                    <label class="btn-upload-pill" style="margin-top:0;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"></path><circle cx="12" cy="13" r="4"></circle></svg>
                        Choisir une photo
                        <input type="file" name="image_camera" accept="image/*" style="display:none;" onchange="previewImage(event)">
                    </label>
                </div>

                <input type="hidden" name="existing_image" value="<?= htmlspecialchars($item['image_url']) ?>">
            </div>

<!-- SECTION PLIABLE : TRADUCTIONS -->
            <details class="form-section">
                <summary><span><i class="fa-solid fa-language" style="margin-right:0.45rem;color:var(--brand-color);"></i>Traductions (optionnel)</span></summary>
                <div class="section-content" style="background:var(--surface); padding:1rem; border-radius:0.5rem; margin-top:0.5rem;">
                    
                    <div class="field-group" style="margin-bottom:0.75rem;">
                        <label class="field-label">Nom en Arabe (العربية)</label>
                        <input type="text" name="nom_ar" class="form-control" value="<?= htmlspecialchars($item['nom_ar'] ?? '') ?>" placeholder="Ex: بيتزا مارغريتا">
                    </div>
                    <div class="field-group" style="margin-bottom:0.75rem;">
                        <label class="field-label">Description en Arabe</label>
                       <textarea name="description_ar" class="form-control" placeholder="وصف الطبق..."><?= htmlspecialchars($item['description_ar'] ?? '') ?></textarea>
                    </div>

                    <div class="field-group" style="margin-bottom:0.75rem;">
                        <label class="field-label">Nom en Anglais (English)</label>
                        <input type="text" name="nom_en" class="form-control" value="<?= htmlspecialchars($item['nom_en'] ?? '') ?>" placeholder="Ex: Margherita Pizza">
                    </div>
                    <div class="field-group">
                        <label class="field-label">Description en Anglais</label>
                      <textarea name="description_en" class="form-control" placeholder="Dish description..."><?= htmlspecialchars($item['description_en'] ?? '') ?></textarea>
                    </div>
                </div>
            </details>

            <!-- SECTION PLIABLE : TAGS & BADGES -->
            <details class="form-section">
                <summary><span><i class="fa-solid fa-tags" style="margin-right:0.45rem;color:var(--brand-color);"></i>Caractéristiques (badges, optionnel)</span></summary>
                <div class="section-content" style="background:var(--surface); padding:1rem; border-radius:0.5rem; margin-top:0.5rem;">
                    <p style="font-size:0.75rem; color:var(--text-gray); margin-bottom:0.75rem;">Ajoutez des badges pour aider vos clients à choisir (Optionnel).</p>
                    
                    <?php 
                    $current_tags = !empty($item['tags']) ? explode(',', $item['tags']) : [];
                    
                    $available_tags = [
                        'nouveau' => ['label' => 'Nouveau', 'icon' => 'fa-solid fa-star'],
                        'best-seller' => ['label' => 'Best-seller', 'icon' => 'fa-solid fa-fire'],
                        'epice' => ['label' => 'Épicé', 'icon' => 'fa-solid fa-pepper-hot'],
                        'fait-maison' => ['label' => 'Fait maison', 'icon' => 'fa-solid fa-utensils'],
                        'sans-gluten' => ['label' => 'Sans gluten', 'icon' => 'fa-solid fa-wheat-awn-circle-exclamation'],
                        'vegetarien' => ['label' => 'Végétarien', 'icon' => 'fa-solid fa-leaf'],
                        'sans-porc' => ['label' => 'Sans porc', 'icon' => 'fa-solid fa-ban'],
                        'contient-fruits-a-coque' => ['label' => 'Fruits à coque', 'icon' => 'fa-solid fa-triangle-exclamation']
                    ];
                    ?>

                    <div class="tags-container">
                        <?php foreach($available_tags as $key => $tag): 
                            $is_checked = in_array($key, $current_tags);
                        ?>
                            <div class="tag-checkbox-wrapper">
                                <input type="checkbox" id="tag-<?= $key ?>" name="tags[]" value="<?= $key ?>" <?= $is_checked ? 'checked' : '' ?>>
                                <label for="tag-<?= $key ?>" class="tag-pill">
                                    <i class="<?= $tag['icon'] ?>"></i>
                                    <?= $tag['label'] ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </details>

<!-- ========================================== -->
<!-- SUPPLÉMENTS                                 -->
<!-- ========================================== -->
<details class="form-section" id="supplements-section" <?= !empty($current_supplements) ? 'open' : '' ?>>
    <summary>
        <span><i class="fa-solid fa-circle-plus" style="margin-right:0.45rem;color:var(--brand-color);"></i>Suppléments <span id="supp-count-badge" style="background:var(--brand-color); color:#fff; font-size:0.72rem; padding:0.15rem 0.55rem; border-radius:999px; margin-left:0.35rem; font-weight:800;"><?= count($current_supplements) ?></span></span>
    </summary>
    <div class="section-content">
        <p style="font-size:0.78rem; color:var(--text-gray); margin-bottom:0.5rem;">
            Ajoutez des options payantes ou gratuites pour ce plat (ex: cheddar +100 DA).
        </p>

        <!-- 1. Liste des suppléments sélectionnés -->
        <div id="selected-supplements" class="supp-selected-list">
            <p class="supp-empty-msg" id="supp-empty-msg" style="color:var(--text-gray); font-size:0.85rem; text-align:center; padding:0.75rem;">
                Aucun supplément ajouté pour ce plat.
            </p>
        </div>

        <!-- 2. Bouton ajouter custom -->
        <button type="button" class="btn-secondary-sm" onclick="addCustomSupplement()" style="width:100%; margin-bottom:1rem; min-height:48px;">
            <i class="fa-solid fa-plus"></i> Créer un supplément personnalisé
        </button>

        <!-- 3. Bibliothèque (habituels en premier, sans doublons) -->
        <label class="field-label" style="font-size:0.8rem;">Choisir des suppléments :</label>
        <p style="font-size:0.75rem; color:var(--text-gray); margin:0 0 0.5rem;">Touchez pour ajouter. Le prix habituel est déjà rempli (modifiable après).</p>
        <div class="supp-search-wrap">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="text" id="supp-search-input" placeholder="Rechercher (Cheddar, Sauce, Frites...)" oninput="filterSupplements(this.value)" autocomplete="off">
        </div>

        <div id="supp-library" class="supp-library-grid">
            <?php
            $habitual_names = [];
            foreach ($habitual_supplements as $hs):
                $hs_name = (string)$hs['nom_fr'];
                $habitual_names[strtolower($hs_name)] = true;
                $hs_prix = (float)($hs['prix_habituel'] ?? 0);
                $search_str = mb_strtolower($hs_name . ' ' . ($hs['nom_ar'] ?? '') . ' ' . ($hs['nom_en'] ?? ''), 'UTF-8');
            ?>
                <button type="button" class="supp-chip"
                        data-search="<?= htmlspecialchars($search_str) ?>"
                        data-name="<?= htmlspecialchars($hs_name) ?>"
                        data-name-ar="<?= htmlspecialchars($hs['nom_ar'] ?? '') ?>"
                        data-name-en="<?= htmlspecialchars($hs['nom_en'] ?? '') ?>"
                        data-price="<?= $hs_prix ?>"
                        onclick="toggleSupplementFromLibrary(this)">
                    <span class="supp-chip-label"><?= htmlspecialchars($hs_name) ?><?= $hs_prix > 0 ? ' +' . (int)$hs_prix . ' DA' : '' ?></span>
                    <span class="supp-chip-icon"><i class="fa-solid fa-plus"></i></span>
                </button>
            <?php endforeach; ?>

            <?php foreach ($predefined_supplements as $ps):
                $ps_name = (string)$ps['nom_fr'];
                if (isset($habitual_names[strtolower($ps_name)])) continue;
                $search_str = mb_strtolower($ps_name . ' ' . ($ps['nom_ar'] ?? '') . ' ' . ($ps['nom_en'] ?? ''), 'UTF-8');
            ?>
                <button type="button" class="supp-chip"
                        data-search="<?= htmlspecialchars($search_str) ?>"
                        data-name="<?= htmlspecialchars($ps_name) ?>"
                        data-name-ar="<?= htmlspecialchars($ps['nom_ar'] ?? '') ?>"
                        data-name-en="<?= htmlspecialchars($ps['nom_en'] ?? '') ?>"
                        onclick="toggleSupplementFromLibrary(this)">
                    <span class="supp-chip-label"><?= htmlspecialchars($ps_name) ?></span>
                    <span class="supp-chip-icon"><i class="fa-solid fa-plus"></i></span>
                </button>
            <?php endforeach; ?>
        </div>

        <div id="supp-empty-search" class="supp-empty-search" style="display:none;">
            Aucun supplément ne correspond à votre recherche.
        </div>

        <!-- 5. Inputs cachés envoyés au serveur -->
        <div id="supplements-inputs"></div>
    </div>
</details>

            <div class="form-sticky-save">
                <button type="submit" class="btn-primary btn-block">
                    <i class="fa-solid fa-check" style="margin-right:0.4rem;"></i><?= $item_id ? 'Enregistrer les modifications' : 'Enregistrer le plat' ?>
                </button>
            </div>
        </form>
    </div>


    <!-- ========================================== -->
    <!-- MODALE : CRÉER UN SUPPLÉMENT PERSONNALISÉ  -->
    <!-- ========================================== -->
    <div id="custom-supp-modal" class="custom-supp-overlay" onclick="closeCustomSuppModal(event)">
        <div class="custom-supp-box" onclick="event.stopPropagation()">
            <div class="custom-supp-handle"></div>

            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem;">
                <h3 class="custom-supp-title">Nouveau supplément</h3>
                <button type="button" onclick="closeCustomSuppModal()" class="custom-supp-close" style="width:44px;height:44px;font-size:1.5rem;" aria-label="Fermer">&times;</button>
            </div>

            <div class="field-group" style="margin-bottom:0.85rem;">
                <label class="field-label">Nom en Français <span class="req-star">*</span></label>
                <input type="text" id="custom-supp-name" class="form-control" placeholder="Ex: Sauce piquante maison" maxlength="80">
            </div>

            <div style="display:flex; gap:0.5rem; margin-bottom:0.85rem;">
                <div class="field-group" style="flex:1;">
                    <label class="field-label">Nom en Arabe</label>
                    <input type="text" id="custom-supp-name-ar" class="form-control" placeholder="اختياري" maxlength="80">
                </div>
                <div class="field-group" style="flex:1;">
                    <label class="field-label">Nom en Anglais</label>
                    <input type="text" id="custom-supp-name-en" class="form-control" placeholder="Optional" maxlength="80">
                </div>
            </div>

            <div class="field-group" style="margin-bottom:1rem;">
                <label class="field-label">Prix (DZD)</label>
                <input type="number" id="custom-supp-price" class="form-control" placeholder="0" min="0" step="50" inputmode="numeric" value="0">
                <span class="field-subhint">Laissez 0 si c'est gratuit</span>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeCustomSuppModal()">Annuler</button>
                <button type="button" class="btn-primary" onclick="confirmAddCustomSupplement()">
                    <i class="fa-solid fa-plus"></i> Ajouter
                </button>
            </div>
        </div>
    </div>

    <script>
        function togglePromoFields() {
            const checked = document.getElementById('promo-active').checked;
            const wrap = document.getElementById('promo-fields');
            const input = document.getElementById('ancien_prix');
            wrap.style.display = checked ? 'block' : 'none';
            input.required = checked;
            if (!checked) { input.value = ''; }
        }
        (function () {
            const form = document.getElementById('item-form');
            if (!form) return;
            form.addEventListener('submit', function (e) {
                if (!document.getElementById('promo-active').checked) return;
                const prix = parseFloat(document.getElementById('prix').value);
                const ancien = parseFloat(document.getElementById('ancien_prix').value);
                if (!(ancien > prix)) {
                    e.preventDefault();
                    alert("L'ancien prix doit être supérieur au prix actuel.");
                }
            });
        })();

        function deleteItemImage() {
            document.getElementById('image-preview').src = '';
            document.getElementById('image-preview').style.display = 'none';
            document.getElementById('no-image-text').style.display = 'inline';
            document.getElementById('btn-delete-img').style.display = 'none';
            document.getElementById('delete_image_flag').value = '1';
            document.querySelector('input[name="image_camera"]').value = '';
        }
        
        function previewImage(event) {
            const file = event.target.files[0];
            if (!file) return;

            const reader = new FileReader();
            reader.onload = function (e) {
                const img = new Image();
                img.onload = function () {
                    const canvas = document.createElement('canvas');
                    const MAX_WIDTH = 1000;
                    const MAX_HEIGHT = 1000;
                    let width = img.width;
                    let height = img.height;

                    if (width > height) {
                        if (width > MAX_WIDTH) {
                            height *= MAX_WIDTH / width;
                            width = MAX_WIDTH;
                        }
                    } else if (height > MAX_HEIGHT) {
                        width *= MAX_HEIGHT / height;
                        height = MAX_HEIGHT;
                    }

                    canvas.width = width;
                    canvas.height = height;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(img, 0, 0, width, height);

                    const compressedBase64 = canvas.toDataURL('image/jpeg', 0.8);

                    const output = document.getElementById('image-preview');
                    const noImageText = document.getElementById('no-image-text');
                    if (output) {
                        output.src = compressedBase64;
                        output.style.display = 'block';
                    }
                    if (noImageText) {
                        noImageText.style.display = 'none';
                    }

                    fetch(compressedBase64)
                        .then(res => res.blob())
                        .then(blob => {
                            const compressedFile = new File([blob], "image.jpg", { type: "image/jpeg" });
                            const dataTransfer = new DataTransfer();
                            dataTransfer.items.add(compressedFile);
                            event.target.files = dataTransfer.files;
                        });
                };
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        }

    // ==========================================
    // SUPPLÉMENTS
    // ==========================================
    // State : liste des suppléments sélectionnés
    window.selectedSupplements = <?= json_encode(array_map(function($s) {
        return [
            'nom_fr' => $s['nom_fr'],
            'nom_ar' => $s['nom_ar'] ?? '',
            'nom_en' => $s['nom_en'] ?? '',
            'prix'   => (float)$s['prix'],
        ];
    }, $current_supplements), JSON_UNESCAPED_UNICODE) ?>;

    function renderSelectedSupplements() {
        const container = document.getElementById('selected-supplements');
        const emptyMsg = document.getElementById('supp-empty-msg');
        const badge = document.getElementById('supp-count-badge');

        if (!container) return;

        // Nettoyer
        container.innerHTML = '';

        if (selectedSupplements.length === 0) {
            container.innerHTML = '<p class="supp-empty-msg" style="color:var(--text-gray); font-size:0.85rem; text-align:center; padding:0.75rem;">Aucun supplément ajouté pour ce plat.</p>';
        } else {
            selectedSupplements.forEach(function(sup, index) {
                const item = document.createElement('div');
                item.className = 'supp-selected-item';
                item.innerHTML = `
                    <div class="supp-selected-name">
                        <i class="fa-solid fa-check-circle" style="color:var(--success);"></i>
                        <span>${escapeHtml(sup.nom_fr)}</span>
                    </div>
                    <div class="supp-selected-actions">
                        <div class="supp-price-input-wrap">
                            <input type="number" min="0" step="50" value="${sup.prix}" inputmode="numeric" onchange="updateSupplementPrice(${index}, this.value)">
                            <span>DA</span>
                        </div>
                        <button type="button" class="supp-remove-btn" onclick="removeSupplement(${index})" title="Retirer">
                            <i class="fa-solid fa-xmark"></i>
                        </button>
                    </div>
                `;
                container.appendChild(item);
            });
        }

        if (badge) badge.textContent = selectedSupplements.length;
        syncSupplementInputs();
    }

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function toggleSupplementFromLibrary(btn) {
        const nomFr = btn.dataset.name;
        const nomAr = btn.dataset.nameAr || '';
        const nomEn = btn.dataset.nameEn || '';

        // Vérifier si déjà sélectionné
        const existingIndex = selectedSupplements.findIndex(function(s) {
            return s.nom_fr.toLowerCase() === nomFr.toLowerCase();
        });

        if (existingIndex >= 0) {
            // Retirer
            selectedSupplements.splice(existingIndex, 1);
        } else {
            // Ajouter : prix habituel si la chip en fournit un (suppléments du resto), sinon 0
            selectedSupplements.push({
                nom_fr: nomFr,
                nom_ar: nomAr,
                nom_en: nomEn,
                prix: parseFloat(btn.dataset.price) || 0
            });
        }
        // Synchroniser toutes les chips du même nom (bibliothèque + habituels)
        const isSelected = existingIndex < 0;
        document.querySelectorAll('.supp-chip').forEach(function(chip) {
            if ((chip.dataset.name || '').toLowerCase() === nomFr.toLowerCase()) {
                chip.classList.toggle('selected', isSelected);
            }
        });

        renderSelectedSupplements();
    }

    function updateSupplementPrice(index, newPrix) {
        if (selectedSupplements[index]) {
            selectedSupplements[index].prix = parseFloat(newPrix) || 0;
            syncSupplementInputs();
        }
    }

    function removeSupplement(index) {
        const removed = selectedSupplements.splice(index, 1)[0];
        // Décocher la chip correspondante si elle existe
        if (removed) {
            document.querySelectorAll('.supp-chip').forEach(function(chip) {
                if ((chip.dataset.name || '').toLowerCase() === removed.nom_fr.toLowerCase()) {
                    chip.classList.remove('selected');
                }
            });
        }
        renderSelectedSupplements();
    }

    function addCustomSupplement() {
        // Reset des champs
        document.getElementById('custom-supp-name').value = '';
        document.getElementById('custom-supp-name-ar').value = '';
        document.getElementById('custom-supp-name-en').value = '';
        document.getElementById('custom-supp-price').value = '0';
        
        // Ouvrir la modale
        document.getElementById('custom-supp-modal').classList.add('active');
        
        // Focus sur le nom
        setTimeout(() => {
            document.getElementById('custom-supp-name').focus();
        }, 100);
    }

    function closeCustomSuppModal(e) {
        if (e && e.target !== e.currentTarget) return;
        document.getElementById('custom-supp-modal').classList.remove('active');
    }

    function confirmAddCustomSupplement() {
        const nomFr = document.getElementById('custom-supp-name').value.trim();
        const nomAr = document.getElementById('custom-supp-name-ar').value.trim();
        const nomEn = document.getElementById('custom-supp-name-en').value.trim();
        const prix = parseFloat(document.getElementById('custom-supp-price').value) || 0;

        if (!nomFr) {
            document.getElementById('custom-supp-name').focus();
            document.getElementById('custom-supp-name').style.borderColor = 'var(--danger)';
            setTimeout(() => {
                document.getElementById('custom-supp-name').style.borderColor = '';
            }, 1500);
            return;
        }

        // Vérifier doublon
        const exists = selectedSupplements.some(s => s.nom_fr.toLowerCase() === nomFr.toLowerCase());
        if (exists) {
            alert("Ce supplément est déjà ajouté.");
            return;
        }

        selectedSupplements.push({
            nom_fr: nomFr,
            nom_ar: nomAr,
            nom_en: nomEn,
            prix: prix
        });

        renderSelectedSupplements();
        closeCustomSuppModal();
    }

    // Permettre d'appuyer sur Entrée pour valider
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && document.getElementById('custom-supp-modal')?.classList.contains('active')) {
            e.preventDefault();
            confirmAddCustomSupplement();
        }
        if (e.key === 'Escape' && document.getElementById('custom-supp-modal')?.classList.contains('active')) {
            closeCustomSuppModal();
        }
    });

    function filterSupplements(query) {
        query = query.toLowerCase().trim();
        let totalVisible = 0;

        document.querySelectorAll('#supp-library .supp-chip').forEach(function(chip) {
            const match = !query || (chip.dataset.search || '').includes(query);
            chip.style.display = match ? '' : 'none';
            if (match) totalVisible++;
        });

        const emptySearch = document.getElementById('supp-empty-search');
        if (emptySearch) emptySearch.style.display = totalVisible === 0 ? 'block' : 'none';
    }

    function syncSupplementInputs() {
        const container = document.getElementById('supplements-inputs');
        if (!container) return;
        container.innerHTML = '';

        selectedSupplements.forEach(function(sup, i) {
            const fields = ['nom_fr', 'nom_ar', 'nom_en', 'prix'];
            fields.forEach(function(field) {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'supplements[' + i + '][' + field + ']';
                input.value = sup[field] || '';
                container.appendChild(input);
            });
        });
    }

    // Initialisation au chargement
    document.addEventListener('DOMContentLoaded', function() {
        // Marquer les chips déjà sélectionnées (mode édition)
        if (window.selectedSupplements && window.selectedSupplements.length > 0) {
            document.querySelectorAll('.supp-chip').forEach(function(chip) {
                const matches = selectedSupplements.some(function(s) {
                    return s.nom_fr.toLowerCase() === (chip.dataset.name || '').toLowerCase();
                });
                if (matches) chip.classList.add('selected');
            });
        }
        renderSelectedSupplements();
    });

    // Fallback si déjà chargé (Turbo)
    if (document.readyState === 'complete' || document.readyState === 'interactive') {
        setTimeout(function() {
            if (window.selectedSupplements && window.selectedSupplements.length > 0) {
                document.querySelectorAll('.supp-chip').forEach(function(chip) {
                    const matches = selectedSupplements.some(function(s) {
                        return s.nom_fr.toLowerCase() === (chip.dataset.name || '').toLowerCase();
                    });
                    if (matches) chip.classList.add('selected');
                });
            }
            renderSelectedSupplements();
        }, 50);
    }

        // On ajoute l'effet de chargement au bouton submit
        document.getElementById('item-form').addEventListener('submit', function () {
            const btn = this.querySelector('button[type="submit"]');
            if (btn) {
                btn.classList.add('btn-loading');
                btn.innerHTML = '<span class="spinner"></span> Enregistrement...';
            }
        });
    </script>

</turbo-frame>