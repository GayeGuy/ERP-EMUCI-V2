<?php
// ============================================================
//  includes/app_parametres.php — réglages de l'application
//  (sql/migration_app_parametres.sql, Administration → Réglages).
//  Sans la table ou sans la ligne, la valeur par défaut s'applique.
//
//  Les secrets (mot de passe du compte Brique, jeton en cours) sont
//  chiffrés en base (libsodium) : une copie de la base ne suffit pas à
//  les lire. La clé vient de APP_SECRET si cette variable d'environnement
//  existe, sinon des paramètres de connexion à la base. Si elle change
//  (APP_SECRET ajoutée, mot de passe de la base changé), les secrets ne se
//  déchiffrent plus : il suffit de ressaisir le mot de passe dans Réglages.
// ============================================================
require_once __DIR__ . '/db.php';

/** Réglages connus : clé → [libellé, valeur par défaut]. */
const APP_PARAMETRES = [
    // Étape livreur des commandes (includes/commande_flux.php,
    // cflux_livreur_actif()) : '0' = en attente, le gestionnaire de stock
    // expédie lui-même les commandes prêtes.
    'commandes_livreur'  => ['Livraison des commandes par un livreur', '1'],
    'brique_actif'       => ['Connexion à Brique active', '0'],
    'brique_url'         => ['Adresse de Brique', ''],
    'brique_utilisateur' => ['Compte de service Brique', ''],
    'brique_mdp'         => ['Mot de passe du compte Brique (chiffré)', ''],
    'brique_delai'       => ["Délai d'attente des appels à Brique (secondes)", '20'],
    'brique_jeton'       => ['Jeton de connexion Brique en cours (chiffré)', ''],
    'brique_jeton_exp'   => ['Expiration du jeton Brique (horodatage Unix)', '0'],
    // OptoPlate interrogé directement (includes/optoplate_direct.php), sans
    // passer par Brique : serveur protégé par une authentification Basic.
    'optoplate_actif'       => ['Connexion directe à OptoPlate active', '0'],
    'optoplate_url'         => ["Adresse de l'API externe OptoPlate", 'https://reditfront.digimmat.ci/FR/external-api'],
    'optoplate_utilisateur' => ['Identifiant OptoPlate (authentification Basic)', ''],
    'optoplate_mdp'         => ['Mot de passe OptoPlate (chiffré)', ''],
    'optoplate_delai'       => ["Délai d'attente des appels à OptoPlate (secondes)", '20'],
];

function app_parametres_pret(): bool {
    static $ok = null;
    return $ok ??= (bool)db_fetch_value(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'app_parametres'");
}

function app_param(string $cle): string {
    $defaut = APP_PARAMETRES[$cle][1] ?? '';
    $v = app_parametres_pret() ? db_fetch_value("SELECT valeur FROM app_parametres WHERE cle=?", [$cle]) : null;
    return ($v === null || $v === false) ? $defaut : (string)$v;
}

function app_param_set(string $cle, string $valeur, ?int $user_id): void {
    if (!isset(APP_PARAMETRES[$cle])) throw new InvalidArgumentException("Réglage inconnu : $cle");
    db_query("INSERT INTO app_parametres (cle, valeur, modifie_par, modifie_le) VALUES (?, ?, ?, CURRENT_TIMESTAMP)
              ON CONFLICT (cle) DO UPDATE SET valeur = EXCLUDED.valeur, modifie_par = EXCLUDED.modifie_par, modifie_le = CURRENT_TIMESTAMP",
        [$cle, $valeur, $user_id]);
}

function app_secret_cle(): string {
    $graine = env('APP_SECRET') ?? (DB_PASS . '|' . DB_HOST . '|' . DB_NAME);
    return sodium_crypto_generichash('erp-emuci/app_parametres|' . $graine, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
}

function app_secret_chiffrer(string $clair): string {
    if ($clair === '') return '';
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($clair, $nonce, app_secret_cle()));
}

/** Secret en clair, '' s'il n'y en a pas, null s'il ne se déchiffre plus (clé changée). */
function app_secret_dechiffrer(string $chiffre): ?string {
    if ($chiffre === '') return '';
    if (!str_starts_with($chiffre, 'v1:')) return null;
    $brut = base64_decode(substr($chiffre, 3), true);
    if ($brut === false || strlen($brut) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $clair = sodium_crypto_secretbox_open(substr($brut, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
        substr($brut, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), app_secret_cle());
    return $clair === false ? null : $clair;
}
