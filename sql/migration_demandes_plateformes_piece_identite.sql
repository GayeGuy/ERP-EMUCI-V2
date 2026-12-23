-- ============================================================
--  Demandes internes : trois plateformes de plus (Nextcloud, ERP, Sage X3)
--  dans la liste des accès (création / basculement d'accès, basculement de
--  compte). Rejouable.
--
--  La pièce d'identité jointe à une création d'accès ne demande pas de
--  changement de schéma : elle est archivée dans fichiers_archives (type
--  'demande', cf. sql/migration_fichiers_archives.sql) et son nom est gardé
--  dans di_demandes.champs.
-- ============================================================
INSERT INTO di_plateformes (code, label, ordre) VALUES
    ('nextcloud', 'Nextcloud', 7),
    ('erp',       'ERP',       8),
    ('sage_x3',   'Sage X3',   9)
ON CONFLICT (code) DO NOTHING;
