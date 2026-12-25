<?php
// ============================================================
//  includes/brique.php — consultations de Brique (lecture seule)
//
//  Brique expose GET /api/external/{source}/{type}/{valeur} : véhicules
//  (CGI, Brique, OptoPlate), bobines et consommables (OptoPlate,
//  Optotrace). Depuis le 24/12/2026, aussi par dates (dateFrom, dateTo) :
//  /api/external/{source}/periode et
//  /api/external/optoplate/consommables/updated. L'ERP s'y connecte avec un
//  compte de service (JWT, POST /auth/jwt) réglé dans Administration →
//  Réglages.
//
//  Seules les consultations sont utilisées : jamais la création de
//  plaques (/api/plate-number…), qui écrit dans le système
//  d'immatriculation.
//
//  Le jeton est gardé (chiffré) dans app_parametres jusqu'à une minute
//  avant son expiration ; un refus 401 provoque une reconnexion et un seul
//  nouvel essai.
// ============================================================
require_once __DIR__ . '/app_parametres.php';

/** Consultations proposées par Brique : source → types de recherche. */
const BRIQUE_SOURCES = [
    'optoplate' => ['bobine', 'consommable', 'chrono', 'vin', 'immat', 'numero_nsiiv', 'site'],
    'optotrace' => ['bobine', 'consommable', 'commande', 'type_consommable'],
    'cgi'       => ['chrono', 'vin', 'immat', 'numero_nsiiv'],
    'brique'    => ['chrono', 'vin', 'immat', 'numero_nsiiv'],
];

/** Consultations entre deux dates : chemin après la source → sources qui le proposent. */
const BRIQUE_PERIODES = [
    'periode'              => ['cgi', 'brique'],
    'consommables/updated' => ['optoplate'],
];
/** Écritures possibles des dates. Brique attend AAAA-MM-JJ, bornes comprises (collection Postman du 25/12/2026). */
const BRIQUE_FORMATS_DATE = [
    'iso'   => ['AAAA-MM-JJ', 'Y-m-d', 'Y-m-d'],
    'heure' => ['AAAA-MM-JJTHH:MM:SS', 'Y-m-d\\T00:00:00', 'Y-m-d\\T23:59:59'],
    'fr'    => ['JJ/MM/AAAA', 'd/m/Y', 'd/m/Y'],
];
const BRIQUE_PERIODE_JOURS_MAX = 31;
/** Taille maximale d'une réponse : au-delà, la lecture est arrêtée (mémoire du serveur). */
const BRIQUE_REPONSE_MAX = 10 * 1024 * 1024;

/** Échec d'un appel à Brique, avec un message lisible par l'utilisateur. */
class BriqueErreur extends RuntimeException {}

function brique_config(): array {
    return [
        'actif'       => app_param('brique_actif') === '1',
        'url'         => rtrim(trim(app_param('brique_url')), '/'),
        'utilisateur' => trim(app_param('brique_utilisateur')),
        'mdp'         => app_secret_dechiffrer(app_param('brique_mdp')),
        'delai'       => max(5, min(120, (int)app_param('brique_delai'))),
    ];
}

/** Adresse acceptable : http(s), un hôte, rien d'autre (pas de chemin de requête ni d'identifiants). */
function brique_url_valide(string $url): bool {
    $p = parse_url($url);
    return $p && in_array($p['scheme'] ?? '', ['http', 'https'], true) && !empty($p['host'])
        && !isset($p['user']) && !isset($p['pass']) && !isset($p['query']) && !isset($p['fragment']);
}

/** Pourquoi la connexion n'est pas utilisable, ou null si elle l'est. */
function brique_indisponible(): ?string {
    if (!app_parametres_pret()) return "La migration des réglages (sql/migration_app_parametres.sql) n'est pas jouée sur cette base.";
    $c = brique_config();
    if (!$c['actif']) return 'La connexion à Brique est désactivée (Administration → Réglages).';
    if ($c['url'] === '' || !brique_url_valide($c['url'])) return "L'adresse de Brique n'est pas réglée (Administration → Réglages).";
    if ($c['utilisateur'] === '' || $c['mdp'] === '') return 'Le compte de service Brique n\'est pas réglé (Administration → Réglages).';
    if ($c['mdp'] === null) return 'Le mot de passe Brique enregistré ne se lit plus (clé de chiffrement changée) : ressaisissez-le dans Réglages.';
    return null;
}

