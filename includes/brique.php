<?php
// ============================================================
//  includes/brique.php — consultations de Brique (lecture seule)
//
//  Brique expose GET /api/external/{source}/{type}/{valeur} : véhicules
//  (CGI, Brique, OptoPlate), bobines et consommables (OptoPlate,
//  Optotrace). L'ERP s'y connecte avec un compte de service (JWT, POST
//  /auth/jwt) réglé dans Administration → Réglages.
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
    'optoplate' => ['bobine', 'consommable', 'chrono', 'vin', 'immat'],
    'optotrace' => ['consommable', 'commande', 'type_consommable'],
    'cgi'       => ['chrono', 'vin', 'immat'],
    'brique'    => ['chrono', 'vin', 'immat'],
];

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

/**
 * Consultation GET /api/external/{source}/{type}/{valeur}.
 * Renvoie ['trouve' => bool (false : 404, rien ne correspond),
 *          'donnees' => mixed (JSON décodé), 'brut' => string, 'code' => int, 'duree_ms' => int].
 * Lève BriqueErreur pour tout le reste.
 */
function brique_consulter(string $source, string $type, string $valeur): array {
    if (!in_array($type, BRIQUE_SOURCES[$source] ?? [], true)) throw new BriqueErreur("Recherche inconnue : $source / $type.");
    $valeur = trim($valeur);
    if ($valeur === '' || mb_strlen($valeur) > 100) throw new BriqueErreur('Valeur à rechercher manquante ou trop longue.');
    if (($pb = brique_indisponible()) !== null) throw new BriqueErreur($pb);
    $c   = brique_config();
    $url = $c['url'] . '/api/external/' . rawurlencode($source) . '/' . rawurlencode($type) . '/' . rawurlencode($valeur);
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
