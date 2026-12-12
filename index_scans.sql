-- À exécuter une seule fois dans la base (SQL Editor de Supabase, ou psql sur le VPS).
-- Accélère les statistiques de scans.
CREATE INDEX IF NOT EXISTS idx_menu_scans_resto_date ON menu_scans (restaurant_id, scanned_at);