/**
 * Appel HTTP brut. Ne suit pas les redirections : Brique renvoie vers sa
 * page de connexion (302) quand il n'accepte pas la session.
 * $basic : [identifiant, mot de passe] pour une authentification Basic
 * (OptoPlate direct, includes/optoplate_direct.php).
 * Renvoie ['code' => int (0 si pas de réponse), 'corps' => string, 'erreur' => ?string, 'duree_ms' => int].
 */
function brique_http(string $methode, string $url, ?array $json, ?string $jeton, int $delai, ?array $basic = null): array {
    $ch = curl_init($url);
    $entetes = ['Accept: application/json'];
    if ($jeton !== null) $entetes[] = 'Authorization: Bearer ' . $jeton;
    if ($json !== null) $entetes[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $methode,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => min(10, $delai),
        CURLOPT_TIMEOUT        => $delai,
        CURLOPT_HTTPHEADER     => $entetes,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_USERAGENT      => 'ERP-EMUCI',
        CURLOPT_NOPROGRESS       => false,
        CURLOPT_XFERINFOFUNCTION => fn($h, $total, $recu) => $recu > BRIQUE_REPONSE_MAX ? 1 : 0,
    ]);
    if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    if ($basic !== null) {
        curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
        curl_setopt($ch, CURLOPT_USERPWD, $basic[0] . ':' . $basic[1]);
    }
    $t0    = microtime(true);
    $corps = curl_exec($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err   = $corps === false ? (curl_error($ch) ?: 'pas de réponse') : null;
    if (curl_errno($ch) === CURLE_ABORTED_BY_CALLBACK)
        throw new BriqueErreur('Réponse de plus de ' . intdiv(BRIQUE_REPONSE_MAX, 1024 * 1024) . ' Mo : lecture arrêtée. Réduisez la période demandée.');
    curl_close($ch);
    return ['code' => $code, 'corps' => $corps === false ? '' : (string)$corps, 'erreur' => $err,
            'duree_ms' => (int)round((microtime(true) - $t0) * 1000)];
}

/** Message d'erreur renvoyé par Brique dans le corps JSON, s'il y en a un. */
function brique_message(string $corps): string {
    $d = json_decode($corps, true);
    $m = is_array($d) ? ($d['message'] ?? $d['error'] ?? '') : '';
    return is_string($m) && $m !== '' ? ' : ' . mb_substr($m, 0, 200) : '';
}

/**
 * Authentification POST /auth/jwt avec la configuration $c (url,
 * utilisateur, mdp, delai) — enregistrée ou seulement saisie (test depuis
 * Réglages). Ne garde rien. Renvoie ['jeton' => string, 'expire' => int].
 */
function brique_authentifier(array $c): array {
    if ($c['url'] === '' || !brique_url_valide($c['url'])) throw new BriqueErreur("Adresse de Brique invalide : par exemple https://rbadd.digimmat.ci");
    if ($c['utilisateur'] === '' || (string)$c['mdp'] === '') throw new BriqueErreur("Renseignez l'identifiant et le mot de passe du compte de service.");
    $r = brique_http('POST', $c['url'] . '/auth/jwt', ['username' => $c['utilisateur'], 'password' => $c['mdp']], null, $c['delai']);
    if ($r['erreur'] !== null) throw new BriqueErreur("Brique ne répond pas ({$r['erreur']}).");
    $d = json_decode($r['corps'], true);
    if ($r['code'] !== 200 || !is_array($d) || empty($d['token']) || !is_string($d['token'])) {
        if (in_array($r['code'], [400, 401, 403], true))
            throw new BriqueErreur('Brique refuse la connexion du compte de service (identifiant ou mot de passe)' . brique_message($r['corps']) . '.');
        throw new BriqueErreur("Connexion à Brique impossible (HTTP {$r['code']})" . brique_message($r['corps']) . '.');
    }
    // expiresIn est en millisecondes ; sans lui, une heure.
    $exp = time() + (isset($d['expiresIn']) && is_numeric($d['expiresIn']) ? intdiv((int)$d['expiresIn'], 1000) : 3600);
    return ['jeton' => $d['token'], 'expire' => $exp];
}

