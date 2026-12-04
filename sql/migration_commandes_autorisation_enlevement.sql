-- ============================================================
--  Commandes : autorisation d'enlèvement par un N+1 de l'Administration.
--  Idempotente. 2026-12-04
-- ============================================================
--  Une commande prête (prete_enlevement) dont le livreur est désigné ne
--  peut être récupérée qu'après l'autorisation d'un N+1 du département
--  ADMINISTRATION (user_departements.is_n1, Admin → Départements). Sans
--  N+1 désigné, l'administrateur autorise. Ni le livreur, ni celui qui l'a
--  désigné (enlevement_demande_par) ne peuvent autoriser.
--  L'autorisation tombe quand le livreur change ou que la préparation est
--  rouverte. Un refus (motif obligatoire) laisse la commande prête : le
--  gestionnaire de stock corrige, puis l'autorisation est redemandée.
--  Tant que cette migration n'est pas passée, l'enlèvement reste libre.
-- ============================================================
ALTER TABLE commandes ADD COLUMN IF NOT EXISTS enlevement_autorise_par integer      DEFAULT NULL;
ALTER TABLE commandes ADD COLUMN IF NOT EXISTS enlevement_autorise_at  timestamp    DEFAULT NULL;
ALTER TABLE commandes ADD COLUMN IF NOT EXISTS enlevement_refus_motif  text         DEFAULT NULL;
ALTER TABLE commandes ADD COLUMN IF NOT EXISTS enlevement_refuse_par   integer      DEFAULT NULL;
ALTER TABLE commandes ADD COLUMN IF NOT EXISTS enlevement_refuse_at    timestamp    DEFAULT NULL;
ALTER TABLE commandes ADD COLUMN IF NOT EXISTS enlevement_demande_par  integer      DEFAULT NULL;
