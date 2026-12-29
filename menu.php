<?php
require 'config/db.php';
require_once 'config/cache.php';
require_once 'config/security.php'; // On inclut le système de cache

// Fonction globale pour afficher une erreur propre (garde ton code existant)
function showError($message) {
    ?>
    <!DOCTYPE html>
    <html lang="fr" class="notranslate" translate="no">
    <head>
        <meta charset="UTF-8">
        <meta name="google" content="notranslate">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
        <title>Menu introuvable - FenneTech</title>
        <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
        <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
        <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
        <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
        <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
        <link rel="stylesheet" href="assets/css/menu.css">
        <style>
            .error-page { min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 1.5rem; position: relative; z-index: 10; }
            .error-card { background: var(--card); backdrop-filter: blur(20px); -webkit-backdrop-filter: blur(20px); border: 1px solid var(--border); border-radius: 1.5rem; padding: 3rem 2rem; text-align: center; max-width: 400px; width: 100%; box-shadow: 0 20px 40px -10px rgba(0,0,0,0.1); animation: slideUpFade 0.6s cubic-bezier(0.16, 1, 0.3, 1); }
            .error-icon { width: 80px; height: 80px; background: #fee2e2; color: #dc2626; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 1.5rem; }
            .error-title { font-family: var(--font-title); font-size: 1.8rem; font-weight: 700; color: var(--text); margin-bottom: 0.75rem; }
            .error-message { color: var(--gray); font-size: 0.95rem; line-height: 1.5; margin-bottom: 2rem; }
            .error-btn { display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; background: var(--brand); color: white; text-decoration: none; padding: 1rem 1.5rem; border-radius: 0.75rem; font-weight: 700; font-size: 0.95rem; transition: all 0.2s; width: 100%; }
            .error-btn:hover { opacity: 0.9; transform: translateY(-2px); }
            @keyframes slideUpFade { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        </style>
    </head>
    <body data-theme="classique" data-font="Plus Jakarta Sans">
        <div class="bg-aurora"><div class="blob blob-1"></div><div class="blob blob-2"></div></div>
        <div class="noise-overlay"></div>
        <div class="error-page">
            <div class="error-card">
                <div class="error-icon">
                    <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                </div>
                <h1 class="error-title">Oups, menu introuvable</h1>
                <p class="error-message"><?= htmlspecialchars($message) ?></p>
                <a href="<?= htmlspecialchars(fennec_whatsapp_url(), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="error-btn">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path></svg>
                    Contacter le support
                </a>
            <p style="margin-top: 1.5rem; font-size: 0.75rem; color: var(--gray);">Propulsé par <a href="https://fennetech.com" target="_blank" style="color: var(--brand); text-decoration: none; font-weight: bold;">FenneTech</a></p>
            </div>
        </div>
    </body>
    </html>
    <?php
    exit;
}

$slug = $_GET['slug'] ?? '';
if (empty($slug)) { showError("Aucun identifiant de restaurant n'a été fourni dans le lien."); }

$pdo = getDB();

// --- SYSTÈME DE CACHE ---
$cache_key = 'menu_' . $slug;
// Cache valide 30 min (vidé automatiquement à chaque modification faite par le gérant).
$cached_data = getCache($cache_key, 1800);

// Cache d'un ancien format ou incomplet : on le jette et on reconstruit
if ($cached_data !== false && !isset($cached_data['resto'], $cached_data['categories'], $cached_data['all_items'], $cached_data['items_by_category'], $cached_data['supplements_by_item'], $cached_data['predefined_map'], $cached_data['lang_flags'])) {
    $cached_data = false;
}

// Le cache ne doit jamais garder un menu visible après expiration ou désactivation du restaurant.
// Si les infos en cache semblent périmées, on ignore le cache : c'est la base de données qui décide.
if ($cached_data !== false) {
    $c = $cached_data['resto'];
    $still_valid = !empty($c['is_active']) && (
        ($c['plan'] ?? '') === 'lifetime'
        || (!empty($c['expires_at']) && strtotime($c['expires_at']) > time())
        || ($c['subscription_status'] ?? '') === 'pending_verification'
    );
    if (!$still_valid) {
        clearCache($cache_key);
        $cached_data = false;
    }
}

if ($cached_data === false) {
    // ==========================================
    // CACHE VIDE : ON FAIT TOUTES LES REQUÊTES
    // ==========================================
    
    // Colonnes réellement affichées par le menu public uniquement : les champs
    // privés (billing_*, email, commission…) ne doivent jamais entrer dans le cache JSON.
    $stmt = $pdo->prepare("SELECT id, nom, nom_ar, nom_en, slogan, slogan_ar, slogan_en, logo_url, theme, font_family, opening_hours, telephone, telephone_2, telephone_3, google_maps_url, google_review_url, facebook_url, instagram_url, tiktok_url, wifi_name, wifi_password, scan_count, is_active, plan, expires_at, subscription_status FROM restaurants WHERE slug = ? AND is_active = true AND (plan = 'lifetime' OR expires_at > (NOW() AT TIME ZONE 'Africa/Algiers') OR subscription_status = 'pending_verification')");
    $stmt->execute([$slug]);
    $resto = $stmt->fetch();

    if (!$resto) { showError("Ce menu n'existe pas, a été déplacé, ou l'abonnement du propriétaire a expiré."); }

    // 2. Récupérer les catégories
    $stmtCat = $pdo->prepare("SELECT * FROM categories WHERE restaurant_id = ? AND is_active = true ORDER BY ordre ASC");
    $stmtCat->execute([$resto['id']]);
    $categories = $stmtCat->fetchAll();

    // Charger les images de la bibliothèque (map slug → url)
    $stmtPre = $pdo->query("SELECT slug, image_url FROM predefined_categories WHERE is_active = true");
    $predefined_map = [];
    while ($row = $stmtPre->fetch()) {
        $predefined_map[$row['slug']] = $row['image_url'];
    }

    // Résoudre l'image de chaque catégorie (custom > biblio > rien)
    foreach ($categories as &$cat) {
        $img = $cat['image_url'];
        if (empty($img) && !empty($cat['predefined_slug']) && isset($predefined_map[$cat['predefined_slug']])) {
            $img = $predefined_map[$cat['predefined_slug']];
        }
        $cat['resolved_image'] = $img;
    }
    unset($cat);

    // 3. Récupérer TOUS les plats en UNE SEULE requête
    $stmtAllItems = $pdo->prepare("
        SELECT items.*, categories.id as cat_id, categories.image_url as cat_image_url
        FROM items 
        JOIN categories ON items.category_id = categories.id 
        WHERE categories.restaurant_id = ? AND categories.is_active = true
            ORDER BY items.ordre ASC, items.id ASC
    ");
    $stmtAllItems->execute([$resto['id']]);
    $all_items = $stmtAllItems->fetchAll();

    // Vignettes résolues une fois ici (cache) plutôt qu'un is_file par image à chaque rendu
    $cat_resolved_by_id = [];
    foreach ($categories as $cat) { $cat_resolved_by_id[$cat['id']] = $cat['resolved_image'] ?? ''; }
    foreach ($all_items as &$item) {
        $disp = !empty($item['image_url']) ? $item['image_url'] : ($cat_resolved_by_id[$item['cat_id']] ?? '');
        if ($disp === '') {
            $item['_display_thumb'] = '';
            continue;
        }
        if (strpos((string)$disp, '/uploads/') !== false) {
            $disp_path = parse_url($disp, PHP_URL_PATH);
            $thumb_path = preg_replace('/\.[^.]+$/', '_400.' . strtolower(pathinfo($disp_path, PATHINFO_EXTENSION)), $disp_path);
            $item['_display_thumb'] = is_file(__DIR__ . $thumb_path) ? $thumb_path : $disp;
        } else {
            $item['_display_thumb'] = $disp . '?width=400&quality=75';
        }
    }
    unset($item);

    // 4. Regrouper les plats par catégorie
    $items_by_category = [];
    foreach ($all_items as $item) {
        $items_by_category[$item['cat_id']][] = $item;
    }

    // ==========================================
    // CHARGER LES SUPPLÉMENTS DE TOUS LES ITEMS
    // ==========================================
    $supplements_by_item = [];
    if (!empty($all_items)) {
        $item_ids = array_column($all_items, 'id');
        $placeholders = implode(',', array_fill(0, count($item_ids), '?'));
        
        $stmtSupp = $pdo->prepare("
            SELECT * FROM item_supplements 
            WHERE item_id IN ($placeholders) 
            ORDER BY ordre ASC
        ");
        $stmtSupp->execute($item_ids);
        $all_supps = $stmtSupp->fetchAll();
        
        foreach ($all_supps as $sup) {
            $supplements_by_item[$sup['item_id']][] = $sup;
        }
    }

    // --- DÉTECTION DES TRADUCTIONS (par langue, pour la détection automatique) ---
    $has_ar = !empty($resto['nom_ar']) || !empty($resto['slogan_ar']);
    $has_en = !empty($resto['nom_en']) || !empty($resto['slogan_en']);
    foreach ($categories as $cat) {
        if ($cat['id'] === 'tout' || $cat['id'] === 'promo') continue;
        if (!empty($cat['nom_ar'])) $has_ar = true;
        if (!empty($cat['nom_en'])) $has_en = true;
        if ($has_ar && $has_en) break;
    }
    if (!$has_ar || !$has_en) {
        foreach ($all_items as $item) {
            if (!$has_ar && (!empty($item['nom_ar']) || !empty($item['description_ar']))) $has_ar = true;
            if (!$has_en && (!empty($item['nom_en']) || !empty($item['description_en']))) $has_en = true;
            if ($has_ar && $has_en) break;
        }
    }
    $has_translations = $has_ar || $has_en;
    $lang_flags = ['ar' => $has_ar, 'en' => $has_en];

    // --- GESTION DES CATÉGORIES VIRTUELLES ---
    $tout_cat = ['id' => 'tout', 'nom' => 'Tous', 'nom_ar' => 'الكل', 'nom_en' => 'All', 'image_url' => null];
    array_unshift($categories, $tout_cat); 

    $promo_items = array_filter($all_items, function($item) {
        return !empty($item['ancien_prix']) && $item['prix'] < $item['ancien_prix'] && $item['disponible'];
    });

    if (!empty($promo_items)) {
        $promo_cat = ['id' => 'promo', 'nom' => 'Promos', 'nom_ar' => 'عروض', 'nom_en' => 'Offers', 'image_url' => null];
        array_splice($categories, 1, 0, [$promo_cat]); 
        $items_by_category['promo'] = $promo_items;
    }

    $first_category_id = 'tout';

    // On prépare TOUTES les données pour le cache
    $cached_data = [
        'resto' => $resto,
        'categories' => $categories,
        'all_items' => $all_items,
        'items_by_category' => $items_by_category,
        'supplements_by_item' => $supplements_by_item,
        'has_translations' => $has_translations,
        'lang_flags' => $lang_flags,
        'predefined_map' => $predefined_map,
        'first_category_id' => $first_category_id
    ];

    // On ne garde JAMAIS dans le cache les informations privées du restaurant (inutiles pour l'affichage)
    foreach (['email', 'commission_percentage', 'referrer_name', 'is_early_adopter'] as $private_key) {
        unset($cached_data['resto'][$private_key]);
    }

    // On sauvegarde TOUT d'un coup
    setCache($cache_key, $cached_data);

} else {
    // ==========================================
    // CACHE EXISTANT : ON UTILISE LES DONNÉES SAUVEGARDÉES
    // ==========================================
    $resto = $cached_data['resto'];
    $categories = $cached_data['categories'];
    $all_items = $cached_data['all_items'];
    $items_by_category = $cached_data['items_by_category'];
    $supplements_by_item = $cached_data['supplements_by_item'];
    $has_translations = $cached_data['has_translations'];
    $lang_flags = $cached_data['lang_flags'] ?? ['ar' => $has_translations, 'en' => $has_translations];
    $predefined_map = $cached_data['predefined_map'];
    $first_category_id = $cached_data['first_category_id'];
}

// ==========================================
// COMPTEUR DE SCANS (doit toujours s'exécuter, même avec le cache)
// ==========================================
// Règles : 1 visite = 1 scan par visiteur et par restaurant toutes les 15 minutes (petit cookie, sans session serveur).
// Ne comptent pas : robots et outils automatiques, aperçus de liens, aperçu du gérant, gérant connecté,
// et les requêtes autres que GET.
$user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';
$is_bot = ($user_agent === '')
    || (stripos($user_agent, 'cubot') === false && preg_match('~bot\b|crawl|spider|slurp|scrap|headless|lighthouse|pingdom|uptime|gtmetrix|facebookexternalhit|facebot|whatsapp/|telegrambot|discordbot|slackbot|skypeuripreview|twitterbot|linkedinbot|pinterest|embedly|preview|curl/|wget/|python-|go-http-client|java/|axios|node-fetch|libwww|postman~i', $user_agent));

$cooldown = 15 * 60;
$scan_cookie = 'fs_' . (int)$resto['id'];
// Cookie de dédup signé HMAC (quand le secret est configuré) : un timestamp
// forgé par le client ne peut plus ni gonfler ni supprimer le comptage.
// Sans secret configuré, ancien comportement (timestamp brut) conservé.
$scan_secret = (string)(getenv('RECEIPT_SIGN_SECRET') ?: '');
$already_scanned = false;
$scan_val = isset($_COOKIE[$scan_cookie]) ? (string)$_COOKIE[$scan_cookie] : '';
if ($scan_val !== '') {
    if ($scan_secret !== '' && strpos($scan_val, '.') !== false) {
        [$scan_ts, $scan_sig] = explode('.', $scan_val, 2);
        if (ctype_digit($scan_ts) && hash_equals(hash_hmac('sha256', $scan_ts . ':' . (int)$resto['id'], $scan_secret), $scan_sig)) {
            $scan_age = time() - (int)$scan_ts;
            $already_scanned = ($scan_age >= 0 && $scan_age < $cooldown);
        }
    } elseif ($scan_secret === '' && ctype_digit($scan_val)) {
        $already_scanned = (time() - (int)$scan_val) < $cooldown;
    }
}
$is_owner = isset($_COOKIE['FENNEC_GERANT']); // gérant connecté sur cet appareil : ses visites ne comptent pas
$is_get = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';

if ($is_get && !$is_bot && !$already_scanned && !$is_owner && !isset($_GET['preview'])) {
    try {
        // Un seul aller-retour : la ligne de détail ET le compteur sont mis à jour ensemble (jamais l'un sans l'autre)
        $stmtScan = $pdo->prepare("
            WITH ins AS (
                INSERT INTO menu_scans (restaurant_id, scanned_at) VALUES (?, (NOW() AT TIME ZONE 'UTC')) RETURNING 1
            )
            UPDATE restaurants SET scan_count = COALESCE(scan_count, 0) + 1 WHERE id = ?
        ");
        $stmtScan->execute([$resto['id'], $resto['id']]);
        $resto['scan_count'] = (int)($resto['scan_count'] ?? 0) + 1;

        $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $scan_ts_now = time();
        setcookie($scan_cookie, $scan_secret !== '' ? $scan_ts_now . '.' . hash_hmac('sha256', $scan_ts_now . ':' . (int)$resto['id'], $scan_secret) : (string)$scan_ts_now, [
            'expires'  => time() + $cooldown,
            'path'     => '/',
            'secure'   => $is_https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } catch (Throwable $e) {
        error_log('Comptage des scans : ' . $e->getMessage()); // le comptage ne doit jamais casser le menu
    }
}

// --- LOGIQUE HORAIRES / OUVERT-FERMÉ ---
date_default_timezone_set('Africa/Algiers');
$current_day_en = strtolower(date('D'));
$current_time = date('H:i');
$hours = json_decode($resto['opening_hours'] ?? '{}', true) ?: [];
$has_hours = !empty($hours);
$is_open = false;

if ($has_hours && isset($hours[$current_day_en])) {
    $open_time = $hours[$current_day_en]['open'] ?? '';
    $close_time = $hours[$current_day_en]['close'] ?? '';
    if ($open_time !== '' && $close_time !== '') {
        if ($current_time >= $open_time && $current_time <= $close_time) { $is_open = true; }
        elseif ($close_time < $open_time) { if ($current_time >= $open_time || $current_time <= $close_time) { $is_open = true; } }
    }
}

$telephones = array_filter([$resto['telephone'], $resto['telephone_2'], $resto['telephone_3']]);

// --- LOGIQUE MULTILINGUE ---
// Priorité : ?lang= explicite, puis cookie du dernier choix, puis langue du navigateur.
$lang = 'fr';
foreach ([$_GET['lang'] ?? '', $_COOKIE['fennetech_lang'] ?? '', $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''] as $langCandidate) {
    $langCandidate = strtolower(substr((string)$langCandidate, 0, 2));
    if ($langCandidate === 'fr') { $lang = 'fr'; break; }
    if (in_array($langCandidate, ['ar', 'en'], true) && !empty($lang_flags[$langCandidate])) { $lang = $langCandidate; break; }
}
$dir = ($lang === 'ar') ? 'rtl' : 'ltr';

function __t($obj, $field, $lang) {
    if ($lang === 'fr') return $obj[$field] ?? '';
    $field_lang = $field . '_' . $lang;
    return !empty($obj[$field_lang]) ? $obj[$field_lang] : ($obj[$field] ?? '');
}

$slogan_text = trim(__t($resto, 'slogan', $lang));

$ui_texts = [
    'fr' => ['open' => 'Ouvert', 'closed' => 'Fermé', 'search' => 'Rechercher un plat...', 'phone' => 'Téléphone', 'route' => 'Itinéraire', 'currency' => 'DZD', 'out_of_stock' => 'Épuisé', 'no_result' => 'Aucun plat trouvé.', 'see_all' => 'Voir tout', 'empty_title' => 'Carte en cours de mise à jour', 'empty_desc' => 'Notre équipe prépare de délicieux plats. Revenez très bientôt !', 'share_text' => 'Découvrez notre menu !', 'supps_hint' => 'Suppléments disponibles', 'wifi' => 'Wi-Fi', 'wifi_network' => 'Réseau', 'wifi_password' => 'Mot de passe', 'wifi_copy' => 'Copier', 'wifi_copied' => 'Copié ✓', 'wifi_close' => 'Fermer', 'review' => 'Avis Google', 'hours' => 'Horaires', 'closes_at' => 'Ferme à', 'opens_at' => 'Ouvre à', 'tomorrow' => 'demain'],
    'ar' => ['open' => 'مفتوح', 'closed' => 'مغلق', 'search' => 'البحث...', 'phone' => 'الهاتف', 'route' => 'الاتجاهات', 'currency' => 'دج', 'out_of_stock' => 'نفد', 'no_result' => 'لا توجد أطباق.', 'see_all' => 'عرض الكل', 'empty_title' => 'القائمة قيد التحديث', 'empty_desc' => 'فريقنا يحضر أطباقاً لذيذة. عد قريباً!', 'share_text' => 'اكتشف قائمتنا!', 'supps_hint' => 'إضافات متاحة', 'wifi' => 'واي فاي', 'wifi_network' => 'اسم الشبكة', 'wifi_password' => 'كلمة المرور', 'wifi_copy' => 'نسخ', 'wifi_copied' => 'تم النسخ ✓', 'wifi_close' => 'إغلاق', 'review' => 'قيّمنا', 'hours' => 'الأوقات', 'closes_at' => 'يغلق عند', 'opens_at' => 'يفتح عند', 'tomorrow' => 'غدًا'],
    'en' => ['open' => 'Open', 'closed' => 'Closed', 'search' => 'Search...', 'phone' => 'Phone', 'route' => 'Directions', 'currency' => 'DZD', 'out_of_stock' => 'Out of stock', 'no_result' => 'No dishes found.', 'see_all' => 'See all', 'empty_title' => 'Menu being updated', 'empty_desc' => 'Our team is preparing delicious dishes. Come back soon!', 'share_text' => 'Discover our menu!', 'supps_hint' => 'Extras available', 'wifi' => 'Wi-Fi', 'wifi_network' => 'Network', 'wifi_password' => 'Password', 'wifi_copy' => 'Copy', 'wifi_copied' => 'Copied ✓', 'wifi_close' => 'Close', 'review' => 'Google review', 'hours' => 'Hours', 'closes_at' => 'Closes at', 'opens_at' => 'Opens at', 'tomorrow' => 'tomorrow']
];
$t = $ui_texts[$lang];

// Détail du badge horaires : « Ferme à 22:00 » si ouvert, sinon prochaine ouverture
$dayNamesByLang = [
    'fr' => ['mon' => 'Lundi', 'tue' => 'Mardi', 'wed' => 'Mercredi', 'thu' => 'Jeudi', 'fri' => 'Vendredi', 'sat' => 'Samedi', 'sun' => 'Dimanche'],
    'ar' => ['mon' => 'الاثنين', 'tue' => 'الثلاثاء', 'wed' => 'الأربعاء', 'thu' => 'الخميس', 'fri' => 'الجمعة', 'sat' => 'السبت', 'sun' => 'الأحد'],
    'en' => ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'],
];
$dayNames = $dayNamesByLang[$lang] ?? $dayNamesByLang['fr'];
$statusDetail = '';
$weekRows = [];
if ($has_hours) {
    $dayKeys = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    foreach ($dayKeys as $dk) {
        $dh = $hours[$dk] ?? [];
        $dOpen = $dh['open'] ?? '';
        $dClose = $dh['close'] ?? '';
        $weekRows[] = ['label' => $dayNames[$dk], 'text' => ($dOpen !== '' && $dClose !== '') ? ($dOpen . ' – ' . $dClose) : $t['closed'], 'today' => ($dk === $current_day_en)];
    }
    $todayH = $hours[$current_day_en] ?? [];
    $todayClose = $todayH['close'] ?? '';
    if ($is_open && $todayClose !== '') {
        $statusDetail = $t['closes_at'] . ' ' . substr($todayClose, 0, 5);
    } elseif (!$is_open) {
        $todayIdx = array_search($current_day_en, $dayKeys, true);
        if ($todayIdx !== false) {
            for ($offset = 0; $offset < 8; $offset++) {
                $dk = $dayKeys[($todayIdx + $offset) % 7];
                $dOpen = $hours[$dk]['open'] ?? '';
                if ($dOpen === '') continue;
                if ($offset === 0) {
                    if ($current_time < $dOpen) { $statusDetail = $t['opens_at'] . ' ' . substr($dOpen, 0, 5); }
                } elseif ($offset === 1) {
                    $statusDetail = $t['opens_at'] . ' ' . $t['tomorrow'] . ' ' . substr($dOpen, 0, 5);
                } else {
                    $statusDetail = $t['opens_at'] . ' ' . $dayNames[$dk] . ' ' . substr($dOpen, 0, 5);
                }
                if ($statusDetail !== '') break;
            }
        }
    }
}

// URL absolue pour les images de partage (Open Graph)
$absUrl = function ($u) {
    $u = trim((string)$u);
    if ($u === '') return '';
    if (preg_match('#^https?://#i', $u)) return $u;
    return 'https://menu.fennetech.com' . (strpos($u, '/') === 0 ? $u : '/' . $u);
};
$ogTitle = trim((string)(__t($resto, 'nom', $lang) ?: ($resto['nom'] ?? '')));
$ogDesc = $slogan_text !== '' ? $slogan_text : $ogTitle;
if (mb_strlen($ogDesc) > 200) $ogDesc = mb_substr($ogDesc, 0, 197) . '…';
$ogImage = $absUrl($resto['logo_url'] ?? '');
if ($ogImage === '') {
    foreach ($categories as $ogCat) {
        if (!empty($ogCat['resolved_image'])) { $ogImage = $absUrl($ogCat['resolved_image']); break; }
    }
}
if ($ogImage === '') $ogImage = 'https://menu.fennetech.com/assets/images/FenneTechLogo.png';
$ogUrl = 'https://menu.fennetech.com/menu.php?slug=' . urlencode($slug);

// Vignette 400px locale si elle existe (générée à l'upload), sinon URL d'origine
$thumbUrl = function ($u) {
    $u = (string)$u;
    if ($u === '' || strpos($u, '/uploads/') === false) return $u;
    $path = parse_url($u, PHP_URL_PATH);
    $thumbPath = preg_replace('/\.[^.]+$/', '_400.' . strtolower(pathinfo($path, PATHINFO_EXTENSION)), $path);
    return is_file(__DIR__ . $thumbPath) ? $thumbPath : $u;
};

// Image héritée par catégorie : map préconstruite (évite un balayage des catégories par plat)
$cat_image_by_id = [];
foreach ($categories as $cat) { $cat_image_by_id[$cat['id']] = $cat['resolved_image'] ?? ''; }

// Police unique selon le choix du restaurateur (une seule famille chargée)
$fontQueryByFamily = [
    'Plus Jakarta Sans' => 'family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Playfair+Display:ital,wght@0,600;0,700;1,600',
    'Poppins' => 'family=Poppins:wght@400;500;600;700',
    'Montserrat' => 'family=Montserrat:wght@400;500;600;700',
    'Lora' => 'family=Lora:ital,wght@0,400;0,600;1,400',
];
$fontQuery = $fontQueryByFamily[$resto['font_family'] ?? ''] ?? $fontQueryByFamily['Plus Jakarta Sans'];
?>
<!DOCTYPE html>
<html lang="<?= $lang ?>" dir="<?= $dir ?>" class="notranslate" translate="no">
<head>
    <meta charset="UTF-8">
    <meta name="google" content="notranslate">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?= htmlspecialchars(__t($resto, 'nom', $lang)) ?> - Menu</title>
    <meta name="description" content="<?= htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="theme-color" content="#c2410c">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= htmlspecialchars($ogTitle, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:description" content="<?= htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') ?>">
    <meta property="og:url" content="<?= htmlspecialchars($ogUrl, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= htmlspecialchars($ogTitle, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="twitter:description" content="<?= htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?<?= htmlspecialchars($fontQuery, ENT_QUOTES, 'UTF-8') ?>&display=swap" rel="stylesheet">
    <link rel="icon" type="image/x-icon" href="/admin/icons/1favicon.ico?v=2">
    <link rel="icon" type="image/png" sizes="32x32" href="/admin/icons/1favicon-32x32.png?v=2">
    <link rel="icon" type="image/png" sizes="16x16" href="/admin/icons/1favicon-16x16.png?v=2">
    <link rel="icon" type="image/png" sizes="192x192" href="/admin/icons/1android-chrome-192x192.png?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="/admin/icons/1apple-touch-icon.png?v=2">
    <link rel="stylesheet" href="assets/css/menu.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .restaurant-slogan {
            margin: 0.35rem auto 0;
            max-width: 34rem;
            font-size: 0.92rem;
            line-height: 1.45;
            color: var(--gray);
            opacity: 0.92;
        }
    </style>
</head>
<body class="notranslate" translate="no" data-theme="<?= htmlspecialchars($resto['theme'] ?? 'classique') ?>" data-font="<?= htmlspecialchars($resto['font_family'] ?? 'Plus Jakarta Sans') ?>">

    <div class="bg-aurora"><div class="blob blob-1"></div><div class="blob blob-2"></div></div>
    <div class="noise-overlay"></div>

    <header class="header">
        <!-- BOUTON PARTAGER -->
        <button type="button" class="share-btn" onclick="shareMenu()" aria-label="Partager">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="18" cy="5" r="3"></circle><circle cx="6" cy="12" r="3"></circle><circle cx="18" cy="19" r="3"></circle><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"></line><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"></line></svg>
        </button>

        <!-- SÉLECTEUR DE LANGUE -->
<?php if ($has_translations):
    $lang_meta = [
        'fr' => [
            'label' => 'FR',
            'title' => 'Français',
            'flag'  => '<svg viewBox="0 0 3 2" aria-hidden="true"><rect width="1" height="2" x="0" fill="#0055A4"/><rect width="1" height="2" x="1" fill="#FFFFFF"/><rect width="1" height="2" x="2" fill="#EF4135"/></svg>'
        ],
        'ar' => [
            'label' => 'AR',
            'title' => 'العربية',
            'flag'  => '<svg viewBox="0 0 3 2" aria-hidden="true"><rect width="1.5" height="2" x="0" fill="#006233"/><rect width="1.5" height="2" x="1.5" fill="#FFFFFF"/><circle cx="1.62" cy="1" r="0.46" fill="#D21034"/><circle cx="1.73" cy="1" r="0.37" fill="#FFFFFF"/><polygon points="1.68,0.82 1.73,0.96 1.88,0.96 1.76,1.05 1.81,1.19 1.68,1.1 1.55,1.19 1.6,1.05 1.48,0.96 1.63,0.96" fill="#D21034"/></svg>'
        ],
        'en' => [
            'label' => 'EN',
            'title' => 'English',
            'flag'  => '<svg viewBox="0 0 60 30" aria-hidden="true"><rect width="60" height="30" fill="#012169"/><path d="M0,0 L60,30 M60,0 L0,30" stroke="#FFFFFF" stroke-width="6"/><path d="M0,0 L60,30 M60,0 L0,30" stroke="#C8102E" stroke-width="2.5"/><path d="M30,0 V30 M0,15 H60" stroke="#FFFFFF" stroke-width="10"/><path d="M30,0 V30 M0,15 H60" stroke="#C8102E" stroke-width="6"/></svg>'
        ]
    ];
    $current_meta = $lang_meta[$lang] ?? $lang_meta['fr'];
?>
    <div class="lang-switcher" id="langSwitcher">
        <button type="button" class="lang-current-btn" onclick="toggleLangMenu(event)" aria-expanded="false" aria-label="Changer de langue" title="<?= htmlspecialchars($current_meta['title']) ?>">
            <?= $current_meta['flag'] ?>
            <span><?= $current_meta['label'] ?></span>
            <i class="fa-solid fa-chevron-down lang-chevron" aria-hidden="true"></i>
        </button>

        <div class="lang-dropdown" id="langDropdown" role="menu">
            <?php foreach ($lang_meta as $code => $meta):
                if ($code === $lang) continue;
            ?>
                <a href="?slug=<?= urlencode($slug) ?>&lang=<?= $code ?>" class="lang-option" role="menuitem" title="<?= htmlspecialchars($meta['title']) ?>">
                    <?= $meta['flag'] ?>
                    <span><?= $meta['label'] ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>

        <?php if($resto['logo_url']): ?>
            <img src="<?= htmlspecialchars($resto['logo_url']) ?>" alt="Logo" class="restaurant-logo">
        <?php endif; ?>
        
        <h1 class="restaurant-name"><?= htmlspecialchars(__t($resto, 'nom', $lang)) ?></h1>

        <?php if ($slogan_text !== ''): ?>
            <p class="restaurant-slogan"><?= htmlspecialchars($slogan_text) ?></p>
        <?php endif; ?>
        
        <div class="header-badges">
            <?php if ($has_hours): ?>
                <?php if ($is_open): ?>
                    <span class="status-badge open"><span class="dot"></span> <?= $t['open'] ?><?= $statusDetail !== '' ? ' · ' . htmlspecialchars($statusDetail) : '' ?></span>
                <?php else: ?>
                    <span class="status-badge closed"><span class="dot"></span> <?= $t['closed'] ?><?= $statusDetail !== '' ? ' · ' . htmlspecialchars($statusDetail) : '' ?></span>
                <?php endif; ?>
                <details class="hours-details">
                    <summary><?= $t['hours'] ?></summary>
                    <ul>
                        <?php foreach ($weekRows as $row): ?>
                        <li class="<?= $row['today'] ? 'today' : '' ?>"><span><?= htmlspecialchars($row['label']) ?></span><strong><?= htmlspecialchars($row['text']) ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
        </div>

        <div class="contact-icons-row">
            <?php if (!empty($telephones)): ?>
                <div class="contact-icon-item" onclick="togglePhoneMenu(event)">
                    <div class="icon-circle"><i class="fa-solid fa-phone"></i></div>
                    <span><?= $t['phone'] ?></span>
                    <div class="phone-dropdown" id="phoneDropdown">
                        <?php foreach ($telephones as $tel): ?>
                            <a href="tel:<?= htmlspecialchars($tel) ?>" class="phone-link">
                                <i class="fa-solid fa-phone"></i> <?= htmlspecialchars($tel) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (safe_url($resto['google_maps_url'] ?? '') !== ''): ?>
                <a href="<?= htmlspecialchars(safe_url($resto['google_maps_url'])) ?>" target="_blank" class="contact-icon-item">
                    <div class="icon-circle"><i class="fa-solid fa-location-dot"></i></div>
                    <span><?= $t['route'] ?></span>
                </a>
            <?php endif; ?>

            <?php if (trim((string)($resto['wifi_name'] ?? '')) !== '' && trim((string)($resto['wifi_password'] ?? '')) !== ''): ?>
                <div class="contact-icon-item" onclick="openWifiModal(event)" role="button" tabindex="0">
                    <div class="icon-circle"><i class="fa-solid fa-wifi"></i></div>
                    <span><?= $t['wifi'] ?></span>
                </div>
            <?php endif; ?>

            <?php if (safe_url($resto['google_review_url'] ?? '') !== ''): ?>
                <a href="<?= htmlspecialchars(safe_url($resto['google_review_url'])) ?>" target="_blank" rel="noopener" class="contact-icon-item">
                    <div class="icon-circle"><i class="fa-solid fa-star"></i></div>
                    <span><?= $t['review'] ?></span>
                </a>
            <?php endif; ?>

            <?php if (safe_url($resto['facebook_url'] ?? '') !== ''): ?>
                <a href="<?= htmlspecialchars(safe_url($resto['facebook_url'])) ?>" target="_blank" class="contact-icon-item">
                    <div class="icon-circle"><i class="fa-brands fa-facebook-f"></i></div>
                    <span>Facebook</span>
                </a>
            <?php endif; ?>

            <?php if (safe_url($resto['instagram_url'] ?? '') !== ''): ?>
                <a href="<?= htmlspecialchars(safe_url($resto['instagram_url'])) ?>" target="_blank" class="contact-icon-item">
                    <div class="icon-circle"><i class="fa-brands fa-instagram"></i></div>
                    <span>Instagram</span>
                </a>
            <?php endif; ?>

            <?php if (safe_url($resto['tiktok_url'] ?? '') !== ''): ?>
                <a href="<?= htmlspecialchars(safe_url($resto['tiktok_url'])) ?>" target="_blank" class="contact-icon-item">
                    <div class="icon-circle"><i class="fa-brands fa-tiktok"></i></div>
                    <span>TikTok</span>
                </a>
            <?php endif; ?>
        </div>
    </header>
    
    <div class="sticky-container" id="stickyHeader">
        <div class="client-search">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
            <input type="text" id="clientSearch" placeholder="<?= $t['search'] ?>" onkeyup="filterMenu()">
            <button type="button" onclick="clearSearch()" id="clearBtn" style="display:none;">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </button>
        </div>

        <!-- NOUVEAU : Barre de catégories en texte (DANS le sticky) -->
        <div class="scrolled-category-tabs-wrapper" id="scrolledTabsWrapper">
            <div class="scrolled-category-tabs">
                <?php foreach ($categories as $cat): 
                    if ($cat['id'] === 'tout') { $count = count($all_items); } else { $count = count($items_by_category[$cat['id']] ?? []); }
                    if ($count === 0) continue;
                ?>
                    <button class="scrolled-tab-btn <?= $first_category_id == $cat['id'] ? 'active' : '' ?>" data-id="<?= $cat['id'] ?>" onclick="switchTab('<?= $cat['id'] ?>')">
                        <?= htmlspecialchars(__t($cat, 'nom', $lang)) ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>
    </div> <!-- Fin de sticky-container -->

    <!-- Catégories avec images (EN DEHORS du sticky, elles défilent normalement) -->
    <div class="category-tabs-wrapper" id="tabsWrapper">
        <div class="category-tabs">
            <?php foreach ($categories as $cat): 
                if ($cat['id'] === 'tout') { $count = count($all_items); } else { $count = count($items_by_category[$cat['id']] ?? []); }
                if ($count === 0) continue;
            ?>
                <button class="tab-btn <?= $first_category_id == $cat['id'] ? 'active' : '' ?>" data-id="<?= $cat['id'] ?>" onclick="switchTab('<?= $cat['id'] ?>')">
                    <?php if (!empty($cat['resolved_image'])): ?>
                        <div class="tab-img-wrapper">
                            <img src="<?= htmlspecialchars($thumbUrl($cat['resolved_image'])) ?>" alt="<?= htmlspecialchars(__t($cat, 'nom', $lang)) ?>" loading="lazy">
                        </div>
                    <?php else: ?>
                        <div class="tab-img-wrapper" style="background:var(--brand-light); color:var(--brand);">
                            <?php if($cat['id'] === 'tout'): ?>
                                <i class="fa-solid fa-border-all" style="font-size:1.2rem;"></i>
                            <?php elseif($cat['id'] === 'promo'): ?>
                                <i class="fa-solid fa-fire" style="font-size:1.2rem;"></i>
                            <?php else: ?>
                                <i class="fa-solid fa-utensils" style="font-size:1.2rem;"></i>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <span class="tab-name"><?= htmlspecialchars(__t($cat, 'nom', $lang)) ?></span>
                </button>
            <?php endforeach; ?>
        </div>
    </div>
        <!-- NOUVEAU : Barre de catégories en texte pour le scroll -->
        <div class="scrolled-category-tabs-wrapper" id="scrolledTabsWrapper">
            <div class="scrolled-category-tabs">
                <?php foreach ($categories as $cat): 
                    if ($cat['id'] === 'tout') { $count = count($all_items); } else { $count = count($items_by_category[$cat['id']] ?? []); }
                    if ($count === 0) continue;
                ?>
                    <button class="scrolled-tab-btn <?= $first_category_id == $cat['id'] ? 'active' : '' ?>" data-id="<?= $cat['id'] ?>" onclick="switchTab('<?= $cat['id'] ?>')">
                        <?= htmlspecialchars(__t($cat, 'nom', $lang)) ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>
    </div> <!-- Fin de sticky-container (Maintenant bien placé) -->
    <main class="main-content">
        <div id="noResultMsg" class="no-result-container">
            <p class="no-result-icon">🦊</p>
            <p class="no-result-text"><?= $t['no_result'] ?></p>
            <button onclick="clearSearch()" class="btn-clear-search"><?= $t['see_all'] ?></button>
        </div>

        <!-- NOUVEAU : ÉTAT VIDE SI AUCUN PLAT -->
        <?php if (empty($all_items)): ?>
            <div class="empty-menu-state">
                <div class="empty-icon">👨‍🍳</div>
                <h2><?= $t['empty_title'] ?></h2>
                <p><?= $t['empty_desc'] ?></p>
            </div>
        <?php else: ?>

            <?php foreach ($categories as $cat): 
                if ($cat['id'] === 'tout') continue; 
                $items = $items_by_category[$cat['id']] ?? [];
                if (empty($items)) continue;
                $is_active = ($first_category_id === 'tout' || $first_category_id == $cat['id']) ? 'active' : '';
            ?>
                <div id="cat-<?= $cat['id'] ?>" class="category-section <?= $is_active ?>">
                    <div class="category-header-row">
                        <h2 class="category-title"><?= htmlspecialchars(__t($cat, 'nom', $lang)) ?></h2>
                        <div class="view-toggle-container">
                            <button class="view-btn btn-list active" onclick="setViewMode('list')"><i class="fa-solid fa-list"></i></button>
                            <button class="view-btn btn-grid" onclick="setViewMode('grid')"><i class="fa-solid fa-table-cells-large"></i></button>
                        </div>
                    </div>

                    <div class="items-list view-list">
                        <?php foreach ($items as $item): ?>
                            <!-- NOUVEAU : data-attributes pour la modale -->
                            <?php 
                                // Image héritée : plat custom > image résolue de la catégorie
                                $display_img = $item['image_url'];
                                if (empty($display_img)) {
                                    $display_img = $cat_image_by_id[$item['cat_id']] ?? '';
                                }
                                
                                // Suppléments de ce plat
                                $item_supps = $supplements_by_item[$item['id']] ?? [];
                                $item_supps_json = json_encode(array_map(function($s) use ($lang) {
                                    $nom = $s['nom_fr'];
                                    if ($lang === 'ar' && !empty($s['nom_ar'])) $nom = $s['nom_ar'];
                                    elseif ($lang === 'en' && !empty($s['nom_en'])) $nom = $s['nom_en'];
                                    
                                    return [
                                        'nom' => $nom,
                                        'prix' => (float)$s['prix'],
                                    ];
                                }, $item_supps), JSON_UNESCAPED_UNICODE);
                            ?>
                            <div class="menu-card reveal <?= !$item['disponible'] ? 'unavailable' : '' ?>" 
                                 onclick="openItemModal(this)"
                                 data-name="<?= htmlspecialchars(__t($item, 'nom', $lang)) ?>"
                                 data-desc="<?= htmlspecialchars(__t($item, 'description', $lang)) ?>"
                                 data-img="<?= htmlspecialchars($display_img) ?>"
                                 data-supps="<?= htmlspecialchars($item_supps_json, ENT_QUOTES, 'UTF-8') ?>"
                                 data-price="<?= number_format($item['prix'], 0, ',', ' ') ?>"
                                 data-old-price="<?= !empty($item['ancien_prix']) && $item['prix'] < $item['ancien_prix'] ? number_format($item['ancien_prix'], 0, ',', ' ') : '' ?>"
                                 data-currency="<?= $t['currency'] ?>"
                                 data-tags="<?= htmlspecialchars($item['tags'] ?? '') ?>"
                                 data-available="<?= $item['disponible'] ? '1' : '0' ?>">
                                
                                <?php if($display_img): ?>
                                    <div class="item-image-container">
                                        <img src="<?= htmlspecialchars($item['_display_thumb'] ?? (strpos((string)$display_img, '/uploads/') !== false ? $thumbUrl($display_img) : $display_img . '?width=400&quality=75')) ?>" loading="lazy" decoding="async" alt="<?= htmlspecialchars(__t($item, 'nom', $lang)) ?>" onload="this.style.opacity='1'">
                                    </div>
                                <?php endif; ?>

                                <div class="item-details">
                                    <h3 class="item-name"><?= htmlspecialchars(__t($item, 'nom', $lang)) ?></h3>
                                    
                                    <?php if (!empty($item['tags'])): 
                                        $tags_array = explode(',', $item['tags']);
                                        $tag_labels = [
                                            'nouveau' => $lang === 'ar' ? 'جديد' : ($lang === 'en' ? 'New' : 'Nouveau'),
                                            'best-seller' => $lang === 'ar' ? 'الأكثر مبيعاً' : ($lang === 'en' ? 'Best-seller' : 'Best-seller'),
                                            'epice' => $lang === 'ar' ? 'حار' : ($lang === 'en' ? 'Spicy' : 'Épicé'),
                                            'fait-maison' => $lang === 'ar' ? 'منزلي' : ($lang === 'en' ? 'Homemade' : 'Fait maison'),
                                            'sans-gluten' => $lang === 'ar' ? 'بدون غلوتين' : ($lang === 'en' ? 'Gluten free' : 'Sans gluten'),
                                            'vegetarien' => $lang === 'ar' ? 'نباتي' : ($lang === 'en' ? 'Vegetarian' : 'Végétarien'),
                                            'sans-porc' => $lang === 'ar' ? 'بدون لحم خنزير' : ($lang === 'en' ? 'No pork' : 'Sans porc'),
                                            'contient-fruits-a-coque' => $lang === 'ar' ? 'يحتوي على مكسرات' : ($lang === 'en' ? 'Contains nuts' : 'Fruits à coque')
                                        ];
                                    ?>
                                        <div class="item-tags-row">
                                            <?php foreach($tags_array as $tag): if(isset($tag_labels[$tag])): ?>
                                                <span class="item-tag tag-<?= $tag ?>"><?= $tag_labels[$tag] ?></span>
                                            <?php endif; endforeach; ?>
                                        </div>
                                    <?php endif; ?>

                                    <p class="item-desc"><?= htmlspecialchars(__t($item, 'description', $lang)) ?></p>
                                    
                                    <div class="item-bottom">
                                        <?php if (!empty($item['ancien_prix']) && $item['prix'] < $item['ancien_prix']): ?>
                                            <span class="item-price price-promo" dir="ltr">
                                                <?= number_format($item['prix'], 0, ',', ' ') ?> <span><?= $t['currency'] ?></span>
                                            </span>
                                            <span class="old-price" dir="ltr"><?= number_format($item['ancien_prix'], 0, ',', ' ') ?> <?= $t['currency'] ?></span>
                                        <?php else: ?>
                                            <span class="item-price" dir="ltr"><?= number_format($item['prix'], 0, ',', ' ') ?> <span><?= $t['currency'] ?></span></span>
                                        <?php endif; ?>
                                        <?php if(!$item['disponible']): ?><span class="badge-out"><?= $t['out_of_stock'] ?></span><?php endif; ?>
                                    </div>
                                    <?php if (!empty($item_supps)): ?>
                                        <div class="item-supp-hint"><i class="fa-solid fa-circle-plus"></i> <?= $t['supps_hint'] ?></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>

    <!-- NOUVEAU : MODALE FICHE PLAT (BOTTOM SHEET) -->
    <div id="item-modal" class="item-modal-overlay" onclick="closeItemModal(event)">
        <div class="item-modal-content" onclick="event.stopPropagation()">
            <button class="close-modal-btn" onclick="closeItemModal()">&times;</button>
            <div class="modal-img-wrap">
                <img id="modal-img" src="" alt="Plat">
            </div>
        <div class="modal-body">
            <div class="modal-header-row">
                <h2 id="modal-name"></h2>
                <div class="modal-price-wrap">
                    <span id="modal-price" class="modal-price"></span>
                    <span id="modal-old-price" class="modal-old-price"></span>
                </div>
            </div>
            <div id="modal-tags-container" class="item-tags-row"></div>
            <p id="modal-desc"></p>
            
            <!-- NOUVEAU : Zone suppléments -->
            <div id="modal-supplements" class="modal-supplements" style="display:none;">
                <div class="modal-supp-header">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="16"></line><line x1="8" y1="12" x2="16" y2="12"></line></svg>
                    <span>Supplements disponibles</span>
                </div>
                <div id="modal-supp-list" class="modal-supp-list"></div>
            </div>
        </div>
        </div>
    </div>

    <footer class="footer">
        <p class="footer-text">Propulsé par <strong>FenneTech — Menu Digital</strong></p>
        <a href="https://fennetech.com/" target="_blank" class="footer-logo-link">
            <img src="assets/images/FenneTechLogo.png" alt="FenneTech" class="footer-logo">
        </a>
    </footer>

    <button id="backToTop" class="back-to-top" aria-label="Retour en haut">
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="19" x2="12" y2="5"></line><polyline points="5 12 12 5 19 12"></polyline></svg>
    </button>

    <script>
               let currentCategoryId = "<?= $first_category_id ?? 'tout' ?>";
        let lastScrollState = false;
        let isProgrammaticScroll = false; // NOUVEAU : Le verrou

        window.addEventListener('scroll', function() {
            // Si on est en train de faire défiler la page via un clic sur un bouton, on ne fait rien
            if (isProgrammaticScroll) return;

            const stickyHeader = document.getElementById('stickyHeader');
            const mainHeader = document.querySelector('.header');
            
            if (!mainHeader || !stickyHeader) return;

            const headerHeight = mainHeader.offsetHeight;
            const isScrolled = window.scrollY >= (headerHeight - 10); 
            
            if (isScrolled !== lastScrollState) {
                if (isScrolled) { 
                    stickyHeader.classList.add('is-scrolled'); 
                } else { 
                    stickyHeader.classList.remove('is-scrolled'); 
                }
                lastScrollState = isScrolled;
            }
        });

        function togglePhoneMenu(e) { e.stopPropagation(); document.getElementById('phoneDropdown').classList.toggle('show'); }

        // WI-FI : fenêtre avec copie en un clic
        function openWifiModal(e) { if (e) e.stopPropagation(); var o = document.getElementById('wifiOverlay'); if (o) o.classList.add('show'); }
        function closeWifiModal() { var o = document.getElementById('wifiOverlay'); if (o) o.classList.remove('show'); }
        function fallbackCopy(text, done) {
            var t = document.createElement('textarea');
            t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
            document.body.appendChild(t); t.select();
            try { document.execCommand('copy'); done(); } catch (err) {}
            document.body.removeChild(t);
        }
        function copyWifi(btn, id) {
            var text = document.getElementById(id).textContent;
            var done = function () {
                btn.textContent = btn.getAttribute('data-done'); btn.classList.add('copied');
                setTimeout(function () { btn.textContent = btn.getAttribute('data-label'); btn.classList.remove('copied'); }, 1600);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done).catch(function () { fallbackCopy(text, done); });
            } else { fallbackCopy(text, done); }
        }
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeWifiModal(); });
        document.addEventListener('click', function() { const d = document.getElementById('phoneDropdown'); if (d) d.classList.remove('show'); });

        // NOUVEAU : PARTAGER LE MENU
        function shareMenu() {
            const shareData = {
                title: "<?= htmlspecialchars(__t($resto, 'nom', $lang)) ?>",
                text: "<?= $t['share_text'] ?>",
                url: window.location.href
            };
            if (navigator.share) {
                navigator.share(shareData).catch(console.error);
            } else {
                navigator.clipboard.writeText(shareData.url).then(() => {
                    alert("Lien copié dans le presse-papiers !");
                }).catch(() => alert("Impossible de copier le lien."));
            }
        }

        // NOUVEAU : OUVRIR LA FICHE PLAT
// NOUVEAU : OUVRIR LA FICHE PLAT (avec préchargement propre de l'image)
function openItemModal(el) {
    const name = el.getAttribute('data-name');
    const desc = el.getAttribute('data-desc');
    const img = el.getAttribute('data-img');
    const price = el.getAttribute('data-price');
    const oldPrice = el.getAttribute('data-old-price');
    const currency = el.getAttribute('data-currency');
    const tags = el.getAttribute('data-tags');
    const suppsJson = el.getAttribute('data-supps');
    
    document.getElementById('modal-name').innerText = name;
    document.getElementById('modal-desc').innerText = desc || "Aucune description fournie.";
    
    // ============ GESTION IMAGE : PAS DE FLASH ============
    const modalImg = document.getElementById('modal-img');
    const modalImgWrap = modalImg.parentElement;
    
    // 1) On vide IMMÉDIATEMENT l'ancienne image (plus aucune trace)
    modalImg.style.opacity = '0';
    modalImg.removeAttribute('src');
    
    if (img && img !== '') {
        const newSrc = (img.startsWith('/assets/') || img.includes('/uploads/')) ? img : (img + '?width=800');
        
        // 2) On précharge la nouvelle image en coulisses
        const preloader = new Image();
        
        preloader.onload = function () {
            // 3) Seulement quand elle est prête → on l'affiche en fondu
            modalImg.src = newSrc;
            modalImg.style.opacity = '1';
        };
        
        preloader.onerror = function () {
            // Si l'image ne charge pas, on cache proprement la zone
            modalImgWrap.style.display = 'none';
        };
        
        preloader.src = newSrc;
        modalImgWrap.style.display = 'block';
    } else {
        modalImgWrap.style.display = 'none';
    }
    // ======================================================
    
    document.getElementById('modal-price').innerHTML = price + ' <span style="font-size:0.8rem;opacity:0.8;">' + currency + '</span>';
    const modalOldPrice = document.getElementById('modal-old-price');
    if (oldPrice) {
        modalOldPrice.innerText = oldPrice + ' ' + currency;
        modalOldPrice.style.display = 'inline';
    } else {
        modalOldPrice.style.display = 'none';
    }
    
    const tagsContainer = document.getElementById('modal-tags-container');
    tagsContainer.innerHTML = '';
    if (tags) {
        const tagMap = {
            'nouveau': 'Nouveau', 'best-seller': 'Best-seller', 'epice': 'Épicé',
            'fait-maison': 'Fait maison', 'sans-gluten': 'Sans gluten',
            'vegetarien': 'Végétarien', 'sans-porc': 'Sans porc', 'contient-fruits-a-coque': 'Fruits à coque'
        };
        tags.split(',').forEach(t => {
            if(tagMap[t]) tagsContainer.innerHTML += `<span class="item-tag tag-${t}">${tagMap[t]}</span>`;
        });
    }
    
    // Afficher les suppléments
    const suppWrapper = document.getElementById('modal-supplements');
    const suppList = document.getElementById('modal-supp-list');
    suppList.innerHTML = '';
    
    let supps = [];
    try {
        supps = suppsJson ? JSON.parse(suppsJson) : [];
    } catch (e) {
        supps = [];
    }
    
    if (supps.length > 0) {
        supps.forEach(function(sup) {
            const prixDisplay = sup.prix > 0 
                ? '+ ' + Math.round(sup.prix).toLocaleString('fr-FR') + ' ' + currency
                : 'Gratuit';
            const prixClass = sup.prix > 0 ? 'supp-price-paid' : 'supp-price-free';
            
            suppList.innerHTML += `
                <div class="modal-supp-row">
                    <span class="modal-supp-name">${escapeHtml(sup.nom)}</span>
                    <span class="modal-supp-price ${prixClass}">${prixDisplay}</span>
                </div>
            `;
        });
        suppWrapper.style.display = 'block';
    } else {
        suppWrapper.style.display = 'none';
    }
    
    document.getElementById('item-modal').classList.add('active');
    document.body.style.overflow = 'hidden';
}
        
        // Helper anti-XSS
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text == null ? '' : text;
            return div.innerHTML;
        }

        function closeItemModal(e) {
            if (e && e.target !== e.currentTarget && !e.target.classList.contains('close-modal-btn')) return;
            document.getElementById('item-modal').classList.remove('active');
            document.body.style.overflow = '';
        }

        // RESTE DU CODE EXISTANT (Vues, switchTab, filter, etc.)
        function setViewMode(mode) {
            const lists = document.querySelectorAll('.items-list');
            const allBtnsList = document.querySelectorAll('.btn-list');
            const allBtnsGrid = document.querySelectorAll('.btn-grid');
            if (mode === 'grid') {
                lists.forEach(l => { l.classList.remove('view-list'); l.classList.add('view-grid'); });
                allBtnsGrid.forEach(b => b.classList.add('active'));
                allBtnsList.forEach(b => b.classList.remove('active'));
                localStorage.setItem('menuViewMode', 'grid');
            } else {
                lists.forEach(l => { l.classList.remove('view-grid'); l.classList.add('view-list'); });
                allBtnsList.forEach(b => b.classList.add('active'));
                allBtnsGrid.forEach(b => b.classList.remove('active'));
                localStorage.setItem('menuViewMode', 'list');
            }
        }

        document.addEventListener("DOMContentLoaded", () => {
            const savedMode = localStorage.getItem('menuViewMode');
            if (savedMode) setViewMode(savedMode);
        });

        function switchTab(catId) {
            currentCategoryId = catId;
            const searchInput = document.getElementById('clientSearch');
            if (searchInput.value.trim() !== '') { searchInput.value = ''; document.getElementById('clearBtn').style.display = 'none'; }
            document.getElementById('tabsWrapper').style.display = 'block';
            document.getElementById('noResultMsg').style.display = 'none';

            document.querySelectorAll('.category-section').forEach(sec => {
                sec.classList.remove('active');
                sec.style.display = ''; 
                sec.querySelectorAll('.menu-card').forEach(item => { item.style.display = 'flex'; item.classList.add('active'); });
            });

            if (catId === 'tout') {
                document.querySelectorAll('.category-section').forEach(sec => sec.classList.add('active'));
            } else {
                const target = document.getElementById('cat-' + catId);
                if(target) target.classList.add('active');
            }

            // Gestion des onglets avec images
            document.querySelectorAll('.tab-btn').forEach(b => {
                b.classList.remove('active');
                if (b.getAttribute('data-id') == catId) { b.classList.add('active'); b.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' }); }
            });

            // NOUVEAU : Gestion des onglets en texte
            document.querySelectorAll('.scrolled-tab-btn').forEach(b => {
                b.classList.remove('active');
                if (b.getAttribute('data-id') == catId) { 
                    b.classList.add('active'); 
                    b.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' }); 
                }
            });
            
            // --- NOUVEAU : LE VERROU ANTI-MODE TEXTE ---
            isProgrammaticScroll = true; 
            
            // On force l'affichage des images pendant le défilement
            const stickyHeader = document.getElementById('stickyHeader');
            if (stickyHeader) stickyHeader.classList.remove('is-scrolled');
            lastScrollState = false;

            setTimeout(() => {
                // NOUVEAU : On cible la barre de catégories avec images pour remonter jusqu'à elle
                let targetElement = document.getElementById('tabsWrapper');
                
                if (targetElement) {
                    const stickyHeader = document.getElementById('stickyHeader');
                    const stickyHeight = stickyHeader ? stickyHeader.offsetHeight : 0;
                    // On calcule la position pour que les catégories avec images soient juste sous la barre de recherche
                    const targetPosition = targetElement.getBoundingClientRect().top + window.scrollY - stickyHeight - 20;
                    
                    window.scrollTo({ top: targetPosition, behavior: 'smooth' });
                }
                
                // On libère le verrou après 800ms (le temps que l'animation de scroll se termine)
                clearTimeout(window._scrollLockTimer);
                window._scrollLockTimer = setTimeout(() => {
                    isProgrammaticScroll = false;
                }, 800);
            }, 50);
        }

        function filterMenu() {
            const query = document.getElementById('clientSearch').value.toLowerCase().trim();
            const clearBtn = document.getElementById('clearBtn');
            const tabsWrapper = document.getElementById('tabsWrapper');
            const sections = document.querySelectorAll('.category-section');
            const noResultMsg = document.getElementById('noResultMsg');
            clearBtn.style.display = query.length > 0 ? 'flex' : 'none';
            if (query === '') { switchTab(currentCategoryId); return; }
            tabsWrapper.style.display = 'none';
            let hasResults = false;
            sections.forEach(sec => {
                let sectionHasVisibleItem = false;
                const items = sec.querySelectorAll('.menu-card');
                items.forEach(item => {
                    const name = item.querySelector('.item-name').textContent.toLowerCase();
                    const desc = item.querySelector('.item-desc').textContent.toLowerCase();
                    if (name.includes(query) || desc.includes(query)) {
                        item.style.display = 'flex'; item.classList.add('active'); sectionHasVisibleItem = true; hasResults = true;
                    } else { item.style.display = 'none'; }
                });
                if (sectionHasVisibleItem) { sec.style.display = 'block'; sec.classList.remove('active'); } else { sec.style.display = 'none'; sec.classList.remove('active'); }
            });
            noResultMsg.style.display = hasResults ? 'none' : 'block';
        }

        function clearSearch() { document.getElementById('clientSearch').value = ''; filterMenu(); }
        document.querySelectorAll('.category-section.active .reveal').forEach(el => el.classList.add('active'));

        const backToTopBtn = document.getElementById("backToTop");
        window.addEventListener("scroll", () => {
            if (window.scrollY > 300) { backToTopBtn.classList.add("show"); } else { backToTopBtn.classList.remove("show"); }
        });
        backToTopBtn.addEventListener("click", () => { window.scrollTo({ top: 0, behavior: "smooth" }); });

        function toggleLangMenu(e) {
    if (e) e.stopPropagation();
    const switcher = document.getElementById('langSwitcher');
    const btn = switcher ? switcher.querySelector('.lang-current-btn') : null;
    if (!switcher) return;
    const isOpen = switcher.classList.toggle('open');
    if (btn) btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
}

document.addEventListener('click', function () {
    const switcher = document.getElementById('langSwitcher');
    const btn = switcher ? switcher.querySelector('.lang-current-btn') : null;
    if (switcher) switcher.classList.remove('open');
    if (btn) btn.setAttribute('aria-expanded', 'false');
});

    </script>
<?php if (trim((string)($resto['wifi_name'] ?? '')) !== '' && trim((string)($resto['wifi_password'] ?? '')) !== ''): ?>
<div class="wifi-overlay" id="wifiOverlay" onclick="closeWifiModal()">
    <div class="wifi-card" onclick="event.stopPropagation()" role="dialog" aria-modal="true" aria-label="<?= $t['wifi'] ?>">
        <div class="wifi-icon"><i class="fa-solid fa-wifi"></i></div>
        <h3><?= $t['wifi'] ?></h3>
        <div class="wifi-row">
            <div><small><?= $t['wifi_network'] ?></small><strong id="wifiSsid"><?= htmlspecialchars($resto['wifi_name']) ?></strong></div>
            <button type="button" class="wifi-copy" data-label="<?= $t['wifi_copy'] ?>" data-done="<?= $t['wifi_copied'] ?>" onclick="copyWifi(this, 'wifiSsid')"><?= $t['wifi_copy'] ?></button>
        </div>
        <div class="wifi-row">
            <div><small><?= $t['wifi_password'] ?></small><strong id="wifiPass"><?= htmlspecialchars($resto['wifi_password']) ?></strong></div>
            <button type="button" class="wifi-copy" data-label="<?= $t['wifi_copy'] ?>" data-done="<?= $t['wifi_copied'] ?>" onclick="copyWifi(this, 'wifiPass')"><?= $t['wifi_copy'] ?></button>
        </div>
        <button type="button" class="wifi-close" onclick="closeWifiModal()"><?= $t['wifi_close'] ?></button>
    </div>
</div>
<?php endif; ?>
<script>
// Mémorise la langue choisie (?lang=) pour les prochaines visites
try {
    const chosenLang = new URLSearchParams(location.search).get('lang');
    if (chosenLang && ['fr', 'ar', 'en'].includes(chosenLang)) {
        document.cookie = 'fennetech_lang=' + encodeURIComponent(chosenLang) + '; path=/; max-age=31536000; samesite=lax';
    }
} catch (e) {}
</script>
</body>
</html>