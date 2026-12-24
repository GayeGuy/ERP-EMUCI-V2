<?php
// ============================================================
//  includes/brique_croisement.php — essai de croisement des API de Brique
//
//  /optoplate/consommables/updated donne les plaques modifiées entre deux
//  dates, sans immatriculation, catégorie ni détail de désactivation. Cet
//  essai mesure ce qu'on retrouve en reliant :
//    1. consommables/updated            → plaque, bobine, VIN ;
//    2. optoplate/bobine/{rollId}       → immatriculation, type de plaque,
//                                         id du site, statut exact ;
//    3. brique/vin/{vin}                → genre du véhicule.
//
//  Lecture seule : rien n'est écrit en base. L'avancement est gardé en
//  session le temps de l'essai (sans nom de client), puis effacé.
//
//  Le serveur de recette (php -S) ne traite qu'une requête à la fois :
//  l'essai avance donc par étapes courtes (BC_ETAPE_SECONDES), appelées par
//  l'écran l'une après l'autre.
// ============================================================
require_once __DIR__ . '/brique.php';
require_once __DIR__ . '/optoplate_comparaison.php';

const BC_SESSION          = 'brique_croisement';
const BC_PLAQUES_MAX      = 1500;
const BC_ETAPE_SECONDES   = 3;
const BC_DELAI_MAX        = 10;   // par appel, même si le réglage Brique est plus long
const BC_ECHECS_DE_SUITE  = 5;

/** Texte utile d'une valeur d'API : « null », « string » (exemple de documentation) et vide valent null. */
function bc_txt(mixed $v): ?string {
    if (!is_scalar($v) || is_bool($v)) return null;
    $v = trim((string)$v);
    return $v === '' || in_array(strtolower($v), ['null', 'string'], true) ? null : $v;
}

/** Valeur d'un champ quel que soit l'usage des majuscules (nNsiiv, nnsiiv…). */
function bc_champ(array $ligne, string $nom): ?string {
    foreach ($ligne as $k => $v)
        if (strcasecmp((string)$k, $nom) === 0) return bc_txt($v);
    return null;
}

/** Genre du véhicule → type du point journalier (VP, CAM, SEMI, MOTO), ou null si non reconnu. */
function bc_type_vehicule(?string $genre): ?string {
    if ($genre === null) return null;
    $t = op_categorie_vers_type(preg_replace('/[\s_]+/', ' ', $genre));
    if ($t === 'AUTRE' && preg_match('/semi[\s_-]*remorque/i', $genre)) $t = 'SEMI';
    return $t === 'AUTRE' ? null : $t;
}

/** Plaques de la réponse « consommables modifiés », indexées par n° de consommable. */
function bc_plaques(array $lignes): array {
    $r = [];
    foreach ($lignes as $l) {
        if (!is_array($l) || ($id = bc_champ($l, 'consumableId')) === null) continue;
        $type = bc_champ($l, 'type');
        if ($type !== null && $type !== 'plate') continue;   // vignettes : pas dans l'import
        $r[$id] = [
            'bobine'  => bc_champ($l, 'rollId'),
            'vin'     => bc_champ($l, 'vin'),
            'dossier' => bc_champ($l, 'caseNumber'),
            'libelle' => bc_champ($l, 'status'),
            'site'    => bc_champ($l, 'installationSiteName') ?? bc_champ($l, 'site'),
            'pose'    => bc_champ($l, 'installationDate'),
            'maj'     => bc_champ($l, 'updatedOn'),
        ];
    }
    return $r;
}

/**
 * Complète $plaques (celles de la bobine $bobine) avec la réponse
 * optoplate/bobine : statut, id du site, et le véhicule de même VIN.
 */
function bc_completer_bobine(array &$plaques, string $bobine, array $lignes): void {
    foreach ($lignes as $l) {
        if (!is_array($l) || ($id = bc_champ($l, 'consumableId')) === null) continue;
        if (!isset($plaques[$id]) || $plaques[$id]['bobine'] !== $bobine) continue;
        $veh = null;
        foreach (is_array($l['vehicles'] ?? null) ? $l['vehicles'] : [] as $v) {
            if (!is_array($v)) continue;
            $veh ??= $v;
            if (bc_champ($v, 'vin') !== null && bc_champ($v, 'vin') === $plaques[$id]['vin']) { $veh = $v; break; }
        }
        $plaques[$id]['detail']      = true;
        $plaques[$id]['statut']      = bc_champ($l, 'status');
        $plaques[$id]['site_id']     = bc_champ($l, 'site');
        $plaques[$id]['immat']       = $veh ? bc_champ($veh, 'immat') : null;
        $plaques[$id]['type_plaque'] = $veh ? bc_champ($veh, 'typePlaque') : null;
    }
}