/**
 * Jeton de connexion valide pour la configuration enregistrée (gardé, ou
 * obtenu par brique_authentifier puis gardé chiffré).
 * $forcer : ignore le jeton gardé (après un refus 401).
 * Renvoie ['jeton' => string, 'expire' => int (horodatage)].
 */
function brique_jeton(bool $forcer = false): array {
    if (!$forcer) {
        $j   = app_secret_dechiffrer(app_param('brique_jeton'));
        $exp = (int)app_param('brique_jeton_exp');
        if ($j && $exp > time() + 60) return ['jeton' => $j, 'expire' => $exp];
    }
    if (($pb = brique_indisponible()) !== null) throw new BriqueErreur($pb);
    $j = brique_authentifier(brique_config());
    app_param_set('brique_jeton', app_secret_chiffrer($j['jeton']), null);
    app_param_set('brique_jeton_exp', (string)$j['expire'], null);
    return $j;
}

/** Consultation GET /api/external/{source}/{type}/{valeur} : voir brique_lire(). */
function brique_consulter(string $source, string $type, string $valeur): array {
    if (!in_array($type, BRIQUE_SOURCES[$source] ?? [], true)) throw new BriqueErreur("Recherche inconnue : $source / $type.");
    $valeur = trim($valeur);
    if ($valeur === '' || mb_strlen($valeur) > 100) throw new BriqueErreur('Valeur à rechercher manquante ou trop longue.');
    return brique_lire($source, rawurlencode($type) . '/' . rawurlencode($valeur));
}

/**
 * Consultation entre deux dates (AAAA-MM-JJ, bornes demandées comprises) :
 * GET /api/external/{source}/{chemin}?dateFrom=…&dateTo=… (BRIQUE_PERIODES).
 * $format : clé de BRIQUE_FORMATS_DATE. Voir brique_lire().
 */
function brique_consulter_periode(string $source, string $chemin, string $du, string $au, string $format = 'iso'): array {
    if (!in_array($source, BRIQUE_PERIODES[$chemin] ?? [], true)) throw new BriqueErreur("Recherche inconnue : $source / $chemin.");
    if (!isset(BRIQUE_FORMATS_DATE[$format])) throw new BriqueErreur('Format de date inconnu.');
    $jour = function (string $v): DateTimeImmutable {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        if (!$d || $d->format('Y-m-d') !== $v) throw new BriqueErreur('Indiquez une date de début et une date de fin.');
        return $d;
    };
    [$d1, $d2] = [$jour($du), $jour($au)];
    if ($d2 < $d1) throw new BriqueErreur('La date de fin est avant la date de début.');
    if ($d1->diff($d2)->days >= BRIQUE_PERIODE_JOURS_MAX)
        throw new BriqueErreur('Période trop longue : ' . BRIQUE_PERIODE_JOURS_MAX . ' jours au plus par appel.');
    [, $f1, $f2] = BRIQUE_FORMATS_DATE[$format];
    return brique_lire($source, $chemin, ['dateFrom' => $d1->format($f1), 'dateTo' => $d2->format($f2)]);
}

/**
 * GET /api/external/{source}/{chemin} ($chemin déjà encodé), en attendant
 * $delai_max secondes au plus même si le réglage est plus long.
 * Renvoie ['trouve' => bool (false : 404, rien ne correspond),
 *          'donnees' => mixed (JSON décodé), 'brut' => string, 'code' => int, 'duree_ms' => int].
 * Lève BriqueErreur pour tout le reste.
 */
