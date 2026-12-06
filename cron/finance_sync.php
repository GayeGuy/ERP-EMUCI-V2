<?php
// ============================================================
//  cron/finance_sync.php — Finance : paiements CIL et recalcul du suivi
//
//  php cron/finance_sync.php            paiements CIL récents (API), puis
//                                       recalcul si l'API a apporté du nouveau
//  php cron/finance_sync.php --complet  recalcul même sans nouveau paiement
//                                       (prend en compte les imports du jour)
//
//  VPS : tâche planifiée (/etc/cron.d/stockapp), toutes les 2 heures en
//  journée et --complet la nuit. Recette Render, sans tâche planifiée :
//  lancé par api/cron_finance.php, appelé par cron-job.org.
//  Synchronisation inscrite au journal des imports (« Automatique »).
// ============================================================
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/finance_dossiers.php';

@set_time_limit(0);
$complet = in_array('--complet', $argv, true);
$journal = function (string $m): void { echo '[' . date('Y-m-d H:i:s') . "] finance_sync : $m\n"; };

if (!fin_module_pret()) { $journal('module finance non installé, rien à faire.'); exit(0); }

// Une seule exécution à la fois (verrou de session, relâché à la sortie).
if (!(int)db_fetch_value("SELECT CASE WHEN pg_try_advisory_lock(hashtext('fin_sync')) THEN 1 ELSE 0 END")) {
    $journal('exécution précédente pas terminée, abandon.');
    exit(0);
}

$erreur = false;
try {
    $b = fin_sync_recente(null);
    $journal("API CIL depuis le {$b['du']} : {$b['lignes']} ligne(s), {$b['ajoutees']} ajoutée(s), "
           . "{$b['maj']} mise(s) à jour, {$b['rejetees']} rejetée(s).");
} catch (Throwable $e) {
    // API injoignable : le recalcul demandé (--complet) a lieu quand même.
    $journal('API CIL : ' . $e->getMessage());
    $b = ['ajoutees' => 0, 'maj' => 0];
    $erreur = true;
}

if (!$complet && !$b['ajoutees'] && !$b['maj']) {
    $journal('rien de nouveau, pas de recalcul.');
    exit($erreur ? 1 : 0);
}

// Recalcul lancé à la main (imports, tarifs) en cours : on attend qu'il
// finisse, 10 minutes au plus.
for ($essai = 1; ; $essai++) {
    try {
        $c = fin_consolider();
        $journal("recalcul : {$c['dossiers']} dossier(s), {$c['modifies']} modifié(s), {$c['supprimes']} supprimé(s), "
               . round($c['duree_ms'] / 1000) . ' s.');
        break;
    } catch (FinRecalculEnCours $e) {
        if ($essai >= 20) { $journal('recalcul : un autre recalcul occupe la base depuis 10 minutes, abandon.'); exit(1); }
        sleep(30);
    } catch (Throwable $e) {
        $journal('recalcul : ' . $e->getMessage());
        exit(1);
    }
}
exit($erreur ? 1 : 0);
