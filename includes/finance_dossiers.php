<?php
// ============================================================
//  includes/finance_dossiers.php — Finance : suivi des dossiers
//
//  Suit chaque dossier de son ouverture chez CIL jusqu'à la pose de ses
//  plaques, en recoupant six sources :
//    · API CIL (ControlPayement)  ouverture, paiement, montants  → fin_src_cil
//    · export Brique              arrivée du dossier chez EMUCI   → fin_src_brique
//    · export CGI                 enrôlement, Primo/Post/Reimmat  → fin_src_cgi
//    · export Sage X3             pose, réconciliation, facture   → fin_src_x3
//    · export Caisse              encaissement, bon de commande   → fin_src_caisse
//    · export OptoPlate           plaques posées                  → fin_src_pose
//      (+ la table import_optoplate des opérations, si elle existe)
//    · annexe concessionnaire     bon de commande (n°, date, prix) → fin_src_bons
//      (migration_finance_04 ; avant l'ouverture CIL, seule trace du dossier)
//    · point caisse               paiements (reliquats, prix complet) → fin_src_paiements
//      (migration_finance_05)
//    · API Reimmat (post.digimmat.ci)  chrono et paiement Reimmat  → fin_src_reimat
//      (migration_finance_09 ; interrogée par VIN, par lots, tâche planifiée)
//
//  Chaque import met à jour sa table sans doublon (clé naturelle de la
//  source) ; fin_consolider() reconstruit ensuite fin_dossiers, un dossier
//  par ligne. Clé du dossier : le VIN ; à défaut le chrono CIL ou le n°
//  NSIIV, rattachés au VIN dès qu'une autre source les relie.
//
//  Schéma : sql/migration_finance_01_dossiers.sql.
// ============================================================

require_once __DIR__ . '/db.php';

const FIN_API_PERIODE = 'https://cidata.cilogistique.ci/EmuciServices_prod/getdata/ControlPayement/%s/%s';
// Même environnement (_prod) que la route par période : elle accepte aussi un
// chrono et renvoie le genre, que la route _bus omet.
const FIN_API_CHRONO  = 'https://cidata.cilogistique.ci/EmuciServices_prod/getdata/ControlPayement/%s';

// Dossier payé chez CIL mais toujours pas arrivé chez EMUCI après ce délai :
// signalé « ouvert non reçu ».
const FIN_DELAI_RECEPTION_JOURS = 7;

// Synchronisation de l'API à l'ouverture de l'écran de suivi, en secours :
// la tâche planifiée (cron/finance_sync.php) la fait toutes les 2 heures ;
// l'écran ne s'en charge que si la dernière date de plus de ce délai (heures).
const FIN_SYNC_AUTO_HEURES = 12;

// Recalcul partiel (fiche du dossier) : au-delà de ce nombre de chronos,
// NSIIV, VIN, plaques et immatriculations reliés, recalcul complet.
const FIN_PERIMETRE_MAX = 1000;

// API Reimmat (post.digimmat.ci) : dernier dossier de réimmatriculation payé
// d'un VIN (chrono REIMSTA…, date de paiement). Les dossiers Reimmat gardent
// leur NSIIV pour clé ; le chrono s'affiche à la place du NSIIV.
const FIN_API_REIMAT = 'https://post.digimmat.ci/api/reimat/paye/%s';
// VIN interrogés par passage de la tâche planifiée (environ 5 minutes) et
// appels simultanés : l'API les traite l'un après l'autre et se bloque
// parfois au-delà de deux (mesuré le 21/12/2026 : 10 simultanés, un appel sur
// cinq sans réponse). L'historique se remplit en une quinzaine de passages.
const FIN_REIMAT_PAR_PASSAGE = 2000;
const FIN_REIMAT_SIMULTANES  = 2;
// Paiement rattaché au dossier Reimmat du véhicule reçu au plus tôt ce nombre
// de jours avant lui (le paiement précède normalement l'enrôlement).
const FIN_REIMAT_TOLERANCE_JOURS = 2;
// L'API ne connaît que les paiements depuis le 02/11/2026 (constaté le
// 21/12/2026) : seuls les dossiers reçus depuis cette date sont interrogés.
const FIN_REIMAT_DEPUIS = '2026-11-01';

// Un recalcul du suivi est déjà en cours (verrou pris par un autre).
class FinRecalculEnCours extends RuntimeException {}

const FIN_SOURCES = [
    'api_cil'   => 'API CIL',
    'brique'    => 'Brique',
    'cgi'       => 'CGI',
    'x3'        => 'X3 (Sage)',
    'caisse'    => 'Caisse',
    'optoplate' => 'OptoPlate',
    'bons'      => 'Bons concessionnaire',
    'paiements' => 'Point caisse',
    'api_reimat' => 'API Reimmat',
];

// Table et clé de chaque source importée.
const FIN_CONF = [
    'api_cil'   => ['table' => 'fin_src_cil',    'cle' => 'chrono'],
    'brique'    => ['table' => 'fin_src_brique', 'cle' => 'id_brique'],
    'cgi'       => ['table' => 'fin_src_cgi',    'cle' => 'nsiiv'],
    'x3'        => ['table' => 'fin_src_x3',     'cle' => 'cle_ligne'],
    'caisse'    => ['table' => 'fin_src_caisse', 'cle' => 'id_caisse'],
    'optoplate' => ['table' => 'fin_src_pose',   'cle' => 'cle_ligne'],
    'bons'      => ['table' => 'fin_src_bons',   'cle' => 'vin'],
    'paiements' => ['table' => 'fin_src_paiements', 'cle' => 'reference'],
];

// 'bon' : bon de commande du concessionnaire (annexe ou caisse) reçu avant
// que le dossier ne soit ouvert — ni chrono, ni dossier CIL, reçu ou posé.
const FIN_ETAPES = [
    'bon'        => 'Bon reçu',
    'ouvert'     => 'Ouvert (CIL)',
    'recu'       => 'Reçu',
    'reconcilie' => 'Réconcilié',
    'pose'       => 'Posé',
];

// Filtre « Complet » de la liste Étape (pas une étape : aucun dossier n'a
// cette valeur) : circuit de son canal entièrement franchi, voir fin_complet_sql.
const FIN_ETAPE_COMPLET = 'complet';
const FIN_ETAPE_COMPLET_LIBELLE = 'Complet (circuit fini)';

const FIN_CANAUX = ['CIL' => 'CIL', 'DGTTC' => 'DGTTC', 'FDS' => 'FDS', 'REIMMAT' => 'Reimmat', 'SPECIALE' => 'Opération spéciale'];

// Catégorie affichée à la place du genre détaillé, et clé des tarifs (le genre
// détaillé reste stocké). Moto : MOTOCYCLETTE, MOTO, MOTO TRICYCLE ;
// Semi-remorque : SEMI REMORQUE (ROUTIER), REMORQUE ROUTIERE ; tout le reste
// (voiture, camionnette, camion, citerne, tracteur, autocar, chariot…) : Auto.
const FIN_CATEGORIES = ['AUTO' => 'Auto', 'MOTO' => 'Moto', 'SEMI' => 'Semi-remorque'];

const FIN_TYPES = ['Primo', 'Post', 'Reimmat', 'Diplo'];

// Mode d'application d'une formule de services.
const FIN_MODES_FORMULE = ['site' => 'Par site', 'dossier' => 'Par dossier'];

// Seuls les sites ERP de pose ou mixtes servent au suivi des dossiers.
const FIN_SITES_TYPES_SQL = "type IN ('pose', 'mixte')";

function fin_categorie(?string $genre): ?string {
    if ($genre === null || $genre === '') return null;
    if (str_starts_with($genre, 'MOTO')) return 'MOTO';
    if (str_contains($genre, 'REMORQUE')) return 'SEMI';
    return 'AUTO';
}

function fin_categorie_libelle(?string $genre): ?string {
    $c = fin_categorie($genre);
    return $c === null ? null : FIN_CATEGORIES[$c];
}

// Même règle en SQL, pour le filtre.
function fin_categorie_sql(string $col): string {
    return "CASE WHEN COALESCE($col, '') = '' THEN NULL WHEN $col LIKE 'MOTO%' THEN 'MOTO'"
         . " WHEN $col LIKE '%REMORQUE%' THEN 'SEMI' ELSE 'AUTO' END";
}

// Chrono servant de clé de dossier. Une référence DGTTC (« DGTTC-26-08855 »)
// peut couvrir plusieurs véhicules : elle ne fait pas la clé, chaque
// véhicule est un dossier identifié par son NSIIV.
const FIN_CHRONO_PARTAGE_PREFIXE = 'DGTTC';
function fin_chrono_partage(?string $chrono): bool {
    return str_starts_with(strtoupper(ltrim((string)$chrono)), FIN_CHRONO_PARTAGE_PREFIXE);
}
function fin_chrono_cle_sql(string $e): string {
    return "CASE WHEN upper(ltrim($e)) LIKE '" . FIN_CHRONO_PARTAGE_PREFIXE . "%' THEN NULL ELSE " . fin_chrono_sql($e) . " END";
}
// Chrono normalisé : majuscules, « / » → « - », sans espaces ni ponctuation
// (« DGTTC/25/17528 », « DGTTC -25-11048 » → DGTTC-25-…). Ce qui n'a pas
// entièrement la forme d'un chrono (courriel, nom de société,
// « DGTTC-205-20576 », « ABJ25CN6360 CODE NSIIV ») donne NULL : la ligne se
// rattache alors par son NSIIV ou son VIN.
function fin_chrono_sql(string $e): string {
    return "substring(regexp_replace(replace(upper($e), '/', '-'), '[^A-Z0-9-]', '', 'g')"
         . " FROM '^([A-Z]{2,6}-?[0-9]{2}-?[A-Z]{0,4}-?[0-9]{1,7}|[0-9]{5,8})$')";
}

function fin_chrono_norm(?string $c): ?string {
    $c = preg_replace('/[^A-Z0-9-]/', '', str_replace('/', '-', strtoupper((string)$c)));
    return preg_match('/^([A-Z]{2,6}-?[0-9]{2}-?[A-Z]{0,4}-?[0-9]{1,7}|[0-9]{5,8})$/', $c) ? $c : null;
}

// VIN comparable d'une source à l'autre (sans tiret ni espace).
function fin_vin_norm_sql(string $e): string {
    // Zéros de tête ignorés : un import Excel les supprime des n° de châssis
    // courts (« 038832 » lu « 38832 »).
    return "ltrim(regexp_replace(upper($e), '[^A-Z0-9]', '', 'g'), '0')";
}

// Tarifs par catégorie (fin_tarifs.genre = AUTO / MOTO / SEMI ; les anciennes
// lignes par genre détaillé sont ignorées). Opération spéciale : clé
// « #SPECIALE:<catégorie> », sans migration. Sans tarif saisi : valeur par
// défaut ci-dessous, sinon tarif normal de la catégorie.
const FIN_TARIF_SPECIALE_PREFIXE = '#SPECIALE:';
const FIN_TARIF_SPECIALE_DEFAUTS = ['MOTO' => 6300];

function fin_tarif_speciale_cle(string $categorie): string {
    return FIN_TARIF_SPECIALE_PREFIXE . $categorie;
}

// CASE SQL des valeurs par défaut, pour la colonne genre $col.
function fin_tarif_speciale_defaut_sql(string $col): string {
    $w = '';
    foreach (FIN_TARIF_SPECIALE_DEFAUTS as $g => $m) $w .= " WHEN $col = " . get_db()->quote($g) . ' THEN ' . (int)$m;
    return $w === '' ? 'NULL' : "CASE$w END";
}

// Anomalies : colonne booléenne de fin_dossiers => libellé.
const FIN_ANOMALIES = [
    'a_ouvert_non_recu'     => 'Payé chez CIL, pas encore reçu',
    'a_pose_non_reconcilie' => 'Posé, pas encore réconcilié',
    'a_ecart'               => 'Écart de montant',
    'a_recu_sans_paiement'  => 'Reçu CIL sans paiement connu',
    'a_pose_sans_dossier'   => 'Posé sans dossier reçu',
    'a_rejet'               => 'Rejet ou échec d\'enrôlement',
];

// Anomalies disponibles : celles des bons concessionnaire une fois la
// migration_finance_04 passée. Pas de « posé avec un reste à payer » : la pose
// est bloquée tant qu'un reliquat BKE / KGO est impayé — un posé avec un reste
// est un ancien dossier, payé à l'ancien prix.
function fin_anomalies(): array {
    return FIN_ANOMALIES + (fin_bons_pret() ? ['a_ecart_bon' => 'Prix du bon ≠ montant attendu'] : [])
        + (fin_trop_percu_pret() ? ['a_trop_percu' => 'Trop-perçu à traiter'] : [])
        + (fin_vin_divergent_pret() ? ['a_vin_divergent' => 'VIN différent selon les sources'] : []);
}

// VIN divergent (migration_finance_08) installé ?
function fin_vin_divergent_pret(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)db_fetch_value("SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema()
                AND table_name = 'fin_dossiers' AND column_name = 'a_vin_divergent'"); }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// Chronos Reimmat (migration_finance_09) installés ?
function fin_reimat_pret(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)db_fetch_value("SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema()
                AND table_name = 'fin_dossiers' AND column_name = 'chrono_reimmat'"); }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// Trop-perçu (migration_finance_06) installé ?
function fin_trop_percu_pret(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = fin_paiements_pret() && (bool)db_fetch_value("SELECT to_regclass('public.fin_trop_percu') IS NOT NULL AND EXISTS (
                SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema()
                  AND table_name = 'fin_dossiers' AND column_name = 'a_trop_percu')"); }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// Décisions possibles sur un trop-perçu ; seule « à traiter » garde l'alarme.
const FIN_DECISIONS_TROP_PERCU = [
    'a_traiter'  => 'À traiter',
    'rembourser' => 'À rembourser',
    'rembourse'  => 'Remboursé',
    'avoir'      => 'Conservé en avoir',
    'erreur'     => 'Erreur de saisie, à corriger',
];

// Ancien prix CIL (BKE, KGO), présumé déjà payé chez CIL par un dossier absent
// de l'API (dossier ancien) : son reliquat est la différence avec le prix
// homologué. Valeurs par défaut, modifiables dans Tarifs (grille « ANCIEN »).
const FIN_ANCIEN_PRIX_CIL = ['MOTO' => 6300, 'AUTO' => 13300, 'SEMI' => 13300];

// Enregistre la décision prise sur un trop-perçu (fiche du dossier).
function fin_trop_percu_decider(string $cle, string $decision, string $commentaire, int $uid): void {
    if (!isset(FIN_DECISIONS_TROP_PERCU[$decision])) throw new RuntimeException('Décision inconnue.');
    $d = db_fetch_one("SELECT cle, trop_percu FROM fin_dossiers WHERE cle = ?", [$cle]);
    if (!$d || (float)$d['trop_percu'] <= 0) throw new RuntimeException('Ce dossier n\'a pas de trop-perçu.');
    $commentaire = mb_substr(trim($commentaire), 0, 500);
    db_begin();
    try {
        db_query("INSERT INTO fin_trop_percu (cle, montant, decision, commentaire, decide_par, decide_le)
                  VALUES (?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
                  ON CONFLICT (cle) DO UPDATE SET montant = EXCLUDED.montant, decision = EXCLUDED.decision,
                      commentaire = EXCLUDED.commentaire, decide_par = EXCLUDED.decide_par, decide_le = CURRENT_TIMESTAMP",
                 [$cle, $d['trop_percu'], $decision, $commentaire !== '' ? $commentaire : null, $uid]);
        db_query("UPDATE fin_dossiers SET a_trop_percu = ? WHERE cle = ?", [$decision === 'a_traiter' ? 't' : 'f', $cle]);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    require_once __DIR__ . '/audit.php';
    audit_log($uid, 'UPDATE', 'finance_dossiers', null, "Trop-perçu $cle (" . number_format((float)$d['trop_percu'], 0, ',', ' ')
            . ' F) : ' . FIN_DECISIONS_TROP_PERCU[$decision] . ($commentaire !== '' ? " — $commentaire" : ''));
}

// Alarme : chaque nouveau trop-perçu est inscrit « à traiter » et signalé par
// notification aux utilisateurs qui peuvent modifier le suivi des dossiers.
function fin_trop_percu_signaler(): int {
    $nouveaux = db_fetch_all("INSERT INTO fin_trop_percu (cle, montant, notifie_le)
        SELECT cle, trop_percu, CURRENT_TIMESTAMP FROM fin_dossiers d
        WHERE trop_percu > 0 AND NOT EXISTS (SELECT 1 FROM fin_trop_percu t WHERE t.cle = d.cle)
        RETURNING cle, montant");
    if (!$nouveaux) return 0;
    $n = count($nouveaux);
    $total = array_sum(array_map(fn($r) => (float)$r['montant'], $nouveaux));
    $ex = implode(', ', array_slice(array_column($nouveaux, 'cle'), 0, 5)) . ($n > 5 ? '…' : '');
    $dest = db_fetch_all("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
        WHERE u.actif = 1 AND (r.slug IN ('admin', 'superadmin') OR EXISTS (
            SELECT 1 FROM permissions p WHERE p.role_id = u.role_id AND p.module = 'finance_dossiers' AND p.can_update = 1))");
    require_once __DIR__ . '/notifications.php';
    foreach ($dest as $u)
        notif_create('info', "Trop-perçu : $n dossier(s) à traiter",
            "Montant payé supérieur au prix homologué (total " . number_format($total, 0, ',', ' ') . " F) : $ex. "
            . "Choisissez la suite à donner sur la fiche de chaque dossier.",
            (int)$u['id'], '/pages/finance/dossiers.php?anomalie=a_trop_percu');
    return $n;
}

// Point caisse (migration_finance_05) installé ?
function fin_paiements_pret(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)db_fetch_value("SELECT to_regclass('public.fin_src_paiements') IS NOT NULL AND EXISTS (
                SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema()
                  AND table_name = 'fin_dossiers' AND column_name = 'a_reliquat')"); }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// ── Prix homologués (TTC) ─────────────────────────────────────
// Grille par groupe et catégorie, modifiable dans Finance → Tarifs (clés
// « #GRILLE:<groupe>:<catégorie> » de fin_tarifs) ; sans saisie, valeurs
// ci-dessous. Groupe ABJ : dossiers CIL d'Abidjan (auto à 23 300 quand
// l'API facture les plaques 15 045, sinon 22 317). Groupe HOMOL : dossiers
// CIL de BKE et KGO, et dossiers concessionnaire de tout centre. La grille
// passe après une formule de services et le tarif d'opération spéciale,
// avant le tarif par catégorie.
const FIN_GRILLE_PREFIXE = '#GRILLE:';
const FIN_GRILLE_GROUPES = ['ABJ' => 'CIL Abidjan (ABJ)', 'HOMOL' => 'CIL BKE, KGO et concessionnaires',
                            'ANCIEN' => 'Ancien prix CIL déjà payé (BKE, KGO)'];
const FIN_GRILLE_DEFAUTS = [
    'ABJ'    => ['MOTO' => 10713, 'AUTO' => 22317, 'AUTO2' => 23300, 'SEMI' => 12630],
    'HOMOL'  => ['MOTO' => 14100, 'AUTO' => 22600, 'SEMI' => 15570],
    'ANCIEN' => FIN_ANCIEN_PRIX_CIL,
];
// Plaques facturées par l'API pour l'auto ABJ au second prix.
const FIN_GRILLE_ABJ_PLAQUES_AUTO2 = 15045;
// Centres sans réconciliation X3 : le dossier est réglé en caisse (reliquat
// ou prix complet) ; ni « Posé, pas encore réconcilié », ni écart X3.
const FIN_CENTRES_SANS_RECONCILIATION = ['BKE', 'KGO'];
// TVA : les montants X3 sont hors taxe, comparés au montant attendu TTC.
const FIN_TVA = 0.18;
// Écart toléré (arrondis) entre montant X3 converti en TTC et montant attendu.
const FIN_TOLERANCE_ECART = 2;

function fin_grille_cle(string $groupe, string $cat): string {
    return FIN_GRILLE_PREFIXE . $groupe . ':' . $cat;
}

// Grille saisie (clé => montant) et valeurs par défaut, pour l'écran Tarifs.
function fin_grille_liste(): array {
    $saisis = [];
    foreach (db_fetch_all("SELECT genre, montant_ttc FROM fin_tarifs WHERE genre LIKE ?", [FIN_GRILLE_PREFIXE . '%']) as $t)
        $saisis[$t['genre']] = (int)$t['montant_ttc'];
    $r = [];
    foreach (FIN_GRILLE_DEFAUTS as $g => $prix)
        foreach ($prix as $c => $m) $r[$g][$c] = ['saisi' => $saisis[fin_grille_cle($g, $c)] ?? null, 'defaut' => $m];
    return $r;
}

// Bons concessionnaire (migration_finance_04) installés ?
function fin_bons_pret(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)db_fetch_value("SELECT to_regclass('public.fin_src_bons') IS NOT NULL AND EXISTS (
                SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema()
                  AND table_name = 'fin_dossiers' AND column_name = 'a_ecart_bon')"); }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// Le module est-il installé (migration finance 01 passée) ?
function fin_module_pret(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)db_fetch_value("SELECT to_regclass('public.fin_dossiers') IS NOT NULL"); }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// Date d'immatriculation (migration_finance_03) : absente tant que la
// migration n'est pas passée, le suivi se calcule alors sans elle.
function fin_date_immat_pret(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)db_fetch_value("SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'fin_dossiers' AND column_name = 'date_immatriculation'"); }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// Services et formules installés (migration finance 02) ?
function fin_services_pret(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)db_fetch_value("SELECT to_regclass('public.fin_formules') IS NOT NULL"); }
        catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

// ── Normalisation des valeurs ──────────────────────────────────

// Texte UTF-8 encodé deux fois (« NÂ° CIL », « crÃ©ation ») : l'export
// Caisse arrive ainsi, réenregistré par un outil qui l'a lu en Latin-1.
function fin_utf8(string $s): string {
    if (!str_contains($s, 'Ã') && !str_contains($s, 'Â')) return $s;
    $r = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
    return ($r !== false && $r !== $s && mb_check_encoding($r, 'UTF-8')) ? $r : $s;
}

function fin_norm_entete(string $s): string {
    $s = mb_strtolower(trim(fin_utf8($s)), 'UTF-8');
    $s = strtr($s, ['é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','ä'=>'a','î'=>'i','ï'=>'i',
                    'ô'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c']);
    return preg_replace('/[^a-z0-9]+/', '', $s);
}

function fin_txt($v, int $max = 250): ?string {
    if ($v === null) return null;
    $v = trim(preg_replace('/\s+/u', ' ', fin_utf8((string)$v)));
    if ($v === '' || strtolower($v) === 'null') return null;
    return mb_substr($v, 0, $max);
}

function fin_maj($v, int $max = 60): ?string {
    $v = fin_txt($v, $max);
    return $v === null ? null : mb_strtoupper($v);
}

function fin_vin($v): ?string {
    $v = strtoupper(preg_replace('/\s+/', '', (string)$v));
    return ($v === '' || $v === 'NULL') ? null : substr($v, 0, 40);
}

// Genre du véhicule, comparable d'une source à l'autre :
// « SEMI-REMORQUE ROUTIER » et « SEMI REMORQUE ROUTIER » donnent la même valeur.
function fin_genre($v): ?string {
    $v = fin_txt($v, 60);
    if ($v === null) return null;
    $v = str_replace(['-', '_'], ' ', mb_strtoupper($v));
    return trim(preg_replace('/\s+/', ' ', $v));
}

function fin_nombre($v): ?float {
    if ($v === null || is_bool($v)) return null;
    if (is_int($v) || is_float($v)) return (float)$v;
    $s = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim((string)$v));
    if ($s === '' || strtolower($s) === 'null') return null;
    if (str_contains($s, ',') && !str_contains($s, '.')) $s = str_replace(',', '.', $s);
    return is_numeric($s) ? (float)$s : null;
}

function fin_entier($v): ?int {
    $n = fin_nombre($v);
    return $n === null ? null : (int)round($n);
}

function fin_montant($v): ?string {
    $n = fin_nombre($v);
    return $n === null ? null : number_format($n, 2, '.', '');
}

// Date (ou date et heure) depuis les formats rencontrés dans les exports :
// numéro de série Excel, 20261027, 2026-10-01 08:12:33.0, 14/10/2026…
function fin_date($v, bool $heure = false): ?string {
    if ($v === null || $v === '') return null;
    $fmt = $heure ? 'Y-m-d H:i:s' : 'Y-m-d';
    $s = trim((string)$v);
    if ($s === '' || strtolower($s) === 'null') return null;
    if (preg_match('/^\d{8}$/', $s)) {
        $d = DateTime::createFromFormat('!Ymd', $s);
        return $d ? $d->format($fmt) : null;
    }
    if (is_numeric($s)) {                      // série Excel (jours depuis 1899-12-30)
        $n = (float)$s;
        if ($n < 20000 || $n > 80000) return null;
        $d = new DateTime('1899-12-30 00:00:00');
        $jours = (int)floor($n);
        $sec = (int)round(($n - $jours) * 86400);
        $d->modify("+$jours days")->modify("+$sec seconds");
        return $d->format($fmt);
    }
    $s = preg_replace('/\.\d+$/', '', $s);     // fraction de seconde
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y', 'd-m-Y', 'Y/m/d'] as $f) {
        $d = DateTime::createFromFormat('!' . $f, $s);
        if ($d && $d->format($f) === $s) return $d->format($fmt);
    }
    return null;
}

// ── Lecture des fichiers ───────────────────────────────────────

// Lignes d'un .xlsx, lues en continu (ZipArchive + XMLReader) : les exports
// Brique et CGI dépassent 15 000 lignes, PhpSpreadsheet les chargerait en
// entier en mémoire. Chaque ligne : [index de colonne => valeur brute].
function fin_xlsx_lignes(string $chemin): Generator {
    $zip = new ZipArchive();
    if ($zip->open($chemin) !== true) throw new RuntimeException('Fichier Excel illisible.');
    $feuille = 'xl/worksheets/sheet1.xml';
    $wb   = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($wb && $rels && preg_match('/<sheet\b[^>]*\br:id="([^"]+)"/', $wb, $m)
        && preg_match('/<Relationship\b[^>]*\bId="' . preg_quote($m[1], '/') . '"[^>]*\bTarget="([^"]+)"/', $rels, $t)) {
        $cible = ltrim($t[1], '/');
        $feuille = str_starts_with($cible, 'xl/') ? $cible : 'xl/' . $cible;
    }
    if ($zip->locateName($feuille) === false) { $zip->close(); throw new RuntimeException('Feuille introuvable dans le fichier Excel.'); }
    $partages = [];
    $xml = $zip->getFromName('xl/sharedStrings.xml');
    $zip->close();
    if ($xml !== false) {
        $r = new XMLReader();
        $r->XML($xml);
        $cur = null; $phon = 0;
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT) {
                if ($r->localName === 'si') $cur = '';
                elseif ($r->localName === 'rPh' && !$r->isEmptyElement) $phon++;
                elseif ($r->localName === 't' && $cur !== null && !$phon) $cur .= $r->readString();
            } elseif ($r->nodeType === XMLReader::END_ELEMENT) {
                if ($r->localName === 'si') { $partages[] = $cur; $cur = null; }
                elseif ($r->localName === 'rPh') $phon--;
            }
        }
        $r->close();
        unset($xml);
    }
    $r = new XMLReader();
    if (!$r->open('zip://' . $chemin . '#' . $feuille)) throw new RuntimeException('Feuille Excel illisible.');
    $ligne = null;
    while ($r->read()) {
        if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'row') {
            if ($r->isEmptyElement) { yield []; continue; }
            $ligne = [];
        } elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'row') {
            yield $ligne;
            $ligne = null;
        } elseif ($ligne !== null && $r->nodeType === XMLReader::ELEMENT && $r->localName === 'c') {
            $ref = (string)$r->getAttribute('r');
            $type = (string)$r->getAttribute('t');
            $col = count($ligne);
            if (preg_match('/^([A-Z]+)/', $ref, $mm)) {
                $col = 0;
                foreach (str_split($mm[1]) as $ch) $col = $col * 26 + (ord($ch) - 64);
                $col--;
            }
            $val = null;
            if (!$r->isEmptyElement) {
                $n = $r->expand();
                $v = null; $is = null;
                foreach ($n->childNodes as $ch) {
                    if ($ch->nodeName === 'v') $v = $ch->textContent;
                    elseif ($ch->nodeName === 'is') $is = $ch->textContent;
                }
                if ($type === 's')                                $val = $v !== null ? ($partages[(int)$v] ?? null) : null;
                elseif ($type === 'inlineStr')                    $val = $is;
                elseif ($type === 'b')                            $val = $v === '1' ? '1' : '0';
                elseif ($type === 'e')                            $val = null;
                else                                              $val = $v ?? $is;
                // Le curseur reste sur <c> : read() parcourt ensuite <v>/<is>,
                // ignorés par la boucle (pas de next(), qui sauterait la
                // cellule suivante).
            }
            $ligne[$col] = $val;
        }
    }
    $r->close();
}

