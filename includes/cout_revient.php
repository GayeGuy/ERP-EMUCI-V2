<?php
// ============================================================
//  includes/cout_revient.php — Coût de revient des films et coût des casses
//  (pages/cout_revient.php, sql/migration_cout_revient.sql).
//
//  ── Ce qui est compté ──
//  Les films des points journaliers VALIDÉS (point 18h et historique), comme
//  les indicateurs de production (conso_source_bobines(true)) : posés =
//  films_utilises, cassés = films_endommages, non conformes = non_conformes
//  (films reçus défectueux, sql/migration_films_nc_numero_consommable.sql ;
//  ignorés tant que la colonne n'existe pas). Les sorties saisies à la main
//  hors point journalier (consommations_bobines) n'ont ni date de pose ni
//  distinction posé / cassé : elles ne sont pas comptées ici.
//
//  ── Valorisation ──
//  Coût d'un film = prix de la bobine en vigueur le jour du point
//  (op_prix_bobines, dernière date d'effet <= jour ; avant le premier prix
//  connu, ce premier prix) / films par bobine du type (op_types_bobines).
//  Un type sans prix n'est pas valorisé : ses films sont comptés à part
//  (« non valorisés ») pour ne pas fausser le coût par plaque.
//  La valorisation se fait en PHP sur des lignes agrégées (site, jour,
//  type) : pas de LATERAL ni de fonction propre à PostgreSQL, la requête
//  passe telle quelle sur la branche MySQL.
//
//  ── Contrôle OptoPlate ──
//  cr_controle_optoplate() interroge OptoPlate (opto_consulter : en direct
//  si cette voie est active, sinon par Brique) pour une bobine et compare
//  ses plaques posées / déclarées cassées aux totaux de l'ERP.
// ============================================================
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/optoplate_direct.php';

