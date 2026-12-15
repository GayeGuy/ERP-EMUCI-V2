-- ============================================================
--  Bons de sortie des distributions d'articles — PostgreSQL
-- ============================================================
--
--  Complète sql/migration_bons_sortie.sql (à jouer avant) : un bon de sortie
--  peut venir d'une distribution d'articles (pages/articles.php, onglet
--  « Distribution site ») et non d'une commande.
--
--  · origine = 'distribution', commande_id NULL ;
--  · destinataire_id : site qui reçoit (pour une commande, il se lit sur la
--    commande) ; article_id : article distribué ;
--  · distribution_id : distributions_site.id une fois la distribution
--    enregistrée (sans clé étrangère : la table est facultative) ;
--  · numéro automatique, un bon par dépôt d'où sort le stock (magasin, puis
--    entrepôt ; stock central pour un reste non couvert par les dépôts) ;
--  · imprimé (facultatif) avant de valider ; la photo du bon signé est
--    facultative, le bon de livraison reste obligatoire.
--
--  Cf. includes/bons_sortie.php (bs_dist_*). Rejouable sans effet de bord.

ALTER TABLE bons_sortie ADD COLUMN IF NOT EXISTS destinataire_id integer REFERENCES sites (id);
ALTER TABLE bons_sortie ADD COLUMN IF NOT EXISTS article_id      integer REFERENCES articles (id);
ALTER TABLE bons_sortie ADD COLUMN IF NOT EXISTS distribution_id integer;

CREATE INDEX IF NOT EXISTS idx_bons_sortie_origine ON bons_sortie (origine, statut, emis_par);
