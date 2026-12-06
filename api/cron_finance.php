<?php
// ============================================================
//  api/cron_finance.php — déclencheur HTTP de cron/finance_sync.php
//
//  Pour un hébergement sans tâche planifiée (recette Render) : appelé par
//  cron-job.org avec l'en-tête « X-Cron-Token: <CRON_TOKEN> ». Le script part
//  en arrière-plan et la réponse revient tout de suite : le recalcul dure
//  plusieurs minutes, cron-job.org coupe la requête au bout de 30 s.
//  ?complet=1 : recalcul même sans nouveau paiement.
//
//  Inactif (404) tant que CRON_TOKEN, 32 caractères au moins, n'est pas
//  défini. Inutile sur le VPS : la tâche planifiée lance le script.
// ============================================================
require_once __DIR__ . '/../includes/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$jeton = (string)env('CRON_TOKEN', '');
$recu  = (string)($_SERVER['HTTP_X_CRON_TOKEN'] ?? '');
if (strlen($jeton) < 32 || !hash_equals($jeton, $recu)) {
    http_response_code(404);
    echo '{}';
    exit;
}

$complet = ($_GET['complet'] ?? '') === '1';
// Sortie du script dans les journaux du conteneur (Render → Logs) si
// possible, sinon dans un fichier temporaire.
$sortie = is_writable('/proc/1/fd/1') ? '/proc/1/fd/1' : sys_get_temp_dir() . '/finance_sync.log';
$php = PHP_SAPI === 'cli-server' ? PHP_BINARY : 'php';
exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/../cron/finance_sync.php') . ($complet ? ' --complet' : '')
     . ' >> ' . escapeshellarg($sortie) . ' 2>&1 &');

http_response_code(202);
echo json_encode(['lance' => true, 'complet' => $complet]);