/**
 * Véhicule retenu dans la réponse brique/vin (une ligne par dossier) : le
 * dossier au n° NSIIV de la plaque, sinon le dernier mis à jour. Le genre
 * est celui du véhicule : pris sur un autre dossier s'il y manque.
 */
function bc_vehicule(array $lignes, array $dossiers): array {
    $lignes = array_values(array_filter($lignes, 'is_array'));
    usort($lignes, fn($a, $b) => [in_array(bc_champ($b, 'nNsiiv'), $dossiers, true), (string)bc_champ($b, 'dateMiseAJour')]
                             <=> [in_array(bc_champ($a, 'nNsiiv'), $dossiers, true), (string)bc_champ($a, 'dateMiseAJour')]);
    $r = ['genre' => null, 'immat' => null];
    foreach ($lignes as $l) {
        $r['genre'] ??= bc_champ($l, 'genreVehicule');
        $r['immat'] ??= bc_champ($l, 'immat');
    }
    return $r;
}

/** Démarre un essai : premier appel, avancement en session. Renvoie l'avancement (bc_avancement). */
function bc_demarrer(string $du, string $au, string $format): array {
    unset($_SESSION[BC_SESSION]);
    $r = brique_consulter_periode('optoplate', 'consommables/updated', $du, $au, $format);
    if (!$r['trouve']) throw new BriqueErreur('Aucun consommable modifié sur cette période.');
    $lignes = brique_liste($r['donnees']);
    if ($lignes === null) throw new BriqueErreur('Réponse inattendue : la liste des consommables n\'a pas été reconnue.');
    $plaques = bc_plaques($lignes);
    if (!$plaques) throw new BriqueErreur('Aucune plaque modifiée sur cette période (' . count($lignes) . ' ligne(s) reçue(s)).');
    if (count($plaques) > BC_PLAQUES_MAX)
        throw new BriqueErreur(count($plaques) . ' plaques sur cette période : ' . BC_PLAQUES_MAX . ' au plus par essai. Réduisez la période.');

    $bobines = array_values(array_unique(array_filter(array_column($plaques, 'bobine'), fn($v) => $v !== null)));
    $vins    = array_values(array_unique(array_filter(array_column($plaques, 'vin'), fn($v) => $v !== null)));
    $_SESSION[BC_SESSION] = [
        'jeton'   => bin2hex(random_bytes(8)),
        'periode' => "$du au $au",
        'lignes'  => count($lignes),
        'plaques' => $plaques,
        'vins'    => [],
        'file'    => array_merge(array_map(fn($b) => ['bobine', $b], $bobines), array_map(fn($v) => ['vin', $v], $vins)),
        'fait'    => 0,
        'nb'      => ['bobines' => count($bobines), 'vins' => count($vins)],
        'champs'  => ['updated' => brique_resume($r['donnees'])['champs'], 'bobine' => [], 'vin' => []],
        'appels'  => ['bobine' => ['ok' => 0, 'absent' => 0, 'echec' => 0, 'ms' => 0], 'vin' => ['ok' => 0, 'absent' => 0, 'echec' => 0, 'ms' => 0]],
        'erreurs' => [],
        'suite'   => 0,
    ];
    return bc_avancement();
}

function bc_avancement(): array {
    $e = $_SESSION[BC_SESSION];
    return ['jeton' => $e['jeton'], 'fait' => $e['fait'], 'total' => count($e['file']),
            'plaques' => count($e['plaques']), 'bobines' => $e['nb']['bobines'], 'vins' => $e['nb']['vins'],
            'fini' => $e['fait'] >= count($e['file'])];
}

/**
 * Étape suivante : des appels pendant BC_ETAPE_SECONDES au plus. À la fin,
 * renvoie en plus 'resume' (bc_resume) et efface l'avancement.
 */
