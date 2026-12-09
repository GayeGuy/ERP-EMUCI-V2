-- ============================================================
--  Réglages de l'application (Administration → Réglages).
--  2026-12-09
-- ============================================================
--  Une ligne par réglage (clé → valeur), modifiable par l'administrateur
--  sans intervention sur le serveur. Premiers réglages : la connexion à
--  Brique (includes/brique.php) — adresse, compte de service, mot de
--  passe (chiffré, jamais affiché), délai d'attente. Le jeton de connexion
--  en cours y est aussi gardé (chiffré) pour ne pas se reconnecter à
--  chaque appel.
--  Sans cette table, la connexion à Brique reste désactivée. Rejouable
--  sans effet.
-- ============================================================

CREATE TABLE IF NOT EXISTS app_parametres (
  cle         varchar(60) PRIMARY KEY,
  valeur      text        NOT NULL DEFAULT '',
  modifie_par integer     NULL,
  modifie_le  timestamp   NOT NULL DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO app_parametres (cle, valeur) VALUES
  ('brique_actif', '0'),
  ('brique_url',   'https://rbadd.digimmat.ci'),
  ('brique_delai', '20')
ON CONFLICT (cle) DO NOTHING;