function brique_lire(string $source, string $chemin, array $params = [], int $delai_max = 120): array {
    if (($pb = brique_indisponible()) !== null) throw new BriqueErreur($pb);
    $c   = brique_config();
    $c['delai'] = min($c['delai'], $delai_max);
    $url = $c['url'] . '/api/external/' . rawurlencode($source) . '/' . $chemin . ($params ? '?' . http_build_query($params) : '');
    $r = brique_http('GET', $url, null, brique_jeton()['jeton'], $c['delai']);
    // Jeton expiré ou révoqué côté Brique : une reconnexion, un nouvel essai.
    if (in_array($r['code'], [401, 302], true))
        $r = brique_http('GET', $url, null, brique_jeton(true)['jeton'], $c['delai']);
    if ($r['erreur'] !== null) throw new BriqueErreur("Brique ne répond pas ({$r['erreur']}).");
    $d = json_decode($r['corps'], true);
    // Brique relaie un « rien trouvé » de la source en HTTP 500, avec
    // {"exception":"ResponseStatusException","error":"404 NOT_FOUND \"Aucun dossier CGI trouvé\""}
    // (constaté le 10/12/2026) : c'est un 404, pas une panne.
    if ($r['code'] === 500 && is_array($d) && is_string($d['error'] ?? null) && str_starts_with($d['error'], '404'))
        $r['code'] = 404;
    // Page HTML (connexion de Brique) au lieu de JSON : erreur de Brique
    // présentée comme une réussite, à ne pas prendre pour un résultat.
    if ($r['code'] === 200 && $d === null && trim($r['corps']) !== '' && trim($r['corps']) !== 'null')
        throw new BriqueErreur('Brique a renvoyé une page web au lieu de données : erreur de son côté sur cette recherche.');
    switch ($r['code']) {
        case 200: return ['trouve' => true,  'donnees' => $d, 'brut' => $r['corps'], 'code' => 200, 'duree_ms' => $r['duree_ms']];
        case 404: return ['trouve' => false, 'donnees' => $d, 'brut' => $r['corps'], 'code' => 404, 'duree_ms' => $r['duree_ms']];
        case 401:
        case 302: throw new BriqueErreur('Brique refuse l\'accès même après reconnexion : vérifiez le compte de service.');
        case 403: throw new BriqueErreur("Le compte de service n'a pas le droit de consulter « $source » dans Brique" . brique_message($r['corps']) . '.');
        case 502: throw new BriqueErreur("Brique n'arrive pas à joindre « $source » en ce moment" . brique_message($r['corps']) . '. Réessayez plus tard.');
        case 503: throw new BriqueErreur("La source « $source » n'est pas configurée côté Brique" . brique_message($r['corps']) . '.');
        default:  throw new BriqueErreur("Réponse inattendue de Brique (HTTP {$r['code']})" . brique_message($r['corps']) . '.');
    }
}

/**
 * Lignes d'une réponse : la réponse elle-même si c'est une liste, sinon sa
 * première liste d'objets (réponses enveloppées : {"data":[…]}), sinon null.
 */
function brique_liste(mixed $donnees): ?array {
    if (!is_array($donnees)) return null;
    if (array_is_list($donnees)) return $donnees;
    foreach ($donnees as $k => $v)
        if ($k !== 'vehicles' && is_array($v) && array_is_list($v) && ($v === [] || is_array($v[0]))) return $v;
    return null;
}

/**
 * Résumé d'une réponse : ['lignes' => ?int, 'champs' => string[]] (lignes :
 * brique_liste()). Champs : relevés sur toutes les lignes, « a.b » pour un
 * objet imbriqué ; jamais de valeurs.
 */
function brique_resume(mixed $donnees): array {
    if (!is_array($donnees)) return ['lignes' => null, 'champs' => []];
    $liste  = brique_liste($donnees);
    $champs = [];
    foreach ($liste ?? [$donnees] as $l) {
        if (!is_array($l)) continue;
        foreach ($l as $k => $v) {
            if (is_array($v) && $v && !array_is_list($v)) foreach (array_keys($v) as $k2) $champs["$k.$k2"] = true;
            else $champs[(string)$k] = true;
        }
    }
    return ['lignes' => $liste === null ? null : count($liste), 'champs' => array_map('strval', array_keys($champs))];
}