// Lignes d'un .csv : séparateur deviné (; , tabulation), UTF-8 avec ou sans
// BOM, sinon Windows-1252 converti.
function fin_csv_lignes(string $chemin): Generator {
    $f = fopen($chemin, 'rb');
    if (!$f) throw new RuntimeException('Fichier CSV illisible.');
    $debut = fread($f, 65536);
    rewind($f);
    $premiere = strtok($debut, "\n");
    $sep = ';';
    $max = -1;
    foreach ([';', ',', "\t"] as $c) {
        $n = substr_count((string)$premiere, $c);
        if ($n > $max) { $max = $n; $sep = $c; }
    }
    // Échantillon coupé à la dernière fin de ligne : un caractère accentué
    // tronqué en limite de lecture ne doit pas faire conclure à du Windows-1252.
    $p = strrpos($debut, "\n");
    $utf8 = mb_check_encoding($p ? substr($debut, 0, $p) : $debut, 'UTF-8');
    $prem = true;
    while (($l = fgetcsv($f, 0, $sep, '"', '')) !== false) {
        if ($prem) { $l[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$l[0]); $prem = false; }
        if (!$utf8) $l = array_map(fn($c) => $c === null ? null : mb_convert_encoding($c, 'UTF-8', 'Windows-1252'), $l);
        yield $l;
    }
    fclose($f);
}

// Source d'un export d'après ses colonnes (en-têtes normalisés).
function fin_detecter_source(array $cles): ?string {
    $a = array_flip($cles);
    if (isset($a['nchrono'], $a['coderec']))               return 'x3';
    // Import X3 en masse (« dossiers non posés au 31/12/2025 ») : CHRONO, VIN.
    if (isset($a['coderec'], $a['chrono'], $a['vin']))     return 'x3';
    if (isset($a['ndedossier'], $a['typedenrolement']))    return 'cgi';
    if (isset($a['nnsiiv'], $a['sourcerequete']))          return 'brique';
    if (isset($a['ncil'], $a['statusdossier']))            return 'caisse';
    if (isset($a['statutplaque'], $a['datedinstallation'])) return 'optoplate';
    if (isset($a['ndubon'], $a['numerochassis']))         return 'bons';
    if (isset($a['reference'], $a['montantdossier']))      return 'paiements';
    return null;
}

// ── Correspondance colonnes de l'export → table ───────────────
//    Chaque fonction renvoie [ligne, null] ou [null, motif du rejet].

// Import X3 en masse (« IMPORT_DOSSIER_NON_POSE_AU_31212025 ») : L ; CODE REC ;
// CHRONO ; VIN ; DATE (AAAAMMJJ, réconciliation) ; CLIENT (code X3) ; montants
// TTC détaillés (sécurisation plaque vierge, pose sécurisation QR code, plaques)
// ; genre (code X3, ignoré). Dossiers pas encore posés : pas de date de pose.
function fin_map_x3_masse(array $v): array {
    $ref = fin_maj($v['chrono'] ?? null, 30);
    if (!$ref) return [null, 'CHRONO manquant'];
    $est_nsiiv = (bool)preg_match('/^\d{8}\.\d{5}$/', $ref);
    // Les trois montants s'additionnent. Les intitulés varient d'un export à
    // l'autre (« sécurisation plaque vierge » / « sécurisation plaques
    // vierge », « pose sécurisation QR code » / « Sécurisation qr code ») :
    // une variante non reconnue faisait réconcilier le seul montant plaques
    // (14 060 au lieu de 22 600). Colonnes repérées par motif.
    $parts = [];
    foreach (['/vierge/', '/qrcode/', '/^(montant)?plaques?$/'] as $motif) {
        foreach ($v as $k => $val) {
            if (!preg_match($motif, (string)$k)) continue;
            if (($m = fin_montant($val)) !== null) $parts[] = $m;
            break;
        }
    }
    // Montants TTC (la somme égale le montant du dossier reçu, ex. 22 600) :
    // enregistrés en TTC, le HT en est déduit. Comptés en HT, ils prenaient
    // 18 % de TVA de trop au contrôle d'écart.
    $ttc = $parts ? array_sum($parts) : null;
    $ht  = $ttc === null ? null : number_format($ttc / (1 + FIN_TVA), 2, '.', '');
    return [[
        'cle_ligne'          => $ref . '|',
        'chrono'             => $est_nsiiv ? null : $ref,
        'nsiiv'              => $est_nsiiv ? $ref : null,
        'vin'                => fin_vin($v['vin'] ?? null),
        'code_rec'           => fin_txt($v['coderec'] ?? null, 40),
        'montant_reconcilie' => $ttc,
        'montant_ht'         => $ht,
        'montant_ttc'        => $ttc,
        'reconcilie_le'      => fin_date($v['date'] ?? null),
    ], null];
}

function fin_map_brique(array $v): array {
    $id = fin_entier($v['id'] ?? null);
    if (!$id) return [null, 'ID Brique manquant'];
    $l = [
        'id_brique'     => $id,
        'chrono'        => fin_maj($v['ncil'] ?? null, 30),
        'vin'           => fin_vin($v['vin'] ?? null),
        'nsiiv'         => fin_txt($v['nnsiiv'] ?? null, 20),
        'source'        => fin_maj($v['sourcerequete'] ?? null, 30),
        'date_creation' => fin_date($v['datecreation'] ?? null, true),
        'statut'        => fin_txt($v['status'] ?? null, 160),
        'date_maj'      => fin_date($v['datemiseajour'] ?? null, true),
        'immat'         => fin_maj($v['immat'] ?? null, 20),
        'type_plaque'   => fin_txt($v['typeplaque'] ?? null, 60),
        'genre'         => fin_genre($v['genre'] ?? null),
        'motif_rejet'   => fin_txt($v['motifrejet'] ?? null, 250),
        'type_personne' => ($t = fin_txt($v['typepersonne'] ?? null, 20)) ? mb_strtolower($t) : null,
        'n_carte_grise' => fin_txt($v['ncartegrise'] ?? null, 30),
    ];
    if (!$l['vin'] && !$l['chrono'] && !$l['nsiiv']) return [null, 'ni VIN, ni N° CIL, ni N° NSIIV'];
    return [$l, null];
}

function fin_map_cgi(array $v): array {
    $nsiiv = fin_txt($v['ndedossier'] ?? null, 20);
    if (!$nsiiv) return [null, 'N° de dossier manquant'];
    $etat = fin_txt($v['etat'] ?? null, 40);
    return [[
        'nsiiv'           => $nsiiv,
        'chrono'          => fin_maj($v['numerocil'] ?? null, 30),
        'vin'             => fin_vin($v['vin'] ?? null),
        'date_creation'   => fin_date($v['datedecreationdudossier'] ?? null, true),
        'date_validation' => fin_date($v['datedevalidation'] ?? null, true),
        'immat'           => fin_maj($v['numerodimmatriculation'] ?? null, 20),
        'ancienne_immat'  => fin_maj($v['ancienneimmat'] ?? null, 20),
        'type_dossier'    => fin_txt($v['type'] ?? null, 20),
        'type_enrolement' => fin_txt($v['typedenrolement'] ?? null, 40),
        'site_enrolement' => fin_txt($v['siteenrolement'] ?? null, 120),
        'etat'            => fin_txt($v['etatdossier'] ?? null, 40),
        'genre'           => fin_genre($v['categorie'] ?? null),
        'nb_plaques'      => fin_entier($v['nombredeplaque'] ?? null),
        'concessionnaire' => fin_txt($v['concessionnaire'] ?? null, 120),
        'client'          => fin_txt($v['nomclient'] ?? null, 250),
        'mode_paiement'   => fin_txt($v['modepaiement'] ?? null, 20),
        'source'          => fin_maj($v['sourcerequete'] ?? null, 30),
        'supprime'        => $etat !== null && stripos($etat, 'supprim') === 0,
    ], null];
}

function fin_map_x3(array $v): array {
    if (!array_key_exists('nchrono', $v)) return fin_map_x3_masse($v);
    $ref = fin_maj($v['nchrono'] ?? null, 30);
    if (!$ref) return [null, 'N° Chrono manquant'];
    // Les dossiers sans chrono CIL (ré-immatriculation) portent leur n° NSIIV.
    $est_nsiiv = (bool)preg_match('/^\d{8}\.\d{5}$/', $ref);
    $date = fin_date($v['datedepose'] ?? null);
    return [[
        'cle_ligne'          => $ref . '|' . ($date ?? ''),
        'chrono'             => $est_nsiiv ? null : $ref,
        'nsiiv'              => $est_nsiiv ? $ref : null,
        'date_pose'          => $date,
        'client'             => fin_txt($v['client'] ?? null, 250),
        'genre'              => fin_genre($v['genrevehicule'] ?? null),
        'vin'                => fin_vin($v['vinvehicule'] ?? null),
        'code_rec'           => fin_txt($v['coderec'] ?? null, 40),
        'montant_reconcilie' => fin_montant($v['montantreconcilie'] ?? null),
        'n_facture'          => fin_txt($v['nfacture'] ?? null, 40),
        'montant_ht'         => fin_montant($v['montantht'] ?? null),
        'montant_ttc'        => fin_montant($v['montantttc'] ?? null),
        'n_sortie'           => fin_txt($v['nsortiestock'] ?? null, 40),
        'quantite'           => fin_entier($v['quantitesortie'] ?? null),
        'article1'           => fin_txt($v['article1'] ?? null, 60),
        'serie1'             => fin_txt($v['serie1'] ?? null, 40),
        'article2'           => fin_txt($v['article2'] ?? null, 60),
        'serie2'             => fin_txt($v['serie2'] ?? null, 40),
    ], null];
}

function fin_map_caisse(array $v): array {
    $id = fin_entier($v['id'] ?? null);
    if (!$id) return [null, 'ID Caisse manquant'];
    // Le montant n'est pas dans l'export actuel : pris s'il apparaît.
    $montant = null;
    foreach (['montantencaisse', 'montantpaye', 'montantttc', 'montant'] as $k) {
        if (array_key_exists($k, $v)) { $montant = fin_montant($v[$k]); break; }
    }
    $l = [
        'id_caisse'         => $id,
        'chrono'            => fin_maj($v['ncil'] ?? null, 30),
        'vin'               => fin_vin($v['vin'] ?? null),
        'concessionnaire'   => fin_txt($v['nomconcess'] ?? null, 120),
        'statut'            => fin_maj($v['statut'] ?? null, 30),
        'mode_paiement'     => fin_txt($v['modepaiement'] ?? null, 30),
        'n_bon'             => fin_txt($v['nboncommande'] ?? null, 60),
        'montant'           => $montant,
        'date_facturation'  => fin_date($v['datefacturation'] ?? null, true),
        'date_encaissement' => fin_date($v['dateencaissement'] ?? null, true),
        'date_creation'     => fin_date($v['datecreation'] ?? null, true),
        'date_maj'          => fin_date($v['datemaj'] ?? null, true),
        'statut_dossier'    => fin_txt($v['statusdossier'] ?? null, 160),
        'genre'             => fin_genre($v['genrevehicule'] ?? null),
        'nb_plaques'        => fin_entier($v['nbplaques'] ?? null),
    ];
    if (!$l['vin'] && !$l['chrono']) return [null, 'ni VIN ni N° CIL'];
    return [$l, null];
}

function fin_map_optoplate(array $v): array {
    $nsiiv = fin_txt($v['numerodedossier'] ?? null, 20);
    $vin   = fin_vin($v['vin'] ?? null);
    $immat = fin_maj($v['numerodimmatriculation'] ?? null, 20);
    $pos   = ($p = fin_txt($v['position'] ?? null, 10)) ? mb_strtolower($p) : '';
    $ref   = $nsiiv ?? $vin ?? $immat;
    if (!$ref) return [null, 'ni N° de dossier, ni VIN, ni immatriculation'];
    return [[
        'cle_ligne'         => $ref . '|' . $pos,
        'nsiiv'             => $nsiiv,
        'vin'               => $vin,
        'immat'             => $immat,
        'position'          => $pos ?: null,
        'num_consommable'   => fin_txt($v['nconsommable'] ?? null, 40),
        'statut_plaque'     => fin_txt($v['statutplaque'] ?? null, 30),
        'date_installation' => fin_date($v['datedinstallation'] ?? null, true),
        'site'              => fin_txt($v['nomdusitedinstallation'] ?? null, 120),
    ], null];
}

function fin_map_api_cil(array $x): array {
    $chrono = fin_maj($x['NUMCHRONOCIL'] ?? null, 30);
    if (!$chrono) return [null, 'chrono CIL manquant'];
    $pdf = fin_txt(explode(',', (string)($x['PDFRECUCIL'] ?? ''))[0], 500);
    return [[
        'chrono'         => $chrono,
        'vin'            => fin_vin($x['NUMEROCHASISIS'] ?? null),
        'numero_recu'    => fin_txt($x['NUMERORECUCIL'] ?? null, 30),
        'date_paiement'  => fin_date($x['DATEPAIEMENT'] ?? null),
        'date_ouverture' => fin_date($x['DATEOUVERTUREDOSSIER'] ?? null),
        'type_dossier'   => fin_txt($x['TYPEDOSSIER'] ?? null, 80),
        'genre'          => fin_genre($x['GENRE'] ?? null),
        'mode_paiement'  => fin_maj($x['MODEDEPAIEMENT'] ?? null, 20),
        'type_client'    => fin_maj($x['TYPE_CLIENT'] ?? null, 40),
        'client'         => fin_txt($x['IDENTITE_CLIENT'] ?? null, 250),
        'mt_plaques'     => fin_entier($x['MT_PLAQUES'] ?? null),
        'mt_secupose'    => fin_entier($x['MT_SECUPOSE'] ?? null),
        'pdf_recu'       => $pdf,
    ], null];
}

// Annexe de facturation d'un concessionnaire. Saisie à la main : une date du
// bon postérieure à la réception (jour et mois inversés : 11/12 pour 12/10)
// est corrigée si l'inversion la rend plausible ; une date illisible est
// laissée vide ; une date au 1er janvier ou plus de 6 mois avant la réception
// (valeur par défaut probable) est gardée. Toutes sont signalées (clé
// _alerte) sans rejeter la ligne.
// Point caisse : une ligne par paiement (référence PAI…). Immatriculation
// « N/A » ignorée ; le timbre est gardé à part, hors montant du dossier.
function fin_map_paiements(array $v): array {
    $ref = fin_maj($v['reference'] ?? null, 40);
    if (!$ref) return [null, 'Référence du paiement manquante'];
    $immat = fin_maj($v['immatriculation'] ?? null, 20);
    $l = [
        'reference'     => $ref,
        'chrono'        => fin_maj($v['nchrono'] ?? ($v['chrono'] ?? null), 30),
        'vin'           => fin_vin($v['vin'] ?? null),
        'client'        => fin_txt($v['client'] ?? null, 250),
        'immat'         => in_array($immat, ['N/A', 'NA', '-'], true) ? null : $immat,
        'montant'       => fin_montant($v['montantdossier'] ?? null),
        'timbre'        => fin_montant($v['timbre'] ?? null),
        'date_paiement' => fin_date($v['date'] ?? null),
    ];
    if (!$l['vin'] && !$l['chrono']) return [null, 'ni VIN ni N° Chrono'];
    if ($l['montant'] === null) return [null, 'Montant du dossier manquant'];
    return [$l, null];
}

