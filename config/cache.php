<?php
// config/cache.php — cache du menu public (fichiers JSON)
// Les fichiers sont stockés HORS du dossier web (dossier temporaire du serveur), donc jamais téléchargeables.
// Chaque fonction est protégée : on peut inclure ce fichier plusieurs fois sans erreur.

if (!function_exists('cacheDir')) {
    function cacheDir() {
        $dir = getenv('CACHE_DIR') ?: (sys_get_temp_dir() . '/fennec_cache');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return rtrim($dir, '/') . '/';
    }
}

if (!function_exists('cacheFile')) {
    function cacheFile($key) {
        return cacheDir() . md5($key) . '.json';
    }
}

if (!function_exists('getCache')) {
    function getCache($key, $ttl = 1800) {
        $file = cacheFile($key);
        if (!is_file($file) || (time() - filemtime($file)) >= $ttl) {
            return false;
        }
        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return false;
        }
        $data = json_decode($raw, true);
        // Fichier vide ou abîmé : on considère qu'il n'y a pas de cache (jamais de page cassée)
        return is_array($data) ? $data : false;
    }
}

if (!function_exists('setCache')) {
    function setCache($key, $data) {
        $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return false;
        }
        $file = cacheFile($key);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            return false;
        }
        // Écriture atomique : un visiteur ne peut jamais lire un fichier à moitié écrit
        return @rename($tmp, $file);
    }
}

if (!function_exists('clearCache')) {
    function clearCache($key) {
        $file = cacheFile($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

// Vide le cache du menu d'un restaurant à partir de son id (à appeler après toute modification)
if (!function_exists('clearMenuCacheByRestaurant')) {
    function clearMenuCacheByRestaurant($pdo, $resto_id) {
        try {
            $resto_id = (int)$resto_id;
            if ($resto_id <= 0) return;
            $stmt = $pdo->prepare("SELECT slug FROM restaurants WHERE id = ?");
            $stmt->execute([$resto_id]);
            $slug = $stmt->fetchColumn();
            if ($slug) {
                clearCache('menu_' . $slug);
            }
        } catch (Throwable $e) {
            // Le cache ne doit jamais faire échouer une action du gérant
            error_log('clearMenuCacheByRestaurant : ' . $e->getMessage());
        }
    }
}

// Vide le cache de TOUS les menus (changement global : images de la bibliothèque, etc.)
if (!function_exists('clearAllMenuCache')) {
    function clearAllMenuCache() {
        foreach (glob(cacheDir() . '*.json') ?: [] as $f) {
            @unlink($f);
        }
    }
}
