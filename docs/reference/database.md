# Base de données — menu-qr (PostgreSQL 16)

> Résumé humain. La vérité syntaxique complète (colonnes, types, défauts) est dans **`docs/reference/schema.sql`** (même dossier, généré depuis `pg_dump --schema-only`, PostgreSQL 16.16) : y faire des `grep` ciblés plutôt que tout charger.
> Avant tout plan/build touchant BDD, migration ou requête : relire ce fichier + la partie de `schema.sql` concernée.
> Si le schéma change : régénérer `schema.sql` et mettre à jour ce résumé **dans le même changement** (procédure en bas).

## Vue d'ensemble des relations

```
restaurants 1─N categories 1─N items 1─N item_supplements        (FK CASCADE en chaîne)
restaurants 1─N users            (FK CASCADE)
restaurants 1─N payments         (FK restaurant_id ON DELETE SET NULL)
restaurants 1─N menu_scans, suggestions, admin_notification_reads  (FK CASCADE)
admin_notifications 1─N admin_notification_reads  (FK CASCADE, unique notification+resto)
invoices            rattachement lâche : restaurant_id / payment_id / credit_of SANS FK dans le dump
referrer_payouts ── referrers   par referrer_name (texte), PAS de FK  ← point fragile connu
predefined_categories, predefined_supplements, app_settings, invoice_counters : tables autonomes
```

## Tables (17)

| Table | Rôle | Contraintes / notes clés |
|---|---|---|
| `restaurants` | Fiche resto (slug public unique), plan, thème, i18n FR/AR/EN, facturation (`billing_*`), `opening_hours` jsonb, `scan_count` | `slug` UNIQUE ; **`nom` NON unique** : homonymes autorisés, slug suffixé `-2`, `-3`… à l'inscription ; `plan` ∈ trial/monthly/3_months/yearly/lifetime ; `is_active=false` tant que l'email n'est pas vérifié (activé par `verify.php`) ; index `idx_resto_public(is_active, plan, expires_at)` |
| `categories` | Catégories de menu d'un resto | UNIQUE(restaurant_id, nom) ; `predefined_slug` → image bibliothèque ; trigger `updated_at` |
| `items` | Plats d'une catégorie, prix, promo (`ancien_prix`), i18n, `tags` | `prix >= 0` ; trigger `updated_at` ; index (category_id, ordre) |
| `item_supplements` | Options de plat (nom FR/AR/EN, prix, ordre) | `prix >= 0` ; FK item CASCADE ; index sur item_id |
| `menu_scans` | Historique des scans QR horodatés | index (restaurant_id, scanned_at) |
| `users` | Comptes gérants + super-admins, verrouillage, reset/verify email | `email` UNIQUE + index `lower(email)` ; `role` ∈ super_admin/gerant ; tokens **hashés SHA-256** (`reset_token`, `email_token`) ; `email_token_expires` = validité 48 h du lien d'activation (migration `sql/email_token_expiry.sql`) |
| `payments` | Paiements plans (CCP/BaridiMob historique, Chargily actuel) | `chargily_checkout_id` indexé ; remboursements partiels (`refunded_amount`, motif, date) ; FK resto SET NULL |
| `invoices` | Factures / avoirs / bons émis, snapshots `seller`/`buyer`/`lines` en jsonb, montant en lettres | **Immuable** (trigger `trg_invoices_immutable`) ; UNIQUE(number), UNIQUE(year, doc_type, seq), index unique partiel (payment_id, doc_type) ; `doc_type` ∈ facture/avoir/bon |
| `invoice_counters` | Compteurrs annuels de numérotation facture/avoir | PK (year, doc_type), `last_seq` |
| `predefined_categories` | Bibliothèque de catégories prédéfinies (slug unique, nom FR/AR/EN, emoji, image) | `slug` UNIQUE |
| `predefined_supplements` | Bibliothèque de suppléments prédéfinis (icône, catégorie suggérée) | — |
| `admin_notifications` | Notifications du super-admin, ciblage optionnel par resto | `notif_type` défaut `info` |
| `admin_notification_reads` | Marqueurs de lecture par resto | UNIQUE(notification_id, restaurant_id) |
| `suggestions` | Messages/suggestions des restos | `statut` défaut `nouveau` |
| `referrers` | Apporteurs d'affaires (nom unique, commission par défaut) | `name` UNIQUE |
| `referrer_payouts` | Versements mensuels par apporteur | UNIQUE(referrer_name, payout_month) — **lien texte, pas FK vers `referrers`** |
| `app_settings` | Clés/valeurs de réglages globaux | PK = `key` (varchar 50) |

## Inscription & vérification email