/** La migration est-elle jouée sur cette base ? */
function cr_pret(): bool {
    static $ok = null;
    return $ok ??= (bool)db_fetch_value(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'op_prix_bobines'");
}

/** Types de bobine : code => [libelle, films_par_bobine, actif]. */
function cr_types(): array {
    static $t = null;
    if ($t !== null) return $t;
    $t = [];
    foreach (db_fetch_all("SELECT code, libelle, films_par_bobine, actif FROM op_types_bobines ORDER BY code") as $r)
        $t[$r['code']] = ['libelle' => $r['libelle'], 'films' => max(1, (int)$r['films_par_bobine']), 'actif' => (int)$r['actif'] === 1];
    return $t;
}

/** Prix connus : type_code => [[date_effet, prix], …] par date croissante. */
function cr_prix_tous(): array {
    if (!cr_pret()) return [];
    $p = [];
    foreach (db_fetch_all("SELECT type_code, prix_bobine, date_effet FROM op_prix_bobines ORDER BY type_code, date_effet") as $r)
        $p[$r['type_code']][] = [(string)$r['date_effet'], (float)$r['prix_bobine']];
    return $p;
}

/** Prix de la bobine en vigueur à une date, ou null si le type n'a aucun prix. */
function cr_prix_a_date(array $prix, string $type, string $date): ?float {
    if (empty($prix[$type])) return null;
    $retenu = $prix[$type][0][1];            // avant le premier prix connu : ce premier prix
    foreach ($prix[$type] as [$d, $v]) {
        if ($d > $date) break;
        $retenu = $v;
    }
    return $retenu;
}

/** Coût d'un film d'un type à une date, ou null si non valorisable. */
function cr_cout_film(array $prix, string $type, string $date): ?float {
    $p = cr_prix_a_date($prix, $type, $date);
    if ($p === null) return null;
    $films = cr_types()[$type]['films'] ?? 0;
    return $films > 0 ? $p / $films : null;
}

/** Filtre commun : points validés de production sur la période (et le site). */
function cr_filtre_points(string $du, string $au, int $site, string $alias = 'p'): array {
    $sql = "$alias.statut = 'valide' AND $alias.type_point IN ('point_18h','historique') AND $alias.date_point BETWEEN ? AND ?";
    $params = [$du, $au];
    if ($site > 0) { $sql .= " AND $alias.site_id = ?"; $params[] = $site; }
    return [$sql, $params];
}

/** Accumulateur vide. */
function cr_zero(): array {
    return ['poses' => 0, 'casses' => 0, 'nc' => 0, 'cout_poses' => 0.0, 'cout_casses' => 0.0, 'cout_nc' => 0.0,
            'non_valorises' => 0, 'poses_valorises' => 0];
}

/** Ajoute une ligne (posés, cassés, non conformes, coût d'un film ou null) à un accumulateur. */
function cr_ajouter(array &$acc, int $poses, int $casses, int $nc, ?float $cout_film): void {
    $acc['poses']  += $poses;
    $acc['casses'] += $casses;
    $acc['nc']     += $nc;
    if ($cout_film === null) { $acc['non_valorises'] += $poses + $casses + $nc; return; }
    $acc['poses_valorises'] += $poses;
    $acc['cout_poses']  += $poses  * $cout_film;
    $acc['cout_casses'] += $casses * $cout_film;
    $acc['cout_nc']     += $nc     * $cout_film;
}

/** Indicateurs dérivés d'un accumulateur. */
function cr_indicateurs(array $a): array {
    $films = $a['poses'] + $a['casses'] + $a['nc'];
    $a['films']        = $films;
    $a['cout_total']   = $a['cout_poses'] + $a['cout_casses'] + $a['cout_nc'];
    $a['taux_casse']   = $films > 0 ? 100 * $a['casses'] / $films : 0.0;
    // Coût matière d'une plaque posée, pertes incluses : seuls les films
    // valorisés entrent au dénominateur, sinon un type sans prix ferait
    // baisser le coût apparent.
    $a['cout_par_plaque'] = $a['poses_valorises'] > 0 ? $a['cout_total'] / $a['poses_valorises'] : null;
    return $a;
}

/**
 * Production valorisée de la période : ['total' => …, 'sites' => [id => …],
 * 'types' => [code => …]]. Chaque entrée porte poses, casses, nc, films,
 * cout_poses, cout_casses, cout_nc, cout_total, taux_casse, cout_par_plaque,
 * non_valorises.
 */
function cr_production(string $du, string $au, int $site = 0): array {
    [$w, $params] = cr_filtre_points($du, $au, $site);
    $nc = db_colonne_existe('op_films_utilises', 'non_conformes') ? 'SUM(fu.non_conformes)' : '0';
    $lignes = db_fetch_all(
        "SELECT p.site_id, p.date_point, b.type_code,
                SUM(fu.films_utilises) AS poses, SUM(fu.films_endommages) AS casses, $nc AS nc
           FROM op_films_utilises fu
           JOIN op_points_journaliers p ON p.id = fu.point_id
           JOIN op_bobines b            ON b.id = fu.bobine_id
          WHERE $w
          GROUP BY p.site_id, p.date_point, b.type_code", $params);

    $prix  = cr_prix_tous();
    $total = cr_zero();
    $sites = $types = [];
    foreach ($lignes as $l) {
        $cf = cr_cout_film($prix, (string)$l['type_code'], (string)$l['date_point']);
        $po = (int)$l['poses']; $ca = (int)$l['casses']; $nc = (int)$l['nc'];
        cr_ajouter($total, $po, $ca, $nc, $cf);
        $sites[(int)$l['site_id']] ??= cr_zero();
        cr_ajouter($sites[(int)$l['site_id']], $po, $ca, $nc, $cf);
        $types[(string)$l['type_code']] ??= cr_zero();
        cr_ajouter($types[(string)$l['type_code']], $po, $ca, $nc, $cf);
    }
    $sites = array_map('cr_indicateurs', $sites);
    $types = array_map('cr_indicateurs', $types);
    uasort($sites, fn($a, $b) => $b['cout_casses'] <=> $a['cout_casses'] ?: $b['casses'] <=> $a['casses']);
    ksort($types);
    return ['total' => cr_indicateurs($total), 'sites' => $sites, 'types' => $types];
}

/**
 * Casses de films justifiées (op_endommagements) sur la période, valorisées :
 * ['personnes' => [nom => [films, cout]], 'causes' => […], 'etapes' => […],
 *  'films' => n, 'non_valorises' => n]. Une ligne d'op_endommagements = un film.
 */
function cr_casses_detail(string $du, string $au, int $site = 0): array {
    [$w, $params] = cr_filtre_points($du, $au, $site);
    $film = db_colonne_existe('op_endommagements', 'objet') ? " AND COALESCE(e.objet,'film') = 'film'" : '';
    $lignes = db_fetch_all(
        "SELECT e.personne, e.cause, e.etape, p.date_point, b.type_code, COUNT(*) AS films
           FROM op_endommagements e
           JOIN op_points_journaliers p ON p.id = e.point_id
           JOIN op_bobines b            ON b.id = e.bobine_id
          WHERE $w$film
          GROUP BY e.personne, e.cause, e.etape, p.date_point, b.type_code", $params);

    $prix = cr_prix_tous();
    $r = ['personnes' => [], 'causes' => [], 'etapes' => [], 'films' => 0, 'non_valorises' => 0];
    foreach ($lignes as $l) {
        $n  = (int)$l['films'];
        $cf = cr_cout_film($prix, (string)$l['type_code'], (string)$l['date_point']);
        $c  = $cf === null ? 0.0 : $n * $cf;
        $r['films'] += $n;
        if ($cf === null) $r['non_valorises'] += $n;
        foreach (['personnes' => trim((string)$l['personne']), 'causes' => trim((string)$l['cause']), 'etapes' => trim((string)$l['etape'])] as $axe => $cle) {
            $cle = $cle === '' ? '—' : $cle;
            $r[$axe][$cle] ??= ['films' => 0, 'cout' => 0.0];
            $r[$axe][$cle]['films'] += $n;
            $r[$axe][$cle]['cout']  += $c;
        }
    }
    foreach (['personnes', 'causes', 'etapes'] as $axe)
        uasort($r[$axe], fn($a, $b) => $b['cout'] <=> $a['cout'] ?: $b['films'] <=> $a['films']);
    return $r;
}

/** Bobines consommées sur la période (points validés), avec leurs totaux ERP depuis l'ouverture. */
function cr_bobines_periode(string $du, string $au, int $site = 0, int $limite = 300): array {
    [$w, $params] = cr_filtre_points($du, $au, $site);
    return db_fetch_all(
        "SELECT b.id, b.numero, b.type_code, b.statut, b.films_total, b.films_utilises, b.films_endommages,
                s.nom AS site_nom, SUM(fu.films_utilises) AS poses_periode, SUM(fu.films_endommages) AS casses_periode
           FROM op_films_utilises fu
           JOIN op_points_journaliers p ON p.id = fu.point_id
           JOIN op_bobines b            ON b.id = fu.bobine_id
           LEFT JOIN sites s            ON s.id = b.site_id
          WHERE $w
          GROUP BY b.id, b.numero, b.type_code, b.statut, b.films_total, b.films_utilises, b.films_endommages, s.nom
          ORDER BY s.nom, b.numero
          LIMIT " . max(1, min(1000, $limite)), $params);
}

/**
 * Compare une bobine de l'ERP à OptoPlate. Renvoie les totaux des deux côtés,
 * la répartition des plaques OptoPlate par état et, si l'ERP enregistre les
 * n° de consommable des films endommagés, les casses OptoPlate absentes des
 * déclarations de l'ERP. Lève BriqueErreur si OptoPlate ne répond pas.
 */
function cr_controle_optoplate(int $bobine_id): array {
    $b = db_fetch_one("SELECT id, numero, films_utilises, films_endommages FROM op_bobines WHERE id = ?", [$bobine_id]);
    if (!$b) throw new BriqueErreur('Bobine introuvable.');
    $r = opto_consulter('bobine', (string)$b['numero']);

    $etats = [];
    $casses_opto = [];
    if ($r['trouve'] && is_array($r['donnees'])) {
        foreach ($r['donnees'] as $c) {
            if (!is_array($c)) continue;
            $st = trim((string)($c['status'] ?? '')) ?: 'inconnu';
            $etats[$st] = ($etats[$st] ?? 0) + 1;
            if ($st === 'declared_broken' && ($c['consumableId'] ?? '') !== '') $casses_opto[] = (string)$c['consumableId'];
        }
    }
    ksort($etats);
    $opto_casses = $etats['declared_broken'] ?? 0;
    $opto_poses  = array_sum($etats) - $opto_casses;

    // Casses OptoPlate non déclarées dans l'ERP (n° de consommable connus).
    $non_declarees = null;
    if (db_colonne_existe('op_endommagements', 'numero_consommable')) {
        $film = db_colonne_existe('op_endommagements', 'objet') ? " AND COALESCE(objet,'film') = 'film'" : '';
        $erp_ids = array_map('strtoupper', array_map('trim', array_column(db_fetch_all(
            "SELECT numero_consommable FROM op_endommagements
              WHERE bobine_id = ? AND numero_consommable IS NOT NULL AND numero_consommable <> ''$film",
            [$bobine_id]), 'numero_consommable')));
        $non_declarees = array_values(array_filter($casses_opto, fn($id) => !in_array(strtoupper(trim($id)), $erp_ids, true)));
    }

    return [
        'bobine'        => $b['numero'],
        'voie'          => $r['voie'],
        'trouve'        => (bool)$r['trouve'],
        'duree_ms'      => (int)($r['duree_ms'] ?? 0),
        'erp_poses'     => (int)$b['films_utilises'],
        'erp_casses'    => (int)$b['films_endommages'],
        'opto_poses'    => $opto_poses,
        'opto_casses'   => $opto_casses,
        'etats'         => $etats,
        'non_declarees' => $non_declarees,
    ];
}

/** Enregistre (ou corrige) le prix d'un type de bobine à une date d'effet. */
function cr_prix_enregistrer(string $type, string $prix, string $date, int $user_id): string {
    $type = trim($type);
    if (!isset(cr_types()[$type])) throw new InvalidArgumentException('Type de bobine inconnu.');
    $prix = str_replace([' ', "\u{00A0}", "\u{202F}"], '', trim($prix));
    $prix = str_replace(',', '.', $prix);
    if ($prix === '' || !is_numeric($prix) || (float)$prix < 0 || (float)$prix > 1e11)
        throw new InvalidArgumentException('Prix invalide : un montant positif en FCFA.');
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) throw new InvalidArgumentException("Date d'effet invalide.");
    $prix = round((float)$prix, 2);

    // Pas d'ON CONFLICT / ON DUPLICATE KEY : la même écriture sert aux deux branches.
    $id = db_fetch_value("SELECT id FROM op_prix_bobines WHERE type_code = ? AND date_effet = ?", [$type, $date]);
    if ($id) {
        db_query("UPDATE op_prix_bobines SET prix_bobine = ?, saisi_par = ?, saisi_at = CURRENT_TIMESTAMP WHERE id = ?",
            [$prix, $user_id, (int)$id]);
        return 'modifie';
    }
    db_query("INSERT INTO op_prix_bobines (type_code, prix_bobine, date_effet, saisi_par) VALUES (?, ?, ?, ?)",
        [$type, $prix, $date, $user_id]);
    return 'ajoute';
}
