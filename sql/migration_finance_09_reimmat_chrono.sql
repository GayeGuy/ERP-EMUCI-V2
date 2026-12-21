-- ============================================================
--  Finance 09 : chrono des dossiers Reimmat (API post.digimmat.ci)
--
--  Les dossiers Reimmat n'ont pas de chrono CIL : ils sont suivis par leur
--  n° NSIIV, qui reste leur clé. L'API Reimmat donne, pour un VIN, le dernier
--  dossier de réimmatriculation payé (chrono REIMSTA…, date de paiement).
--
--  fin_src_reimat             un chrono Reimmat par ligne (historique : un
--                             véhicule réimmatriculé deux fois garde ses deux
--                             chronos, l'API ne renvoyant que le dernier)
--  fin_reimat_interrogations  dernière interrogation de chaque VIN (trouvé ou
--                             non), pour ne pas le redemander à chaque passage
--  fin_dossiers               chrono et date de paiement Reimmat du dossier
--
--  Remplissage par la tâche planifiée (cron/finance_sync.php), par lots ;
--  ensuite « Recalculer le suivi » n'est pas nécessaire : chaque lot rattache
--  ses chronos aux dossiers. À passer après migration_finance_08. Rejouable.
-- ============================================================

BEGIN;

CREATE TABLE IF NOT EXISTS fin_src_reimat (
    num_chrono    varchar(30)  PRIMARY KEY,
    vin           varchar(40)  NOT NULL,
    date_paiement timestamp,
    cree_le       timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    maj_le        timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_fin_src_reimat_vin ON fin_src_reimat (vin);

CREATE TABLE IF NOT EXISTS fin_reimat_interrogations (
    vin           varchar(40)  PRIMARY KEY,
    trouve        boolean      NOT NULL,
    interroge_le  timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP
);

ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS chrono_reimmat        varchar(30) DEFAULT NULL;
ALTER TABLE fin_dossiers ADD COLUMN IF NOT EXISTS date_paiement_reimmat timestamp   DEFAULT NULL;

COMMIT;
