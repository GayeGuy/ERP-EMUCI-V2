-- ============================================================
--  Finance 06 : trop-perçu et paiement CIL présumé (PostgreSQL)
--
--  BKE et KGO : un dossier qui a payé plus que le prix homologué (par
--  exemple 6 300 chez CIL puis 14 100 en caisse) est un trop-perçu. Le suivi
--  le signale (exception « Trop-perçu à traiter ») et prévient par
--  notification les utilisateurs qui peuvent modifier le suivi des dossiers ;
--  la décision (à rembourser, remboursé, conservé en avoir, erreur de
--  saisie) se prend sur la fiche du dossier et lève l'alarme.
--
--  Dossier antérieur aux données de l'API CIL qui règle un reliquat en
--  caisse : l'ancien prix CIL (6 300 pour une moto) est présumé payé.
--
--  Après la migration : « Recalculer le suivi ».
--  À passer après migration_finance_05_point_caisse.sql. Rejouable.
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS fin_trop_percu (
    cle          varchar(40)   PRIMARY KEY,
    montant      numeric(14,2),
    decision     varchar(30)   NOT NULL DEFAULT 'a_traiter',
    commentaire  varchar(500),
    decide_par   integer,
    decide_le    timestamp,
    notifie_le   timestamp,
    cree_le      timestamp     NOT NULL DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS montant_cil_presume  numeric(14,2) DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS trop_percu           numeric(14,2) DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS a_trop_percu         boolean       NOT NULL DEFAULT false;

COMMIT;
