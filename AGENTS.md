# AGENTS.md — menu-qr (FenneTech)

## Stack
- PHP 8.2 + Apache (`Dockerfile`), extensions: `pdo_pgsql`, `gd`, `curl`, `opcache`.
- PostgreSQL via PDO (`config/db.php`); timezone `Africa/Algiers`.
- Front statique: HTML/CSS/JS vanilla + Font Awesome, Turbo (admin), QRCodeJS (paramètres).
- Stockage images: **en prod, local sur le VPS** (`STORAGE_MODE=local` => `/uploads/`, volume Docker) via `actions/upload_helper.php`. Le code sait aussi utiliser Supabase Storage, mais ce n'est **pas** la prod.
- Déploiement: Docker (`docker-entrypoint.sh` crée `/uploads`, ajuste le port `PORT`), géré par Dokploy sur VPS.

## Références à consulter — obligatoire avant plan/build (prod réelle)
- Base de données / migrations / requêtes : lire `docs/reference/database.md` puis `grep` ciblé dans `docs/reference/schema.sql` (schéma PostgreSQL 16 complet et nettoyé, 17 tables). Ne pas recharger le dump entier en aveugle.
- Déploiement, performance, stockage, backups, env : lire `docs/reference/infrastructure.md` (VPS Octenium 2 vCPU/4 Go, Ubuntu 24.04, Dokploy, PostgreSQL 16 Docker, cache fichiers JSON, Brevo, Chargily, MinIO backup quotidien/7 j, `menu.fennetech.com`).
- En cas de conflit entre ces fichiers et un commentaire historique du code, la référence fait foi pour la prod : signaler l'écart au lieu de coder sur l'hypothèse ancienne.
- Tout changement de schéma impose de régénérer `docs/reference/schema.sql` (`pg_dump --schema-only`, retirer `\restrict`/`OWNER TO`/ACL) et de mettre à jour `database.md` dans le même changement. Jamais de dump brut ni de données committés.

## Structure
- Racine: pages publiques/auth (`index.php` -> `login.php`, `register.php`, `resend_verification.php`, `verify.php`, `forgot_password.php`, `reset_password.php`, `menu.php`, `receipt.php`, `super_admin.php`, `ping.php`).
- `admin/`: back-office gérant (`accueil.php`, `admin.php`, `item_form.php`, `reorder.php`, `settings.php`, `stats.php`, `subscription.php`, PWA `manifest.json`/`service-worker.js`).
- `actions/`: endpoints POST/GET (CRUD menu, réglages, auth admin, paiements Chargily, export, email/upload helpers).
- `config/`: `db.php` (PDO + charge la sécurité), `security.php`, `cache.php`, `seller.php`, `invoice.php`.
- `assets/`: `css/` (admin/login/menu/super_admin), `images/`, `predefined/categories/`.

