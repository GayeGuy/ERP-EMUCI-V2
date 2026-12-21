-- ============================================================
--  Finance 07 : suppression des index inutilisés (≈ 175 Mo)
--
--  Aucune donnée supprimée. Ces index ne servent à aucune requête
--  (vérifié par EXPLAIN le 05/12/2026) :
--   · fin_dossiers vin / nsiiv / immat : la recherche « VIN, chrono,
--     NSIIV, immat., n° bon » combine ces colonnes avec le n° de bon
--     (expression non indexée) : PostgreSQL parcourt la table de toute
--     façon (≈ 70 ms).
--   · fin_dossiers date_ref : les périodes filtrent sur COALESCE(...).
--   · fin_src_brique vin / chrono, fin_src_x3 vin / chrono,
--     fin_src_pose vin : la fiche du dossier y cherche aussi par NSIIV,
--     non indexé : parcours complet dans tous les cas (≈ 25 ms).
--  La base Neon de la recette est plafonnée à 1 024 Mo.
--
--  Rejouable. Ne pas lancer dans une transaction avec d'autres ordres.
-- ============================================================

DROP INDEX IF EXISTS idx_fin_dossiers_vin;
DROP INDEX IF EXISTS idx_fin_dossiers_nsiiv;
DROP INDEX IF EXISTS idx_fin_dossiers_immat;
DROP INDEX IF EXISTS idx_fin_dossiers_date_ref;
DROP INDEX IF EXISTS idx_fin_src_brique_vin;
DROP INDEX IF EXISTS idx_fin_src_brique_chrono;
DROP INDEX IF EXISTS idx_fin_src_x3_vin;
DROP INDEX IF EXISTS idx_fin_src_x3_chrono;
DROP INDEX IF EXISTS idx_fin_src_pose_vin;
