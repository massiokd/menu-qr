<?php
session_name('FENNEC_GERANT');
session_start();
require '../config/db.php';
require_once '../config/cache.php';

header('Content-Type: application/json; charset=utf-8');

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
$action = $_POST['action'] ?? '';

function detect_delimiter($line) {
    $candidates = ['|', ';', "\t", ','];
    $best = '|';
    $bestCount = 0;
    foreach ($candidates as $c) {
        $count = substr_count($line, $c);
        if ($count > $bestCount) { $bestCount = $count; $best = $c; }
    }
    return $best;
}

function parse_menu_lines($raw) {
    // Plafonds anti-abus : payload et nombre de plats bornés
    if (strlen((string)$raw) > 2000000) {
        return [[], ['Import trop volumineux (2 Mo maximum).']];
    }
    $lines = preg_split('/\r\n|\r|\n/', trim((string)$raw));
    if (count($lines) > 5000) {
        $lines = array_slice($lines, 0, 5000);
    }
    $items = [];
    $errors = [];
    $firstNonEmpty = '';
    foreach ($lines as $l) { if (trim($l) !== '') { $firstNonEmpty = $l; break; } }
    $delim = detect_delimiter($firstNonEmpty);

    foreach ($lines as $i => $line) {
        $line = trim($line);
        if ($line === '') continue;

        $parts = array_map('trim', explode($delim, $line));
        if (count($parts) < 2) {
            $alt = detect_delimiter($line);
            if ($alt !== $delim) $parts = array_map('trim', explode($alt, $line));
        }
        if (count($parts) < 2) {
            $errors[] = "Ligne " . ($i + 1) . " : format non reconnu (attendu : Nom | Prix).";
            continue;
        }

        $nom = trim((string)$parts[0]);
        $prix_raw = trim((string)$parts[1]);
        $description = isset($parts[2]) ? trim((string)$parts[2]) : '';

        $nomLower = mb_strtolower($nom, 'UTF-8');
        if (in_array($nomLower, ['nom', 'nom du plat', 'plat', 'name', 'item'], true) && !is_numeric($prix_raw)) {
            continue;
        }

        if ($nom === '' || $prix_raw === '') {
            $errors[] = "Ligne " . ($i + 1) . " : nom ou prix manquant.";
            continue;
        }

        $prix_norm = str_replace([' ', ','], ['', '.'], $prix_raw);
        $prix_norm = preg_replace('/[^0-9.]/', '', $prix_norm);
        if ($prix_norm === '' || !is_numeric($prix_norm) || (float)$prix_norm < 0) {
            $errors[] = "Ligne " . ($i + 1) . " (« {$nom} ») : prix invalide.";
            continue;
        }

        $items[] = [
            'nom' => $nom,
            'prix' => (float)$prix_norm,
            'description' => $description,
        ];
        if (count($items) >= 2000) {
            $errors[] = 'Import tronqué à 2000 plats maximum.';
            break;
        }
    }
    return [$items, $errors];
}

function resolve_category(PDO $pdo, int $resto_id, $category_id_post, string $category_name_post) {
    $category_id = (int)$category_id_post;
    if ($category_id > 0) {
        $stmt = $pdo->prepare("SELECT id FROM categories WHERE id = ? AND restaurant_id = ?");
        $stmt->execute([$category_id, $resto_id]);
        $id = $stmt->fetchColumn();
        if ($id) return (int)$id;
    }

    $name = trim($category_name_post);
    if ($name !== '') {
        $stmt = $pdo->prepare("SELECT id FROM categories WHERE restaurant_id = ? AND lower(nom) = lower(?) LIMIT 1");
        $stmt->execute([$resto_id, $name]);
        $id = $stmt->fetchColumn();
        if ($id) return (int)$id;

        $stmtOrd = $pdo->prepare("SELECT COALESCE(MAX(ordre), -1) + 1 FROM categories WHERE restaurant_id = ?");
        $stmtOrd->execute([$resto_id]);
        $ordre = (int)$stmtOrd->fetchColumn();
        $stmtIns = $pdo->prepare("INSERT INTO categories (nom, restaurant_id, ordre) VALUES (?, ?, ?) RETURNING id");
        $stmtIns->execute([$name, $resto_id, $ordre]);
        return (int)$stmtIns->fetchColumn();
    }

    $stmt = $pdo->prepare("SELECT id FROM categories WHERE restaurant_id = ? ORDER BY ordre ASC LIMIT 1");
    $stmt->execute([$resto_id]);
    $id = $stmt->fetchColumn();
    if ($id) return (int)$id;

    $stmtIns = $pdo->prepare("INSERT INTO categories (nom, restaurant_id, ordre) VALUES ('Menu importé', ?, 0) RETURNING id");
    $stmtIns->execute([$resto_id]);
    return (int)$stmtIns->fetchColumn();
}

try {
    if ($action === 'preview') {
        $raw = (string)($_POST['data'] ?? '');
        if (trim($raw) === '' && isset($_FILES['csv_file']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
            $raw = file_get_contents($_FILES['csv_file']['tmp_name']);
        }
        if (trim($raw) === '') {
            echo json_encode(['success' => false, 'message' => 'Collez votre menu ou choisissez un fichier CSV.']);
            exit;
        }
        [$items, $errors] = parse_menu_lines($raw);
        echo json_encode([
            'success' => true,
            'items' => $items,
            'errors' => $errors,
            'count' => count($items),
        ]);
        exit;
    }

    if ($action === 'import') {
        $raw = (string)($_POST['data'] ?? '');
        if (trim($raw) === '') {
            echo json_encode(['success' => false, 'message' => 'Aucune donnée à importer.']);
            exit;
        }
        [$items, $errors] = parse_menu_lines($raw);
        if (empty($items)) {
            echo json_encode(['success' => false, 'message' => 'Aucun plat valide trouvé. Format attendu : Nom | Prix | Description.', 'errors' => $errors]);
            exit;
        }

        $pdo->beginTransaction();
        $cat_id = resolve_category($pdo, $resto_id, $_POST['category_id'] ?? 0, (string)($_POST['category_name'] ?? ''));

        $stmtOrd = $pdo->prepare("SELECT COALESCE(MAX(ordre), -1) + 1 FROM items WHERE category_id = ?");
        $stmtOrd->execute([$cat_id]);
        $ordre = (int)$stmtOrd->fetchColumn();

        $stmtIns = $pdo->prepare("INSERT INTO items (category_id, nom, description, prix, disponible, ordre) VALUES (?, ?, ?, ?, true, ?)");
        $created = 0;
        foreach ($items as $it) {
            $stmtIns->execute([$cat_id, $it['nom'], $it['description'], $it['prix'], $ordre]);
            $ordre++;
            $created++;
        }

        $pdo->commit();
        clearMenuCacheByRestaurant($pdo, $resto_id);

        echo json_encode(['success' => true, 'imported' => $created, 'errors' => $errors, 'category_id' => $cat_id]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => 'Action inconnue.']);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Import menu error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Erreur serveur. Veuillez réessayer.']);
}