## Sécurité / conventions (ne pas contourner)
- `config/db.php` inclut `config/security.php` automatiquement: toute page qui fait `require config/db.php` hérite des protections.
- CSRF/origin: `enforce_same_origin()` refuse POST/actions cross-site (sec-fetch-site / Origin-Referer); exceptions: `chargily_webhook.php`, `cron_expiration.php`, `ping.php`.
- Sessions séparées: `FENNEC_GERANT` (restaurateur) et `FENNEC_ADMIN` (super admin + 2FA). Toujours `session_name(...)` avant `session_start()`, régénérer l'id à la connexion.
- AuthZ/IDOR: chaque action admin vérifie `$_SESSION['user_id']` + `role=gerant` et scope les requêtes par `restaurant_id` (JOIN catégories/items). Ne jamais faire confiance à un id objet seul.
- Rate limiting fichier (cache dir): login, 2FA, forgot, register, etc. via `rate_limit_*` + `client_ip()`.
- Mots de passe: `password_hash`/`password_verify`; reset/verify par token hashé (`hash('sha256', token)` en base). Vérification email : token expirant 48 h (`users.email_token_expires`, migration `sql/email_token_expiry.sql`), correction d'adresse via `resend_verification.php` (mot de passe requis, transaction `users`+`restaurants`). `restaurants.nom` n'est **pas** unique (homonymes OK, slug suffixé `-2`, `-3`…) ; resto créé `is_active=false`, activé par `verify.php`.
- Sorties HTML: `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`. URLs externes nettoyées avec `safe_url()`/`clean_url()` (bloque `javascript:`).
- Uploads (`actions/upload_helper.php`): contrôle MIME réel (`finfo`), taille max 5 Mo, réencodage GD en WebP (800px), nom aléatoire; suppression storage seulement si `imageUsedElsewhere()` est faux.
- Facture/reçu: `receipt.php` exige signature HMAC (`RECEIPT_SIGN_SECRET`); webhook Chargily vérifie signature HMAC payload + clé secrète.
- Ne jamais exposer secrets/logique sensible; clés/DSN viennent d'env vars (`DB_*`, `SUPABASE_*`, `CHARGILY_*`, `RECEIPT_SIGN_SECRET`, etc.).

## Menu QR public (`menu.php`)
- Entrée: `menu.php?slug=...`. Charge restaurant actif/non expiré (`plan=lifetime` ou `expires_at` futur ou `subscription_status=pending_verification`).
- Cache fichier JSON (`config/cache.php`, TTL 30 min, clé `menu_<slug>` hors webroot). Contient resto/catégories/items/suppléments/traductions; les champs privés resto sont retirés avant `setCache`. Invalidé par `clearMenuCacheByRestaurant()` après toute mutation menu (items/catégories/réglages pertinents).
- Cache ignoré/reconstruit si format incomplet ou resto plus valide. Le cache ne doit pas rendre visible un menu expiré/désactivé.
- Données: catégories actives ordonnées, image résolue (`image_url` custom > `predefined_categories` slug), items par catégorie, promos virtuelles (`ancien_prix`), catégorie virtuelle "Tous".
- i18n: `lang=fr|ar|en` (`dir=rtl` pour ar), champs `*_ar/*_en` avec fallback FR via `__t()`.
- Compteur de scans: insertion `menu_scans` + incrément `restaurants.scan_count` en une requête; 1 scan / visiteur / resto / 15 min (cookie `fs_<id>`), ignore bots, requêtes non-GET, `?preview`, et gérant connecté (`FENNEC_GERANT`).

## Suppléments (options de plat)
- Tables: `predefined_supplements` (bibliothèque) et `item_supplements` (lignes par plat: `item_id`, `nom_fr/ar/en`, `prix`, `ordre`).
- Admin (`admin/item_form.php`): charge les suppléments existants du plat + la bibliothèque; JS construit les inputs `supplements[n][...]` envoyés au POST.
- Sauvegarde (`actions/save_item.php`): transaction; insert/update item puis remplace les suppléments du plat (`DELETE FROM item_supplements WHERE item_id=?` puis `INSERT` des lignes non vides, `prix >= 0`).
- Duplication (`actions/duplicate_item.php`) copie aussi `item_supplements`; duplication catégorie copie items puis leurs suppléments. Suppression d'item/catégorie s'appuie sur FK `ON DELETE CASCADE` pour `item_supplements`.
- Affichage public (`menu.php`): charge tous les suppléments des items du menu en une requête (`IN (...)`), groupe par `item_id`, sérialise en JSON (`data-supps`) avec nom localisé; la modale affiche la liste/prix.

## Commandes utiles
- Build/run local: `docker build -t menu-qr .` puis `docker run -p 8080:80 --env-file .env menu-qr` (prévoir `DB_*` et secrets requis).
- Pas de suite de tests/lint PHP configurée dans le repo; vérifier manuellement les flux impactés (login, CRUD menu, cache, menu public, suppléments, upload, paiement/reçu).
