<?php
// config/security.php — protections communes.
// Inclus automatiquement par config/db.php (voir LISEZMOI.txt) : s'applique alors à tout le site.

if (!defined('FENNEC_SECURITY_LOADED')) {
    define('FENNEC_SECURITY_LOADED', true);

    require_once __DIR__ . '/cache.php';

    // ---------------------------------------------------------------
    // IP réelle du visiteur (derrière notre proxy Traefik : dernière IP de X-Forwarded-For)
    // ---------------------------------------------------------------
    if (!function_exists('client_ip')) {
        function client_ip() {
            $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
            $is_public = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
            if (!$is_public && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $parts = array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
                $last = end($parts);
                if ($last !== false && filter_var($last, FILTER_VALIDATE_IP)) {
                    return $last;
                }
            }
            return $remote;
        }
    }

    // ---------------------------------------------------------------
    // Limiteur de tentatives (fichiers, aucun changement de base de données)
    // ---------------------------------------------------------------
    if (!function_exists('rate_limit_file')) {
        function rate_limit_file($bucket) {
            return cacheDir() . 'rl_' . md5($bucket) . '.json';
        }
    }
    if (!function_exists('rate_limit_count')) {
        function rate_limit_count($bucket, $window) {
            $file = rate_limit_file($bucket);
            if (!is_file($file)) return 0;
            $list = json_decode((string)@file_get_contents($file), true);
            if (!is_array($list)) return 0;
            $min = time() - (int)$window;
            $n = 0;
            foreach ($list as $t) {
                if ((int)$t > $min) $n++;
            }
            return $n;
        }
    }
    if (!function_exists('rate_limit_hit')) {
        function rate_limit_hit($bucket, $window) {
            $file = rate_limit_file($bucket);
            $now = time();
            $min = $now - (int)$window;
            $fh = @fopen($file, 'c+');
            if (!$fh) return;
            if (flock($fh, LOCK_EX)) {
                $list = [];
                $old = json_decode((string)stream_get_contents($fh), true);
                if (is_array($old)) {
                    foreach ($old as $t) {
                        if ((int)$t > $min) $list[] = (int)$t;
                    }
                }
                $list[] = $now;
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, json_encode($list));
                fflush($fh);
                flock($fh, LOCK_UN);
            }
            fclose($fh);
            if (mt_rand(1, 100) === 1) {
                foreach (glob(cacheDir() . 'rl_*.json') ?: [] as $f) {
                    if (filemtime($f) < time() - 86400) @unlink($f);
                }
            }
        }
    }

    if (!function_exists('rate_limit_try_hit')) {
        // Variante atomique : contrôle + enregistrement sous le même verrou.
        // Évite le dépassement par requêtes parallèles entre rate_limit_count()
        // et rate_limit_hit(). Renvoie false si le plafond est déjà atteint
        // (ou si le fichier ne peut pas être verrouillé : on refuse plutôt
        // que d'envoyer).
        function rate_limit_try_hit($bucket, $max, $window) {
            $file = rate_limit_file($bucket);
            $now = time();
            $min = $now - (int)$window;
            $fh = @fopen($file, 'c+');
            if (!$fh) return false;
            $allowed = false;
            if (flock($fh, LOCK_EX)) {
                $list = [];
                $old = json_decode((string)stream_get_contents($fh), true);
                if (is_array($old)) {
                    foreach ($old as $t) {
                        if ((int)$t > $min) $list[] = (int)$t;
                    }
                }
                if (count($list) < (int)$max) {
                    $list[] = $now;
                    ftruncate($fh, 0);
                    rewind($fh);
                    fwrite($fh, json_encode($list));
                    fflush($fh);
                    $allowed = true;
                }
                flock($fh, LOCK_UN);
            }
            fclose($fh);
            if ($allowed && mt_rand(1, 100) === 1) {
                foreach (glob(cacheDir() . 'rl_*.json') ?: [] as $f) {
                    if (filemtime($f) < time() - 86400) @unlink($f);
                }
            }
            return $allowed;
        }
    }

    if (!function_exists('rate_limit_hit_if_below')) {
        // Enregistre un échec seulement si le plafond n'est pas déjà atteint,
        // contrôle + écriture sous le même verrou. Pour les chemins d'échec
        // du login : les requêtes parallèles ne peuvent pas dépasser le plafond
        // (contrairement à count() puis hit() séparés), sans compter les succès.
        function rate_limit_hit_if_below($bucket, $max, $window) {
            $file = rate_limit_file($bucket);
            $now = time();
            $min = $now - (int)$window;
            $fh = @fopen($file, 'c+');
            if (!$fh) return false;
            $allowed = false;
            if (flock($fh, LOCK_EX)) {
                $list = [];
                $old = json_decode((string)stream_get_contents($fh), true);
                if (is_array($old)) {
                    foreach ($old as $t) {
                        if ((int)$t > $min) $list[] = (int)$t;
                    }
                }
                if (count($list) < (int)$max) {
                    $list[] = $now;
                    ftruncate($fh, 0);
                    rewind($fh);
                    fwrite($fh, json_encode($list));
                    fflush($fh);
                    $allowed = true;
                }
                flock($fh, LOCK_UN);
            }
            fclose($fh);
            if ($allowed && mt_rand(1, 100) === 1) {
                foreach (glob(cacheDir() . 'rl_*.json') ?: [] as $f) {
                    if (filemtime($f) < time() - 86400) @unlink($f);
                }
            }
            return $allowed;
        }
    }

    if (!function_exists('invalidate_user_sessions')) {
        // Supprime les fichiers de session des autres sessions d'un utilisateur
        // (par ex. après un changement de mot de passe) : une session volée
        // cesse de fonctionner, seule la session courante (si exclue) survit.
        // Les sessions de ce projet stockent l'id sous la clé user_id (entier).
        function invalidate_user_sessions($user_id, $except_session_id = null) {
            $uid = (int)$user_id;
            if ($uid <= 0) return;
            $dir = rtrim((string)session_save_path(), '/');
            if ($dir === '') $dir = sys_get_temp_dir();
            // Deux sérialiseurs possibles (php : user_id|i:N; / php_serialize :
            // s:7:"user_id";i:N;) et user_id entier ou chaîne selon l'affectation.
            $uid_len = strlen((string)$uid);
            $needles = [
                'user_id|i:' . $uid . ';',
                '"user_id";i:' . $uid . ';',
                'user_id|s:' . $uid_len . ':"' . $uid . '";',
                '"user_id";s:' . $uid_len . ':"' . $uid . '";',
            ];
            foreach (glob($dir . '/sess_*') ?: [] as $file) {
                if ($except_session_id !== null && basename($file) === 'sess_' . $except_session_id) continue;
                $content = @file_get_contents($file);
                if ($content === false) continue;
                foreach ($needles as $needle) {
                    if (strpos($content, $needle) !== false) {
                        @unlink($file);
                        break;
                    }
                }
            }
        }
    }

    // ---------------------------------------------------------------
    // Expiration des tokens de vérification d'email (colonne ajoutée par
    // sql/email_token_expiry.sql). Le code fonctionne aussi avant l'application
    // de la migration : les requêtes s'adaptent selon la présence de la colonne.
    // ---------------------------------------------------------------
    if (!function_exists('email_token_expiry_supported')) {
        function email_token_expiry_supported($pdo) {
            static $supported = null;
            if ($supported !== null) return $supported;
            try {
                $stmt = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'users' AND column_name = 'email_token_expires' LIMIT 1");
                $supported = (bool)$stmt->fetchColumn();
            } catch (Throwable $e) {
                $supported = false;
            }
            return $supported;
        }
    }

    // ---------------------------------------------------------------
    // Liens externes : seuls http:// et https:// sont acceptés (jamais javascript:)
    // ---------------------------------------------------------------
    if (!function_exists('safe_url')) {
        function safe_url($url) {
            $url = trim((string)$url);
            if ($url === '' || strlen($url) > 500) return '';
            if (!preg_match('#^https?://[^\s<>"\']+$#iu', $url)) return '';
            return $url;
        }
    }
    if (!function_exists('clean_url')) {
        // Accepte tout ce qu'un gérant peut raisonnablement coller :
        //  - un lien complet (avec ou sans texte autour : on garde le premier lien trouvé)
        //  - un pseudo seul (@mon_compte) pour Instagram / Facebook / TikTok
        //  - une adresse sans https:// (ex : instagram.com/mon_compte)
        // Tout le reste (javascript:, data:, texte inutilisable) renvoie '' (lien refusé).
        function clean_url($url, $network = '') {
            $url = trim((string)$url);
            if ($url === '') return '';
            if (preg_match('#https?://[^\s<>"\']+#iu', $url, $m)) {
                return safe_url(rtrim($m[0], '.,;)'));
            }
            $bases = [
                'instagram' => 'https://www.instagram.com/',
                'facebook'  => 'https://www.facebook.com/',
                'tiktok'    => 'https://www.tiktok.com/@',
            ];
            if (isset($bases[$network]) && preg_match('/^@?([A-Za-z0-9._\-]{2,60})$/', $url, $m)) {
                return $bases[$network] . $m[1];
            }
            if (preg_match('#^(www\.)?[a-z0-9\-]+(\.[a-z0-9\-]+)+(/\S*)?$#iu', $url)) {
                return safe_url('https://' . $url);
            }
            return '';
        }
    }

    // ---------------------------------------------------------------
    // Contacts support (WhatsApp / Instagram) : numéro et pseudo centralisés ici.
    // WhatsApp accepte un message pré-rempli via ?text= ; Instagram n'en a pas,
    // le lien ig.me/m/ ouvre directement la conversation DM.
    // ---------------------------------------------------------------
    if (!function_exists('fennec_whatsapp_url')) {
        function fennec_whatsapp_url($message = '') {
            $url = 'https://wa.me/213559322518';
            $message = trim((string)$message);
            if ($message !== '') $url .= '?text=' . rawurlencode($message);
            return $url;
        }
    }
    if (!function_exists('fennec_instagram_url')) {
        function fennec_instagram_url() {
            return 'https://ig.me/m/fennetech_';
        }
    }

    // ---------------------------------------------------------------
    // Une même image peut être partagée (plat dupliqué) : ne la supprimer que si personne d'autre ne l'utilise
    // ---------------------------------------------------------------
    if (!function_exists('imageUsedElsewhere')) {
        function imageUsedElsewhere($pdo, $url, $ignoreItemId = 0, $ignoreCategoryId = 0, $ignoreRestoId = 0) {
            try {
                $stmt = $pdo->prepare("
                    SELECT
                      (SELECT COUNT(*) FROM items WHERE image_url = ? AND id <> ? AND category_id <> ?) +
                      (SELECT COUNT(*) FROM categories WHERE image_url = ? AND id <> ?) +
                      (SELECT COUNT(*) FROM restaurants WHERE logo_url = ? AND id <> ?)
                ");
                $stmt->execute([$url, (int)$ignoreItemId, (int)$ignoreCategoryId, $url, (int)$ignoreCategoryId, $url, (int)$ignoreRestoId]);
                return ((int)$stmt->fetchColumn()) > 0;
            } catch (Throwable $e) {
                return true; // en cas de doute, on ne supprime pas
            }
        }
    }

    // ---------------------------------------------------------------
    // Protection CSRF sans aucun changement dans les formulaires :
    // - toute requête POST, et tout lien d'action (/actions/...), doit venir de notre propre site.
    // - le webhook Chargily, le cron et le ping sont exemptés (ce sont des serveurs, pas des navigateurs).
    // ---------------------------------------------------------------
    if (!function_exists('enforce_same_origin')) {
        function enforce_same_origin() {
            $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
            if (in_array($script, ['chargily_webhook.php', 'cron_expiration.php', 'ping.php'], true)) return;

            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            $is_action = strpos($_SERVER['SCRIPT_NAME'] ?? '', '/actions/') !== false;
            if (($method === 'GET' || $method === 'HEAD') && !$is_action) return;

            $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
            if ($site !== '') {
                if (!in_array($site, ['same-origin', 'none'], true)) {
                    http_response_code(403);
                    exit('Requête refusée.');
                }
                return;
            }
            // Anciens navigateurs : on compare Origin / Referer avec notre domaine
            $src = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
            if ($src !== '') {
                $host = parse_url($src, PHP_URL_HOST);
                $our = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? '');
                if ($host && strcasecmp($host, $our) !== 0) {
                    http_response_code(403);
                    exit('Requête refusée.');
                }
            }
        }
    }
    enforce_same_origin();
}
