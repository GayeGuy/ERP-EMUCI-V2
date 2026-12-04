-- ============================================================
--  Finance 05 : point caisse (paiements) et reste à payer (PostgreSQL)
--
--  Point caisse quotidien : une ligne par paiement (Vin, Client, N° Chrono,
--  Référence, Immatriculation, Montant Dossier, Timbre, Date), déposé dans
--  Finance → Imports et reconnu à ses colonnes. Clé : la référence du
--  paiement ; un nouvel import met la ligne à jour.
--
--  À BKE et KGO, la réconciliation X3 est arrêtée : un dossier déjà payé à
--  CIL (6 300) règle un reliquat en caisse pour atteindre le prix homologué,
--  un nouveau dossier paie le prix complet en caisse. Le suivi en tire :
--    · le montant payé (API CIL + caisse) et le reste à payer ;
--    · l'exception « Posé avec un reste à payer » (BKE, KGO).
--  Après la migration : importer les points caisse, puis « Recalculer le suivi ».
--
--  À passer après migration_finance_01_dossiers.sql. Rejouable.
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS fin_src_paiements (
    reference      varchar(40)   PRIMARY KEY,
    chrono         varchar(30),
    vin            varchar(40),
    client         varchar(250),
    immat          varchar(20),
    montant        numeric(14,2),
    timbre         numeric(14,2),
    date_paiement  date,
    cree_le        timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    maj_le         timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_fin_src_paiements_chrono ON fin_src_paiements (chrono);
CREATE INDEX IF NOT EXISTS idx_fin_src_paiements_vin    ON fin_src_paiements (vin);

ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS montant_caisse        numeric(14,2) DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS date_paiement_caisse  date          DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS montant_paye          numeric(14,2) DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS reste_a_payer         numeric(14,2) DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS a_reliquat            boolean       NOT NULL DEFAULT false;

COMMIT;
