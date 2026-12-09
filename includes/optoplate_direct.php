<?php
// ============================================================
//  includes/optoplate_direct.php — OptoPlate interrogé directement
//
//  Brique relaie les recherches OptoPlate vers l'API externe d'OptoPlate
//  (…/FR/external-api/consumables/{bobine|consommable}/{code}). Quand ce
//  relais est en panne (adresse mal configurée côté Brique, 09/12/2026),
//  l'ERP peut appeler cette API lui-même : https://reditfront.digimmat.ci,
//  protégée par une authentification Basic (nginx).
//
//  Lecture seule : uniquement des GET. Réglages dans Administration →
//  Réglages ; opto_consulter() choisit la voie directe si elle est active,
//  Brique sinon.
// ============================================================
require_once __DIR__ . '/brique.php';

/** Recherches connues de l'API externe OptoPlate : type → chemin (sans la valeur). */
const OPTOPLATE_CHEMINS = [
    'bobine'      => 'consumables/bobine',
    'consommable' => 'consumables/consommable',
];

function optoplate_config(): array {
    return [
        'actif'       => app_param('optoplate_actif') === '1',
        'url'         => rtrim(trim(app_param('optoplate_url')), '/'),
        'utilisateur' => trim(app_param('optoplate_utilisateur')),
        'mdp'         => app_secret_dechiffrer(app_param('optoplate_mdp')),
        'delai'       => max(5, min(120, (int)app_param('optoplate_delai'))),
    ];
}

/** Adresse acceptable : https uniquement (les identifiants Basic voyagent à chaque appel), un hôte, un chemin éventuel. */
function optoplate_url_valide(string $url): bool {
    $p = parse_url($url);
    return $p && ($p['scheme'] ?? '') === 'https' && !empty($p['host'])
        && !isset($p['user']) && !isset($p['pass']) && !isset($p['query']) && !isset($p['fragment']);
}

/** Pourquoi la voie directe n'est pas utilisable, ou null si elle l'est. */
function optoplate_indisponible(): ?string {
    if (!app_parametres_pret()) return "La migration des réglages (sql/migration_app_parametres.sql) n'est pas jouée sur cette base.";
    $c = optoplate_config();
    if (!$c['actif']) return 'La connexion directe à OptoPlate est désactivée (Administration → Réglages).';
    if (!optoplate_url_valide($c['url'])) return "L'adresse d'OptoPlate n'est pas réglée (Administration → Réglages).";
    if ($c['mdp'] === null) return 'Le mot de passe OptoPlate enregistré ne se lit plus (clé de chiffrement changée) : ressaisissez-le dans Réglages.';
    if ($c['utilisateur'] === '' || $c['mdp'] === '') return "Les identifiants d'OptoPlate ne sont pas réglés (Administration → Réglages).";
    return null;
}

/**
 * GET {url}/{chemin} avec la configuration $c (enregistrée ou seulement
 * saisie dans Réglages). $chemin : relatif, déjà encodé.
 * Renvoie ['trouve' => bool, 'donnees' => mixed, 'brut' => string, 'code' => int, 'duree_ms' => int].
 * BriqueErreur : code -1 saisie invalide, 0 pas de réponse, sinon le code HTTP.
 */
function optoplate_get(array $c, string $chemin): array {
    if (!optoplate_url_valide($c['url'])) throw new BriqueErreur("Adresse d'OptoPlate invalide (https obligatoire) : par exemple https://reditfront.digimmat.ci/FR/external-api", -1);
    if ($c['utilisateur'] === '' || (string)$c['mdp'] === '') throw new BriqueErreur("Renseignez l'identifiant et le mot de passe d'OptoPlate.", -1);
    $r = brique_http('GET', $c['url'] . '/' . ltrim($chemin, '/'), null, null, $c['delai'], [$c['utilisateur'], (string)$c['mdp']]);
    if ($r['erreur'] !== null) throw new BriqueErreur("OptoPlate ne répond pas ({$r['erreur']}).", 0);
    $d = json_decode($r['corps'], true);
    switch (true) {
        case $r['code'] >= 200 && $r['code'] < 300:
            return ['trouve' => true, 'donnees' => $d, 'brut' => $r['corps'], 'code' => $r['code'], 'duree_ms' => $r['duree_ms']];
        case $r['code'] === 404:
            return ['trouve' => false, 'donnees' => $d, 'brut' => $r['corps'], 'code' => 404, 'duree_ms' => $r['duree_ms']];
        case $r['code'] === 401:
            throw new BriqueErreur("OptoPlate refuse l'identifiant ou le mot de passe (authentification Basic).", 401);
        case $r['code'] === 403:
            throw new BriqueErreur("OptoPlate refuse l'accès à cette ressource" . brique_message($r['corps']) . '.', 403);
        default:
            throw new BriqueErreur("Réponse inattendue d'OptoPlate (HTTP {$r['code']})" . brique_message($r['corps']) . '.', $r['code']);
    }
}

/** Chemin d'une recherche connue : type + valeur encodée. */
function optoplate_chemin(string $type, string $valeur): string {
    if (!isset(OPTOPLATE_CHEMINS[$type])) throw new BriqueErreur("Recherche OptoPlate inconnue : $type.");
    $valeur = trim($valeur);
    if ($valeur === '' || mb_strlen($valeur) > 100) throw new BriqueErreur('Valeur à rechercher manquante ou trop longue.');
    return OPTOPLATE_CHEMINS[$type] . '/' . rawurlencode($valeur);
}

/**
 * Chemin libre saisi dans l'essai de Réglages (pour découvrir les autres
 * recherches d'OptoPlate) : relatif à l'adresse réglée, sans « .. », sans
 * paramètres, caractères simples.
 */
function optoplate_chemin_libre(string $chemin): string {
    $chemin = trim($chemin, " /");
    if ($chemin === '' || mb_strlen($chemin) > 200 || !preg_match('#^[A-Za-z0-9_\-./]+$#', $chemin)
        || preg_match('#(^|/)\.\.?(/|$)#', $chemin))
        throw new BriqueErreur('Chemin invalide : par exemple consumables/bobine/H9913-12-1-B-69 (lettres, chiffres, - _ . /).');
    return $chemin;
}

/** Recherche OptoPlate par la voie directe (configuration enregistrée). */
function optoplate_consulter(string $type, string $valeur): array {
    if (($pb = optoplate_indisponible()) !== null) throw new BriqueErreur($pb);
    return optoplate_get(optoplate_config(), optoplate_chemin($type, $valeur));
}

/**
 * Recherche OptoPlate (bobine, consommable) : en direct si cette voie est
 * active, sinon par Brique. Renvoie le résultat de la voie utilisée, avec
 * 'voie' => 'direct' | 'brique'.
 */
function opto_consulter(string $type, string $valeur): array {
    if (optoplate_indisponible() === null) return ['voie' => 'direct'] + optoplate_consulter($type, $valeur);
    return ['voie' => 'brique'] + brique_consulter('optoplate', $type, $valeur);
}
