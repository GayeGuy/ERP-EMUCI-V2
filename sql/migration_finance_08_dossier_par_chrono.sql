-- ============================================================
--  Finance 08 : un dossier = un chrono ; VIN différent selon les sources
--
--  Le suivi regroupe désormais les lignes par chrono (une demande), et non
--  plus par VIN : un même véhicule revient sous un nouveau chrono à chaque
--  nouvelle demande (rachat, réimmatriculation…). Un chrono ne désigne
--  qu'un véhicule : si les sources donnent des VIN différents pour un même
--  chrono, le dossier garde celui de la source la plus sûre (CIL, Brique,
--  CGI, Caisse, X3) et signale les autres (exception « VIN différent selon
--  les sources »), à corriger dans la source.
--
--  Après la migration : « Recalculer le suivi » (les clés des dossiers
--  changent : tout le suivi est réécrit une fois).
--  À passer après migration_finance_06_trop_percu.sql. Rejouable.
-- ============================================================

BEGIN;

ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS vins_autres      varchar(300) DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS a_vin_divergent  boolean      NOT NULL DEFAULT false;

COMMIT;
