# Infrastructure de production — menu-qr (FenneTech)

> Source de vérité **prod réelle**, déclarée par l'exploitant le 2026-12-23.
> En cas de conflit avec un ancien commentaire dans le code ou `AGENTS.md`, ce document fait foi : signaler l'écart au lieu de coder sur l'hypothèse historique.
> Avant tout plan/build touchant déploiement, performance, stockage, backups ou variables d'environnement : relire ce fichier.

## VPS

- Hébergeur : **Octenium**
- Ressources : **2 vCPU, 4 Go RAM, 80 Go SSD** ← contrainte forte : pas de service lourd supplémentaire, surveiller la RAM (PHP + OPcache 128 Mo, cache fichiers)
- OS : **Ubuntu 24.04 LTS**
- Gestion / déploiement / SSL / backups : **Dokploy**

## Application (Docker)

- Code : **PHP 8.2 + Apache** (`Dockerfile` racine)
- Base de données : **PostgreSQL 16** (conteneur Docker, accès PDO via `config/db.php`)
- Images uploadées : **stockées sur le VPS dans un volume Docker** (`/uploads`, `STORAGE_MODE=local`) via `actions/upload_helper.php`
  - ⚠️ Le code sait aussi utiliser Supabase Storage (défaut dans `upload_helper.php`), mais **ce n'est pas la prod** : en prod, `STORAGE_MODE=local` doit être positionné dans l'environnement Dokploy. Ne pas changer ce défaut sans vérifier l'env de prod.
- Cache applicatif : **fichiers JSON locaux** sur le VPS (`config/cache.php`, TTL 30 min pour le menu public) — aucun Redis/external cache.

## Services externes

- Emails transactionnels : **Brevo** (envoi gratuit)
- Paiement : **Chargily** (CIB / Edahabia), webhook signé HMAC (`actions/chargily_webhook.php`)

## Sauvegardes

- **MinIO (Silo)** hébergé sur le même VPS
- Sauvegarde **quotidienne de la base PostgreSQL**, **rotation 7 jours**
- Le volume des images uploadées doit être compris dans le plan de backup (à vérifier côté Dokploy/MinIO si un build touche au stockage).

## Domaines / réseau

- `menu.fennetech.com` → pointe vers le VPS
- SSL : **Let's Encrypt** (via Dokploy)

## Conséquences pour les builds

- PostgreSQL 16 en cible : le schéma de référence est `docs/reference/schema.sql` (voir `docs/reference/database.md`).
- RAM limitée (4 Go partagés PHP/PostgreSQL/MinIO/Dokploy) : éviter toute dépendance gourmande ; privilégier le cache fichier existant.
- Images : rester sur le volume local `/uploads` ; ne pas réintroduire de dépendance Supabase en prod sans décision explicite.
- Secrets par variables d'environnement uniquement (`DB_*`, `CHARGILY_*`, `BREVO_*`, `RECEIPT_SIGN_SECRET`, …) — jamais en clair dans le repo.