function fin_map_bons(array $v): array {
    $vin = fin_vin($v['numerochassis'] ?? null);
    if (!$vin) return [null, 'N° de châssis manquant'];
    $recu = fin_date($v['datedereception'] ?? null);
    $brut = fin_txt($v['datedubon'] ?? null, 30);
    $date = fin_date($v['datedubon'] ?? null);
    $alerte = null;
    $fr = fn(string $d) => DateTime::createFromFormat('!Y-m-d', $d)->format('d/m/Y');
    if ($brut !== null && $date === null) {
        $alerte = "date du bon illisible (« $brut »), laissée vide";
    } elseif ($date !== null && $date > ($recu ?? date('Y-m-d'))) {
        [$a, $m, $j] = explode('-', $date);
        $inv = (int)$j <= 12 && checkdate((int)$j, (int)$m, (int)$a) ? sprintf('%s-%s-%s', $a, $j, $m) : null;
        if ($inv !== null && $inv <= ($recu ?? date('Y-m-d'))) {
            $alerte = 'date du bon ' . $fr($date) . ' postérieure à la réception, lue ' . $fr($inv);
            $date = $inv;
        } else {
            $alerte = 'date du bon ' . $fr($date) . ' postérieure à la réception' . ($recu ? ' (' . $fr($recu) . ')' : '');
        }
    } elseif ($date !== null && (substr($date, 5) === '01-01'
                                 || ($recu !== null && $date < date('Y-m-d', strtotime("$recu -6 months"))))) {
        $alerte = 'date du bon ' . $fr($date) . (substr($date, 5) === '01-01' ? ', un 1er janvier' : ', plus de 6 mois avant la réception')
                . ($recu ? ' (reçu le ' . $fr($recu) . ')' : '') . ' : probablement une valeur par défaut';
    }
    $l = [
        'vin'             => $vin,
        'n_bon'           => fin_txt($v['ndubon'] ?? null, 60),
        'date_bon'        => $date,
        'montant'         => fin_montant($v['prix'] ?? null),
        'concessionnaire' => fin_txt($v['dossierclient'] ?? null, 120),
        'proprietaire'    => fin_txt($v['proprietaire'] ?? null, 250),
        'marque'          => fin_maj($v['marque'] ?? null, 60),
        'genre'           => fin_genre($v['genre'] ?? null),
        'date_reception'  => $recu,
        'date_traitement' => fin_date($v['datedetraitement'] ?? null),
        'periode'         => fin_txt($v['mois'] ?? null, 60),
        'numero'          => fin_entier($v['numero'] ?? null),
        'nb'              => fin_entier($v['nbre'] ?? null),
        'etat_bon'        => fin_txt($v['etatdubon'] ?? null, 60),
        'statut'          => fin_txt($v['statut'] ?? null, 60),
    ];
    if ($alerte !== null) $l['_alerte'] = $alerte;
    return [$l, null];
}

// Deux lignes du même dossier dans un fichier : les valeurs renseignées de la
// seconde complètent la première.
function fin_fusion(array $a, array $b): array {
    foreach ($b as $k => $v) if ($v !== null && $v !== '') $a[$k] = $v;
    return $a;
}

// ── Écriture ───────────────────────────────────────────────────

// Insère ou met à jour par la clé ; une ligne identique n'est pas réécrite.
// Renvoie le nombre de lignes ajoutées, mises à jour et inchangées.
// $fusion : les valeurs vides de la ligne n'écrasent pas celles déjà en base
// (doublon d'une ligne d'un lot précédent du même fichier, cf. fin_fusion).
function fin_upsert(string $table, string $cle, array $lignes, bool $fusion = false): array {
    $n = ['ajoutees' => 0, 'maj' => 0, 'inchangees' => 0];
    if (!$lignes) return $n;
    $cols = array_keys($lignes[0]);
    $maj  = array_values(array_diff($cols, [$cle]));
    $set  = implode(', ', array_map(fn($c) => $fusion ? "$c = COALESCE(EXCLUDED.$c, $table.$c)" : "$c = EXCLUDED.$c", $maj))
          . ', maj_le = CURRENT_TIMESTAMP';
    $diff = '(' . implode(', ', array_map(fn($c) => "$table.$c", $maj)) . ') IS DISTINCT FROM ('
          . implode(', ', array_map(fn($c) => $fusion ? "COALESCE(EXCLUDED.$c, $table.$c)" : "EXCLUDED.$c", $maj)) . ')';
    $ph   = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $par  = max(1, intdiv(20000, count($cols)));
    foreach (array_chunk($lignes, $par) as $lot) {
        $params = [];
        foreach ($lot as $l) {
            foreach ($cols as $c) {
                $val = $l[$c] ?? null;
                $params[] = is_bool($val) ? ($val ? 't' : 'f') : $val;
            }
        }
        $st = db_query(
            "INSERT INTO $table (" . implode(', ', $cols) . ") VALUES " . implode(', ', array_fill(0, count($lot), $ph))
            . " ON CONFLICT ($cle) DO UPDATE SET $set WHERE $diff RETURNING (xmax = 0) AS ajout",
            $params);
        foreach ($st->fetchAll() as $r) {
            if ($r['ajout'] === true || $r['ajout'] === 't' || $r['ajout'] === 1 || $r['ajout'] === '1') $n['ajoutees']++;
            else $n['maj']++;
        }
    }
    $n['inchangees'] = count($lignes) - $n['ajoutees'] - $n['maj'];
    return $n;
}

function fin_journaliser(string $source, ?string $fichier, array $b, ?int $uid, ?string $du = null, ?string $au = null): int {
    db_query(
        "INSERT INTO fin_imports (source, fichier, periode_du, periode_au, nb_lignes, nb_ajoutees, nb_maj, nb_inchangees, nb_rejetees, details, duree_ms, importe_par)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
        [$source, $fichier, $du, $au, $b['lignes'], $b['ajoutees'], $b['maj'], $b['inchangees'], $b['rejetees'],
         ($b['rejets'] || !empty($b['alertes'])) ? implode("\n", array_merge($b['rejets'],
             array_map(fn($x) => "À vérifier — $x", $b['alertes'] ?? []))) : null, $b['duree_ms'], $uid]);
    return (int)db_last_id('fin_imports_id_seq');
}

// Lignes écrites par requête groupée lors d'un import (mémoire bornée).
const FIN_IMPORT_LOT = 5000;