function bc_avancer(string $jeton): array {
    if (!isset($_SESSION[BC_SESSION]) || !hash_equals($_SESSION[BC_SESSION]['jeton'], $jeton))
        throw new BriqueErreur('Cet essai n\'est plus en cours (un autre a été lancé, ou la session a expiré). Relancez-le.');
    $e  = &$_SESSION[BC_SESSION];
    $t0 = microtime(true);
    while ($e['fait'] < count($e['file']) && microtime(true) - $t0 < BC_ETAPE_SECONDES) {
        [$type, $valeur] = $e['file'][$e['fait']++];
        $a = &$e['appels'][$type];
        try {
            $r = brique_lire($type === 'bobine' ? 'optoplate' : 'brique', $type . '/' . rawurlencode($valeur), [], BC_DELAI_MAX);
            $e['suite'] = 0;
            $a['ms'] += $r['duree_ms'];
            $lignes = $r['trouve'] && is_array($r['donnees']) ? (brique_liste($r['donnees']) ?? [$r['donnees']]) : [];
            $a[$lignes ? 'ok' : 'absent']++;
            $e['champs'][$type] = array_values(array_unique(array_merge($e['champs'][$type], brique_resume($lignes)['champs'], bc_champs_vehicules($lignes))));
            if ($type === 'bobine') bc_completer_bobine($e['plaques'], $valeur, $lignes);
            elseif ($lignes) {
                $dossiers = array_column(array_filter($e['plaques'], fn($p) => $p['vin'] === $valeur), 'dossier');
                $e['vins'][$valeur] = bc_vehicule($lignes, array_filter($dossiers));
            }
        } catch (BriqueErreur $x) {
            $a['echec']++;
            $m = $x->getMessage();
            if (isset($e['erreurs'][$m]) || count($e['erreurs']) < 10) $e['erreurs'][$m] = ($e['erreurs'][$m] ?? 0) + 1;
            if (++$e['suite'] >= BC_ECHECS_DE_SUITE) {
                unset($a, $e, $_SESSION[BC_SESSION]);
                throw new BriqueErreur('Essai arrêté après ' . BC_ECHECS_DE_SUITE . " échecs de suite. Dernier message : $m");
            }
        }
        unset($a);
    }
    $r = bc_avancement();
    if ($r['fini']) {
        $r['resume'] = bc_resume($e, db_fetch_all("SELECT nom, nom_emuci FROM sites WHERE actif=1"),
                                 bc_bobines_connues(array_column($e['plaques'], 'bobine')));
        unset($e, $_SESSION[BC_SESSION]);
    }
    return $r;
}

/** Champs des véhicules imbriqués dans les lignes d'une bobine : « vehicles.immat »… */
function bc_champs_vehicules(array $lignes): array {
    $r = [];
    foreach ($lignes as $l)
        foreach (is_array($l['vehicles'] ?? null) ? $l['vehicles'] : [] as $v)
            if (is_array($v)) foreach (array_keys($v) as $k) $r["vehicles.$k"] = true;
    return array_keys($r);
}

/** Bobines de la liste qui existent dans l'ERP : [numéro => true]. */
function bc_bobines_connues(array $numeros): array {
    $r = [];
    foreach (array_chunk(array_values(array_unique(array_filter($numeros))), 500) as $lot)
        foreach (db_fetch_all('SELECT numero FROM op_bobines WHERE numero IN (' . implode(',', array_fill(0, count($lot), '?')) . ')', $lot) as $b)
            $r[$b['numero']] = true;
    return $r;
}

