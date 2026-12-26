<?php
// ============================================================
//  includes/brique_stock.php — essai de comparaison du stock de bobines
//
//  Compare, pour un site, le stock de l'ERP (op_bobines.films_restants) au
//  stock d'Optotrace lu par l'API (optotrace/bobine/{n°} → inStock).
//
//  L'API ne sait ni lister les bobines d'un site ni dater leur dernière
//  utilisation : l'ERP le fait lui-même.
//    1. Liste : ses propres bobines, plus celles qu'OptoPlate a vues sur ce
//       site ces derniers jours (optoplate/consommables/updated), qui
//       révèlent une bobine absente de l'ERP ou rangée ailleurs.
//    2. Dernière utilisation : la plus récente entre la dernière plaque
//       connue d'OptoPlate et le dernier point journalier.
//
//  L'API donne le stock du moment, jamais celui d'une date passée : les deux
//  stocks sont donc lus au même instant, sans choix de date.
//
//  Lecture seule : aucun stock n'est corrigé, aucun point validé.
//  L'avancement est en session, par étapes courtes, comme l'essai de
//  croisement (includes/brique_croisement.php).
// ============================================================
require_once __DIR__ . '/brique_croisement.php';

const BS_SESSION      = 'brique_stock';
const BS_JOURS        = 15;   // jours relus dans OptoPlate et dans les points
const BS_JOURS_ECHECS = 2;    // échecs de suite avant de renoncer à cette relecture

/** Site de l'ERP auquel ce nom de site est rattaché : même règle que l'import OptoPlate. */
function bs_site_id(?string $nom): ?int {
    static $sites = null;
    $sites ??= db_fetch_all("SELECT id, nom, nom_emuci FROM sites WHERE actif=1 ORDER BY nom");
    return $nom === null ? null : trouver_site_id($nom, $sites);
}

