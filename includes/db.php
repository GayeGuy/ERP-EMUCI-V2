<?php
// ============================================================
//  includes/db.php  —  Connexion PDO centralisée (PostgreSQL / Neon)
// ============================================================
//
//  La configuration est lue depuis les variables d'environnement
//  (Render, Neon, Docker...). Aucun secret n'est stocké en dur.
//  En développement local, des valeurs par défaut sont utilisées.
//
//  Variables attendues :
//    DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS
//    DB_SSLMODE  (require pour Neon, disable/prefer en local)
//    APP_URL     (URL publique de l'application)
// ------------------------------------------------------------

/**
 * Récupère une variable d'environnement (getenv + $_ENV + $_SERVER),
 * avec une valeur par défaut si absente ou vide.
 */
function env(string $key, ?string $default = null): ?string {
    $val = getenv($key);
    if ($val === false || $val === '') {
        $val = $_ENV[$key] ?? $_SERVER[$key] ?? null;
    }
    return ($val === null || $val === '') ? $default : $val;
}

// --- Configuration base de données -------------------------------------
//
// Neon, Render et la plupart des hébergeurs livrent la connexion sous forme
// d'une seule chaîne (postgresql://user:motdepasse@hote/base?sslmode=require).
// La découper à la main en cinq variables est fastidieux et se prête aux
// fautes de recopie — sur un mot de passe, l'erreur ne se voit pas. DATABASE_URL
// est donc acceptée telle quelle et décomposée ici.
//
// Les variables séparées restent prioritaires : une base déjà configurée avec
// DB_HOST/DB_USER/... ne change pas de comportement.
function env_url_bdd(): array {
    $url = env('DATABASE_URL');
    if (!$url) return [];
    $p = parse_url($url);
    if (!$p || empty($p['host'])) return [];

    $parts = [
        'DB_HOST' => $p['host'],
        'DB_PORT' => isset($p['port']) ? (string)$p['port'] : null,
        'DB_NAME' => isset($p['path']) ? ltrim($p['path'], '/') : null,
        'DB_USER' => isset($p['user']) ? rawurldecode($p['user']) : null,
        'DB_PASS' => isset($p['pass']) ? rawurldecode($p['pass']) : null,
    ];
    // sslmode voyage dans la query string chez Neon.
    if (!empty($p['query'])) {
        parse_str($p['query'], $q);
        if (!empty($q['sslmode'])) $parts['DB_SSLMODE'] = $q['sslmode'];
    }
    return array_filter($parts, fn($v) => $v !== null && $v !== '');
}

$_bdd_url = env_url_bdd();
function env_bdd(string $cle, string $defaut): string {
    global $_bdd_url;
    return env($cle) ?? ($_bdd_url[$cle] ?? $defaut);
}

define('DB_HOST',    env_bdd('DB_HOST',    'localhost'));
define('DB_PORT',    env_bdd('DB_PORT',    '5432'));
define('DB_NAME',    env_bdd('DB_NAME',    'stockapp'));
define('DB_USER',    env_bdd('DB_USER',    'postgres'));
define('DB_PASS',    env_bdd('DB_PASS',    'postgres'));
define('DB_SSLMODE', env_bdd('DB_SSLMODE', 'prefer'));   // Neon => require

// --- Configuration application -----------------------------------------
define('APP_NAME',    'ERP EMUCI');
define('APP_VERSION', '2.0.0');
define('APP_URL',     env('APP_URL', 'http://localhost:8080'));
define('APP_TIMEZONE', env('APP_TIMEZONE', 'Africa/Abidjan'));

// Recette Achats : réduit l'application au seul module Achats, pour que les
// retours des testeurs restent centrés dessus. Piloté par l'environnement et
// non par le code, afin que la branche de recette ne diverge pas de la
// branche de développement — on active la restriction sur le service Render
// de recette, nulle part ailleurs.
define('RECETTE_ACHATS', env('RECETTE_ACHATS', '0') === '1');

