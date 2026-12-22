-- sql/invoice_bon_type.sql
-- Autorise le type de document « bon » (reçu de paiement simple) dans la table invoices,
-- à côté de « facture » (création manuelle super-admin) et « avoir » (futur).
-- À appliquer AVANT le déploiement du code qui émet des bons (sinon l'insertion échoue sur la contrainte).
-- Déjà appliqué en production le 2026-12-22 ; fichier conservé comme trace. Idempotent.

BEGIN;
ALTER TABLE public.invoices DROP CONSTRAINT IF EXISTS invoices_doc_type_check;
ALTER TABLE public.invoices ADD CONSTRAINT invoices_doc_type_check
    CHECK (doc_type IN ('facture', 'avoir', 'bon'));
COMMIT;