/** Date et heure d'une réponse d'API (avec fuseau) en heure locale, ou null. */
function bs_date(?string $v): ?string {
    if ($v === null) return null;
    try { return (new DateTimeImmutable($v))->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'); }
    catch (Exception) { return null; }
}

/**
 * Relève dans $vues les bobines d'une réponse « consommables modifiés » :
 * [n° => ['dernier' => date|null, 'sites' => [nom du site => true]]].
 * La date est celle de la pose, sinon celle de la mise à jour (plaque
 * imprimée mais pas posée) : l'API ne donne pas la date d'impression.
 */
function bs_relever(array &$vues, array $lignes): void {
    foreach ($lignes as $l) {
        if (!is_array($l) || ($n = bc_champ($l, 'rollId')) === null) continue;
        $vues[$n] ??= ['dernier' => null, 'sites' => []];
        $d = bs_date(bc_champ($l, 'installationDate') ?? bc_champ($l, 'updatedOn'));
        if ($d !== null && $d > (string)$vues[$n]['dernier']) $vues[$n]['dernier'] = $d;
        $site = bc_champ($l, 'installationSiteName') ?? bc_champ($l, 'site');
        if ($site !== null) $vues[$n]['sites'][$site] = true;
    }
}

/** Démarre un essai. $portee : 'recentes' (utilisées ces BS_JOURS jours) ou 'toutes' (toutes les bobines actives du site). */
function bs_demarrer(int $site_id, string $portee): array {
    unset($_SESSION[BS_SESSION]);
    if (($pb = brique_indisponible()) !== null) throw new BriqueErreur($pb);
    if (!in_array($portee, ['recentes', 'toutes'], true)) throw new BriqueErreur('Choix des bobines inconnu.');
    $site = db_fetch_one("SELECT id, nom FROM sites WHERE id=? AND actif=1", [$site_id]);
    if (!$site) throw new BriqueErreur('Choisissez un site.');
    $jours = [];
    for ($i = 0; $i < BS_JOURS; $i++) $jours[] = date('Y-m-d', strtotime("-$i day"));
    $_SESSION[BS_SESSION] = [
        'jeton'   => bin2hex(random_bytes(8)),
        'site'    => ['id' => (int)$site['id'], 'nom' => $site['nom']],
        'portee'  => $portee,
        'jours'   => $jours, 'jours_lus' => 0, 'jours_faits' => 0,
        'vues'    => [],
        'sites_vus' => [],          // sites où OptoPlate a vu des bobines
        'bobines' => null,          // connue après la relecture des jours
        'fait'    => 0,
        'lignes'  => [],
        'erreurs' => [],
        'suite'   => 0,
    ];
    return bs_avancement();
}

function bs_avancement(): array {
    $e = $_SESSION[BS_SESSION];
    $liste = $e['bobines'] === null;
    return ['jeton' => $e['jeton'], 'phase' => $liste ? 'jours' : 'bobines',
            'fait'  => $liste ? $e['jours_faits'] : $e['fait'],
            'total' => $liste ? count($e['jours']) : count($e['bobines']),
            'fini'  => !$liste && $e['fait'] >= count($e['bobines'])];
}

/** Sites où OptoPlate a vu des bobines : [nom OptoPlate, site de l'ERP ou null, nombre de bobines]. */
function bs_sites_vus(array $vues): array {
    $nb = [];
    foreach ($vues as $v) foreach (array_keys($v['sites']) as $s) $nb[$s] = ($nb[$s] ?? 0) + 1;
    arsort($nb);
    $noms = array_column(db_fetch_all("SELECT id, nom FROM sites"), 'nom', 'id');
    return array_map(fn($s, $n) => [(string)$s, $noms[bs_site_id((string)$s) ?? 0] ?? null, $n], array_keys($nb), $nb);
}

/** Numéros des bobines à comparer, les plus récemment utilisées d'abord. */
function bs_choisir_bobines(array $site, string $portee, array $vues): array {
    $ici    = array_filter($vues, fn($v) => in_array($site['id'], array_map(fn($s) => bs_site_id((string)$s), array_keys($v['sites'])), true));
    $depuis = date('Y-m-d', strtotime('-' . (BS_JOURS - 1) . ' day'));
    $points = array_column(db_fetch_all(
        "SELECT b.numero, MAX(p.date_point) AS jour
           FROM op_films_utilises f
           JOIN op_points_journaliers p ON p.id = f.point_id
           JOIN op_bobines b ON b.id = f.bobine_id
          WHERE p.site_id=? AND p.date_point >= ? AND p.statut <> 'rejete' AND f.films_utilises + f.films_endommages > 0
          GROUP BY b.numero", [$site['id'], $depuis]), 'jour', 'numero');
    $r = [];
    foreach ($ici as $n => $v)    $r[(string)$n] = (string)$v['dernier'];
    foreach ($points as $n => $j) $r[(string)$n] = max($r[(string)$n] ?? '', (string)$j);
    if ($portee === 'toutes')
        foreach (db_fetch_all("SELECT numero FROM op_bobines WHERE site_id=? AND statut IN ('en_cours','en_stock')", [$site['id']]) as $b)
            $r[$b['numero']] ??= '';
    uksort($r, fn($a, $b) => [$r[$b], (string)$a] <=> [$r[$a], (string)$b]);
    return array_map('strval', array_keys($r));
}

/** Ce que l'ERP sait d'une bobine à cet instant, ou null si elle n'y est pas. */
function bs_bobine_erp(string $numero): ?array {
    $attente = db_colonne_existe('op_points_journaliers', 'stock_deduit')
        ? "(SELECT COALESCE(SUM(f.films_utilises + f.films_endommages),0) FROM op_films_utilises f
              JOIN op_points_journaliers p ON p.id = f.point_id
             WHERE f.bobine_id = b.id AND p.stock_deduit = 0 AND p.statut <> 'rejete')" : '0';
    return db_fetch_one(
        "SELECT b.films_restants, b.qte_initiale, b.type_code, b.format, b.statut, b.site_id, s.nom AS site,
                $attente AS en_attente,
                (SELECT MAX(p.date_point) FROM op_films_utilises f JOIN op_points_journaliers p ON p.id = f.point_id
                  WHERE f.bobine_id = b.id AND p.statut <> 'rejete' AND f.films_utilises + f.films_endommages > 0) AS dernier_point
           FROM op_bobines b LEFT JOIN sites s ON s.id = b.site_id
          WHERE b.numero = ?", [$numero]) ?: null;
}

/**
 * Ligne de comparaison d'une bobine. $api : réponse d'Optotrace, null si
 * elle n'y est pas ; $erp : bs_bobine_erp() ; $vue : relevé d'OptoPlate.
 * L'écart suit la règle du contrôle de stock : ERP moins Optotrace.
 */
function bs_comparer(string $numero, ?array $erp, ?array $api, ?array $vue, array $site): array {
    $entier  = fn(?string $v): ?int => $v !== null && preg_match('/^-?\d+$/', $v) ? (int)$v : null;
    $stock   = $api ? $entier(bc_champ($api, 'inStock')) : null;
    $utilise = $api ? $entier(bc_champ($api, 'inUse')) : null;
    $notes   = [];
    $etat = match (true) {
        $api === null && $erp === null => 'inconnue',
        $api === null                  => 'absente_optotrace',
        $stock === null                => 'illisible',
        $erp === null                  => 'absente_erp',
        default                        => (int)$erp['films_restants'] === $stock ? 'egal' : 'ecart',
    };
    $ecart = in_array($etat, ['egal', 'ecart'], true) ? (int)$erp['films_restants'] - $stock : null;

    if ($etat === 'inconnue')          $notes[] = 'Vue dans OptoPlate, absente de l\'ERP et d\'Optotrace';
    if ($etat === 'absente_optotrace') $notes[] = 'Inconnue d\'Optotrace';
    if ($etat === 'absente_erp')       $notes[] = 'Absente de l\'ERP';
    if ($etat === 'illisible')         $notes[] = 'Stock illisible dans la réponse d\'Optotrace';
    if ($erp !== null) {
        if (!in_array($erp['statut'], ['en_cours', 'en_stock'], true))
            $notes[] = 'Dans l\'ERP : ' . (['epuisee' => 'épuisée', 'retiree' => 'retirée'][$erp['statut']] ?? str_replace('_', ' ', (string)$erp['statut']));
        if ((int)$erp['site_id'] !== $site['id'])
            $notes[] = $erp['site'] !== null ? "Dans l'ERP, rangée à {$erp['site']}" : 'Sans site dans l\'ERP';
        if ((int)$erp['en_attente'] > 0 && $etat === 'ecart')
            $notes[] = (int)$erp['en_attente'] . ' film(s) dans un point pas encore validé'
                . ((int)$erp['en_attente'] === $ecart ? ' : explique l\'écart' : '');
    }
    if ($api !== null) {
        $site_api = bc_champ($api, 'site');
        if ($site_api !== null && bs_site_id($site_api) !== (int)($erp['site_id'] ?? $site['id'])) $notes[] = "Dans Optotrace, à $site_api";
        $type_api = bc_champ($api, 'type');
        $type_erp = $erp !== null ? (bc_txt($erp['format']) ?? bc_txt($erp['type_code'])) : null;
        if ($type_api !== null && $type_erp !== null && strcasecmp($type_api, $type_erp) !== 0) $notes[] = "Type $type_erp dans l'ERP, $type_api dans Optotrace";
        if ($erp !== null && $stock !== null && $utilise !== null && $stock + $utilise !== (int)$erp['qte_initiale'])
            $notes[] = 'Capacité ' . (int)$erp['qte_initiale'] . ' dans l\'ERP, ' . ($stock + $utilise) . ' dans Optotrace';
    }
    // Dernière utilisation : la plus récente des deux. À jour égal,
    // OptoPlate, qui donne aussi l'heure.
    $point = $erp['dernier_point'] ?? null;
    $opto  = $vue['dernier'] ?? null;
    $d_opto = $opto !== null && ($point === null || substr($opto, 0, 10) >= substr((string)$point, 0, 10));
    return [
        'numero'    => $numero,
        'type'      => bc_txt($erp['format'] ?? null) ?? bc_txt($erp['type_code'] ?? null) ?? ($api ? bc_champ($api, 'type') : null),
        'etat'      => $etat,
        'stock_erp' => $erp !== null ? (int)$erp['films_restants'] : null,
        'stock_api' => $stock,
        'utilise'   => $utilise,
        'ecart'     => $ecart,
        'dernier'   => $d_opto ? date('d/m/Y H:i', strtotime($opto)) : ($point !== null ? date('d/m/Y', strtotime((string)$point)) : null),
        'source'    => $d_opto ? 'OptoPlate' : ($point !== null ? 'point journalier' : null),
        'notes'     => $notes,
    ];
}

/** Note un échec d'appel ; renvoie le nombre d'échecs de suite. */
function bs_noter_echec(array &$e, string $message): int {
    if (isset($e['erreurs'][$message]) || count($e['erreurs']) < 10) $e['erreurs'][$message] = ($e['erreurs'][$message] ?? 0) + 1;
    return ++$e['suite'];
}

/**
 * Étape suivante, BC_ETAPE_SECONDES au plus : relecture des jours, puis
 * comparaison des bobines. À la fin, renvoie en plus 'resume'.
 */
function bs_avancer(string $jeton): array {
    if (!isset($_SESSION[BS_SESSION]) || !hash_equals($_SESSION[BS_SESSION]['jeton'], $jeton))
        throw new BriqueErreur('Cet essai n\'est plus en cours (un autre a été lancé, ou la session a expiré). Relancez-le.');
    $e  = &$_SESSION[BS_SESSION];
    $t0 = microtime(true);
    while ($e['bobines'] === null && microtime(true) - $t0 < BC_ETAPE_SECONDES) {
        $jour = $e['jours'][$e['jours_faits']++];
        try {
            $r = brique_lire('optoplate', 'consommables/updated', ['dateFrom' => $jour, 'dateTo' => $jour], BC_DELAI_MAX);
            bs_relever($e['vues'], $r['trouve'] ? (brique_liste($r['donnees']) ?? []) : []);
            $e['jours_lus']++;
            $e['suite'] = 0;
        } catch (BriqueErreur $x) {
            // Sans cette relecture, la comparaison reste utile : on continue.
            if (bs_noter_echec($e, $x->getMessage()) >= BS_JOURS_ECHECS) $e['jours_faits'] = count($e['jours']);
        }
        if ($e['jours_faits'] >= count($e['jours'])) {
            $e['bobines'] = bs_choisir_bobines($e['site'], $e['portee'], $e['vues']);
            $e['sites_vus'] = bs_sites_vus($e['vues']);
            $e['vues']    = array_intersect_key($e['vues'], array_flip($e['bobines']));
            $e['suite']   = 0;
        }
    }
    while ($e['bobines'] !== null && $e['fait'] < count($e['bobines']) && microtime(true) - $t0 < BC_ETAPE_SECONDES) {
        $n = $e['bobines'][$e['fait']++];
        try {
            $r   = brique_lire('optotrace', 'bobine/' . rawurlencode($n), [], BC_DELAI_MAX);
            $api = $r['trouve'] && is_array($r['donnees']) && $r['donnees'] ? $r['donnees'] : null;
            if ($api !== null && array_is_list($api)) $api = is_array($api[0]) ? $api[0] : null;
            $e['suite'] = 0;
            // Stock de l'ERP lu juste après la réponse : même instant.
            $e['lignes'][] = bs_comparer($n, bs_bobine_erp($n), $api, $e['vues'][$n] ?? null, $e['site']);
        } catch (BriqueErreur $x) {
            $m = $x->getMessage();
            $e['lignes'][] = ['etat' => 'echec', 'notes' => ['Pas de réponse : non comparée']] + bs_comparer($n, bs_bobine_erp($n), null, $e['vues'][$n] ?? null, $e['site']);
            if (bs_noter_echec($e, $m) >= BC_ECHECS_DE_SUITE) {
                unset($e, $_SESSION[BS_SESSION]);
                throw new BriqueErreur('Essai arrêté après ' . BC_ECHECS_DE_SUITE . " échecs de suite. Dernier message : $m");
            }
        }
    }
    $r = bs_avancement();
    if ($r['fini']) {
        $r['resume'] = [
            'site'      => $e['site']['nom'],
            'portee'    => $e['portee'],
            'heure'     => date('d/m/Y à H:i'),
            'jours'     => count($e['jours']),
            'jours_lus' => $e['jours_lus'],
            'sites_vus' => array_slice($e['sites_vus'], 0, 60),
            'etats'     => array_count_values(array_column($e['lignes'], 'etat')),
            'lignes'    => $e['lignes'],
            'erreurs'   => array_map(fn($k, $n) => [(string)$k, $n], array_keys($e['erreurs']), $e['erreurs']),
        ];
        unset($e, $_SESSION[BS_SESSION]);
    }
    return $r;
}