date_default_timezone_set(APP_TIMEZONE);
define('SESSION_LIFETIME', 28800);
// Filet de sécurité côté serveur pour la déconnexion pour inactivité : le
// minuteur JS (templates/footer.php) ne suffit pas seul, un onglet mis en
// arrière-plan peut être déchargé par le navigateur (JS perdu, la page se
// recharge simplement au retour sans passer par la déconnexion) — ce garde-
// fou tranche sur la dernière requête reçue, indépendamment du JS.
define('INACTIVITY_TIMEOUT', 900);   // 15 min — cf. le même délai côté JS dans templates/footer.php
// Livreur : il roule souvent plus de 15 min entre l'enlèvement et la
// livraison, téléphone en poche ; il ne voit que les commandes qu'on lui
// confie. Cf. session_delai_inactivite() (includes/session.php).
define('INACTIVITY_TIMEOUT_LIVREUR', 8 * 3600);

function get_db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
            DB_HOST, DB_PORT, DB_NAME, DB_SSLMODE
        );
        // PgBouncer en mode transaction — le point d'accès « pooled » de Neon,
        // dont l'hôte porte « -pooler » — ne gère pas les requêtes préparées
        // côté serveur : la seconde préparation du même nom échoue, et comme
        // audit_log() avale ses exceptions, la transaction est condamnée sans
        // un mot. On bascule alors PDO en préparation émulée ; les paramètres
        // restent échappés par le pilote, et rowCount() comme FOR UPDATE
        // continuent de répondre (vérifié).
        //
        // DB_EMULATE_PREPARES force le comportement si l'hôte ne trahit pas
        // le pooler.
        $forcage = env('DB_EMULATE_PREPARES');
        $emuler  = $forcage !== null ? ($forcage === '1') : (strpos(DB_HOST, 'pooler') !== false);

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => $emuler,
            ]);
            // Encodage client UTF-8 (équivalent utf8mb4)
            $pdo->exec("SET client_encoding TO 'UTF8'");
        } catch (PDOException $e) {
            error_log('DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            die('<div style="font-family:Arial;padding:40px;color:#e74c3c"><h2>Erreur DB</h2><p>' . htmlspecialchars($e->getMessage()) . '</p></div>');
        }
    }
    return $pdo;
}

function db_query(string $sql, array $params = []): PDOStatement {
    $stmt = get_db()->prepare($sql);
    try {
        $stmt->execute($params);
    } catch (PDOException $e) {
        // SQLSTATE classe 01xxx = warnings (ex: 01000) — la requête a quand
        // même été exécutée : on logue et on continue.
        if (substr((string)$e->getCode(), 0, 2) === '01') {
            error_log('DB warning (ignored): ' . $e->getMessage());
        } else {
            throw $e;
        }
    }
    return $stmt;
}
function db_fetch_all(string $sql, array $params = []): array {
    return db_query($sql, $params)->fetchAll();
}
function db_fetch_one(string $sql, array $params = []): ?array {
    $row = db_query($sql, $params)->fetch();
    return $row ?: null;
}
function db_fetch_value(string $sql, array $params = []) {
    $row = db_query($sql, $params)->fetch(PDO::FETCH_NUM);
    return $row ? $row[0] : null;
}
// PostgreSQL : lastInsertId() sans argument renvoie lastval() (dernière
// valeur de séquence obtenue dans la session). Un nom de séquence optionnel
// peut être fourni : "<table>_<colonne>_seq".
function db_last_id(?string $seq = null): string {
    return $seq ? get_db()->lastInsertId($seq) : get_db()->lastInsertId();
}
function db_begin(): void    { get_db()->beginTransaction(); }
function db_commit(): void   { get_db()->commit(); }
function db_rollback(): void { if (get_db()->inTransaction()) get_db()->rollBack(); }

/**
 * La colonne existe-t-elle en base ? Le code part en production dès le push,
 * les migrations SQL sont lancées à la main sur Neon ensuite : une page qui
 * écrit dans une nouvelle colonne doit continuer à marcher sans elle.
 */
function db_colonne_existe(string $table, string $colonne): bool {
    static $cache = [];
    return $cache["$table.$colonne"] ??= (bool)db_fetch_value(
        "SELECT COUNT(*) FROM information_schema.columns WHERE table_name=? AND column_name=?",
        [$table, $colonne]);
}
