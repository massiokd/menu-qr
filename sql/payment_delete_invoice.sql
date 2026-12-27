-- sql/payment_delete_invoice.sql
-- Permet la suppression définitive d'un paiement manuel erroné (actions/delete_payment.php),
-- qui doit aussi supprimer le(s) document(s) généré(s) dans `invoices` (bon, facture éventuelle).
-- Le trigger reste bloquant pour UPDATE et pour DELETE hors transaction explicitement autorisée :
-- seul le code de suppression positionne le réglage local (set_config(..., true)) avant le DELETE.
-- À appliquer en production. Idempotent (CREATE OR REPLACE).

BEGIN;
CREATE OR REPLACE FUNCTION public.invoices_immutable() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
  IF TG_OP = 'DELETE' AND current_setting('fennec.allow_invoice_delete', true) = '1' THEN
    RETURN OLD;
  END IF;
  RAISE EXCEPTION 'Une facture émise ne peut ni être modifiée ni supprimée (émettre un avoir).';
END;
$$;
COMMIT;
