-- ============================================================
--  Équipements : envoi en maintenance suivi par ticket GLPI (PostgreSQL)
-- ============================================================
--  Les pannes et interventions se gèrent dans GLPI ; l'ERP suit le
--  déplacement physique de l'équipement envoyé en réparation :
--
--  · statut_stock 'en_maintenance' : l'équipement est parti en réparation,
--    il n'est ni affectable ni transférable tant qu'il n'est pas revenu ;
--  · maintenances_equipements : un envoi = une ligne, avec le n° de ticket
--    GLPI, la destination (un site de l'ERP — atelier, siège, magasin — ou
--    un prestataire externe), le statut qu'il avait avant (rendu au retour),
--    puis l'issue (réparé / irréparable) et le site de retour.
--
--  Cf. pages/equipements.php (envoyer_maintenance, retour_maintenance).
--  Rejouable sans effet de bord.
-- ============================================================
ALTER TABLE equipements DROP CONSTRAINT IF EXISTS equipements_statut_stock_check;
ALTER TABLE equipements
    ADD CONSTRAINT equipements_statut_stock_check
    CHECK (statut_stock IN ('affecte','en_stock','hs','en_attente_affectation','affectation_en_cours','en_transit',
                            'en_utilisation','epuise','perdu','en_maintenance'));

CREATE TABLE IF NOT EXISTS maintenances_equipements (
    id                  serial PRIMARY KEY,
    equipement_id       integer NOT NULL REFERENCES equipements (id),
    ticket_glpi         varchar(50) NOT NULL,
    motif               text,
    site_origine_id     integer REFERENCES sites (id),
    statut_avant        varchar(30) NOT NULL,
    destination_site_id integer REFERENCES sites (id),
    prestataire         varchar(150),
    envoye_par          integer REFERENCES users (id),
    envoye_at           timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    mouvement_envoi_id  integer,
    statut              varchar(20) NOT NULL DEFAULT 'en_cours'
                        CHECK (statut IN ('en_cours','repare','irreparable')),
    retour_site_id      integer REFERENCES sites (id),
    retour_notes        text,
    retour_par          integer REFERENCES users (id),
    retour_at           timestamp,
    mouvement_retour_id integer,
    CHECK (destination_site_id IS NOT NULL OR prestataire IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS idx_maintenances_equipement ON maintenances_equipements (equipement_id, statut);
CREATE INDEX IF NOT EXISTS idx_maintenances_ticket     ON maintenances_equipements (ticket_glpi);
-- Un seul envoi en cours par équipement.
CREATE UNIQUE INDEX IF NOT EXISTS uq_maintenances_en_cours
    ON maintenances_equipements (equipement_id) WHERE statut = 'en_cours';
