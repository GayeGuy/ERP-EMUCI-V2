-- ============================================================
--  Finance 04 : bons de commande des concessionnaires (PostgreSQL)
--
--  Annexe de facturation d'un concessionnaire (même format pour tous :
--  N° du bon, date du bon, numéro châssis, prix, dossier client…),
--  déposée dans Finance → Imports et reconnue à ses colonnes. Une ligne par
--  châssis (clé : VIN) ; un nouvel import met la ligne à jour.
--
--  Le suivi en tire :
--    · l'étape « Bon reçu » : bon connu, dossier pas encore ouvert (pas de
--      chrono, inconnu de CIL, de la réception et de la pose) ;
--    · le n°, la date et le prix du bon sur le dossier ;
--    · l'exception « Prix du bon ≠ montant attendu » (montant attendu connu).
--  Après la migration : importer les annexes, puis « Recalculer le suivi ».
--
--  À passer après migration_finance_01_dossiers.sql. Rejouable.
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS fin_src_bons (
    vin              varchar(40)   PRIMARY KEY,
    n_bon            varchar(60),
    date_bon         date,
    montant          numeric(14,2),
    concessionnaire  varchar(120),
    proprietaire     varchar(250),
    marque           varchar(60),
    genre            varchar(60),
    date_reception   date,
    date_traitement  date,
    periode          varchar(60),
    numero           integer,
    nb               integer,
    etat_bon         varchar(60),
    statut           varchar(60),
    cree_le          timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    maj_le           timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_fin_src_bons_n_bon ON fin_src_bons (n_bon);

ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS date_bon     date          DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS montant_bon  numeric(14,2) DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS a_ecart_bon  boolean       NOT NULL DEFAULT false;

COMMIT;
