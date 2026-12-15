-- ============================================================
--  Bons de sortie — PostgreSQL
-- ============================================================
--
--  Pièce remise par le dépôt (ou le site fournisseur d'une sortie diverse)
--  à qui enlève la marchandise : livreur, ou chauffeur quand l'étape livreur
--  est en attente. Un bon par dépôt et par commande ; une commande partagée
--  entre l'entrepôt et le magasin a donc deux bons.
--
--  · émis (numéro réservé) à la première impression, la commande étant
--    prête à enlever ; les lignes sont figées dans bons_sortie_lignes ;
--  · signé à l'enlèvement (« Récupérer » ou « Expédier ») : la photo du bon
--    signé est obligatoire, le stock du dépôt baisse à ce moment-là ;
--  · annulé si la préparation est rouverte, la commande annulée, ou si son
--    contenu a changé depuis l'impression (un autre bon est alors émis).
--
--  Numérotation : BS-<code du dépôt>-<année>-<n° à 5 chiffres>, suivie par
--  dépôt et par année, sans trou (un bon annulé garde son numéro).
--  origine : 'commande' ici ; d'autres sorties (distribution d'articles,
--  équipements) pourront s'y ajouter.
--
--  Cf. includes/bons_sortie.php. Rejouable sans effet de bord.

CREATE TABLE IF NOT EXISTS bons_sortie (
    id            serial       PRIMARY KEY,
    numero        varchar(40)  NOT NULL UNIQUE,
    serie         varchar(30)  NOT NULL,
    sequence      integer      NOT NULL,
    origine       varchar(20)  NOT NULL DEFAULT 'commande',
    commande_id   integer      REFERENCES commandes (id) ON DELETE CASCADE,
    depot_id      integer      REFERENCES sites (id),
    statut        varchar(10)  NOT NULL DEFAULT 'emis'
                  CHECK (statut IN ('emis', 'signe', 'annule')),
    empreinte     char(64)     NOT NULL,
    emis_par      integer,
    emis_at       timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    remis_a       varchar(150),
    photo         varchar(255),
    signe_par     integer,
    signe_at      timestamp,
    annule_at     timestamp,
    annule_motif  varchar(255),
    UNIQUE (serie, sequence)
);
CREATE INDEX IF NOT EXISTS idx_bons_sortie_commande ON bons_sortie (commande_id, statut);

CREATE TABLE IF NOT EXISTS bons_sortie_lignes (
    id                 serial       PRIMARY KEY,
    bon_id             integer      NOT NULL REFERENCES bons_sortie (id) ON DELETE CASCADE,
    commande_ligne_id  integer,
    libelle            varchar(255) NOT NULL,
    unite              varchar(40),
    quantite           integer      NOT NULL,
    detail             text
);
CREATE INDEX IF NOT EXISTS idx_bons_sortie_lignes_bon ON bons_sortie_lignes (bon_id);

-- Dernier numéro attribué par série (dépôt × année) : la ligne verrouillée
-- départage deux impressions simultanées sans laisser de trou.
CREATE TABLE IF NOT EXISTS bons_sortie_compteurs (
    serie    varchar(30) PRIMARY KEY,
    dernier  integer     NOT NULL DEFAULT 0
);
