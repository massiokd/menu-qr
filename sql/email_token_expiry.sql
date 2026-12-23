-- sql/email_token_expiry.sql
-- Ajoute la colonne d'expiration des tokens de vérification d'email (users.email_token_expires),
-- utilisée par l'inscription / la page de correction (resend_verification.php) : liens valides 48 h.
-- À appliquer en production. Idempotent : sans effet si la colonne existe déjà.
-- Le code fonctionne aussi avant l'application (détection via information_schema dans config/security.php),
-- mais l'expiration ne s'applique qu'une fois la colonne créée.

BEGIN;
ALTER TABLE public.users ADD COLUMN IF NOT EXISTS email_token_expires timestamp without time zone;
COMMIT;