// Importe un export déposé (.xlsx ou .csv) : source reconnue à ses colonnes.
function fin_importer_fichier(string $chemin, string $nom, ?int $uid): array {
    $t0 = microtime(true);
    $ext = strtolower(pathinfo($nom, PATHINFO_EXTENSION));
    if (!in_array($ext, ['xlsx', 'csv'], true))
        throw new RuntimeException('Format non pris en charge : déposez un fichier .xlsx ou .csv.');
    @set_time_limit(300);
    $gen = $ext === 'xlsx' ? fin_xlsx_lignes($chemin) : fin_csv_lignes($chemin);
    // Écriture par lots de FIN_IMPORT_LOT lignes : la mémoire ne dépend plus de
    // la taille du fichier (exports Brique ou CGI complets : 500 000 lignes).
    // Un doublon dans le lot en cours est fusionné en mémoire ; celui d'une
    // ligne déjà écrite est mis de côté et fusionné en base à la fin.
    $entetes = null; $source = null; $num = 0; $rejets = []; $nb_rej = 0; $nb = 0; $alertes = [];
    $lot = []; $vus = []; $tardifs = []; $n = ['ajoutees' => 0, 'maj' => 0, 'inchangees' => 0];
    $ecrire = function () use (&$lot, &$n, &$source) {
        if (!$lot) return;
        foreach (fin_upsert(FIN_CONF[$source]['table'], FIN_CONF[$source]['cle'], array_values($lot)) as $k => $v) $n[$k] += $v;
        $lot = [];
    };
    db_begin();
    try {
        foreach ($gen as $brut) {
            $num++;
            $remplies = array_filter($brut, fn($c) => $c !== null && trim((string)$c) !== '');
            if ($entetes === null) {
                if (count($remplies) < 3) continue;          // titre au-dessus de l'en-tête
                $entetes = [];
                foreach ($brut as $i => $c) {
                    $k = fin_norm_entete((string)$c);
                    if ($k !== '' && !isset($entetes[$k])) $entetes[$k] = $i;
                }
                $source = fin_detecter_source(array_keys($entetes));
                if ($source === 'bons' && !fin_bons_pret())
                    throw new RuntimeException('Annexe de bons concessionnaire reconnue, mais la migration sql/migration_finance_04_bons_concessionnaire.sql n\'est pas passée.');
                if ($source === 'paiements' && !fin_paiements_pret())
                    throw new RuntimeException('Point caisse reconnu, mais la migration sql/migration_finance_05_point_caisse.sql n\'est pas passée.');
                if (!$source) throw new RuntimeException('Fichier non reconnu : ses colonnes ne correspondent à aucun export connu (Brique, CGI, X3, Caisse, point caisse, OptoPlate, annexe de bons concessionnaire).');
                continue;
            }
            if (!$remplies) continue;
            $nb++;
            $v = [];
            foreach ($entetes as $k => $i) $v[$k] = $brut[$i] ?? null;
            [$l, $err] = ('fin_map_' . $source)($v);
            if ($err) {
                $nb_rej++;
                if (count($rejets) < 20) $rejets[] = "Ligne $num : $err";
                continue;
            }
            if (isset($l['_alerte'])) {
                if (count($alertes) < 20) $alertes[] = "Ligne $num ({$l['vin']}) : {$l['_alerte']}";
                unset($l['_alerte']);
            }
            $cle = (string)$l[FIN_CONF[$source]['cle']];
            if (isset($lot[$cle]))          $lot[$cle] = fin_fusion($lot[$cle], $l);
            elseif (isset($vus[$cle]))      $tardifs[$cle] = isset($tardifs[$cle]) ? fin_fusion($tardifs[$cle], $l) : $l;
            else {
                $vus[$cle] = true;
                $lot[$cle] = $l;
                if (count($lot) >= FIN_IMPORT_LOT) $ecrire();
            }
        }
        if ($entetes === null) throw new RuntimeException('Fichier vide ou sans ligne d\'en-tête.');
        $ecrire();
        // Doublons de lignes déjà écrites : fusionnés (les champs vides ne
        // remplacent rien), comptés comme doublons.
        foreach (array_chunk(array_values($tardifs), FIN_IMPORT_LOT) as $t)
            fin_upsert(FIN_CONF[$source]['table'], FIN_CONF[$source]['cle'], $t, true);
        if ($source === 'x3') {
            db_query("UPDATE fin_src_x3 SET reconcilie_le = CURRENT_DATE
                      WHERE reconcilie_le IS NULL AND (code_rec IS NOT NULL OR COALESCE(montant_reconcilie, 0) > 0)");
        }
        $bilan = $n + [
            'source'   => $source,
            'libelle'  => FIN_SOURCES[$source],
            'lignes'   => $nb,
            'doublons' => $nb - $nb_rej - count($vus),
            'rejetees' => $nb_rej,
            'rejets'   => $rejets,
            'alertes'  => $alertes,
            'duree_ms' => (int)round((microtime(true) - $t0) * 1000),
        ];
        $bilan['import_id'] = fin_journaliser($source, mb_substr($nom, 0, 250), $bilan, $uid);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    return $bilan;
}

// ── API CIL ────────────────────────────────────────────────────

function fin_api_get(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 180,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_USERAGENT      => 'ERP-EMUCI',
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $corps = curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err   = curl_error($ch);
    curl_close($ch);
    if ($corps === false) throw new RuntimeException('API CIL injoignable : ' . $err);
    if ($code !== 200)   throw new RuntimeException("API CIL : réponse HTTP $code.");
    $d = json_decode($corps, true);
    if ($d === null && trim($corps) !== 'null') throw new RuntimeException('API CIL : réponse illisible.');
    if (!is_array($d)) return [];
    return array_is_list($d) ? $d : [$d];
}

// Paiements CIL de la période (date de paiement), par tranches de 31 jours.
function fin_sync_cil(string $du, string $au, ?int $uid): array {
    $t0 = microtime(true);
    $d1 = DateTime::createFromFormat('!Y-m-d', $du);
    $d2 = DateTime::createFromFormat('!Y-m-d', $au);
    if (!$d1 || !$d2) throw new RuntimeException('Période invalide.');
    if ($d2 < $d1) [$d1, $d2] = [$d2, $d1];
    if ($d1->diff($d2)->days > 92) throw new RuntimeException('Période trop longue : 92 jours au plus par synchronisation.');
    @set_time_limit(300);
    $lignes = []; $rejets = []; $nb_rej = 0; $nb = 0;
    for ($deb = clone $d1; $deb <= $d2; $deb->modify('+31 days')) {
        $fin = (clone $deb)->modify('+30 days');
        if ($fin > $d2) $fin = clone $d2;
        foreach (fin_api_get(sprintf(FIN_API_PERIODE, $deb->format('Ymd'), $fin->format('Ymd'))) as $x) {
            $nb++;
            [$l, $err] = fin_map_api_cil(is_array($x) ? $x : []);
            if ($err) { $nb_rej++; if (count($rejets) < 20) $rejets[] = $err; continue; }
            $lignes[$l['chrono']] = $l;
        }
    }
    db_begin();
    try {
        $n = fin_upsert('fin_src_cil', 'chrono', array_values($lignes));
        $bilan = $n + [
            'source' => 'api_cil', 'libelle' => FIN_SOURCES['api_cil'],
            'lignes' => $nb, 'doublons' => $nb - $nb_rej - count($lignes),
            'rejetees' => $nb_rej, 'rejets' => $rejets,
            'duree_ms' => (int)round((microtime(true) - $t0) * 1000),
        ];
        $bilan['import_id'] = fin_journaliser('api_cil', null, $bilan, $uid, $d1->format('Y-m-d'), $d2->format('Y-m-d'));
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    return $bilan;
}

// Un dossier CIL par son chrono (fiche dossier, « Actualiser depuis CIL »).
// Cette route ne renvoie pas le genre : celui déjà connu est gardé.
function fin_cil_par_chrono(string $chrono): ?array {
    $chrono = strtoupper(trim($chrono));
    if (!preg_match('/^[A-Z0-9.]{4,30}$/', $chrono)) throw new RuntimeException('Chrono invalide.');
    $data = fin_api_get(sprintf(FIN_API_CHRONO, rawurlencode($chrono)));
    if (!$data) return null;
    [$l, $err] = fin_map_api_cil($data[0]);
    if ($err) return null;
    if ($l['genre'] === null) $l['genre'] = db_fetch_value("SELECT genre FROM fin_src_cil WHERE chrono=?", [$l['chrono']]) ?: null;
    fin_upsert('fin_src_cil', 'chrono', [$l]);
    return $l;
}

function fin_derniere_sync(): ?string {
    return db_fetch_value("SELECT MAX(cree_le) FROM fin_imports WHERE source='api_cil'") ?: null;
}

// Paiements CIL récents : depuis le dernier paiement connu (deux jours de
// recouvrement), 90 jours au plus ; un trou plus long se charge depuis
// l'écran Imports (historique). Tâche planifiée et, en secours, écran de suivi.
function fin_sync_recente(?int $uid): array {
    $max = db_fetch_value("SELECT MAX(date_paiement) FROM fin_src_cil");
    $du  = $max ? date('Y-m-d', strtotime($max . ' -2 days')) : date('Y-m-d', strtotime('-30 days'));
    if ($du < date('Y-m-d', strtotime('-90 days'))) $du = date('Y-m-d', strtotime('-90 days'));
    if ($du > date('Y-m-d')) $du = date('Y-m-d');
    return fin_sync_cil($du, date('Y-m-d'), $uid) + ['du' => $du];
}

// ── API Reimmat ────────────────────────────────────────────────

// Interroge l'API Reimmat pour ces VIN, FIN_REIMAT_SIMULTANES à la fois.
// resultats : VIN → ['chrono', 'date'] si un dossier payé est trouvé, false
// s'il n'y en a pas ; un VIN en erreur (réseau, réponse inattendue) n'y
// figure pas et sera redemandé. Après 20 erreurs sans aucune réponse valable,
// l'API est jugée injoignable : on s'arrête là.
function fin_api_reimat(array $vins, int $simultanes = FIN_REIMAT_SIMULTANES): array {
    $file = array_values(array_unique(array_filter(array_map(fn($v) => strtoupper(trim((string)$v)), $vins),
        fn($v) => preg_match('/^[A-Z0-9]{5,25}$/', $v))));
    $res = []; $erreurs = 0; $derniere = null; $i = 0; $actifs = []; $stop = false;
    $mh = curl_multi_init();
    $lancer = function () use (&$i, &$actifs, $file, $mh): void {
        $vin = $file[$i++];
        $ch = curl_init(sprintf(FIN_API_REIMAT, rawurlencode($vin)));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,      // réponse en 0,5 s ; au-delà, appel bloqué
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT      => 'ERP-EMUCI',
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        curl_multi_add_handle($mh, $ch);
        $actifs[spl_object_id($ch)] = $vin;
    };
    while ($i < count($file) && count($actifs) < max(1, $simultanes)) $lancer();
    while ($actifs) {
        curl_multi_exec($mh, $en_cours);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $vin = $actifs[spl_object_id($ch)];
            unset($actifs[spl_object_id($ch)]);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $d = json_decode((string)curl_multi_getcontent($ch), true);
            $chrono = is_array($d) ? strtoupper(trim((string)($d['data']['num_chrono'] ?? ''))) : '';
            if ($code === 200 && ($d['status'] ?? '') === 'SUCCESS' && preg_match('/^[A-Z0-9.\/-]{4,30}$/', $chrono)) {
                $date = (string)($d['data']['date_paiement'] ?? '');
                $res[$vin] = ['chrono' => $chrono, 'date' => strtotime($date) ? date('Y-m-d H:i:s', strtotime($date)) : null];
            } elseif ($code === 404 && is_array($d) && ($d['status'] ?? '') === 'NOT_FOUND') {
                $res[$vin] = false;
            } else {
                $erreurs++;
                $derniere = $info['result'] !== CURLE_OK ? 'API Reimmat injoignable : ' . curl_error($ch)
                          : "API Reimmat : réponse HTTP $code inattendue.";
                if ($erreurs >= 20 && !$res) $stop = true;
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if (!$stop && $i < count($file)) $lancer();
        }
        if ($actifs) curl_multi_select($mh, 1.0);
    }
    curl_multi_close($mh);
    return ['resultats' => $res, 'erreurs' => $erreurs, 'derniere_erreur' => $derniere,
            'non_interroges' => count($file) - $i];
}

// Rattache les chronos Reimmat aux dossiers Reimmat de la table $t
// (fin_dossiers, ou fin_t_new pendant le recalcul) : chaque dossier reçoit le
// dernier paiement de son véhicule antérieur à sa réception (tolérance
// FIN_REIMAT_TOLERANCE_JOURS) ; un même paiement va au premier dossier reçu
// après lui. $vins : seulement les dossiers de ces véhicules.
function fin_reimat_rattacher(string $t, ?array $vins = null): int {
    $tol = (int)FIN_REIMAT_TOLERANCE_JOURS;
    return db_query("UPDATE $t d SET chrono_reimmat = m.num_chrono, date_paiement_reimmat = m.date_paiement
        FROM (SELECT DISTINCT ON (c.num_chrono) c.cle, c.num_chrono, c.date_paiement
              FROM (SELECT DISTINCT ON (x.cle) x.cle, x.date_reception, r.num_chrono, r.date_paiement
                    FROM $t x JOIN fin_src_reimat r ON r.vin = x.vin
                    WHERE x.canal = 'REIMMAT'" . ($vins !== null ? " AND x.vin = ANY (?::text[])" : '') . "
                      AND (x.date_reception IS NULL OR r.date_paiement IS NULL
                           OR r.date_paiement::date <= x.date_reception::date + $tol)
                    ORDER BY x.cle, r.date_paiement DESC NULLS LAST) c
              ORDER BY c.num_chrono, c.date_reception NULLS LAST, c.cle) m
        WHERE m.cle = d.cle
          AND (d.chrono_reimmat, d.date_paiement_reimmat) IS DISTINCT FROM (m.num_chrono, m.date_paiement)",
        $vins !== null ? [fin_pg_liste($vins)] : [])->rowCount();
}

// Enregistre les réponses de l'API (chronos, VIN interrogés) et rattache les
// chronos aux dossiers de ces véhicules.
function fin_reimat_enregistrer(array $resultats): array {
    $lignes = [];
    foreach ($resultats as $vin => $r) if ($r) $lignes[$r['chrono']] = ['num_chrono' => $r['chrono'], 'vin' => (string)$vin, 'date_paiement' => $r['date']];
    $n = fin_upsert('fin_src_reimat', 'num_chrono', array_values($lignes));
    foreach (array_chunk(array_keys($resultats), 2000) as $lot) {
        $ph = []; $pr = [];
        foreach ($lot as $vin) { $ph[] = '(?, ?, CURRENT_TIMESTAMP)'; array_push($pr, (string)$vin, $resultats[$vin] ? 't' : 'f'); }
        db_query("INSERT INTO fin_reimat_interrogations (vin, trouve, interroge_le) VALUES " . implode(', ', $ph) . "
                  ON CONFLICT (vin) DO UPDATE SET trouve = EXCLUDED.trouve, interroge_le = EXCLUDED.interroge_le", $pr);
    }
    $n['rattaches'] = $resultats ? fin_reimat_rattacher('fin_dossiers', array_map('strval', array_keys($resultats))) : 0;
    $n['trouves'] = count($lignes);
    $n['inconnus'] = count(array_filter($resultats, fn($r) => $r === false));
    return $n;
}

// VIN des dossiers Reimmat encore sans chrono, reçus depuis FIN_REIMAT_DEPUIS,
// à interroger : jamais interrogés, reçus depuis la dernière interrogation, ou récents (30 jours :
// redemandés une fois par jour, le paiement pouvant être enregistré en
// retard). Les plus récents d'abord.
function fin_reimat_a_interroger_sql(): string {
    return "FROM fin_dossiers d LEFT JOIN fin_reimat_interrogations q ON q.vin = d.vin
        WHERE d.canal = 'REIMMAT' AND d.chrono_reimmat IS NULL AND d.vin ~ '^[A-Z0-9]{5,25}$'
          AND COALESCE(d.date_reception::date, d.date_ref) >= DATE '" . FIN_REIMAT_DEPUIS . "'
          AND (q.vin IS NULL OR q.interroge_le < d.date_reception
               OR (q.interroge_le < CURRENT_TIMESTAMP - interval '1 day' AND d.date_ref >= CURRENT_DATE - 30))";
}

// Un lot de VIN Reimmat (tâche planifiée). Inscrit au journal des imports.
function fin_sync_reimat(?int $uid, int $max = FIN_REIMAT_PAR_PASSAGE): array {
    $t0 = microtime(true);
    @set_time_limit(0);
    $vins = array_column(db_fetch_all("SELECT d.vin " . fin_reimat_a_interroger_sql() . "
        GROUP BY d.vin ORDER BY MAX(COALESCE(d.date_reception::date, d.date_ref)) DESC NULLS LAST, d.vin LIMIT " . max(1, $max)), 'vin');
    $api = $vins ? fin_api_reimat($vins) : ['resultats' => [], 'erreurs' => 0, 'derniere_erreur' => null, 'non_interroges' => 0];
    if ($vins && !$api['resultats'] && $api['erreurs']) throw new RuntimeException($api['derniere_erreur']);
    db_begin();
    try {
        $n = fin_reimat_enregistrer($api['resultats']);
        $bilan = [
            'source' => 'api_reimat', 'libelle' => FIN_SOURCES['api_reimat'],
            'lignes' => count($api['resultats']) + $api['erreurs'],
            'ajoutees' => $n['ajoutees'], 'maj' => $n['maj'],
            'inchangees' => count($api['resultats']) - $n['ajoutees'] - $n['maj'],
            'rejetees' => $api['erreurs'], 'rejets' => $api['erreurs'] ? [$api['derniere_erreur']] : [],
            'duree_ms' => (int)round((microtime(true) - $t0) * 1000),
            'trouves' => $n['trouves'], 'inconnus' => $n['inconnus'], 'rattaches' => $n['rattaches'],
        ];
        if ($vins) $bilan['import_id'] = fin_journaliser('api_reimat', null, $bilan, $uid);
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    $bilan['restants'] = (int)db_fetch_value("SELECT COUNT(DISTINCT d.vin) " . fin_reimat_a_interroger_sql());
    return $bilan;
}

// Un dossier Reimmat (fiche, « Actualiser depuis l'API Reimmat »).
function fin_reimat_par_vin(string $vin): ?array {
    $api = fin_api_reimat([$vin]);
    if (!$api['resultats']) throw new RuntimeException($api['derniere_erreur'] ?? 'VIN invalide.');
    db_begin();
    try { fin_reimat_enregistrer($api['resultats']); db_commit(); }
    catch (Throwable $e) { db_rollback(); throw $e; }
    return reset($api['resultats']) ?: null;
}

// Avancement de l'historique Reimmat (écran Imports).
function fin_reimat_avancement(): array {
    return db_fetch_one("SELECT COUNT(*) AS dossiers, COUNT(chrono_reimmat) AS avec_chrono,
            COUNT(*) FILTER (WHERE chrono_reimmat IS NULL AND EXISTS (SELECT 1 FROM fin_reimat_interrogations q WHERE q.vin = d.vin)) AS interroges_sans
        FROM fin_dossiers d WHERE canal = 'REIMMAT'") + ['restants' => (int)db_fetch_value("SELECT COUNT(DISTINCT d.vin) " . fin_reimat_a_interroger_sql())];
}

// ── Consolidation ──────────────────────────────────────────────

// Tableau PHP → tableau PostgreSQL littéral (paramètre « ?::text[] »), vide compris.
function fin_pg_liste(array $v): string {
    return fin_pg_tableau($v) ?? '{}';
}

// Plaque (n° de consommable) ou immatriculation → VIN, toutes lignes
// confondues ; l'appelant ne garde que les clés d'un seul véhicule.
function fin_pv_sql(bool $opto): string {
    return "SELECT 'P:' || upper(trim(num_consommable)) AS k, vin FROM fin_src_pose
             WHERE vin IS NOT NULL AND COALESCE(trim(num_consommable), '') <> ''
            UNION ALL SELECT 'I:' || immat, vin FROM fin_src_pose WHERE vin IS NOT NULL AND immat IS NOT NULL
            UNION ALL SELECT 'I:' || immat, vin FROM fin_src_cgi WHERE vin IS NOT NULL AND immat IS NOT NULL
            UNION ALL SELECT 'I:' || immat, vin FROM fin_src_brique WHERE vin IS NOT NULL AND immat IS NOT NULL"
        . ($opto ? "
            UNION ALL SELECT 'P:' || upper(trim(num_consommable)), upper(trim(vin)) FROM import_optoplate
             WHERE COALESCE(trim(vin), '') <> '' AND COALESCE(trim(num_consommable), '') <> ''
            UNION ALL SELECT 'I:' || upper(trim(immatriculation)), upper(trim(vin)) FROM import_optoplate
             WHERE COALESCE(trim(vin), '') <> '' AND COALESCE(trim(immatriculation), '') <> ''" : '');
}

// Tables sources et, pour chacune, la condition « ligne du périmètre » :
// chrono normalisé, NSIIV, VIN, plaque ou immatriculation dans les ensembles
// donnés. Renvoie [source => [table, condition SQL, paramètres]].
function fin_perimetre_sources(array $e, bool $opto): array {
    $chn = "regexp_replace(upper(replace(chrono, '/', '-')), '[^A-Z0-9-]', '', 'g')";   // = clé du chrono s'il est valide
    $cols = [
        'cil'    => ['fin_src_cil',    ['chronos' => $chn, 'vins' => 'vin']],
        'brique' => ['fin_src_brique', ['chronos' => $chn, 'nsiivs' => 'nsiiv', 'vins' => 'vin']],
        'cgi'    => ['fin_src_cgi',    ['chronos' => $chn, 'nsiivs' => 'nsiiv', 'vins' => 'vin']],
        'x3'     => ['fin_src_x3',     ['chronos' => $chn, 'nsiivs' => 'nsiiv', 'vins' => 'vin']],
        'caisse' => ['fin_src_caisse', ['chronos' => $chn, 'vins' => 'vin']],
        'pose'   => ['fin_src_pose',   ['nsiivs' => 'nsiiv', 'vins' => 'vin', 'plaques' => 'upper(trim(num_consommable))', 'immats' => 'immat']],
    ];
    if (fin_bons_pret()) $cols['bons'] = ['fin_src_bons', ['vins' => 'vin']];
    if (fin_paiements_pret()) $cols['paiements'] = ['fin_src_paiements', ['chronos' => $chn, 'vins' => 'vin']];
    if ($opto) $cols['optoplate'] = ['import_optoplate', ['nsiivs' => 'numero_dossier', 'vins' => 'upper(trim(vin))',
        'plaques' => 'upper(trim(num_consommable))', 'immats' => 'upper(trim(immatriculation))']];
    $r = [];
    foreach ($cols as $s => [$table, $exprs]) {
        $ou = []; $prm = [];
        foreach ($exprs as $ens => $x) if (!empty($e[$ens])) { $ou[] = "$x = ANY (?::text[])"; $prm[] = fin_pg_liste($e[$ens]); }
        $r[$s] = [$table, $ou ? implode(' OR ', $ou) : 'false', $prm];
    }
    return $r;
}

// Périmètre d'un recalcul partiel : de proche en proche, toutes les lignes
// sources qui partagent un chrono, un NSIIV ou un VIN avec celles du départ
// (plus les poses reliées par plaque ou immatriculation, et le véhicule
// qu'elles désignent). Le recalcul de ces seules lignes donne les mêmes
// dossiers que le recalcul complet : chaque rattachement (NSIIV → dossier,
// VIN → dossier le plus récent…) ne dépend que de lignes du périmètre.
// null : périmètre trop grand (FIN_PERIMETRE_MAX), recalcul complet.
function fin_perimetre(array $chronos, array $nsiivs, array $vins): ?array {
    $opto = (bool)db_fetch_value("SELECT to_regclass('public.import_optoplate') IS NOT NULL");
    $ck = fin_chrono_cle_sql('chrono');
    $attr = [   // chrono (clé), NSIIV, VIN, plaque, immatriculation de chaque ligne
        'cil'       => [$ck, null, 'vin', null, null],
        'brique'    => [$ck, 'nsiiv', 'vin', null, 'immat'],
        'cgi'       => [$ck, 'nsiiv', 'vin', null, 'immat'],
        'x3'        => [$ck, 'nsiiv', 'vin', null, null],
        'caisse'    => [$ck, null, 'vin', null, null],
        'pose'      => [null, 'nsiiv', 'vin', 'upper(trim(num_consommable))', 'immat'],
        'bons'      => [null, null, 'vin', null, null],
        'paiements' => [$ck, null, 'vin', null, null],
        'optoplate' => [null, 'numero_dossier', "NULLIF(upper(trim(vin)), '')", 'upper(trim(num_consommable))', 'upper(trim(immatriculation))'],
    ];
    $ens = ['chronos', 'nsiivs', 'vins', 'plaques', 'immats'];
    $p = array_fill_keys($ens, []);
    $nouv = ['chronos' => array_map(fn($c) => fin_chrono_partage($c) ? null : fin_chrono_norm($c), $chronos),
             'nsiivs' => $nsiivs, 'vins' => $vins];
    for ($tour = 0; $tour < 12; $tour++) {
        $delta = []; $taille = 0;
        foreach ($nouv as $e => $vals) foreach ($vals as $v) {
            if ($v === null || trim((string)$v) === '' || isset($p[$e][$v])) continue;
            $p[$e][$v] = true; $delta[$e][] = (string)$v;
        }
        if (!$delta) return array_map(fn($x) => array_map('strval', array_keys($x)), $p);
        foreach ($p as $x) $taille += count($x);
        if ($taille > FIN_PERIMETRE_MAX) return null;
        $sql = []; $prm = [];
        foreach (fin_perimetre_sources($delta, $opto) as $s => [$table, $cond, $pr]) {
            if ($cond === 'false') continue;
            $c = array_map(fn($x) => $x === null ? 'NULL::text' : "($x)::text", $attr[$s]);
            $sql[] = "SELECT $c[0] AS k, $c[1] AS n, $c[2] AS v, $c[3] AS pl, $c[4] AS im FROM $table WHERE $cond";
            array_push($prm, ...$pr);
        }
        $nouv = array_fill_keys($ens, []);
        if ($sql) foreach (db_fetch_all(implode("\nUNION ", $sql), $prm) as $r) {
            $nouv['chronos'][] = $r['k']; $nouv['nsiivs'][] = $r['n']; $nouv['vins'][] = $r['v'];
            $nouv['plaques'][] = $r['pl']; $nouv['immats'][] = $r['im'];
        }
        // Pose rattachée par plaque ou immatriculation : au véhicule que la
        // clé désigne, s'il est seul à la porter.
        $cles = array_merge(array_map(fn($x) => "P:$x", $delta['plaques'] ?? []), array_map(fn($x) => "I:$x", $delta['immats'] ?? []));
        if ($cles) foreach (db_fetch_all("SELECT MIN(vin) AS vin FROM (" . fin_pv_sql($opto) . ") pi
                WHERE k = ANY (?::text[]) GROUP BY k HAVING COUNT(DISTINCT vin) = 1", [fin_pg_liste($cles)]) as $r)
            $nouv['vins'][] = $r['vin'];
    }
    return null;
}

// Reconstruit fin_dossiers à partir des tables sources. Un dossier par
// demande : clé = chrono (sinon NSIIV, sinon VIN) ; pour chaque source, la
// ligne la plus récente du dossier.
// $p (fin_perimetre) : recalcul des seuls dossiers du périmètre, en quelques
// secondes au lieu de plusieurs minutes (fiche du dossier).
function fin_consolider(?array $p = null): array {
    $t0 = microtime(true);
    $opto = (bool)db_fetch_value("SELECT to_regclass('public.import_optoplate') IS NOT NULL");
    $delai = (int)FIN_DELAI_RECEPTION_JOURS;
    db_begin();
    try {
        // Un seul recalcul à la fois (tâche planifiée, imports, fiche) : deux
        // recalculs simultanés se disputeraient les mêmes lignes, et le plus
        // lent réécrirait un état plus ancien. Verrou relâché avec la transaction.
        if (!(int)db_fetch_value("SELECT CASE WHEN pg_try_advisory_xact_lock(hashtext('fin_consolider')) THEN 1 ELSE 0 END"))
            throw new FinRecalculEnCours('Un recalcul du suivi est déjà en cours. Réessayez dans quelques minutes.');
        // Recalcul partiel : les lignes du périmètre, copiées en tables
        // temporaires, remplacent les tables sources.
        $sources = fin_perimetre_sources($p ?? [], $opto);
        $src = fn(string $s): string => $p ? "fin_p_$s" : $sources[$s][0];
        // Compilation JIT : près de 5 s pour une requête qui ne traite ici que
        // quelques lignes (le coût estimé, sans statistiques, la déclenche).
        if ($p) db_query("SET LOCAL jit = off");
        if ($p) foreach ($sources as $s => [$table, $cond, $pr])
            db_query("CREATE TEMP TABLE fin_p_$s ON COMMIT DROP AS SELECT * FROM $table WHERE $cond", $pr);
        // Un dossier = une demande = un chrono. Un chrono ne désigne qu'un
        // véhicule ; un même véhicule revient sous un nouveau chrono à chaque
        // nouvelle demande (rachat, réimmatriculation…) : le VIN ne sert de clé
        // qu'aux lignes sans chrono ni NSIIV. Sans chrono, la clé est le NSIIV.
        // Référence DGTTC (plusieurs véhicules) : pas une clé, voir fin_chrono_cle_sql.
        $ch = fn(string $e): string => fin_chrono_sql($e);
        $ck = fn(string $e): string => fin_chrono_cle_sql($e);
        // Clé VIN préfixée « V: » : un n° de châssis court (« 992539 ») ne doit
        // pas se confondre avec un chrono numérique (le NSIIV, avec son point,
        // ne ressemble ni à l'un ni à l'autre).
        $kv = fn(string $e): string => "('V:' || $e)";
        // NSIIV → dossier, connu par les sources qui portent les deux.
        db_query("CREATE TEMP TABLE fin_t_nk ON COMMIT DROP AS
            SELECT DISTINCT ON (nsiiv) nsiiv, cle FROM (
                SELECT nsiiv, " . $ck('chrono') . " AS cle, 1 AS prio FROM " . $src('brique') . " WHERE nsiiv IS NOT NULL
                UNION ALL SELECT nsiiv, " . $ck('chrono') . ", 2 FROM " . $src('cgi') . " WHERE nsiiv IS NOT NULL AND NOT supprime
                UNION ALL SELECT nsiiv, " . $ck('chrono') . ", 3 FROM " . $src('x3') . " WHERE nsiiv IS NOT NULL
            ) m WHERE cle IS NOT NULL ORDER BY nsiiv, prio");
        db_query("CREATE INDEX ON fin_t_nk (nsiiv)");
        $nk = fn(string $e): string => "(SELECT cle FROM fin_t_nk WHERE nsiiv = $e)";

        // Sources qui ouvrent un dossier : API CIL, Brique, CGI.
        // Demande CGI supprimée (puis souvent ressaisie, VIN corrigé, sous un
        // nouveau NSIIV) : la ligne Brique de l'ancien NSIIV est périmée, son
        // VIN n'est pas retenu.
        db_query("CREATE TEMP TABLE fin_t_nsup ON COMMIT DROP AS
            SELECT nsiiv FROM " . $src('cgi') . " WHERE nsiiv IS NOT NULL GROUP BY nsiiv HAVING bool_and(supprime)");
        db_query("CREATE INDEX ON fin_t_nsup (nsiiv)");
        db_query("CREATE TEMP TABLE fin_t_kbri ON COMMIT DROP AS
            SELECT COALESCE(" . $ck('s.chrono') . ", " . $nk('s.nsiiv') . ", s.nsiiv, " . $kv('s.vin') . ") AS cle,
                   EXISTS (SELECT 1 FROM fin_t_nsup n WHERE n.nsiiv = s.nsiiv) AS perime, s.* FROM " . $src('brique') . " s");
        db_query("CREATE TEMP TABLE fin_t_kcgi ON COMMIT DROP AS
            SELECT COALESCE(" . $ck('s.chrono') . ", " . $nk('s.nsiiv') . ", s.nsiiv, " . $kv('s.vin') . ") AS cle, s.* FROM " . $src('cgi') . " s WHERE NOT s.supprime");
        // Paiement CIL sans chrono utilisable : dossier le plus récent du
        // véhicule chez Brique / CGI, plutôt qu'un dossier à part.
        db_query("CREATE TEMP TABLE fin_t_vk0 ON COMMIT DROP AS
            SELECT DISTINCT ON (vin) vin, cle FROM (SELECT vin, cle, date_creation FROM fin_t_kbri
                UNION ALL SELECT vin, cle, date_creation FROM fin_t_kcgi) v
            WHERE vin IS NOT NULL AND cle IS NOT NULL ORDER BY vin, date_creation DESC NULLS LAST, cle DESC");
        db_query("CREATE INDEX ON fin_t_vk0 (vin)");
        db_query("CREATE TEMP TABLE fin_t_kcil ON COMMIT DROP AS
            SELECT COALESCE(" . $ck('s.chrono') . ", (SELECT cle FROM fin_t_vk0 WHERE vin = s.vin), " . $kv('s.vin') . ") AS cle, s.*
            FROM " . $src('cil') . " s");
        // VIN → dossier, pour les lignes qui n'ont que le VIN : le dossier le
        // plus récent du véhicule ; pour un bon concessionnaire, le dossier
        // ouvert par le concessionnaire (chrono « …CN… » ou client CIL
        // concessionnaire), sinon le premier du véhicule.
        $cn = "~ '^[A-Z]{3}[0-9]{2}CN'";
        db_query("CREATE TEMP TABLE fin_t_vl ON COMMIT DROP AS
            SELECT vin, cle, d, conc FROM (
                SELECT vin, cle, COALESCE(date_paiement, date_ouverture::date)::timestamp AS d,
                       (COALESCE(type_client, '') = 'CONCESSIONNAIRE' OR cle $cn) AS conc FROM fin_t_kcil
                UNION ALL SELECT vin, cle, date_creation, cle $cn FROM fin_t_kbri
                UNION ALL SELECT vin, cle, date_creation, cle $cn FROM fin_t_kcgi
            ) v WHERE vin IS NOT NULL AND cle IS NOT NULL");
        db_query("CREATE TEMP TABLE fin_t_vk ON COMMIT DROP AS
            SELECT DISTINCT ON (vin) vin, cle FROM fin_t_vl ORDER BY vin, d DESC NULLS LAST, cle DESC");
        db_query("CREATE TEMP TABLE fin_t_bk ON COMMIT DROP AS
            SELECT DISTINCT ON (vin) vin, cle FROM fin_t_vl ORDER BY vin, conc DESC, d NULLS LAST, cle");
        db_query("CREATE INDEX ON fin_t_vk (vin)");
        db_query("CREATE INDEX ON fin_t_bk (vin)");
        $vk = fn(string $e): string => "(SELECT cle FROM fin_t_vk WHERE vin = $e)";
        $bk = fn(string $e): string => "(SELECT cle FROM fin_t_bk WHERE vin = $e)";
        // Plaque (n° de consommable) ou immatriculation → VIN, s'ils ne
        // désignent qu'un seul véhicule : rattache au dossier posé les lignes
        // OptoPlate connues seulement par un NSIIV sans correspondance.
        // Recalcul partiel : « un seul véhicule » vérifié sur toutes les lignes,
        // pour les seules clés du périmètre.
        $cles_pv = $p ? array_merge(array_map(fn($x) => "P:$x", $p['plaques']), array_map(fn($x) => "I:$x", $p['immats'])) : [];
        db_query("CREATE TEMP TABLE fin_t_pv ON COMMIT DROP AS
            SELECT k, MIN(vin) AS vin FROM (" . fin_pv_sql($opto) . ") pi"
            . ($p ? " WHERE k = ANY (?::text[])" : '') . " GROUP BY k HAVING COUNT(DISTINCT vin) = 1",
            $p ? [fin_pg_liste($cles_pv)] : []);
        db_query("CREATE INDEX ON fin_t_pv (k)");
        $pv = fn(string $e): string => $vk("(SELECT vin FROM fin_t_pv WHERE k = $e)");

        // Autres sources : chrono, sinon NSIIV, sinon VIN.
        db_query("CREATE TEMP TABLE fin_t_kx3 ON COMMIT DROP AS
            SELECT COALESCE(" . $ck('s.chrono') . ", " . $nk('s.nsiiv') . ", " . $vk('s.vin') . ", s.nsiiv, " . $kv('s.vin') . ") AS cle, s.* FROM " . $src('x3') . " s");
        db_query("CREATE TEMP TABLE fin_t_kcai ON COMMIT DROP AS
            SELECT COALESCE(" . $ck('s.chrono') . ",
                            CASE WHEN COALESCE(s.n_bon, '') <> '' OR COALESCE(s.statut, '') = 'FACTURE_BON' THEN " . $bk('s.vin') . " END,
                            " . $vk('s.vin') . ", " . $kv('s.vin') . ") AS cle, s.* FROM " . $src('caisse') . " s");
        db_query("CREATE TEMP TABLE fin_t_kpos ON COMMIT DROP AS
            SELECT COALESCE(" . $nk('s.nsiiv') . ", " . $vk('s.vin') . ", " . $pv("'P:' || upper(trim(s.num_consommable))") . ",
                            " . $pv("'I:' || s.immat") . ", s.nsiiv, " . $kv('s.vin') . ") AS cle,
                   s.vin, s.date_installation, s.position, s.num_consommable, s.immat, s.nsiiv, s.site
            FROM " . $src('pose') . " s WHERE COALESCE(s.statut_plaque, 'in_use') = 'in_use'"
            . ($opto ? "
            UNION ALL
            SELECT COALESCE(" . $nk('o.numero_dossier') . ", " . $vk("NULLIF(upper(trim(o.vin)), '')") . ",
                            " . $pv("'P:' || upper(trim(o.num_consommable))") . ", " . $pv("'I:' || upper(trim(o.immatriculation))") . ",
                            o.numero_dossier, " . $kv("NULLIF(upper(trim(o.vin)), '')") . "),
                   NULLIF(upper(trim(o.vin)), ''), o.date_installation, lower(o.position), o.num_consommable, upper(o.immatriculation),
                   o.numero_dossier, o.site_nom_emuci
            FROM " . $src('optoplate') . " o WHERE o.statut_plaque = 'in_use'" : ''));

        db_query("CREATE TEMP TABLE fin_t_cil ON COMMIT DROP AS
            SELECT DISTINCT ON (cle) * FROM fin_t_kcil WHERE cle IS NOT NULL ORDER BY cle, date_paiement DESC NULLS LAST");
        db_query("CREATE TEMP TABLE fin_t_bri ON COMMIT DROP AS
            SELECT DISTINCT ON (cle) * FROM (
                SELECT y.*, MIN(y.date_creation) OVER (PARTITION BY y.cle) AS premiere_creation FROM fin_t_kbri y WHERE y.cle IS NOT NULL) x
            ORDER BY cle, perime, date_maj DESC NULLS LAST, id_brique DESC");
        db_query("CREATE TEMP TABLE fin_t_cgi ON COMMIT DROP AS
            SELECT DISTINCT ON (cle) * FROM fin_t_kcgi WHERE cle IS NOT NULL ORDER BY cle, date_creation DESC NULLS LAST");
        db_query("CREATE TEMP TABLE fin_t_x3 ON COMMIT DROP AS
            SELECT DISTINCT ON (cle) * FROM fin_t_kx3 WHERE cle IS NOT NULL
            ORDER BY cle, (code_rec IS NOT NULL OR COALESCE(montant_reconcilie, 0) > 0) DESC, date_pose DESC NULLS LAST");
        db_query("CREATE TEMP TABLE fin_t_cai ON COMMIT DROP AS
            SELECT DISTINCT ON (cle) * FROM fin_t_kcai WHERE cle IS NOT NULL ORDER BY cle, date_maj DESC NULLS LAST, id_caisse DESC");
        // Bons concessionnaire : table vide tant que la migration 04 n'est pas passée.
        $bons = fin_bons_pret();
        db_query($bons ? "CREATE TEMP TABLE fin_t_bon ON COMMIT DROP AS
            SELECT DISTINCT ON (cle) * FROM (SELECT COALESCE(" . $bk('s.vin') . ", " . $kv('s.vin') . ") AS cle, s.* FROM " . $src('bons') . " s) x ORDER BY cle, date_bon DESC NULLS LAST"
            : "CREATE TEMP TABLE fin_t_bon (cle varchar(40), vin varchar(40), n_bon varchar(60), date_bon date, montant numeric(14,2),
                concessionnaire varchar(120), genre varchar(60), date_reception date) ON COMMIT DROP");
        // Point caisse : paiements additionnés par dossier (vide sans la migration 05).
        $pai = fin_paiements_pret();
        db_query($pai ? "CREATE TEMP TABLE fin_t_kpai ON COMMIT DROP AS
            SELECT COALESCE(" . $ck('s.chrono') . ", " . $vk('s.vin') . ", " . $kv('s.vin') . ") AS cle, s.* FROM " . $src('paiements') . " s"
            : "CREATE TEMP TABLE fin_t_kpai (cle varchar(40), vin varchar(40), montant numeric(14,2), date_paiement date,
                client varchar(250), chrono varchar(30)) ON COMMIT DROP");
        db_query("CREATE TEMP TABLE fin_t_pai ON COMMIT DROP AS
            SELECT cle, SUM(montant) AS montant, MAX(date_paiement) AS date_paiement, MAX(client) AS client, MAX(chrono) AS chrono,
                   MAX(vin) AS vin
            FROM fin_t_kpai WHERE cle IS NOT NULL GROUP BY cle");
        db_query("CREATE TEMP TABLE fin_t_pos ON COMMIT DROP AS
            SELECT cle, MIN(date_installation) AS date_installation,
                   MAX(num_consommable) FILTER (WHERE position IN ('front', 'avant')) AS avant,
                   MAX(num_consommable) FILTER (WHERE position IN ('rear', 'arriere', 'arrière')) AS arriere,
                   MAX(immat) AS immat, MAX(nsiiv) AS nsiiv, MAX(vin) AS vin,
                   (array_agg(site ORDER BY date_installation DESC NULLS LAST) FILTER (WHERE COALESCE(site, '') <> ''))[1] AS site_pose
            FROM fin_t_kpos WHERE cle IS NOT NULL GROUP BY cle");

        // Résultat calculé à part (table temporaire, hors journal), puis seuls
        // les dossiers qui ont changé sont réécrits : réécrire les 200 000
        // lignes à chaque import gonflerait la base (Neon) pour rien.
        $cols = ['cle', 'vin', 'chrono', 'nsiiv', 'immat', 'canal', 'type_dossier', 'type_dossier_cil', 'genre', 'centre', 'client', 'type_client',
            'date_ouverture', 'date_paiement', 'mode_paiement', 'numero_recu', 'pdf_recu', 'mt_plaques', 'mt_secupose', 'montant_dossier',
            'date_reception', 'statut_brique', 'motif_rejet', 'date_enrolement', 'etat_cgi',
            'code_rec', 'n_facture', 'montant_reconcilie', 'montant_ht', 'montant_ttc', 'date_reconciliation', 'caisse_statut', 'n_bon',
            'date_installation', 'date_pose', 'plaque_avant', 'plaque_arriere', 'source_pose', 'montant_attendu', 'ecart',
            'est_ouvert', 'est_recu', 'est_reconcilie', 'est_pose', 'paye_par_bon', 'etape',
            'a_ouvert_non_recu', 'a_pose_non_reconcilie', 'a_ecart', 'a_recu_sans_paiement', 'a_rejet', 'a_pose_sans_dossier',
            'date_ref', 'maj_le'];
        $services = fin_services_pret();
        if ($services) array_push($cols, 'site', 'site_ids', 'formule_id', 'montant_variable', 'formule_attente');
        $date_immat = fin_date_immat_pret();
        if ($date_immat) $cols[] = 'date_immatriculation';
        if ($bons) array_push($cols, 'date_bon', 'montant_bon', 'a_ecart_bon');
        if ($pai) array_push($cols, 'montant_caisse', 'date_paiement_caisse', 'montant_paye', 'reste_a_payer', 'a_reliquat');
        $tp = fin_trop_percu_pret();
        if ($tp) array_push($cols, 'montant_cil_presume', 'trop_percu', 'a_trop_percu');
        $vd = fin_vin_divergent_pret();
        if ($vd) array_push($cols, 'vins_autres', 'a_vin_divergent');   // calculés plus bas
        $rm = fin_reimat_pret();
        if ($rm) array_push($cols, 'chrono_reimmat', 'date_paiement_reimmat');   // rattachés plus bas
        // Ancien prix CIL présumé et trop-perçu : ne concernent que les dossiers
        // payés en caisse, recalculés après coup sur ces seules lignes (plus bas).
        $paye = 'z.montant_paye';
        // Formules : services fixes additionnés par catégorie (prix manquant pour
        // un service = montant inconnu) ; un service variable (reliquat) accepte
        // le complément réconcilié au-delà. Une formule par site l'emporte sur une
        // formule par dossier, puis la plus précise (canal, type, catégorie).
        if ($services) {
            db_query("CREATE TEMP TABLE fin_t_form ON COMMIT DROP AS
                SELECT f.id, f.mode, f.site_ids, f.canaux, f.types, f.categories,
                       (CASE WHEN f.mode = 'site' THEN 8 ELSE 0 END + CASE WHEN f.canaux IS NOT NULL THEN 4 ELSE 0 END
                        + CASE WHEN f.types IS NOT NULL THEN 2 ELSE 0 END + CASE WHEN f.categories IS NOT NULL THEN 1 ELSE 0 END) AS prec,
                       COALESCE(bool_or(s.variable), false) AS variable
                FROM fin_formules f
                LEFT JOIN fin_formule_services fs ON fs.formule_id = f.id
                LEFT JOIN fin_services s ON s.id = fs.service_id AND s.actif
                WHERE f.actif GROUP BY f.id");
            db_query("CREATE TEMP TABLE fin_t_form_prix ON COMMIT DROP AS
                SELECT fs.formule_id, c.cat,
                       CASE WHEN COUNT(*) FILTER (WHERE NOT s.variable AND p.montant_ttc IS NULL) = 0
                            THEN COALESCE(SUM(p.montant_ttc) FILTER (WHERE NOT s.variable), 0) END AS montant
                FROM fin_formule_services fs
                JOIN fin_services s ON s.id = fs.service_id AND s.actif
                CROSS JOIN (VALUES ('AUTO'), ('MOTO'), ('SEMI')) c (cat)
                LEFT JOIN fin_service_prix p ON p.service_id = s.id AND p.categorie = c.cat
                GROUP BY 1, 2");
            $cat_b = fin_categorie_sql('b.genre');
            // Sites ERP du dossier (pose ou mixte) : rattachements manuels du code
            // (un code peut aller vers plusieurs sites), sinon un site trouvé
            // automatiquement (nom du site, puis code, puis préfixe « XXX-01 »).
            db_query("CREATE TEMP TABLE fin_t_site_auto ON COMMIT DROP AS
                SELECT DISTINCT ON (k) k, id AS site_id FROM (
                    SELECT upper(trim(nom)) AS k, id, 1 AS prio, actif FROM sites WHERE " . FIN_SITES_TYPES_SQL . "
                    UNION ALL SELECT upper(trim(code)), id, 2, actif FROM sites WHERE " . FIN_SITES_TYPES_SQL . "
                    UNION ALL SELECT upper(regexp_replace(trim(code), '-01$', '')), id, 3, actif FROM sites
                              WHERE code LIKE '%-01' AND " . FIN_SITES_TYPES_SQL . "
                ) x ORDER BY k, prio, actif DESC, id");
            db_query("CREATE TEMP TABLE fin_t_site ON COMMIT DROP AS
                SELECT upper(trim(m.code)) AS k, array_agg(m.site_id ORDER BY m.site_id) AS site_ids
                FROM fin_site_codes m JOIN sites s ON s.id = m.site_id AND s." . FIN_SITES_TYPES_SQL . "
                GROUP BY 1");
            db_query("INSERT INTO fin_t_site SELECT a.k, ARRAY[a.site_id] FROM fin_t_site_auto a
                      WHERE NOT EXISTS (SELECT 1 FROM fin_site_codes m WHERE upper(trim(m.code)) = a.k)");
            db_query("CREATE INDEX ON fin_t_site (k)");
            $formule = "LEFT JOIN fin_t_site sc ON sc.k = upper(trim(b.site))
                LEFT JOIN LATERAL (
                    SELECT f.id, f.mode, f.variable, fp.montant FROM fin_t_form f
                    LEFT JOIN fin_t_form_prix fp ON fp.formule_id = f.id AND fp.cat = $cat_b
                    WHERE (f.mode = 'dossier' OR sc.site_ids && f.site_ids)
                      AND (f.canaux IS NULL OR b.canal = ANY (f.canaux))
                      AND (f.types IS NULL OR b.type_dossier = ANY (f.types))
                      AND (f.categories IS NULL OR $cat_b = ANY (f.categories))
                    ORDER BY f.prec DESC, f.id LIMIT 1) fo ON true";
        } else {
            $formule = "LEFT JOIN LATERAL (SELECT NULL::integer[] AS site_ids) sc ON true
                LEFT JOIN LATERAL (SELECT NULL::integer AS id, NULL::varchar AS mode, false AS variable, NULL::integer AS montant) fo ON true";
        }
        // Montant réconcilié comparable au montant attendu ; au-delà, complément
        // accepté si la formule a un service variable.
        // Montants X3 hors taxe : comparés en TTC (TTC de X3, sinon HT × 1,18,
        // sinon montant réconcilié), à l'arrondi près. Pas de comparaison pour
        // les centres sans réconciliation (BKE, KGO : réglés en caisse).
        $comparable = "z.est_reconcilie AND COALESCE(z.x3_ttc, 0) > 0 AND z.montant_attendu IS NOT NULL AND NOT z.sans_rec";
        $complement = "(z.variable AND z.x3_ttc > z.montant_attendu)";
        $hors_tol   = "abs(z.x3_ttc - z.montant_attendu) > " . (int)FIN_TOLERANCE_ECART;
        $sans_rec_sql = implode(', ', array_map(fn($c) => get_db()->quote($c), FIN_CENTRES_SANS_RECONCILIATION));
        // Prix homologué : grille (saisie, sinon valeur par défaut) en table
        // temporaire ; clé du dossier : groupe ABJ (CIL d'Abidjan) ou HOMOL
        // (CIL BKE/KGO et concessionnaires), puis catégorie.
        db_query("CREATE TEMP TABLE fin_t_grille ON COMMIT DROP AS
            SELECT d.cle, COALESCE(t.montant_ttc, d.montant) AS montant
            FROM (VALUES " . implode(', ', array_merge(...array_map(fn($g) => array_map(
                fn($c) => '(' . get_db()->quote(fin_grille_cle($g, $c)) . ', ' . (int)FIN_GRILLE_DEFAUTS[$g][$c] . ')',
                array_keys(FIN_GRILLE_DEFAUTS[$g])), array_keys(FIN_GRILLE_DEFAUTS)))) . ") d (cle, montant)
            LEFT JOIN fin_tarifs t ON t.genre = d.cle");
        $cat_g = fin_categorie_sql('b.genre');
        $cle_g = "CASE WHEN b.concession OR (COALESCE(b.canal, 'CIL') = 'CIL' AND b.centre_chrono IN ($sans_rec_sql))
                            THEN " . get_db()->quote(FIN_GRILLE_PREFIXE . 'HOMOL:') . " || $cat_g
                       WHEN COALESCE(b.canal, 'CIL') = 'CIL' AND b.centre_chrono = 'ABJ'
                            THEN " . get_db()->quote(FIN_GRILLE_PREFIXE . 'ABJ:') . " || $cat_g
                                 || CASE WHEN b.mt_plaques = " . (int)FIN_GRILLE_ABJ_PLAQUES_AUTO2 . " THEN '2' ELSE '' END END";
        // Opération spéciale (Abobo) : repérée dans le CGI par le site d'enrôlement
        // ou le concessionnaire, ou dossier Primo sans N° CIL (ni dans le CGI, ni
        // dans CIL ou Brique : les anciennes lignes CGI n'en portent pas) ni source requête.
        $speciale = "COALESCE(g.site_enrolement ILIKE 'ABOBO PREFECTURE POLICE%' OR g.concessionnaire ILIKE 'OPERATION ABOBO%'
                      OR (g.cle IS NOT NULL AND g.type_dossier = 'Primo' AND g.chrono IS NULL AND COALESCE(g.source, '') = ''
                          AND a.cle IS NULL AND r.chrono IS NULL), false)";   // chrono CIL connu ailleurs : pas une opération spéciale
        $tarif_speciale_defaut = fin_tarif_speciale_defaut_sql(fin_categorie_sql('b.genre'));
        // VIN de la ligne, sauf s'il ne fait que répéter son chrono, son NSIIV ou
        // la clé du dossier (ligne CGI sans chrono dont le VIN est le chrono).
        $vin_ok = fn(string $s, bool $ns = false): string => "CASE WHEN upper(trim($s.vin)) NOT IN (k.cle, upper(trim(COALESCE($s.chrono, '')))"
            . ($ns ? ", upper(trim(COALESCE($s.nsiiv, '')))" : '') . ") THEN $s.vin END";
        db_query("CREATE TEMP TABLE fin_t_new (LIKE fin_dossiers INCLUDING DEFAULTS) ON COMMIT DROP");
        db_query("INSERT INTO fin_t_new (" . implode(', ', $cols) . ")
            SELECT z.cle, z.vin, z.chrono, z.nsiiv, z.immat, z.canal, z.type_dossier, z.type_dossier_cil, z.genre, z.centre, z.client, z.type_client,
                z.date_ouverture, z.date_paiement, z.mode_paiement, z.numero_recu, z.pdf_recu, z.mt_plaques, z.mt_secupose, z.montant_dossier,
                z.date_reception, z.statut_brique, z.motif_rejet, z.date_enrolement, z.etat_cgi,
                z.code_rec, z.n_facture, z.montant_reconcilie, z.montant_ht, z.montant_ttc, z.date_reconciliation, z.caisse_statut, z.n_bon,
                z.date_installation, z.date_pose, z.plaque_avant, z.plaque_arriere, z.source_pose, z.montant_attendu,
                CASE WHEN $comparable THEN CASE WHEN $complement OR NOT $hors_tol THEN 0 ELSE z.x3_ttc - z.montant_attendu END END,
                z.est_ouvert, z.est_recu, z.est_reconcilie, z.est_pose, z.bon AND NOT z.est_reconcilie,
                -- Bon de commande reçu en caisse avant l'ouverture du dossier (pas de
                -- chrono, inconnu de CIL, de la réception et de la pose) : étape à part,
                -- encaissé ou non. Sinon, dossier connu seulement de la Caisse : reçu.
                CASE WHEN z.est_pose THEN 'pose'
                     WHEN (z.bon_annexe OR COALESCE(z.n_bon, '') <> '' OR COALESCE(z.caisse_statut, '') = 'FACTURE_BON')
                          AND z.chrono IS NULL AND NOT z.est_ouvert AND NOT z.est_recu THEN 'bon'
                     WHEN z.est_reconcilie THEN 'reconcilie' WHEN z.est_ouvert AND NOT z.est_recu THEN 'ouvert' ELSE 'recu' END,
                z.est_ouvert AND NOT z.est_recu AND NOT z.est_pose
                    AND COALESCE(z.date_paiement, z.date_ouverture) < CURRENT_DATE - $delai,
                z.est_pose AND NOT z.est_reconcilie AND NOT z.bon AND NOT z.sans_rec,
                $comparable AND $hors_tol AND NOT $complement,
                COALESCE(z.canal, '') = 'CIL' AND z.est_recu AND NOT z.est_ouvert,
                COALESCE(z.statut_brique ILIKE '%rejet%' OR z.statut_brique ILIKE '%chou%', false),
                z.est_pose AND NOT z.est_recu,
                COALESCE(z.date_reception::date, z.date_paiement, z.date_pose, z.date_ouverture, z.date_caisse::date,
                         z.date_reception_bon, z.date_bon),     -- bon : sa réception, saisie plus sûre que sa date
                CURRENT_TIMESTAMP" . ($services ? ",
                z.site, z.site_ids, z.formule_id, CASE WHEN $comparable AND $complement THEN z.x3_ttc - z.montant_attendu END,
                z.formule_attente" : '') . ($date_immat ? ", z.date_immatriculation" : '') . ($bons ? ",
                z.date_bon, z.montant_bon,
                z.montant_bon IS NOT NULL AND COALESCE(z.montant_attendu, 0) > 0 AND z.montant_bon <> z.montant_attendu" : '') . ($pai ? ",
                z.montant_caisse, z.date_paiement_caisse, $paye,
                CASE WHEN z.sans_rec AND z.montant_attendu IS NOT NULL THEN GREATEST(z.montant_attendu - COALESCE($paye, 0), 0) END,
                z.est_pose AND z.sans_rec AND z.montant_attendu IS NOT NULL
                    AND COALESCE($paye, 0) < z.montant_attendu - " . (int)FIN_TOLERANCE_ECART : '') . ($tp ? ",
                NULL::numeric, NULL::numeric, false" : '') . ($vd ? ", NULL, false" : '') . ($rm ? ", NULL, NULL::timestamp" : '') . "
            FROM (
                -- Dossier rattaché à plusieurs sites (pas encore posé) dont la
                -- formule retenue est une formule par site : il attend la pose,
                -- qui fixera son site, pour recevoir sa formule et son montant.
                SELECT b.*, sc.site_ids, fa.attente AS formule_attente,
                       CASE WHEN NOT fa.attente THEN fo.id END AS formule_id,
                       COALESCE(fo.variable AND NOT fa.attente, false) AS variable,
                       CASE WHEN fa.attente THEN NULL
                            WHEN fo.id IS NOT NULL THEN fo.montant
                            WHEN b.canal = 'SPECIALE' THEN COALESCE(ts.montant_ttc, $tarif_speciale_defaut, t.montant_ttc)
                            ELSE COALESCE((SELECT gr.montant FROM fin_t_grille gr WHERE gr.cle = $cle_g), t.montant_ttc, b.montant_dossier) END AS montant_attendu,
                       COALESCE(b.centre_chrono IN ($sans_rec_sql), false) AS sans_rec,
                       CASE WHEN COALESCE(b.montant_dossier, 0) > 0 OR b.montant_caisse IS NOT NULL
                            THEN COALESCE(b.montant_dossier, 0) + COALESCE(b.montant_caisse, 0) END AS montant_paye
                FROM (
                    SELECT k.cle,
                        -- VIN : celui de la source la plus sûre : CIL, CGI, OptoPlate (lu sur le
                        -- châssis à la pose), Brique, Caisse, X3. Relégués en fin de liste : n° de
                        -- châssis purement numérique dans OptoPlate (zéros de tête perdus à
                        -- l'import), Brique périmée (demande CGI supprimée) et VIN qui n'est que
                        -- le chrono ou le NSIIV de sa ligne ou du dossier (mauvais champ).
                        COALESCE(" . $vin_ok('a') . ", " . $vin_ok('g', true) . ", CASE WHEN p.vin !~ '^[0-9]+$' THEN p.vin END,
                                 CASE WHEN NOT r.perime THEN " . $vin_ok('r', true) . " END, " . $vin_ok('c') . ", " . $vin_ok('x', true) . ",
                                 p.vin, bo.vin, pa.vin, r.vin, a.vin, g.vin, c.vin, x.vin) AS vin,
                        COALESCE(" . implode(', ', array_map($ch, ['a.chrono', 'r.chrono', 'g.chrono', 'x.chrono', 'c.chrono', 'pa.chrono'])) . ") AS chrono,
                        COALESCE(g.nsiiv, r.nsiiv, x.nsiiv, p.nsiiv) AS nsiiv,
                        COALESCE(g.immat, r.immat, p.immat) AS immat,
                        -- Canal : export CGI (source principale), sinon Brique pour un
                        -- dossier pas encore enrôlé. Source requête vide au CGI :
                        -- Reimmat / Post → Reimmat, Primo sans N° CIL → opération spéciale.
                        CASE WHEN $speciale THEN 'SPECIALE'
                             WHEN COALESCE(g.source, r.source) LIKE 'DGTTC_FDS%' THEN 'FDS'
                             WHEN COALESCE(g.source, r.source) LIKE 'DGTTC%' THEN 'DGTTC'
                             WHEN COALESCE(g.source, r.source) = 'CIL' THEN 'CIL'
                             WHEN g.type_dossier = 'Reimmat' THEN 'REIMMAT'
                             WHEN a.chrono IS NOT NULL THEN 'CIL' END AS canal,
                        -- Type : CGI uniquement. Un dossier connu seulement de CIL est
                        -- une primo-immatriculation (les réimmatriculations n'ont pas de N° CIL).
                        CASE WHEN g.type_enrolement ILIKE '%diplo%' OR r.type_plaque ILIKE '%DIPLO%'
                                  OR a.type_dossier ILIKE '%diplomati%' THEN 'Diplo'
                             WHEN g.type_dossier IS NOT NULL THEN g.type_dossier
                             WHEN a.cle IS NOT NULL OR r.source = 'CIL' THEN 'Primo' END AS type_dossier,
                        a.type_dossier AS type_dossier_cil,
                        COALESCE(a.genre, g.genre, r.genre, c.genre,
                                 CASE x.genre WHEN 'MOTO' THEN 'MOTOCYCLETTE' ELSE x.genre END, bo.genre) AS genre,
                        COALESCE(g.site_enrolement,
                                 substring(COALESCE(a.chrono, r.chrono, g.chrono, x.chrono, c.chrono, pa.chrono) FROM '^[A-Z]{2,3}')) AS centre,
                        -- Site : celui de la pose (OptoPlate) s'il est connu, sinon celui de
                        -- l'enrôlement (préfixe du chrono : BKE, ABJ… ; sinon site CGI).
                        COALESCE(p.site_pose, substring(COALESCE(a.chrono, r.chrono, g.chrono, x.chrono, c.chrono, pa.chrono) FROM '^[A-Z]{2,3}'),
                                 g.site_enrolement) AS site,
                        COALESCE(a.client, g.client, x.client, c.concessionnaire, bo.concessionnaire, pa.client) AS client,
                        a.type_client,
                        a.date_ouverture, a.date_paiement, a.mode_paiement, a.numero_recu, a.pdf_recu, a.mt_plaques, a.mt_secupose,
                        CASE WHEN a.cle IS NOT NULL THEN COALESCE(a.mt_plaques, 0) + COALESCE(a.mt_secupose, 0) END AS montant_dossier,
                        COALESCE(r.premiere_creation, g.date_creation) AS date_reception,
                        r.statut AS statut_brique, r.motif_rejet,
                        g.date_creation AS date_enrolement, g.etat AS etat_cgi,
                        g.date_validation AS date_immatriculation,          -- CGI « Date de validation »
                        x.code_rec, x.n_facture, x.montant_reconcilie, x.montant_ht, x.montant_ttc,
                        COALESCE(c.date_encaissement::date, x.reconcilie_le) AS date_reconciliation,
                        c.statut AS caisse_statut, COALESCE(bo.n_bon, c.n_bon) AS n_bon, c.date_creation AS date_caisse,
                        bo.date_bon, bo.montant AS montant_bon, bo.date_reception AS date_reception_bon,   -- annexe concessionnaire
                        (bo.cle IS NOT NULL) AS bon_annexe,
                        COALESCE(NULLIF(x.montant_ttc, 0), round(x.montant_ht * " . (1 + FIN_TVA) . "), x.montant_reconcilie) AS x3_ttc,
                        substring(COALESCE(a.chrono, r.chrono, g.chrono, x.chrono, c.chrono, pa.chrono) FROM '^[A-Z]{3}') AS centre_chrono,
                        -- Concessionnaire payant par bon (API CIL, annexe ou caisse) : prix
                        -- homologué ; un concessionnaire qui paie en espèces suit son centre.
                        ((COALESCE(a.type_client, '') = 'CONCESSIONNAIRE' AND COALESCE(a.mode_paiement, '') = 'BON')
                            OR bo.cle IS NOT NULL OR COALESCE(c.n_bon, '') <> '' OR COALESCE(c.statut, '') = 'FACTURE_BON') AS concession,
                        pa.montant AS montant_caisse, pa.date_paiement AS date_paiement_caisse,
                        p.date_installation,                              -- OptoPlate
                        COALESCE(x.date_pose, p.date_installation::date) AS date_pose,   -- X3, sinon OptoPlate
                        COALESCE(p.avant, x.serie1) AS plaque_avant,
                        COALESCE(p.arriere, x.serie2) AS plaque_arriere,
                        CASE WHEN p.date_installation IS NOT NULL THEN 'optoplate' WHEN x.date_pose IS NOT NULL THEN 'x3' END AS source_pose,
                        (a.cle IS NOT NULL AND NOT $speciale) AS est_ouvert,
                        (r.cle IS NOT NULL OR g.cle IS NOT NULL) AS est_recu,
                        (x.code_rec IS NOT NULL OR COALESCE(x.montant_reconcilie, 0) > 0
                            OR COALESCE(c.statut, '') = 'ENCAISSER') AS est_reconcilie,
                        (p.cle IS NOT NULL OR x.date_pose IS NOT NULL) AS est_pose,
                        -- Payé par bon : ligne X3 réconciliée à 0 (sauf dossier CIL payé
                        -- en espèces avec un montant dû) ou facture sur bon en caisse.
                        ((x.cle IS NOT NULL AND x.code_rec IS NULL AND COALESCE(x.montant_reconcilie, 0) = 0
                          AND NOT (COALESCE(a.mode_paiement, '') = 'ESPECE'
                                   AND COALESCE(a.mt_plaques, 0) + COALESCE(a.mt_secupose, 0) > 0))
                         OR COALESCE(c.statut, '') = 'FACTURE_BON') AS bon
                    FROM (SELECT cle FROM fin_t_cil UNION SELECT cle FROM fin_t_bri UNION SELECT cle FROM fin_t_cgi
                          UNION SELECT cle FROM fin_t_x3 UNION SELECT cle FROM fin_t_cai UNION SELECT cle FROM fin_t_pos
                          UNION SELECT cle FROM fin_t_bon UNION SELECT cle FROM fin_t_pai) k
                    LEFT JOIN fin_t_cil a ON a.cle = k.cle
                    LEFT JOIN fin_t_bri r ON r.cle = k.cle
                    LEFT JOIN fin_t_cgi g ON g.cle = k.cle
                    LEFT JOIN fin_t_x3  x ON x.cle = k.cle
                    LEFT JOIN fin_t_cai c ON c.cle = k.cle
                    LEFT JOIN fin_t_pos p ON p.cle = k.cle
                    LEFT JOIN fin_t_bon bo ON bo.cle = k.cle
                    LEFT JOIN fin_t_pai pa ON pa.cle = k.cle
                ) b
                LEFT JOIN fin_tarifs t ON t.genre = " . fin_categorie_sql('b.genre') . "
                LEFT JOIN fin_tarifs ts ON b.canal = 'SPECIALE' AND ts.genre = " . get_db()->quote(FIN_TARIF_SPECIALE_PREFIXE) . " || " . fin_categorie_sql('b.genre') . "
                $formule
                CROSS JOIN LATERAL (SELECT COALESCE(fo.mode = 'site' AND cardinality(sc.site_ids) > 1, false) AS attente) fa
            ) z");
        db_query("CREATE INDEX ON fin_t_new (cle)");
        if ($vd) {
            // VIN différent selon les sources pour un même dossier (un chrono ne
            // désigne qu'un véhicule : l'un des VIN est mal saisi). Le dossier
            // garde le VIN de la source la plus sûre ; les autres sont signalés.
            $vn = fn(string $e): string => fin_vin_norm_sql($e);
            db_query("UPDATE fin_t_new n SET vins_autres = v.autres, a_vin_divergent = true
                -- Cinq VIN au plus, entiers (la colonne fait 300 caractères).
                FROM (SELECT l.cle, left(array_to_string((array_agg(DISTINCT l.src || ' : ' || l.vin))[1:5], ' ; '), 300) AS autres
                      FROM (SELECT cle, 'API CIL' AS src, vin FROM fin_t_kcil
                            UNION ALL SELECT cle, 'Brique', vin FROM fin_t_kbri WHERE NOT perime
                            UNION ALL SELECT cle, 'CGI', vin FROM fin_t_kcgi
                            UNION ALL SELECT cle, 'X3', vin FROM fin_t_kx3
                            UNION ALL SELECT cle, 'Caisse', vin FROM fin_t_kcai
                            UNION ALL SELECT cle, 'OptoPlate', vin FROM fin_t_kpos
                            UNION ALL SELECT cle, 'Bon', vin FROM fin_t_bon
                            UNION ALL SELECT cle, 'Point caisse', vin FROM fin_t_kpai) l
                      JOIN fin_t_new d ON d.cle = l.cle
                      WHERE COALESCE(trim(l.vin), '') <> '' AND d.vin IS NOT NULL AND " . $vn('l.vin') . " <> " . $vn('d.vin') . "
                      GROUP BY l.cle) v
                WHERE v.cle = n.cle");
        }
        // Chrono Reimmat (API post.digimmat.ci) : affiché à la place du NSIIV.
        if ($rm) fin_reimat_rattacher('fin_t_new');
        if ($tp) {
            // Décisions prises quand le dossier avait pour clé son VIN : reportées
            // sur le dossier BKE / KGO du véhicule s'il n'en a qu'un (sinon la
            // décision reste en attente, sans être attribuée à la mauvaise demande).
            db_query("UPDATE fin_trop_percu t SET cle = n.cle
                FROM (SELECT vin, MIN(cle) AS cle FROM fin_t_new
                      WHERE vin IS NOT NULL AND substring(chrono FROM '^[A-Z]{3}') IN ($sans_rec_sql)
                      GROUP BY vin HAVING COUNT(*) = 1) n
                WHERE n.vin = t.cle AND n.cle <> t.cle
                  AND NOT EXISTS (SELECT 1 FROM fin_t_new x WHERE x.cle = t.cle)
                  AND NOT EXISTS (SELECT 1 FROM fin_trop_percu y WHERE y.cle = n.cle)");
            // Dossiers BKE/KGO : payé chez CIL = montant de l'API ; absent de
            // l'API (dossier ancien), ancien prix CIL présumé payé (Tarifs) —
            // sauf prix plein payé en caisse (nouveau dossier). Les montants
            // X3 sont hors taxe : la réconciliation ne sert pas de montant payé.
            // Puis montant payé, reste, trop-perçu (alarme levée par une décision).
            $ancien = "(SELECT gr.montant FROM fin_t_grille gr WHERE gr.cle = " . get_db()->quote(FIN_GRILLE_PREFIXE . 'ANCIEN:')
                    . ' || ' . fin_categorie_sql('n.genre') . ')';
            $tol = (int)FIN_TOLERANCE_ECART;
            db_query("UPDATE fin_t_new t SET montant_cil_presume = c.pr, montant_paye = c.paye,
                    reste_a_payer = CASE WHEN t.montant_attendu IS NOT NULL THEN GREATEST(t.montant_attendu - c.paye, 0) END,
                    a_reliquat = t.est_pose AND t.montant_attendu IS NOT NULL AND c.paye < t.montant_attendu - $tol,
                    trop_percu = CASE WHEN c.paye > t.montant_attendu + $tol THEN c.paye - t.montant_attendu END,
                    a_trop_percu = COALESCE(c.paye > t.montant_attendu + $tol, false)
                        AND NOT EXISTS (SELECT 1 FROM fin_trop_percu tp WHERE tp.cle = t.cle AND tp.decision <> 'a_traiter')
                FROM (SELECT p.cle, p.pr, COALESCE(p.montant_dossier, 0) + COALESCE(p.montant_caisse, 0) + COALESCE(p.pr, 0) AS paye
                      FROM (SELECT n.cle, n.montant_dossier, n.montant_caisse,
                                   CASE WHEN n.montant_dossier IS NULL AND n.montant_attendu IS NOT NULL
                                             AND COALESCE(n.montant_caisse, 0) < n.montant_attendu - $tol
                                        THEN $ancien END AS pr
                            FROM fin_t_new n
                            WHERE n.montant_attendu IS NOT NULL AND substring(n.chrono FROM '^[A-Z]{3}') IN ($sans_rec_sql)) p) c
                WHERE c.cle = t.cle");
        }
        // Recalcul partiel : seuls les dossiers du périmètre (par leur clé, leur
        // VIN ou leur NSIIV) peuvent disparaître.
        $supprimes = db_query("DELETE FROM fin_dossiers d WHERE NOT EXISTS (SELECT 1 FROM fin_t_new n WHERE n.cle = d.cle)"
            . ($p ? " AND (d.cle = ANY (?::text[]) OR d.vin = ANY (?::text[]) OR d.nsiiv = ANY (?::text[]))" : ''),
            $p ? [fin_pg_liste(array_merge($p['chronos'], $p['nsiivs'], array_map(fn($v) => "V:$v", $p['vins']))),
                  fin_pg_liste($p['vins']), fin_pg_liste($p['nsiivs'])] : [])->rowCount();
        $comp = array_values(array_diff($cols, ['cle', 'maj_le']));
        $res = db_query("INSERT INTO fin_dossiers (" . implode(', ', $cols) . ")
            SELECT " . implode(', ', $cols) . " FROM fin_t_new
            ON CONFLICT (cle) DO UPDATE SET " . implode(', ', array_map(fn($c) => "$c = EXCLUDED.$c", array_merge($comp, ['maj_le']))) . "
            WHERE (" . implode(', ', array_map(fn($c) => "fin_dossiers.$c", $comp)) . ") IS DISTINCT FROM ("
                     . implode(', ', array_map(fn($c) => "EXCLUDED.$c", $comp)) . ")");
        $ecrits = $res->rowCount();
        $nb = (int)db_fetch_value("SELECT COUNT(*) FROM fin_t_new");
        $trop_nouveaux = $tp ? fin_trop_percu_signaler() : 0;
        db_commit();
    } catch (Throwable $e) {
        db_rollback();
        throw $e;
    }
    return ['dossiers' => $nb, 'modifies' => $ecrits, 'supprimes' => $supprimes, 'trop_percus_nouveaux' => $trop_nouveaux,
            'partiel' => $p !== null, 'duree_ms' => (int)round((microtime(true) - $t0) * 1000)];
}

// ── Lecture pour les écrans ────────────────────────────────────

// Date sur laquelle porte la période Du/Au de l'écran de suivi. Elle était
// fixée à date_ref (réception, sinon paiement…) : un dossier payé hors de la
// période mais reçu dedans s'affichait quand même, et l'écran semblait ignorer
// le filtre. Le choix est maintenant explicite (liste « Période selon »).
const FIN_PERIODES = [
    'paiement'  => 'Paiement (sinon réception, pose…)',
    'reception' => 'Réception chez EMUCI',
    'pose'      => 'Pose des plaques',
];
function fin_periode_sql(string $periode): string {
    switch ($periode) {
        case 'reception': return 'date_reception::date';
        case 'pose':      return 'date_pose';
        // Sans paiement CIL ni réception (posé connu seulement d'OptoPlate / X3,
        // bon pas encore ouvert…) : date de référence du dossier (pose, caisse,
        // réception du bon), sinon le dossier n'entrerait dans aucune période.
        // Reimmat : date de paiement de l'API Reimmat.
        default:          return 'COALESCE(date_paiement, ' . (fin_reimat_pret() ? 'date_paiement_reimmat::date, ' : '')
                               . 'date_reception::date, date_ref)';
    }
}

// Filtres de l'écran de suivi → [clause WHERE, paramètres].
function fin_filtres_sql(array $f): array {
    $w = ['1=1']; $p = [];
    $d = fin_periode_sql((string)($f['periode'] ?? 'paiement'));
    if (!empty($f['du']))   { $w[] = "$d >= ?"; $p[] = $f['du']; }
    if (!empty($f['au']))   { $w[] = "$d <= ?"; $p[] = $f['au']; }
    if (!empty($f['canal']) && isset(FIN_CANAUX[$f['canal']])) { $w[] = 'canal = ?'; $p[] = $f['canal']; }
    if (!empty($f['type'])) { $w[] = 'type_dossier = ?'; $p[] = $f['type']; }
    if (!empty($f['genre']) && isset(FIN_CATEGORIES[$f['genre']])) { $w[] = fin_categorie_sql('genre') . ' = ?'; $p[] = $f['genre']; }
    // « Réconcilié » : tous les dossiers réconciliés dans X3, posés ou non (un
    // dossier posé est à l'étape « Posé », le filtre strict n'en montrait aucun).
    if (($f['etape'] ?? '') === 'reconcilie') $w[] = 'est_reconcilie';
    elseif (($f['etape'] ?? '') === FIN_ETAPE_COMPLET) $w[] = fin_complet_sql();
    elseif (!empty($f['etape']) && isset(FIN_ETAPES[$f['etape']])) { $w[] = 'etape = ?'; $p[] = $f['etape']; }
    if (!empty($f['anomalie'])) {
        if (isset(fin_anomalies()[$f['anomalie']])) $w[] = $f['anomalie'];
        elseif ($f['anomalie'] === 'bon')        $w[] = 'paye_par_bon';
        // Sans chrono : bons pas encore ouverts, Reimmat sans chrono (NSIIV), opérations
        // spéciales, posés connus seulement d'OptoPlate / X3.
        elseif ($f['anomalie'] === 'sans_chrono') $w[] = fin_sans_chrono_sql();
        elseif ($f['anomalie'] === 'toutes')     $w[] = '(' . implode(' OR ', array_keys(fin_anomalies())) . ')';
    }
    if (!empty($f['caisse']) && fin_paiements_pret() && ($c = fin_situation_caisse_sql($f['caisse']))) $w[] = $c;
    if (!empty($f['q'])) {
        $q = strtoupper(trim($f['q']));
        // N° de bon : zéros de tête ignorés (« 2256 » trouve « 0002256 »).
        $rm = fin_reimat_pret();
        $w[] = "(vin = ? OR chrono = ? OR nsiiv = ? OR immat = ? OR vin LIKE ? OR chrono LIKE ?"
             . ($rm ? " OR chrono_reimmat = ?" : '') . "
                 OR NULLIF(ltrim(upper(n_bon), '0'), '') = NULLIF(ltrim(?, '0'), ''))";
        array_push($p, $q, $q, $q, $q, $q . '%', $q . '%', ...($rm ? [$q] : []), ...[$q]);
    }
    return [implode(' AND ', $w), $p];
}

function fin_kpis(string $where, array $p): array {
    $anom = implode(', ', array_map(fn($a) => "COUNT(*) FILTER (WHERE $a) AS $a", array_keys(fin_anomalies())));
    return db_fetch_one("SELECT COUNT(*) AS total,
            COUNT(*) FILTER (WHERE etape = 'bon') AS n_etape_bon,
            COUNT(*) FILTER (WHERE etape = 'ouvert') AS n_ouvert,
            COUNT(*) FILTER (WHERE etape = 'recu') AS n_recu,
            COUNT(*) FILTER (WHERE etape = 'reconcilie') AS n_reconcilie,
            COUNT(*) FILTER (WHERE etape = 'pose') AS n_pose,
            COUNT(*) FILTER (WHERE est_reconcilie) AS n_reconcilies,
            COUNT(*) FILTER (WHERE paye_par_bon) AS n_bon,
            COUNT(*) FILTER (WHERE " . fin_sans_chrono_sql() . ") AS n_sans_chrono,
            COALESCE(SUM(montant_dossier), 0) AS mt_dossiers,
            COALESCE(SUM(mt_plaques), 0) AS mt_plaques,
            COALESCE(SUM(mt_secupose), 0) AS mt_secupose,
            COALESCE(SUM(montant_attendu), 0) AS mt_attendu,
            COALESCE(SUM(montant_reconcilie) FILTER (WHERE est_reconcilie), 0) AS mt_reconcilie,
            COALESCE(SUM(montant_attendu) FILTER (WHERE a_pose_non_reconcilie AND NOT paye_par_bon), 0) AS mt_a_reconcilier,
            COALESCE(SUM(ecart) FILTER (WHERE a_ecart), 0) AS mt_ecart,
            $anom,
            ROUND(AVG(date_reception::date - date_paiement) FILTER (WHERE date_reception IS NOT NULL AND date_paiement IS NOT NULL), 1) AS d_transmission,
            percentile_cont(0.5) WITHIN GROUP (ORDER BY date_reception::date - date_paiement)
                FILTER (WHERE date_reception IS NOT NULL AND date_paiement IS NOT NULL) AS d_transmission_med,
            ROUND(AVG(date_pose - date_reception::date) FILTER (WHERE date_pose IS NOT NULL AND date_reception IS NOT NULL), 1) AS d_pose,
            percentile_cont(0.5) WITHIN GROUP (ORDER BY date_pose - date_reception::date)
                FILTER (WHERE date_pose IS NOT NULL AND date_reception IS NOT NULL) AS d_pose_med
        FROM fin_dossiers WHERE $where", $p) ?? [];
}

// Période couverte par chaque source : les anomalies ne valent que sur les
// dates couvertes par toutes.
function fin_couverture(): array {
    $r = [];
    $defs = [
        'api_cil'   => ['fin_src_cil', 'date_paiement'],
        'brique'    => ['fin_src_brique', 'date_creation'],
        'cgi'       => ['fin_src_cgi', 'date_creation'],
        'x3'        => ['fin_src_x3', 'date_pose'],
        'caisse'    => ['fin_src_caisse', 'date_creation'],
        'optoplate' => ['fin_src_pose', 'date_installation'],
    ];
    // Date de réception : la date du bon, saisie à la main, peut être fausse.
    if (fin_bons_pret()) $defs['bons'] = ['fin_src_bons', 'date_reception'];
    if (fin_paiements_pret()) $defs['paiements'] = ['fin_src_paiements', 'date_paiement'];
    if (fin_reimat_pret()) $defs['api_reimat'] = ['fin_src_reimat', 'date_paiement'];
    foreach ($defs as $src => [$t, $c]) {
        $l = db_fetch_one("SELECT COUNT(*) AS n, MIN($c)::date AS du, MAX($c)::date AS au FROM $t");
        $l['dernier'] = db_fetch_value("SELECT MAX(cree_le) FROM fin_imports WHERE source = ?", [$src]);
        $r[$src] = $l;
    }
    return $r;
}

// Toutes les lignes sources d'un dossier, pour la fiche.
function fin_dossier_detail(string $cle): ?array {
    $d = db_fetch_one("SELECT * FROM fin_dossiers WHERE cle = ?", [$cle]);
    if (!$d) return null;
    $d['categorie'] = fin_categorie_libelle($d['genre']);
    $d['canal_libelle'] = FIN_CANAUX[$d['canal'] ?? ''] ?? $d['canal'];
    $d['formule'] = null; $d['services'] = []; $d['site_nom'] = null;
    if (fin_services_pret() && !empty($d['site_ids']))
        $d['site_nom'] = db_fetch_value("SELECT string_agg(nom, ', ' ORDER BY nom) FROM sites WHERE id = ANY (?::integer[])", [$d['site_ids']]) ?: null;
    if (fin_services_pret() && !empty($d['formule_id'])) {
        $d['formule'] = db_fetch_value("SELECT libelle FROM fin_formules WHERE id = ?", [(int)$d['formule_id']]);
        $d['services'] = db_fetch_all("SELECT s.libelle, s.variable, p.montant_ttc FROM fin_formule_services fs
            JOIN fin_services s ON s.id = fs.service_id AND s.actif
            LEFT JOIN fin_service_prix p ON p.service_id = s.id AND p.categorie = ?
            WHERE fs.formule_id = ? ORDER BY s.variable, s.ordre, s.libelle",
            [fin_categorie($d['genre']) ?? '', (int)$d['formule_id']]);
    }
    // Lignes de la demande, rattachées comme dans fin_consolider : chrono
    // normalisé, sinon NSIIV. Le VIN seul ne sert qu'aux lignes sans chrono
    // utilisable (absent, mal formé, référence DGTTC) et seulement pour le
    // dossier qui les a reçues : le plus récent du véhicule ou, pour un bon,
    // celui du concessionnaire.
    $vin = $d['vin'] ?: '#'; $ch = ($d['chrono'] && !fin_chrono_partage($d['chrono'])) ? $d['chrono'] : '#'; $ns = $d['nsiiv'] ?: '#';
    $chn = "regexp_replace(upper(replace(chrono, '/', '-')), '[^A-Z0-9-]', '', 'g')";   // = chrono normalisé s'il est valide
    $sans_ch = '(' . fin_chrono_cle_sql('chrono') . ') IS NULL';
    $recent = $conc = false;
    if ($d['vin']) {
        $dv = db_fetch_all("SELECT cle, date_ref, type_client FROM fin_dossiers WHERE vin = ?", [$d['vin']]);
        usort($dv, fn($x, $y) => [$y['date_ref'] !== null, (string)$y['date_ref'], $y['cle']] <=> [$x['date_ref'] !== null, (string)$x['date_ref'], $x['cle']]);
        $recent = ($dv[0]['cle'] ?? null) === $cle;
        $est_conc = fn($x) => ($x['type_client'] ?? '') === 'CONCESSIONNAIRE' || preg_match('/^[A-Z]{3}[0-9]{2}CN/', $x['cle']);
        usort($dv, fn($x, $y) => [!$est_conc($x), $x['date_ref'] === null, (string)$x['date_ref'], $x['cle']] <=> [!$est_conc($y), $y['date_ref'] === null, (string)$y['date_ref'], $y['cle']]);
        $conc = ($dv[0]['cle'] ?? null) === $cle;
    }
    $b = fn(bool $v): string => $v ? 'true' : 'false';
    // CASE : l'expression régulière (coûteuse) seulement sur les lignes du VIN.
    $seul_vin = "CASE WHEN vin = ? AND ?::boolean THEN $sans_ch ELSE false END";
    $p_vin = [$vin, $b($recent)];
    $bon = "COALESCE(n_bon, '') <> '' OR COALESCE(statut, '') = 'FACTURE_BON'";
    $plaques = [strtoupper(trim((string)$d['plaque_avant'])) ?: '#', strtoupper(trim((string)$d['plaque_arriere'])) ?: '#'];
    // Pose connue par le seul VIN : pas celle d'un autre dossier (NSIIV connu).
    $pose_vin = fn(string $n, string $v): string => "($v = ? AND ?::boolean AND ($n IS NULL OR NOT EXISTS (SELECT 1 FROM fin_dossiers fd WHERE fd.nsiiv = $n)))";
    $poses = db_fetch_all("SELECT 'Import finance' AS origine, * FROM fin_src_pose p
                           WHERE nsiiv = ? OR upper(trim(num_consommable)) IN (?, ?) OR " . $pose_vin('p.nsiiv', 'p.vin') . "
                           ORDER BY date_installation", array_merge([$ns], $plaques, $p_vin));
    if ((bool)db_fetch_value("SELECT to_regclass('public.import_optoplate') IS NOT NULL")) $poses = array_merge($poses, db_fetch_all(
        "SELECT 'Point EMUCI' AS origine, o.numero_dossier AS nsiiv, o.immatriculation AS immat, o.vin, o.position, o.num_consommable,
                o.statut_plaque, o.date_installation, o.site_nom_emuci AS site
         FROM import_optoplate o
         WHERE o.numero_dossier = ? OR upper(trim(o.num_consommable)) IN (?, ?) OR " . $pose_vin('o.numero_dossier', 'upper(trim(o.vin))') . "
         ORDER BY o.date_installation", array_merge([$ns], $plaques, $p_vin)));
    $d['sources'] = [
        'api_cil' => db_fetch_all("SELECT * FROM fin_src_cil WHERE $chn = ? OR ($seul_vin) ORDER BY date_paiement DESC", array_merge([$ch], $p_vin)),
        'brique'  => db_fetch_all("SELECT * FROM fin_src_brique WHERE $chn = ? OR nsiiv = ? ORDER BY date_creation DESC", [$ch, $ns]),
        'cgi'     => db_fetch_all("SELECT * FROM fin_src_cgi WHERE $chn = ? OR nsiiv = ? ORDER BY date_creation DESC", [$ch, $ns]),
        'x3'      => db_fetch_all("SELECT * FROM fin_src_x3 WHERE $chn = ? OR nsiiv = ? OR (nsiiv IS NULL AND $seul_vin) ORDER BY date_pose DESC",
                                  array_merge([$ch, $ns], $p_vin)),
        'caisse'  => db_fetch_all("SELECT * FROM fin_src_caisse WHERE $chn = ?
                                   OR CASE WHEN vin = ? AND CASE WHEN $bon THEN ?::boolean ELSE ?::boolean END THEN $sans_ch ELSE false END
                                   ORDER BY date_maj DESC",
                                  [$ch, $vin, $b($conc), $b($recent)]),
        'optoplate' => $poses,
    ];
    // Bons concessionnaire : rattachés au dossier du concessionnaire.
    if (fin_bons_pret()) $d['sources']['bons'] = $conc || $d['n_bon'] || $d['date_bon'] !== null
        ? db_fetch_all("SELECT * FROM fin_src_bons WHERE vin = ?", [$vin]) : [];
    $d['trop_percu_decision'] = fin_trop_percu_pret()
        ? db_fetch_one("SELECT t.decision, t.commentaire, t.decide_le, u.prenom || ' ' || u.nom AS decide_par
                        FROM fin_trop_percu t LEFT JOIN users u ON u.id = t.decide_par WHERE t.cle = ?", [$cle]) : null;
    if (fin_paiements_pret()) $d['sources']['paiements'] = db_fetch_all(
        "SELECT * FROM fin_src_paiements WHERE $chn = ? OR ($seul_vin) ORDER BY date_paiement DESC", array_merge([$ch], $p_vin));
    if (fin_reimat_pret() && ($d['canal'] ?? '') === 'REIMMAT') $d['sources']['api_reimat'] = db_fetch_all(
        "SELECT r.*, (r.num_chrono = ?) AS retenu FROM fin_src_reimat r WHERE r.vin = ? ORDER BY r.date_paiement DESC", [$d['chrono_reimmat'] ?? '', $vin]);
    return $d;
}

// Genres connus et montants observés, pour le paramétrage des tarifs.
function fin_tarifs_observes(): array {
    return db_fetch_all("
        WITH d AS (SELECT " . fin_categorie_sql('genre') . " AS genre, canal, a_ecart, montant_dossier, montant_reconcilie
                   FROM fin_dossiers WHERE COALESCE(genre, '') <> ''),
             n AS (SELECT genre, COUNT(*) AS nb, COUNT(*) FILTER (WHERE a_ecart) AS nb_ecarts,
                          COUNT(*) FILTER (WHERE canal = 'SPECIALE') AS nb_speciale
                   FROM d GROUP BY genre),
             api AS (SELECT DISTINCT ON (genre) genre, montant_dossier AS v
                     FROM (SELECT genre, montant_dossier, COUNT(*) AS c FROM d
                           WHERE montant_dossier > 0 AND canal <> 'SPECIALE' GROUP BY 1, 2) s
                     ORDER BY genre, c DESC),
             x3 AS (SELECT DISTINCT ON (genre) genre, montant_reconcilie AS v
                    FROM (SELECT genre, montant_reconcilie, COUNT(*) AS c FROM d
                          WHERE montant_reconcilie > 0 AND canal <> 'SPECIALE' GROUP BY 1, 2) s
                    ORDER BY genre, c DESC)
        SELECT g.genre, t.montant_ttc, COALESCE(n.nb, 0) AS nb, api.v AS api_habituel,
               x3.v AS x3_habituel, COALESCE(n.nb_ecarts, 0) AS nb_ecarts,
               COALESCE(n.nb_speciale, 0) AS nb_speciale, ts.montant_ttc AS montant_speciale,
               " . fin_tarif_speciale_defaut_sql('g.genre') . " AS defaut_speciale
        FROM (VALUES ('MOTO', 1), ('AUTO', 2), ('SEMI', 3)) g (genre, ordre)
        LEFT JOIN n ON n.genre = g.genre
        LEFT JOIN api ON api.genre = g.genre
        LEFT JOIN x3 ON x3.genre = g.genre
        LEFT JOIN fin_tarifs t ON t.genre = g.genre
        LEFT JOIN fin_tarifs ts ON ts.genre = " . get_db()->quote(FIN_TARIF_SPECIALE_PREFIXE) . " || g.genre
        ORDER BY g.ordre");
}

// ── Services et formules (Finance → Tarifs) ───────────────────

// Services avec leurs prix par catégorie et le nombre de formules qui les utilisent.
function fin_services_liste(): array {
    $l = db_fetch_all("SELECT s.*, (SELECT COUNT(*) FROM fin_formule_services fs WHERE fs.service_id = s.id) AS nb_formules
                       FROM fin_services s ORDER BY s.actif DESC, s.ordre, s.libelle");
    $prix = db_fetch_all("SELECT service_id, categorie, montant_ttc FROM fin_service_prix");
    foreach ($l as &$s) {
        $s['prix'] = [];
        foreach ($prix as $p) if ((int)$p['service_id'] === (int)$s['id']) $s['prix'][$p['categorie']] = (int)$p['montant_ttc'];
    }
    return $l;
}

// Formules avec leurs services, le montant fixe par catégorie et le nombre de dossiers.
function fin_formules_liste(): array {
    $l = db_fetch_all("SELECT f.id, f.libelle, f.mode, f.actif, array_to_json(f.site_ids) AS site_ids, array_to_json(f.canaux) AS canaux,
            array_to_json(f.types) AS types, array_to_json(f.categories) AS categories,
            (SELECT COUNT(*) FROM fin_dossiers d WHERE d.formule_id = f.id) AS nb_dossiers
        FROM fin_formules f ORDER BY f.actif DESC, f.libelle");
    $liens = db_fetch_all("SELECT formule_id, service_id FROM fin_formule_services");
    $services = [];
    foreach (fin_services_liste() as $s) $services[(int)$s['id']] = $s;
    foreach ($l as &$f) {
        foreach (['site_ids', 'canaux', 'types', 'categories'] as $c) $f[$c] = $f[$c] ? json_decode($f[$c], true) : [];
        $f['services'] = [];
        foreach ($liens as $x) if ((int)$x['formule_id'] === (int)$f['id']) $f['services'][] = (int)$x['service_id'];
        // Montant fixe par catégorie : null si un service fixe actif n'a pas de prix.
        $f['montants'] = []; $f['variable'] = false;
        foreach (FIN_CATEGORIES as $cat => $_) {
            $m = 0;
            foreach ($f['services'] as $sid) {
                $s = $services[$sid] ?? null;
                if (!$s || !$s['actif']) continue;
                if ($s['variable']) { $f['variable'] = true; continue; }
                if (!isset($s['prix'][$cat])) { $m = null; break; }
                $m += $s['prix'][$cat];
            }
            $f['montants'][$cat] = $m;
        }
    }
    return $l;
}

// Codes de site trouvés dans les dossiers (site de pose OptoPlate, sinon
// préfixe du chrono ou site d'enrôlement CGI), par fréquence, avec les sites
// ERP retenus au dernier calcul et les rattachements manuels.
function fin_codes_site(): array {
    $l = db_fetch_all("SELECT d.site AS code, COUNT(*) AS nb, array_to_json(MIN(d.site_ids)) AS sites,
            (SELECT array_to_json(array_agg(m.site_id ORDER BY m.site_id)) FROM fin_site_codes m WHERE m.code = d.site) AS manuels
        FROM fin_dossiers d WHERE COALESCE(d.site, '') <> '' GROUP BY d.site ORDER BY nb DESC, d.site");
    foreach ($l as &$c) {
        $c['sites'] = $c['sites'] ? json_decode($c['sites'], true) : [];
        $c['manuels'] = $c['manuels'] ? json_decode($c['manuels'], true) : [];
    }
    return $l;
}

// Sites de pose ou mixtes de l'ERP (Administration → Sites), avec leur nombre de dossiers.
function fin_sites_liste(): array {
    return db_fetch_all("SELECT s.id, s.code, s.nom, s.actif, COALESCE(n.nb, 0) AS nb_dossiers
        FROM sites s LEFT JOIN (SELECT u.id, COUNT(*) AS nb FROM fin_dossiers d, unnest(d.site_ids) u (id) GROUP BY u.id) n ON n.id = s.id
        WHERE s." . FIN_SITES_TYPES_SQL . " ORDER BY s.actif DESC, s.nom");
}

// Liste de valeurs autorisées → tableau PostgreSQL littéral, ou null (= tous).
function fin_pg_tableau(array $v): ?string {
    $v = array_values(array_unique(array_filter(array_map('strval', $v), fn($x) => $x !== '')));
    if (!$v) return null;
    return '{' . implode(',', array_map(fn($x) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $x) . '"', $v)) . '}';
}

// Actions AJAX de l'écran des tarifs → [message, recalcul nécessaire].
function fin_tarifs_action_services(string $action, array $post, int $uid): array {
    $id = (int)($post['id'] ?? 0);
    switch ($action) {
    case 'site_code':
        // Rattache un code à un ou plusieurs sites ERP ; aucun = automatique.
        $code = fin_txt($post['code'] ?? null, 120);
        if ($code === null) throw new RuntimeException('Code manquant.');
        $ids = json_decode((string)($post['site_ids'] ?? '[]'), true);
        if (!is_array($ids)) throw new RuntimeException('Données invalides.');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $noms = $ids ? array_column(db_fetch_all("SELECT nom FROM sites WHERE id IN (" . implode(',', $ids) . ") AND "
                                                 . FIN_SITES_TYPES_SQL . " ORDER BY nom"), 'nom') : [];
        if (count($noms) !== count($ids)) throw new RuntimeException('Site inconnu, ou ni de pose ni mixte.');
        db_begin();
        db_query("DELETE FROM fin_site_codes WHERE code = ?", [$code]);
        foreach ($ids as $sid) db_query("INSERT INTO fin_site_codes (code, site_id) VALUES (?, ?)", [$code, $sid]);
        db_commit();
        $txt = $noms ? 'rattaché à ' . implode(', ', $noms) : 'rattachement automatique';
        audit_log($uid, 'UPDATE', 'finance_dossiers', null, "Code site « $code » : $txt");
        return ["« $code » : $txt.", true];

    case 'service_enregistrer':
        $lib = fin_txt($post['libelle'] ?? null, 80);
        if ($lib === null) throw new RuntimeException('Libellé du service obligatoire.');
        $variable = !empty($post['variable']) && $post['variable'] !== '0';
        $actif = !isset($post['actif']) || $post['actif'] !== '0';
        $prix = json_decode((string)($post['prix'] ?? '{}'), true);
        if (!is_array($prix)) throw new RuntimeException('Prix invalides.');
        if (db_fetch_value("SELECT 1 FROM fin_services WHERE lower(libelle) = lower(?) AND id <> ?", [$lib, $id]))
            throw new RuntimeException("Un service « $lib » existe déjà.");
        db_begin();
        if ($id) {
            if (!db_query("UPDATE fin_services SET libelle = ?, variable = ?, actif = ?, maj_par = ?, maj_le = CURRENT_TIMESTAMP WHERE id = ?",
                          [$lib, $variable ? 't' : 'f', $actif ? 't' : 'f', $uid, $id])->rowCount())
                throw new RuntimeException('Service introuvable.');
        } else {
            db_query("INSERT INTO fin_services (libelle, variable, actif, ordre, maj_par)
                      VALUES (?, ?, ?, (SELECT COALESCE(MAX(ordre), 0) + 1 FROM fin_services), ?)",
                     [$lib, $variable ? 't' : 'f', $actif ? 't' : 'f', $uid]);
            $id = (int)db_fetch_value("SELECT id FROM fin_services WHERE libelle = ?", [$lib]);
        }
        db_query("DELETE FROM fin_service_prix WHERE service_id = ?", [$id]);
        $detail = [];
        if (!$variable) foreach (FIN_CATEGORIES as $cat => $libcat) {
            $brut = trim(str_replace(' ', '', (string)($prix[$cat] ?? '')));
            if ($brut === '') continue;
            $m = fin_entier($brut);
            if ($m === null || $m < 0 || $m > 10000000) throw new RuntimeException("Prix invalide pour $libcat.");
            db_query("INSERT INTO fin_service_prix (service_id, categorie, montant_ttc) VALUES (?, ?, ?)", [$id, $cat, $m]);
            $detail[] = "$libcat " . number_format($m, 0, ',', ' ');
        }
        db_commit();
        audit_log($uid, 'UPDATE', 'finance_dossiers', $id, "Service tarif « $lib » : "
            . ($variable ? 'montant variable' : ($detail ? implode(', ', $detail) : 'sans prix')) . ($actif ? '' : ' (inactif)'));
        $utilise = (bool)db_fetch_value("SELECT 1 FROM fin_formule_services WHERE service_id = ?", [$id]);
        return ["Service « $lib » enregistré.", $utilise];

    case 'service_supprimer':
        $lib = db_fetch_value("SELECT libelle FROM fin_services WHERE id = ?", [$id]);
        if ($lib === null) throw new RuntimeException('Service introuvable.');
        $utilise = (bool)db_fetch_value("SELECT 1 FROM fin_formule_services WHERE service_id = ?", [$id]);
        db_query("DELETE FROM fin_services WHERE id = ?", [$id]);
        audit_log($uid, 'DELETE', 'finance_dossiers', $id, "Service tarif « $lib » supprimé");
        return ["Service « $lib » supprimé.", $utilise];

    case 'formule_enregistrer':
        $lib = fin_txt($post['libelle'] ?? null, 120);
        if ($lib === null) throw new RuntimeException('Libellé de la formule obligatoire.');
        $liste = function (string $k, ?array $permis = null) use ($post): array {
            $v = json_decode((string)($post[$k] ?? '[]'), true);
            if (!is_array($v)) throw new RuntimeException('Données invalides.');
            $v = array_map(fn($x) => mb_substr(trim((string)$x), 0, 120), $v);
            return $permis === null ? $v : array_values(array_intersect($v, $permis));
        };
        $mode = isset(FIN_MODES_FORMULE[$post['mode'] ?? '']) ? $post['mode'] : 'site';
        $site_ids = array_values(array_unique(array_filter(array_map('intval', $liste('sites')))));
        if ($mode === 'site') {
            if (!$site_ids) throw new RuntimeException('Choisissez au moins un site, ou passez la formule en mode « par dossier ».');
            if ((int)db_fetch_value("SELECT COUNT(*) FROM sites WHERE id IN (" . implode(',', $site_ids) . ") AND " . FIN_SITES_TYPES_SQL) !== count($site_ids))
                throw new RuntimeException('Site inconnu, ou ni de pose ni mixte.');
            $types = [];
        } else {
            $site_ids = [];
            $types = $liste('types', FIN_TYPES);
        }
        $canaux = $liste('canaux', array_keys(FIN_CANAUX));
        $cats = $liste('categories', array_keys(FIN_CATEGORIES));
        $sids = array_values(array_unique(array_map('intval', $liste('services'))));
        if (!$sids) throw new RuntimeException('Choisissez au moins un service.');
        if ((int)db_fetch_value("SELECT COUNT(*) FROM fin_services WHERE id IN (" . implode(',', $sids) . ")") !== count($sids))
            throw new RuntimeException('Service inconnu.');
        $actif = !isset($post['actif']) || $post['actif'] !== '0';
        $p = [$lib, $mode, fin_pg_tableau($site_ids), fin_pg_tableau($canaux), fin_pg_tableau($types), fin_pg_tableau($cats), $actif ? 't' : 'f', $uid];
        db_begin();
        if ($id) {
            if (!db_query("UPDATE fin_formules SET libelle = ?, mode = ?, site_ids = ?::integer[], canaux = ?::text[], types = ?::text[],
                           categories = ?::text[], actif = ?, maj_par = ?, maj_le = CURRENT_TIMESTAMP WHERE id = ?", array_merge($p, [$id]))->rowCount())
                throw new RuntimeException('Formule introuvable.');
        } else {
            $id = (int)db_fetch_value("INSERT INTO fin_formules (libelle, mode, site_ids, canaux, types, categories, actif, maj_par)
                                       VALUES (?, ?, ?::integer[], ?::text[], ?::text[], ?::text[], ?, ?) RETURNING id", $p);
        }
        db_query("DELETE FROM fin_formule_services WHERE formule_id = ?", [$id]);
        foreach ($sids as $sid) db_query("INSERT INTO fin_formule_services (formule_id, service_id) VALUES (?, ?)", [$id, $sid]);
        db_commit();
        $c = fn(array $v) => $v ? implode(', ', $v) : 'tous';
        $noms = $site_ids ? array_column(db_fetch_all("SELECT nom FROM sites WHERE id IN (" . implode(',', $site_ids) . ") ORDER BY nom"), 'nom') : [];
        audit_log($uid, 'UPDATE', 'finance_dossiers', $id, "Formule tarif « $lib » (" . mb_strtolower(FIN_MODES_FORMULE[$mode]) . ') : '
            . ($mode === 'site' ? 'sites ' . $c($noms) : 'types ' . $c($types)) . ', canaux ' . $c($canaux) . ', catégories ' . $c($cats) . ', ' . count($sids) . ' service(s)' . ($actif ? '' : ' (inactive)'));
        return ["Formule « $lib » enregistrée.", true];

    case 'formule_supprimer':
        $lib = db_fetch_value("SELECT libelle FROM fin_formules WHERE id = ?", [$id]);
        if ($lib === null) throw new RuntimeException('Formule introuvable.');
        db_query("DELETE FROM fin_formules WHERE id = ?", [$id]);
        audit_log($uid, 'DELETE', 'finance_dossiers', $id, "Formule tarif « $lib » supprimée");
        return ["Formule « $lib » supprimée.", true];
    }
    throw new RuntimeException('Action inconnue.');
}

// ── Export Excel au format du tableau de bord finance ─────────

// Groupes de colonnes : [titre du groupe, [[en-tête, valeur, type, largeur], …]].
// La valeur est une colonne de fin_dossiers ou une fonction du dossier ;
// type : txt, num (montant) ou date.
function fin_export_colonnes(): array {
    $si = fn(string $drapeau, string $col) => fn(array $d) => $d[$drapeau] ? $d[$col] : null;
    return [
        // Identifiants présents pour tout dossier, même seulement posé : les
        // colonnes VIN des sections ne sont remplies qu'à l'étape concernée.
        ['Dossier', [
            ['VIN', 'vin', 'txt', 20],
            ['Immatriculation', 'immat', 'txt', 12],
        ]],
        // Annexe du concessionnaire (ou caisse) : avant l'ouverture CIL, seule trace.
        ['Bon de commande', [
            ['N° du bon', 'n_bon', 'txt', 12],
            ['Date du bon', 'date_bon', 'date', 12],
            ['Prix du bon', 'montant_bon', 'num', 12],
        ]],
        ['Dossier ouvert CIL', [
            ["Date d'ouverture", $si('est_ouvert', 'date_ouverture'), 'date', 12],
            ['Date de paiement', $si('est_ouvert', 'date_paiement'), 'date', 12],
            ['Chrono', $si('est_ouvert', 'chrono'), 'txt', 16],
            ['VIN', $si('est_ouvert', 'vin'), 'txt', 20],
            ['Genre', fn($d) => $d['est_ouvert'] ? fin_categorie_libelle($d['genre']) : null, 'txt', 14],
            ['Client', $si('est_ouvert', 'client'), 'txt', 30],
            ['Montant plaques', $si('est_ouvert', 'mt_plaques'), 'num', 12],
            ['Montant sécurisation pose', $si('est_ouvert', 'mt_secupose'), 'num', 13],
            ['Montant', $si('est_ouvert', 'montant_dossier'), 'num', 12],
        ]],
        ['Dossier reçu', [
            ['Date de création', $si('est_recu', 'date_reception'), 'date', 12],
            ['Chrono (N° NSIIV si Reimmat sans chrono)', fn($d) => $d['est_recu'] ? fin_chrono_affiche($d) : null, 'txt', 18],
            ['N° NSIIV', $si('est_recu', 'nsiiv'), 'txt', 16],
            ['VIN', $si('est_recu', 'vin'), 'txt', 20],
            ['Genre', fn($d) => $d['est_recu'] ? fin_categorie_libelle($d['genre']) : null, 'txt', 14],
            ['Client', $si('est_recu', 'client'), 'txt', 30],
            ['Montant', $si('est_recu', 'montant_attendu'), 'num', 12],
        ]],
        ['', [
            ['Type enrôlement', fn($d) => FIN_CANAUX[$d['canal']] ?? null, 'txt', 12],
            ['Type de dossier', 'type_dossier', 'txt', 11],
        ]],
        ['Réconciliation', [
            ['VIN réconcilié', $si('est_reconcilie', 'vin'), 'txt', 20],
            ['Montant réconcilié', $si('est_reconcilie', 'montant_reconcilie'), 'num', 12],
            ['Date réconciliée', $si('est_reconcilie', 'date_reconciliation'), 'date', 12],
            ['Code rec.', 'code_rec', 'txt', 16],
            ['N° facture', 'n_facture', 'txt', 18],
            ['Payé par bon', fn($d) => $d['paye_par_bon'] ? 'Oui' : null, 'txt', 8],
        ]],
        ['Production', [
            ["Date d'installation", 'date_installation', 'date', 12],
            ['Statut', 'statut_brique', 'txt', 26],
            ['Plaque avant', 'plaque_avant', 'txt', 13],
            ['Plaque arrière', 'plaque_arriere', 'txt', 13],
            ['Date pose', 'date_pose', 'date', 12],
        ]],
        ['Paiement', [
            ['Payé en caisse', fn($d) => $d['montant_caisse'] ?? null, 'num', 12],
            ['Date paiement caisse', fn($d) => $d['date_paiement_caisse'] ?? null, 'date', 12],
            ['Montant payé', fn($d) => $d['montant_paye'] ?? null, 'num', 12],
            ['Reste à payer', fn($d) => $d['reste_a_payer'] ?? null, 'num', 12],
            ['Dont présumé payé chez CIL', fn($d) => $d['montant_cil_presume'] ?? null, 'num', 12],
            ['Trop-perçu', fn($d) => $d['trop_percu'] ?? null, 'num', 12],
        ]],
        ['Contrôle', [
            ['Montant attendu', 'montant_attendu', 'num', 12],
            ['Écart', 'ecart', 'num', 10],
            ['Étape', fn($d) => FIN_ETAPES[$d['etape']] ?? null, 'txt', 12],
            ['Exceptions', fn($d) => implode(' ; ', array_keys(array_filter(
                array_combine(array_values(fin_anomalies()), array_map(fn($k) => (bool)$d[$k], array_keys(fin_anomalies())))))), 'txt', 40],
        ]],
    ];
}

// Onglet « Tableau de bord » : les colonnes du tableau de bord remis par la
// Finance (TABLEAU DE BORD FINANCE.xlsx), dans son ordre et sous ses titres,
// sans colonne en plus. Même forme que fin_export_colonnes() ; un groupe
// marqué vertical (3e élément) est une colonne seule dont le titre occupe les
// deux lignes d'en-tête (Type enrôlement, Type de dossier).
// Tableau de bord à l'écran : le chrono, le VIN et l'immatriculation, répétés
// dans chaque section du fichier de la Finance (même valeur, le suivi n'a
// qu'une ligne par dossier), sont affichés une seule fois, figés à gauche
// avec le type d'enrôlement et le type de dossier (4e élément du groupe à
// true). L'export garde la disposition du fichier.
// Dossier complet : toutes les étapes de son circuit franchies. CIL : ouvert,
// reçu, réconcilié (ou payé par bon), posé. Reimmat, DGTTC, FDS, opération
// spéciale : pas d'ouverture CIL, seulement reçu, réconcilié, posé. Centres
// réglés en caisse (BKE, KGO, sans réconciliation X3) : la caisse en tient
// lieu (encaissé, ou soldé à FIN_TOLERANCE_ECART près, comme « Payé en caisse »).
function fin_complet_sql(): string {
    $sans_rec = implode(', ', array_map(fn($c) => get_db()->quote($c), FIN_CENTRES_SANS_RECONCILIATION));
    $caisse = "substring(chrono FROM '^[A-Z]{3}') IN ($sans_rec)"
            . (fin_paiements_pret() ? " AND reste_a_payer <= " . (int)FIN_TOLERANCE_ECART : " AND false");
    return "(est_recu AND est_pose AND (canal IS DISTINCT FROM 'CIL' OR est_ouvert)
             AND (est_reconcilie OR paye_par_bon OR ($caisse)))";
}

// Dossier sans chrono (ni CIL, ni Reimmat).
function fin_sans_chrono_sql(): string {
    return fin_reimat_pret() ? '(chrono IS NULL AND chrono_reimmat IS NULL)' : 'chrono IS NULL';
}

// Chrono affiché : chrono CIL, sinon chrono Reimmat (API Reimmat), sinon NSIIV.
function fin_chrono_affiche(array $d): ?string {
    return ($d['chrono'] ?? null) ?: (($d['chrono_reimmat'] ?? null) ?: ($d['nsiiv'] ?? null));
}

function fin_tableau_colonnes_ecran(): array {
    $ident = ['Chrono', 'VIN', 'VIN réconcilié', 'Immatriculation'];
    $groupes = [['Dossier', [
        // Reimmat : chrono de l'API Reimmat, sinon le numéro NSIIV.
        ['Chrono', fn($d) => fin_chrono_affiche($d), 'txt', 18],
        ['VIN', 'vin', 'txt', 20],
        ['Immatriculation', 'immat', 'txt', 12],
    ], false, true]];
    foreach (fin_tableau_colonnes() as $g) {
        if (in_array($g[0], ['Type enrôlement', 'Type de dossier'], true)) {
            array_push($groupes[0][1], ...$g[1]);
            continue;
        }
        $g[1] = array_values(array_filter($g[1], fn($c) => !in_array($c[0], $ident, true)));
        if ($g[1]) $groupes[] = $g;
    }
    return $groupes;
}

function fin_tableau_colonnes(): array {
    $si  = fn(string $drapeau, string $col) => fn(array $d) => $d[$drapeau] ? $d[$col] : null;
    $cat = fn(string $drapeau) => fn(array $d) => $d[$drapeau] ? fin_categorie_libelle($d['genre']) : null;
    return [
        ['Dossier ouvert CIL', [
            ["Date d'ouverture", $si('est_ouvert', 'date_ouverture'), 'date', 12],
            ['Chrono', $si('est_ouvert', 'chrono'), 'txt', 16],
            ['VIN', $si('est_ouvert', 'vin'), 'txt', 20],
            ['Genre', $cat('est_ouvert'), 'txt', 14],
            ['Client', $si('est_ouvert', 'client'), 'txt', 30],
            ['Montant', $si('est_ouvert', 'montant_dossier'), 'num', 12],
        ]],
        ['Dossier reçu', [
            ['Date de création', $si('est_recu', 'date_reception'), 'date', 12],
            ["Date d'immatriculation", fn($d) => $d['est_recu'] ? ($d['date_immatriculation'] ?? null) : null, 'date', 12],
            ['Immatriculation', $si('est_recu', 'immat'), 'txt', 12],
            // Reimmat : chrono de l'API Reimmat, sinon le numéro NSIIV.
            ['Chrono', fn($d) => $d['est_recu'] ? fin_chrono_affiche($d) : null, 'txt', 18],
            ['VIN', $si('est_recu', 'vin'), 'txt', 20],
            ['Genre', $cat('est_recu'), 'txt', 14],
            ['Client', $si('est_recu', 'client'), 'txt', 30],
            ['Montant', $si('est_recu', 'montant_attendu'), 'num', 12],
        ]],
        ['Type enrôlement', [['Type enrôlement', fn($d) => FIN_CANAUX[$d['canal']] ?? null, 'txt', 12]], true],
        ['Type de dossier', [['Type de dossier', 'type_dossier', 'txt', 11]], true],
        ['Réconciliation', [
            ['VIN réconcilié', $si('est_reconcilie', 'vin'), 'txt', 20],
            ['Montant réconcilié', $si('est_reconcilie', 'montant_reconcilie'), 'num', 12],
            ['Date réconciliée', $si('est_reconcilie', 'date_reconciliation'), 'date', 12],
        ]],
        // BKE / KGO : reliquat ou prix plein payé en caisse, au lieu de la réconciliation.
        ...(fin_paiements_pret() ? [['Caisse', [
            ['Situation', fn($d) => fin_reliquat($d)[0] ?? null, 'txt', 18],
            ['Payé en caisse', 'montant_caisse', 'num', 12],
            ['Date caisse', 'date_paiement_caisse', 'date', 12],
            ['Montant payé', fn($d) => fin_reliquat($d) ? $d['montant_paye'] : null, 'num', 12],
            ['Reste à payer', fn($d) => fin_reliquat($d) && (float)$d['reste_a_payer'] > 0 ? $d['reste_a_payer'] : null, 'num', 12],
        ]]] : []),
        ['Production', [
            ["Date d'installation", 'date_installation', 'date', 12],
            ['Statut', 'statut_brique', 'txt', 26],
            ['Plaque avant', 'plaque_avant', 'txt', 13],
            ['Plaque arrière', 'plaque_arriere', 'txt', 13],
            ['Date pose', 'date_pose', 'date', 12],
        ]],
    ];
}

/** Filtre « Caisse » : situations de paiement BKE / KGO, comme fin_reliquat() ;
 *  « Payé en caisse » et « Tout paiement en caisse » : tous centres. */
const FIN_SITUATIONS_CAISSE = [
    'reste'         => 'Reste à payer (à payer ou reliquat dû)',
    'a_payer'       => 'À payer',
    'reliquat_du'   => 'Reliquat dû',
    'reliquat_paye' => 'Reliquat payé',
    'paye_caisse'   => 'Payé en caisse',
    'caisse'        => 'Tout paiement en caisse',
];

/** Condition SQL d'une situation de FIN_SITUATIONS_CAISSE (mêmes règles que fin_reliquat()). */
function fin_situation_caisse_sql(string $s): ?string {
    $t = FIN_TOLERANCE_ECART;
    $reste = "reste_a_payer > $t AND COALESCE(etape, '') <> 'pose'";
    $solde = "reste_a_payer <= $t AND montant_caisse IS NOT NULL";
    // Paiement en caisse connu : point caisse, ou « ENCAISSER » dans l'export Caisse.
    $caisse = "(COALESCE(montant_caisse, 0) > 0 OR COALESCE(caisse_statut, '') = 'ENCAISSER')";
    return [
        'reste'         => "($reste)",
        'a_payer'       => "($reste AND COALESCE(montant_paye, 0) <= 0)",
        'reliquat_du'   => "($reste AND montant_paye > 0)",
        'reliquat_paye' => "($solde AND montant_caisse + $t < montant_attendu)",
        // Tous centres ; un dossier BKE / KGO qui doit encore un reliquat reste
        // dans « Reliquat dû ».
        'paye_caisse'   => "($caisse AND NOT COALESCE($reste, false))",
        'caisse'        => $caisse,
    ][$s] ?? null;
}

/**
 * Situation de paiement d'un dossier BKE / KGO (plus de réconciliation : le
 * client paie en caisse le reliquat jusqu'au prix homologué, ou le prix plein).
 * [libellé, classe de pastille], ou null hors BKE / KGO.
 */
function fin_reliquat(array $d): ?array {
    if (($d['reste_a_payer'] ?? null) === null) return null;
    if ((float)$d['reste_a_payer'] > FIN_TOLERANCE_ECART) {
        // La pose est bloquée tant qu'un reliquat est impayé : un dossier posé
        // avec un reste est un ancien dossier payé à l'ancien prix, rien de dû.
        if (($d['etape'] ?? '') === 'pose') return null;
        // Rien payé (nouveau dossier, prix plein en caisse) : « à payer ».
        return [(float)($d['montant_paye'] ?? 0) > 0 ? 'Reliquat dû' : 'À payer', 'reliquat'];
    }
    if (($d['montant_caisse'] ?? null) !== null)
        return [(float)$d['montant_caisse'] + FIN_TOLERANCE_ECART < (float)$d['montant_attendu'] ? 'Reliquat payé' : 'Payé en caisse', 'solde'];
    return null;
}

/** Valeur d'une colonne (fin_export_colonnes / fin_tableau_colonnes) pour un dossier. */
function fin_colonne_valeur(array $c, array $d) {
    return is_callable($c[1]) ? $c[1]($d) : ($d[$c[1]] ?? null);
}

function fin_xlsx_lettre(int $i): string {
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}

function fin_xlsx_cellule(string $ref, $v, string $type, int $style = 0): string {
    if ($v === null || $v === '' || $v === false) return '';
    if ($type === 'date') {
        $d = DateTime::createFromFormat('!Y-m-d', substr((string)$v, 0, 10), new DateTimeZone('UTC'));
        return $d ? "<c r=\"$ref\" s=\"3\"><v>" . (intdiv($d->getTimestamp(), 86400) + 25569) . '</v></c>' : '';
    }
    if ($type === 'num' && is_numeric($v)) return "<c r=\"$ref\" s=\"4\"><v>" . (0 + $v) . '</v></c>';
    $t = htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    return "<c r=\"$ref\" t=\"inlineStr\"" . ($style ? " s=\"$style\"" : '') . "><is><t xml:space=\"preserve\">$t</t></is></c>";
}

// Écrit l'export des dossiers filtrés dans un .xlsx, ligne à ligne : plus de
// 200 000 dossiers ne tiennent pas en mémoire dans PhpSpreadsheet.
// Renvoie [chemin du fichier temporaire, nombre de dossiers].
// $groupes : colonnes de l'export (par défaut fin_export_colonnes()).
function fin_exporter_xlsx(string $where, array $params, ?array $groupes = null): array {
    @set_time_limit(300);
    $groupes  = $groupes ?? fin_export_colonnes();
    $colonnes = array_merge(...array_map(fn($g) => $g[1], $groupes));
    $derniere = fin_xlsx_lettre(count($colonnes) - 1);

    $feuille = tempnam(sys_get_temp_dir(), 'finx_');
    $f = fopen($feuille, 'wb');
    fwrite($f, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="2" topLeftCell="A3" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/><cols>');
    foreach ($colonnes as $i => $c) fwrite($f, '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $c[3] . '" customWidth="1"/>');
    fwrite($f, '</cols><sheetData>');

    // Ligne 1 : groupes (fusionnés) ; ligne 2 : en-têtes.
    $l1 = $l2 = ''; $fusions = []; $i = 0;
    foreach ($groupes as $g) {
        [$titre, $cols] = $g;
        $vertical = !empty($g[2]);
        $deb = $i;
        foreach ($cols as $c) {
            $ref = fin_xlsx_lettre($i);
            $l1 .= ($i === $deb && $titre !== '') ? fin_xlsx_cellule($ref . '1', $titre, 'txt', 1) : "<c r=\"{$ref}1\" s=\"1\"/>";
            // Colonne seule à titre vertical : le titre couvre les deux lignes.
            $l2 .= $vertical ? "<c r=\"{$ref}2\" s=\"1\"/>" : fin_xlsx_cellule($ref . '2', $c[0], 'txt', 2);
            $i++;
        }
        if ($vertical) $fusions[] = fin_xlsx_lettre($deb) . '1:' . fin_xlsx_lettre($deb) . '2';
        elseif (count($cols) > 1 && $titre !== '') $fusions[] = fin_xlsx_lettre($deb) . '1:' . fin_xlsx_lettre($i - 1) . '1';
    }
    fwrite($f, '<row r="1" ht="20" customHeight="1">' . $l1 . '</row><row r="2" ht="30" customHeight="1">' . $l2 . '</row>');

    // Dossiers par lots de 5 000, du plus récent au plus ancien (pagination
    // par clé : date de référence puis clé du dossier).
    $r = 2; $curseur = null;
    do {
        $cond = $where; $p = $params;
        if ($curseur) {
            $cond .= " AND (COALESCE(date_ref, DATE '1900-01-01'), cle) < (CAST(? AS date), CAST(? AS varchar))";
            array_push($p, $curseur[0], $curseur[1]);
        }
        $lot = db_fetch_all("SELECT *, COALESCE(date_ref, DATE '1900-01-01') AS _tri FROM fin_dossiers WHERE $cond
                             ORDER BY COALESCE(date_ref, DATE '1900-01-01') DESC, cle DESC LIMIT 5000", $p);
        foreach ($lot as $d) {
            $r++;
            $x = '';
            foreach ($colonnes as $k => $c) {
                $v = fin_colonne_valeur($c, $d);
                $x .= fin_xlsx_cellule(fin_xlsx_lettre($k) . $r, $v, $c[2]);
            }
            fwrite($f, "<row r=\"$r\">$x</row>");
        }
        if ($lot) { $der = end($lot); $curseur = [$der['_tri'], $der['cle']]; }
    } while (count($lot) === 5000);

    fwrite($f, '</sheetData><autoFilter ref="A2:' . $derniere . max(2, $r) . '"/>');
    if ($fusions) fwrite($f, '<mergeCells count="' . count($fusions) . '">'
        . implode('', array_map(fn($m) => "<mergeCell ref=\"$m\"/>", $fusions)) . '</mergeCells>');
    fwrite($f, '</worksheet>');
    fclose($f);

    $xlsx = tempnam(sys_get_temp_dir(), 'finx_');
    $zip = new ZipArchive();
    if ($zip->open($xlsx, ZipArchive::OVERWRITE) !== true) { @unlink($feuille); throw new RuntimeException('Création du fichier Excel impossible.'); }
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $zip->addFromString('[Content_Types].xml', $xml
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>');
    $zip->addFromString('_rels/.rels', $xml
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/workbook.xml', $xml
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Dossiers" sheetId="1" r:id="rId1"/></sheets>'
        . '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">Dossiers!$A$2:$' . $derniere . '$' . max(2, $r) . '</definedName></definedNames>'
        . '</workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', $xml
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>');
    // Styles : 1 groupe (blanc sur marine), 2 en-tête (marine sur bleu pâle),
    // 3 date jj/mm/aaaa, 4 montant avec séparateur de milliers.
    $bord = '<left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right>'
          . '<top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom><diagonal/>';
    $zip->addFromString('xl/styles.xml', $xml
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/></numFmts>'
        . '<fonts count="3"><font><sz val="10"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="10"/><color rgb="FF06033A"/><name val="Calibri"/></font></fonts>'
        . '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF06033A"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE8ECF7"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border>' . $bord . '</border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>');
    $zip->addFile($feuille, 'xl/worksheets/sheet1.xml');
    $zip->close();
    @unlink($feuille);
    return [$xlsx, $r - 2];
}