- `register.php` : seul `users.email` est unique. Compte vérifié → erreur « déjà utilisé » ; compte **non vérifié** → renvoi vers `resend_verification.php` (pas de doublon). Slug généré unique par suffixe `-2`, `-3`… (retry sur violation 23505).
- `resend_verification.php` : renvoi du lien et **correction de l'adresse** (faute de frappe) pour un compte non activé, après vérification du mot de passe. Met à jour `users.email` + `restaurants.email` en transaction, régénère le token (48 h), repart l'essai à 14 jours. Le compte reste inactif jusqu'au clic sur le lien envoyé à la nouvelle adresse.
- `verify.php` : active `users` **et** `restaurants` (`is_active=true`), invalide le token. Avant ce clic, le menu public du resto est invisible.
- Cron (`actions/cron_expiration.php`, quotidien) : supprime les établissements jamais activés depuis 30 jours — restaurant **et** gérant inactifs uniquement (les comptes legacy actifs non vérifiés sont épargnés), sans paiement/facture ni gérant vérifié ; DELETE gardé atomique (CASCADE, cache menu invalidé).

## Paiement manuel (super-admin)

- `actions/add_manual_payment.php` : encaissement espèces/chèque/CCP enregistré `valide`, prolongation via `sub_period()` (même calcul que Chargily/CCP), ligne restaurant verrouillée (`FOR UPDATE`).
- Montant **réellement encaissé** enregistré ; écart vs tarif attendu (catalogue `app_settings` moins remise premiers clients 25/20/16 %) exige un motif tracé dans `admin_note`.
- Bon (`invoices.bon`) **obligatoire** dans le flux manuel : échec d'émission = rollback complet. Les demandes `en_attente` non-Chargily du même resto sont closes (`refuse`, note de remplacement). Jeton de formulaire anti-double-soumission (session).
- Resto déjà `plan=lifetime` : paiement + bon enregistrés, **aucun changement de formule** (miroir du webhook et de `validate_payment.php`).
- Suppression d'un paiement manuel erroné (`actions/delete_payment.php`, super-admin, POST) : **suppression définitive** réservée aux paiements manuels (liste blanche `especes`/`cheque`/`ccp_baridimob`/vide, jamais `chargily` ni `chargily_checkout_id` présent) `valide`/`en_attente` non remboursés, sans facture/avoir lié. Dans une transaction verrouillée (`FOR UPDATE` paiement + restaurant) : échéance reconstruite depuis les snapshots `period_end` des bons des paiements `valide` restants (MAX + delta des prolongations sans paiement ; aucun changement si un autre `lifetime` valide existe ; `trial` si plus aucun paiement à période ; bascule `pending_verification` recalculée comme `reject_payment.php`), suppression du bon (`doc_type='bon'`), puis du paiement. Trace par `error_log` après commit (la ligne disparaît). Les compteurs `invoice_counters` ne sont pas décrémentés (numéros jamais réutilisés).
- Le `DELETE` sur `invoices` n'est possible que via le réglage local `fennec.allow_invoice_delete='1'` (`set_config(..., true)` dans la seule transaction de suppression) : migration `sql/payment_delete_invoice.sql`, qui assouplit `invoices_immutable()` pour ce cas. Garde anti-accident uniquement : toute session DB ayant le privilège `DELETE` peut positionner ce réglage — `UPDATE` reste toujours bloqué par le trigger.

## Fonctions et triggers

- `set_updated_at()` : `NEW.updated_at = NOW()` — triggers sur `categories`, `items`, `restaurants` uniquement.
- `invoices_immutable()` : lève une exception sur UPDATE/DELETE de `invoices` → toute correction passe par un **avoir** (`doc_type='avoir'`, `credit_of`). Seule exception : `DELETE` avec le réglage local `fennec.allow_invoice_delete='1'` (suppression d'un paiement manuel, migration `sql/payment_delete_invoice.sql`).
- `rls_auto_enable()` : event trigger qui active le **Row Level Security sur toute nouvelle table du schéma public**.

## Sécurité / invariants à respecter

- **RLS activée sur les 17 tables, mais aucune POLICY dans le dump** : l'isolation ne repose donc pas sur la RLS ; l'application tourne avec un rôle propriétaire et doit continuer à scoper chaque requête par `restaurant_id` (voir `AGENTS.md`).
- Champs **privés/sensibles, jamais exposés côté public ni dans le cache menu** : `restaurants.wifi_password`, `billing_*`, `commission_percentage`, `referrer_name` ; `users.password_hash`, `reset_token`, `email_token`.
- Prix en `numeric`, contrôles `>= 0` sur `items` et `item_supplements` seulement.
- Suppression d'un restaurant : CASCADE partout sauf `payments` (SET NULL, conservation de l'historique financier) et `invoices` (aucune FK).

## Régénérer la référence après un changement de schéma

```bash
pg_dump "$DB_URL" --schema-only --no-owner --no-privileges --no-comments > docs/reference/schema.sql
# puis retirer à la main les lignes \restrict / \unrestrict et l'en-tête, garder le commentaire de tête du fichier
```

Ne jamais committer de dump brut (token `\restrict`, propriétaires, ACL) ni de dump avec données (`COPY`). Le schéma committé ne contient aucune donnée.