/** Bilan de l'essai : taux par information, genres, statuts, appels. Sans VIN, immatriculation ni nom. */
function bc_resume(array $e, array $sites, array $bobines_erp): array {
    $noms_sites = [];
    foreach ($sites as $s)
        foreach ([$s['nom_emuci'] ?? '', $s['nom'] ?? ''] as $n)
            if (trim((string)$n) !== '') $noms_sites[mb_strtolower(trim((string)$n))] = true;

    $infos = [];
    $noter = function (string $cle, bool $ok, string $id) use (&$infos): void {
        $infos[$cle] ??= ['ok' => 0, 'total' => 0, 'manque' => []];
        $infos[$cle]['total']++;
        if ($ok) $infos[$cle]['ok']++;
        elseif (count($infos[$cle]['manque']) < 5) $infos[$cle]['manque'][] = $id;
    };
    $genres = []; $statuts = []; $sites_inconnus = []; $immat = ['egales' => 0, 'differentes' => 0]; $desactivees = 0;
    foreach ($e['plaques'] as $id => $p) {
        $id     = (string)$id;
        $v      = $p['vin'] !== null ? ($e['vins'][$p['vin']] ?? null) : null;
        $genre  = $v['genre'] ?? null;
        $statut = $p['statut'] ?? null;
        $lib    = mb_strtolower((string)$p['libelle']);
        $noter('bobine', $p['bobine'] !== null, $id);
        $noter('bobine_erp', $p['bobine'] !== null && isset($bobines_erp[$p['bobine']]), $id);
        $noter('vin', $p['vin'] !== null, $id);
        $noter('detail', !empty($p['detail']), $id);
        $noter('statut', $statut !== null, $id);
        $noter('immat', ($p['immat'] ?? $v['immat'] ?? null) !== null, $id);
        $noter('type_plaque', ($p['type_plaque'] ?? null) !== null, $id);
        $noter('site_id', ($p['site_id'] ?? null) !== null, $id);
        $connu = $p['site'] !== null && isset($noms_sites[mb_strtolower($p['site'])]);
        $noter('site_erp', $connu, $id);
        if (!$connu && $p['site'] !== null) $sites_inconnus[$p['site']] = ($sites_inconnus[$p['site']] ?? 0) + 1;
        $noter('genre', $genre !== null, $id);
        $noter('categorie', bc_type_vehicule($genre) !== null, $id);
        if (str_starts_with($lib, 'pos')) $noter('pose', $p['pose'] !== null, $id);
        $noter('impression', $p['pose'] !== null || $p['maj'] !== null, $id);
        if ($statut === 'declared_broken' || str_starts_with($lib, 'désactiv')) {
            $desactivees++;
            $noter('date_desactivation', $p['maj'] !== null, $id);
        }
        if (($p['immat'] ?? null) !== null && ($v['immat'] ?? null) !== null)
            $immat[mb_strtoupper($p['immat']) === mb_strtoupper($v['immat']) ? 'egales' : 'differentes']++;
        $statuts[($p['libelle'] ?? '(vide)') . ' → ' . ($statut ?? '(inconnu)')] = ($statuts[($p['libelle'] ?? '(vide)') . ' → ' . ($statut ?? '(inconnu)')] ?? 0) + 1;
        if ($genre !== null) {
            $genres[$genre] ??= ['genre' => $genre, 'type' => bc_type_vehicule($genre), 'plaques' => 0, 'series' => []];
            $genres[$genre]['plaques']++;
            $s = strtoupper($id[0]);   // 1re lettre du consommable : type du PMMA (A, B, C, D)
            $genres[$genre]['series'][$s] = ($genres[$genre]['series'][$s] ?? 0) + 1;
        }
    }
    foreach ($genres as &$g) ksort($g['series']);
    unset($g);
    usort($genres, fn($a, $b) => $b['plaques'] <=> $a['plaques']);
    arsort($statuts);
    arsort($sites_inconnus);

    // Un champ de désactivation apparaîtrait ici le jour où l'API l'ajoute.
    $tous = array_merge(...array_values($e['champs']));
    return [
        'periode'        => $e['periode'],
        'lignes'         => $e['lignes'],
        'plaques'        => count($e['plaques']),
        'desactivees'    => $desactivees,
        'champs_desact'  => array_values(array_unique(array_filter($tous, fn($c) => (bool)preg_match('/d[ée]?s?activ|disable|deactiv|motif|reason/iu', $c) && strcasecmp($c, 'motifrejet') !== 0))),
        'infos'          => $infos,
        'genres'         => $genres,
        'statuts'        => array_map(fn($k, $n) => [$k, $n], array_keys($statuts), $statuts),
        'sites_inconnus' => array_slice(array_map(fn($k, $n) => [(string)$k, $n], array_keys($sites_inconnus), $sites_inconnus), 0, 30),
        'immat'          => $immat,
        'champs'         => $e['champs'],
        'appels'         => $e['appels'],
        'erreurs'        => array_map(fn($k, $n) => [(string)$k, $n], array_keys($e['erreurs']), $e['erreurs']),
    ];
}
