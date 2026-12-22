<?php
// ============================================================
//  pages/finance/dossiers.php — Finance : suivi des dossiers
//  De l'ouverture du dossier chez CIL à la pose de ses plaques : étapes,
//  montants, délais, exceptions, et fiche détaillée de chaque dossier.
//  Données : includes/finance_dossiers.php (sql/migration_finance_01_dossiers.sql).
// ============================================================
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/finance_dossiers.php';

require_auth();
$user = current_user();
require_permission('finance_dossiers', 'can_read');
$_SESSION['groupe_actif'] = 'FINANCE';
$page_title  = 'Suivi des dossiers';
$active_page = 'finance_dossiers';

$pret          = fin_module_pret();
$peut_importer = can('finance_dossiers', 'can_create');
$peut_exporter = can('finance_dossiers', 'can_export');
$peut_modifier = can('finance_dossiers', 'can_update');

// ── AJAX ────────────────────────────────────────────────────
if (is_ajax() && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    if (!$pret) json_response(false, 'Module non installé : la migration finance 01 n\'a pas été passée.');
    $action = $_POST['action'] ?? '';
    // Une synchronisation peut durer : la session est libérée pour ne pas
    // bloquer les autres onglets de l'utilisateur pendant ce temps.
    session_write_close();

    if ($action === 'detail') {
        $d = fin_dossier_detail((string)($_POST['cle'] ?? ''));
        if (!$d) json_response(false, 'Dossier introuvable.');
        json_response(true, '', $d);
    }

    if ($action === 'trop_percu') {
        if (!$peut_modifier) json_response(false, 'Action réservée.');
        $cle = (string)($_POST['cle'] ?? '');
        try {
            fin_trop_percu_decider($cle, (string)($_POST['decision'] ?? ''), (string)($_POST['commentaire'] ?? ''), (int)$user['id']);
        } catch (RuntimeException $e) {
            json_response(false, $e->getMessage());
        }
        json_response(true, 'Décision enregistrée.', fin_dossier_detail($cle));
    }
    if ($action === 'actualiser_cil') {
        if (!$peut_importer) json_response(false, 'Action réservée.');
        $d = fin_dossier_detail((string)($_POST['cle'] ?? ''));
        if (!$d || !$d['chrono']) json_response(false, 'Ce dossier n\'a pas de chrono CIL.');
        try {
            $l = fin_cil_par_chrono($d['chrono']);
            if (!$l) json_response(false, 'Chrono inconnu de l\'API CIL.');
            // Recalcul des seuls dossiers du véhicule (quelques secondes) ;
            // complet si ses lignes en touchent trop d'autres.
            fin_consolider(fin_perimetre([$d['chrono'], $l['chrono']], [$d['nsiiv']], [$d['vin'], $l['vin']]));
        } catch (FinRecalculEnCours $e) {
            json_response(false, 'Ligne CIL mise à jour, mais un recalcul du suivi est en cours : rouvrez la fiche dans quelques minutes.');
        } catch (Throwable $e) {
            json_response(false, $e->getMessage());
        }
        audit_log((int)$user['id'], 'UPDATE', 'finance_dossiers', null, 'Dossier actualisé depuis l\'API CIL : ' . $d['chrono']);
        $nouv = fin_dossier_detail((string)$_POST['cle']) ?? fin_dossier_detail(fin_chrono_norm($l['chrono']) ?? $d['chrono']);
        json_response(true, 'Dossier actualisé depuis l\'API CIL.', $nouv);
    }

    if ($action === 'actualiser_reimat') {
        if (!$peut_importer) json_response(false, 'Action réservée.');
        $d = fin_dossier_detail((string)($_POST['cle'] ?? ''));
        if (!$d || ($d['canal'] ?? '') !== 'REIMMAT' || !$d['vin']) json_response(false, 'Ce dossier n\'est pas un dossier Reimmat avec un VIN.');
        if (!fin_reimat_pret()) json_response(false, 'La migration sql/migration_finance_09_reimmat_chrono.sql n\'est pas passée.');
        try {
            $r = fin_reimat_par_vin($d['vin']);
        } catch (Throwable $e) {
            json_response(false, $e->getMessage());
        }
        audit_log((int)$user['id'], 'UPDATE', 'finance_dossiers', null, 'Dossier actualisé depuis l\'API Reimmat : ' . $d['vin']);
        $nouv = fin_dossier_detail((string)$_POST['cle']);
        json_response(true, !$r ? 'Aucun dossier Reimmat payé pour ce VIN.'
            : ($nouv['chrono_reimmat'] ?? null ? 'Chrono Reimmat : ' . $nouv['chrono_reimmat'] . '.'
                : 'Paiement ' . $r['chrono'] . ' trouvé, mais postérieur à la réception de ce dossier : il concerne une autre demande.'), $nouv);
    }

    // Paiements CIL récents, en secours de la tâche planifiée : seulement si
    // la dernière synchronisation date de plus de FIN_SYNC_AUTO_HEURES heures.
    if ($action === 'sync_auto') {
        $derniere = fin_derniere_sync();
        if ($derniere && strtotime($derniere) > time() - FIN_SYNC_AUTO_HEURES * 3600)
            json_response(true, '', ['synced' => false]);
        try {
            $b = fin_sync_recente((int)$user['id']);
            // Recalcul déjà en cours : il, ou le suivant, prendra ces paiements.
            if ($b['ajoutees'] || $b['maj']) try { fin_consolider(); } catch (FinRecalculEnCours $e) {}
        } catch (Throwable $e) {
            json_response(false, 'Synchronisation CIL impossible : ' . $e->getMessage());
        }
        json_response(true, '', ['synced' => true, 'ajoutees' => $b['ajoutees'], 'maj' => $b['maj']]);
    }
    json_response(false, 'Action inconnue.');
}

// ── PAGE ────────────────────────────────────────────────────
// Dates vides à l'ouverture : toutes les dates, les autres filtres
// (étape, exception, canal…) portent sur l'ensemble des dossiers.
$f = [
    'du'       => trim($_GET['du'] ?? ''),
    'au'       => trim($_GET['au'] ?? ''),
    'periode'  => isset(FIN_PERIODES[$_GET['periode'] ?? '']) ? $_GET['periode'] : 'paiement',
    'canal'    => trim($_GET['canal'] ?? ''),
    'type'     => trim($_GET['type'] ?? ''),
    'genre'    => trim($_GET['genre'] ?? ''),
    'etape'    => trim($_GET['etape'] ?? ''),
    'anomalie' => trim($_GET['anomalie'] ?? ''),
    'caisse'   => isset(FIN_SITUATIONS_CAISSE[$_GET['caisse'] ?? '']) ? $_GET['caisse'] : '',
    'q'        => trim($_GET['q'] ?? ''),
];
// Une recherche par VIN, chrono ou NSIIV porte sur toutes les dates : le
// formulaire renvoie toujours la période affichée, qui cacherait un dossier
// ancien. De même la liste des dossiers sans chrono, à traiter quelle que
// soit leur date (bons pas encore ouverts…). La période reste dans le
// formulaire et les liens : retirer le filtre la retrouve.
// Recherche, « Sans chrono » et trop-perçu (alarme) : toutes dates.
$toutes_dates = $f['q'] !== '' || in_array($f['anomalie'], ['sans_chrono', 'a_trop_percu'], true);
$f_sql = $toutes_dates ? ['du' => '', 'au' => ''] + $f : $f;
// Onglets : « Synthèse » (étapes, montants, exceptions) et « Tableau de bord »
// (les dossiers présentés comme le tableau de bord de la Finance). Mêmes filtres.
$vue = ($_GET['vue'] ?? '') === 'tableau' ? 'tableau' : 'synthese';

// ── Export Excel des dossiers filtrés, au format du tableau de bord finance
if (($_GET['export'] ?? '') === 'xlsx') {
    if (!$pret || !$peut_exporter) { http_response_code(403); include __DIR__ . '/../../templates/403.php'; exit; }
    session_write_close();
    [$where, $params] = fin_filtres_sql($f_sql);
    try {
        [$fichier, $nb] = fin_exporter_xlsx($where, $params, $vue === 'tableau' ? fin_tableau_colonnes() : null);
    } catch (Throwable $e) {
        http_response_code(500);
        exit('Export impossible : ' . h($e->getMessage()));
    }
    audit_log((int)$user['id'], 'EXPORT', 'finance_dossiers', null, "Export Excel des dossiers : $nb dossier(s)");
    $nom = ($vue === 'tableau' ? 'tableau_de_bord_' : 'suivi_dossiers_') . ($f_sql['du'] ?: 'debut') . '_' . ($f_sql['au'] ?: date('Y-m-d')) . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $nom . '"');
    header('Content-Length: ' . filesize($fichier));
    header('Cache-Control: no-store');
    readfile($fichier);
    @unlink($fichier);
    exit;
}

$par_page = 50;
$page = max(1, (int)($_GET['page'] ?? 1));
$kpi = $lignes = $couverture = $genres = [];
$total = 0;
if ($pret) {
    [$where, $params] = fin_filtres_sql($f_sql);
    $kpi   = fin_kpis($where, $params);
    // Carte « Sans chrono » : comptée comme sa liste, toutes dates.
    [$w_sc, $p_sc] = fin_filtres_sql(['du' => '', 'au' => ''] + $f);
    $kpi['n_sans_chrono'] = (int)db_fetch_value("SELECT COUNT(*) FROM fin_dossiers WHERE $w_sc AND " . fin_sans_chrono_sql(), $p_sc);
    // Carte « Trop-perçu à traiter » : alarme, toutes dates comme sa liste.
    if (isset(fin_anomalies()['a_trop_percu']))
        $kpi['a_trop_percu'] = (int)db_fetch_value("SELECT COUNT(*) FROM fin_dossiers WHERE $w_sc AND a_trop_percu", $p_sc);
    $total = (int)($kpi['total'] ?? 0);
    $lignes = db_fetch_all(
        "SELECT " . ($vue === 'tableau' ? '*' : "cle, vin, chrono, " . (fin_reimat_pret() ? 'chrono_reimmat, date_paiement_reimmat, ' : '') . "nsiiv, immat, canal, type_dossier, genre, date_paiement, date_reception, date_pose,
                montant_dossier, montant_attendu, montant_reconcilie, code_rec, ecart, etape, paye_par_bon,
                " . (fin_paiements_pret() ? 'montant_caisse, montant_paye, reste_a_payer, ' : '') . implode(', ', array_keys(fin_anomalies()))) . "
         FROM fin_dossiers WHERE $where
         ORDER BY " . fin_periode_sql($f['periode']) . " DESC NULLS LAST, cle LIMIT $par_page OFFSET " . (($page - 1) * $par_page), $params);
    $couverture = fin_couverture();
    $genres = FIN_CATEGORIES;
}
$f_vue = $f + ['vue' => $vue === 'tableau' ? 'tableau' : ''];
$qs = array_filter($f_vue, fn($v) => $v !== '');
$base_url = 'dossiers.php?' . http_build_query($qs);
$lien = fn(array $sup) => 'dossiers.php?' . http_build_query(array_filter(array_merge($f_vue, $sup), fn($v) => $v !== ''));

function fin_fcfa($n): string { return $n === null || $n === '' ? '—' : number_format((float)$n, 0, ',', ' '); }
function fin_jours($n): string { return $n === null || $n === '' ? '—' : number_format((float)$n, 1, ',', ' ') . ' j'; }

include __DIR__ . '/../../templates/header.php';
?>
<style>
.fin-vins{margin:-4px 0 14px;display:grid;gap:4px;font-size:13px;color:#475569}
.fin-vin{font-family:ui-monospace,Consolas,monospace;font-size:14px;letter-spacing:.05em;color:var(--navy);font-weight:600}
.fin-vin .ok,.fin-vin .ko{font-weight:800;border-radius:3px;padding:0 2px;border-bottom:2px solid}
.fin-vin .ok{background:#dcfce7;color:#14532d}
.fin-vin .ko{background:#fee2e2;color:#991b1b}
.fin-toolbar{display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin-bottom:18px}
.fin-fg label{display:block;font-size:12px;font-weight:700;color:#374151;margin-bottom:5px}
.fin-fg select,.fin-fg input{padding:9px 12px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;font-family:inherit;background:white}
.fin-flux{display:grid;grid-template-columns:repeat(5,1fr);gap:0;margin-bottom:18px;border:1px solid var(--border);border-radius:16px;overflow:hidden;background:white}
.fin-etape{padding:16px 18px;text-decoration:none;color:inherit;position:relative;transition:background .15s}
.fin-etape+.fin-etape{border-left:1px solid var(--border)}
.fin-etape:hover{background:#f8fafc}
.fin-etape.actif{background:#eef2ff}
.fin-etape .n{font-family:'Plus Jakarta Sans',sans-serif;font-size:26px;font-weight:900;color:var(--navy);line-height:1.1}
.fin-etape .l{font-size:12.5px;font-weight:700;color:var(--navy);margin-top:4px}
.fin-etape .s{font-size:11.5px;color:#64748b;margin-top:3px}
.fin-etape .num{display:inline-flex;width:20px;height:20px;border-radius:50%;background:var(--navy);color:white;font-size:11px;font-weight:800;align-items:center;justify-content:center;margin-right:6px}
.fin-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-bottom:18px}
.fin-tile{background:white;border:1px solid var(--border);border-radius:14px;padding:14px 16px}
.fin-tile .v{font-family:'Plus Jakarta Sans',sans-serif;font-size:20px;font-weight:900;color:var(--navy);line-height:1.15}
.fin-tile .l{font-size:12px;color:#64748b;margin-top:4px}
.fin-tile .s{font-size:11.5px;color:#64748b;margin-top:3px}
.fin-alerte{display:block;text-decoration:none;color:inherit;background:#fff7ed;border:1px solid #fed7aa;border-radius:12px;padding:12px 14px;transition:box-shadow .15s}
.fin-alerte:hover{box-shadow:0 4px 14px rgba(0,0,0,.07)}
.fin-alerte.zero{background:#f0fdf4;border-color:#bbf7d0}
.fin-alerte.info{background:#eff6ff;border-color:#bfdbfe}
.fin-alerte.actif{outline:2px solid var(--navy)}
.fin-alerte .v{font-family:'Plus Jakarta Sans',sans-serif;font-size:20px;font-weight:900;color:#9a3412}
.fin-alerte.zero .v{color:#166534}
.fin-alerte.info .v{color:#1e40af}
.fin-alerte .l{font-size:12px;color:#334155;margin-top:2px}
.fin-ttl{font-family:'Plus Jakarta Sans',sans-serif;font-size:14px;font-weight:800;color:var(--navy);margin:20px 0 10px}
.fin-cov{background:white;border:1px solid var(--border);border-radius:14px;padding:12px 16px;margin-bottom:18px;font-size:12.5px}
.fin-cov summary{cursor:pointer;font-weight:700;color:var(--navy)}
.fin-cov table{width:100%;border-collapse:collapse;margin-top:10px}
.fin-cov td,.fin-cov th{padding:6px 8px;border-bottom:1px solid var(--border);text-align:left}
.fin-table{width:100%;border-collapse:collapse;font-size:12.5px}
.fin-table th{white-space:nowrap}
.fin-table td{padding:9px 10px;border-bottom:1px solid var(--border);vertical-align:top}
.fin-table tr.clic{cursor:pointer}
.fin-table tr.clic:hover td{background:#f8fafc}
.fin-mono{font-family:ui-monospace,Consolas,monospace;font-size:12px}
.fin-sub{font-size:11px;color:#64748b}
.fin-pill{display:inline-block;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;white-space:nowrap;margin:1px 2px 1px 0}
.fin-pill.ouvert{background:#f1f5f9;color:#334155}.fin-pill.recu{background:#dbeafe;color:#1e40af}
.fin-pill.reconcilie{background:#ede9fe;color:#5b21b6}.fin-pill.pose{background:#dcfce7;color:#166534}
.fin-tp{margin-top:14px;padding:12px 14px;border:1px solid #fed7aa;background:#fff7ed;border-radius:12px}
.fin-tp-form{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.fin-tp-form select,.fin-tp-form input{padding:7px 10px;border:1.5px solid var(--border);border-radius:8px;font-size:13px;font-family:inherit;background:white}
.fin-tp-form input{flex:1;min-width:220px}
.fin-pill.alerte{background:#ffedd5;color:#9a3412}.fin-pill.reliquat{background:#fef3c7;color:#92400e}.fin-pill.solde{background:#dcfce7;color:#166534}.fin-pill.bon{background:#e0f2fe;color:#075985}
.fin-ecart-neg{color:#b91c1c;font-weight:700}.fin-ecart-pos{color:#b45309;font-weight:700}
.fin-modal-bg{display:none;position:fixed;inset:0;background:rgba(6,3,58,.45);z-index:2000;align-items:flex-start;justify-content:center;padding:24px 16px;overflow-y:auto}
.fin-modal-bg.open{display:flex}
.fin-modal{background:white;border-radius:16px;padding:24px;width:100%;max-width:880px;box-shadow:0 20px 60px rgba(0,0,0,.2)}
.fin-timeline{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:14px 0}
.fin-tl{border:1px solid var(--border);border-radius:12px;padding:10px 12px;background:#f8fafc}
.fin-tl.fait{background:#f0fdf4;border-color:#bbf7d0}
.fin-tl .t{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;color:#64748b}
.fin-tl .d{font-size:13.5px;font-weight:700;color:var(--navy);margin-top:3px}
.fin-kv{display:grid;grid-template-columns:repeat(3,1fr);gap:10px 16px;font-size:13px}
.fin-kv .k{font-size:11px;color:#64748b;text-transform:uppercase;letter-spacing:.3px}
.fin-kv .vv{font-weight:600;color:var(--navy);word-break:break-word}
.fin-src{margin-top:12px;border:1px solid var(--border);border-radius:10px;padding:8px 12px}
.fin-src summary{cursor:pointer;font-weight:700;font-size:13px;color:var(--navy)}
.fin-src table{width:100%;border-collapse:collapse;font-size:12px;margin-top:6px}
.fin-src td{padding:4px 6px;border-bottom:1px solid #f1f5f9;vertical-align:top}
.fin-src td:first-child{color:#64748b;width:38%}
.fin-maj{margin:0 0 10px;font-size:12px;color:#64748b}
.fin-bandeau{display:none;align-items:center;gap:12px;background:#eff6ff;border:1px solid #bfdbfe;color:#1e3a8a;border-radius:12px;padding:10px 14px;margin-bottom:14px;font-size:13px}
.fin-onglets{display:flex;gap:4px;border-bottom:2px solid var(--border);margin-bottom:16px}
.fin-onglet{padding:10px 18px;font-size:13.5px;font-weight:700;color:#64748b;text-decoration:none;border-bottom:3px solid transparent;margin-bottom:-2px;display:inline-flex;align-items:center;gap:7px}
.fin-onglet:hover{color:var(--navy)}
.fin-onglet.actif{color:var(--navy);border-bottom-color:var(--blue)}
.fin-tdb-wrap{overflow:auto;max-height:70vh}
.fin-tdb{border-collapse:separate;border-spacing:0;font-size:12px;min-width:100%}
.fin-tdb th,.fin-tdb td{border-right:1px solid var(--border);border-bottom:1px solid var(--border);padding:7px 9px;white-space:nowrap}
/* !important : le style global des th (templates/header.php) impose déjà le sien. */
.fin-tdb thead th{position:sticky;background:#e8ecf7 !important;color:var(--navy) !important;font-weight:800;text-align:center;z-index:2;text-transform:none;letter-spacing:0}
.fin-tdb thead tr:first-child th{top:0;background:var(--navy) !important;color:white !important;font-size:11.5px;text-transform:uppercase;letter-spacing:.4px;height:34px}
.fin-tdb thead tr:first-child th.vert{background:#e8ecf7 !important;color:var(--navy) !important;text-transform:none;letter-spacing:0;font-size:12px;vertical-align:middle}
.fin-tdb thead tr:nth-child(2) th{top:34px;font-size:11.5px}
.fin-tdb th.g-deb,.fin-tdb td.g-deb{border-left:2px solid #94a3b8}
.fin-tdb td.num{text-align:right;font-variant-numeric:tabular-nums}
.fin-tdb td.vide{color:#cbd5e1;text-align:center}
.fin-tdb tbody tr{cursor:pointer}
.fin-tdb tbody tr:nth-child(even) td{background:#fafbfd}
.fin-tdb tbody tr:hover td{background:#eef2ff}
/* Identité du dossier figée à gauche : largeurs fixes pour les décalages. */
.fin-tdb .fige{position:sticky;z-index:1;background:white}
.fin-tdb thead .fige{z-index:3}
.fin-tdb .fige-1{left:0;min-width:140px;max-width:140px}   /* chrono Reimmat : 16 caractères */
.fin-tdb .fige-2{left:140px;min-width:168px;max-width:168px}
.fin-tdb .fige-3{left:308px;min-width:112px;max-width:112px}
.fin-tdb .fige-4{left:420px;min-width:124px;max-width:124px}
.fin-tdb .fige-5{left:544px;min-width:108px;max-width:108px;border-right:2px solid #94a3b8;box-shadow:4px 0 6px -4px rgba(6,3,58,.25)}
.fin-tdb th.fige-g{left:0;border-right:2px solid #94a3b8}
.fin-tdb td.fige{overflow:hidden;text-overflow:ellipsis}
@media(max-width:900px){.fin-flux{grid-template-columns:repeat(2,1fr)}.fin-etape:nth-child(odd){border-left:none}.fin-etape:nth-child(n+3){border-top:1px solid var(--border)}.fin-timeline,.fin-kv{grid-template-columns:repeat(2,1fr)}}
</style>

<?php if (!$pret): ?>
  <div class="alert alert-warning">
    Le module de suivi des dossiers n'est pas encore installé sur cette base :
    la migration <code>sql/migration_finance_01_dossiers.sql</code> doit être passée par l'administrateur.
  </div>
<?php else: ?>

<div class="fin-bandeau" id="fin-bandeau" role="status"></div>
<?php $fin_sync = fin_derniere_sync(); ?>
<p class="fin-maj">Paiements CIL synchronisés <?= $fin_sync ? 'le ' . h(fmt_datetime($fin_sync)) : ': jamais' ?></p>

<nav class="fin-onglets" aria-label="Vues du suivi des dossiers">
  <a class="fin-onglet <?= $vue === 'synthese' ? 'actif' : '' ?>" href="<?= h($lien(['vue' => '', 'page' => ''])) ?>" <?= $vue === 'synthese' ? 'aria-current="page"' : '' ?>><i class="ph ph-chart-bar" aria-hidden="true"></i> Synthèse</a>
  <a class="fin-onglet <?= $vue === 'tableau' ? 'actif' : '' ?>" href="<?= h($lien(['vue' => 'tableau', 'page' => ''])) ?>" <?= $vue === 'tableau' ? 'aria-current="page"' : '' ?>><i class="ph ph-table" aria-hidden="true"></i> Tableau de bord</a>
</nav>

<form class="fin-toolbar" method="GET">
  <?php if ($vue === 'tableau'): ?><input type="hidden" name="vue" value="tableau"><?php endif; ?>
  <div class="fin-fg"><label for="f-du">Du</label><input type="date" id="f-du" name="du" value="<?= h($f['du']) ?>"></div>
  <div class="fin-fg"><label for="f-au">Au</label><input type="date" id="f-au" name="au" value="<?= h($f['au']) ?>"></div>
  <div class="fin-fg"><label for="f-periode">Période selon</label>
    <select id="f-periode" name="periode">
      <?php foreach (FIN_PERIODES as $k => $l): ?><option value="<?= $k ?>" <?= $f['periode'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select></div>
  <div class="fin-fg"><label for="f-canal">Canal</label>
    <select id="f-canal" name="canal"><option value="">Tous</option>
      <?php foreach (FIN_CANAUX as $k => $l): ?><option value="<?= $k ?>" <?= $f['canal'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select></div>
  <div class="fin-fg"><label for="f-type">Type</label>
    <select id="f-type" name="type"><option value="">Tous</option>
      <?php foreach (['Primo', 'Post', 'Reimmat', 'Diplo'] as $t): ?><option <?= $f['type'] === $t ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
    </select></div>
  <div class="fin-fg"><label for="f-genre">Genre</label>
    <select id="f-genre" name="genre"><option value="">Tous</option>
      <?php foreach ($genres as $k => $g): ?><option value="<?= h($k) ?>" <?= $f['genre'] === $k ? 'selected' : '' ?>><?= h($g) ?></option><?php endforeach; ?>
    </select></div>
  <div class="fin-fg"><label for="f-etape">Étape</label>
    <select id="f-etape" name="etape"><option value="">Toutes</option>
      <?php foreach (FIN_ETAPES as $k => $l): ?><option value="<?= $k ?>" <?= $f['etape'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
      <option value="<?= FIN_ETAPE_COMPLET ?>" <?= $f['etape'] === FIN_ETAPE_COMPLET ? 'selected' : '' ?>><?= h(FIN_ETAPE_COMPLET_LIBELLE) ?></option>
    </select></div>
  <div class="fin-fg"><label for="f-anomalie">Exception</label>
    <select id="f-anomalie" name="anomalie"><option value="">—</option>
      <option value="toutes" <?= $f['anomalie'] === 'toutes' ? 'selected' : '' ?>>Toutes les exceptions</option>
      <?php foreach (fin_anomalies() as $k => $l): ?><option value="<?= $k ?>" <?= $f['anomalie'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
      <option value="bon" <?= $f['anomalie'] === 'bon' ? 'selected' : '' ?>>Payés par bon</option>
      <option value="sans_chrono" <?= $f['anomalie'] === 'sans_chrono' ? 'selected' : '' ?>>Sans chrono</option>
    </select></div>
  <?php if (fin_paiements_pret()): ?>
  <div class="fin-fg"><label for="f-caisse">Caisse</label>
    <select id="f-caisse" name="caisse"><option value="">—</option>
      <?php foreach (FIN_SITUATIONS_CAISSE as $k => $l): ?><option value="<?= $k ?>" <?= $f['caisse'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?>
    </select></div>
  <?php endif; ?>
  <div class="fin-fg"><label for="f-q">VIN, chrono, NSIIV, immat., n° bon</label><input type="search" id="f-q" name="q" value="<?= h($f['q']) ?>" placeholder="Rechercher" style="width:180px"></div>
  <button type="submit" class="btn btn-primary">Filtrer</button>
  <a href="dossiers.php<?= $vue === 'tableau' ? '?vue=tableau' : '' ?>" class="btn btn-secondary">Réinitialiser</a>
</form>

<?php if ($vue === 'synthese'): ?>
<div class="fin-flux" aria-label="Dossiers par étape">
  <?php $i = 0; foreach ([
      'bon'        => ['Bons de commande, dossier pas encore ouvert', fin_fcfa($kpi['n_etape_bon'] ?? 0)],
      'ouvert'     => ['Payés chez CIL, pas encore reçus', fin_fcfa($kpi['n_ouvert'] ?? 0)],
      'recu'       => ['Reçus chez EMUCI, pas encore posés', fin_fcfa($kpi['n_recu'] ?? 0)],
      'reconcilie' => ['Réconciliés dans X3, posés ou non', fin_fcfa($kpi['n_reconcilies'] ?? 0)],
      'pose'       => ['Plaques posées', fin_fcfa($kpi['n_pose'] ?? 0)],
  ] as $k => [$sous, $n]): $i++; ?>
  <a class="fin-etape <?= $f['etape'] === $k ? 'actif' : '' ?>" href="<?= h($lien(['etape' => $f['etape'] === $k ? '' : $k, 'page' => ''])) ?>">
    <div class="n"><?= $n ?></div>
    <div class="l"><span class="num"><?= $i ?></span><?= h(FIN_ETAPES[$k]) ?></div>
    <div class="s"><?= h($sous) ?></div>
  </a>
  <?php endforeach; ?>
</div>

<div class="fin-grid">
  <div class="fin-tile">
    <div class="v"><?= fin_fcfa($kpi['mt_dossiers'] ?? 0) ?></div>
    <div class="l">Montant des dossiers CIL (FCFA)</div>
    <div class="s">Plaques <?= fin_fcfa($kpi['mt_plaques'] ?? 0) ?> · Sécurisation pose <?= fin_fcfa($kpi['mt_secupose'] ?? 0) ?></div>
  </div>
  <div class="fin-tile">
    <div class="v"><?= fin_fcfa($kpi['mt_reconcilie'] ?? 0) ?></div>
    <div class="l">Montant réconcilié (X3)</div>
    <div class="s"><?= fin_fcfa($kpi['n_reconcilies'] ?? 0) ?> dossier(s) réconcilié(s)</div>
  </div>
  <div class="fin-tile">
    <div class="v"><?= fin_fcfa($kpi['mt_a_reconcilier'] ?? 0) ?></div>
    <div class="l">Posés en attente de réconciliation</div>
    <div class="s"><?= fin_fcfa($kpi['a_pose_non_reconcilie'] ?? 0) ?> dossier(s), hors payés par bon · montant attendu connu</div>
  </div>
  <div class="fin-tile">
    <div class="v"><?= fin_jours($kpi['d_transmission']) ?></div>
    <div class="l">Paiement CIL → réception EMUCI</div>
    <div class="s">Médiane <?= fin_jours($kpi['d_transmission_med']) ?></div>
  </div>
  <div class="fin-tile">
    <div class="v"><?= fin_jours($kpi['d_pose']) ?></div>
    <div class="l">Réception → pose</div>
    <div class="s">Médiane <?= fin_jours($kpi['d_pose_med']) ?></div>
  </div>
</div>

<div class="fin-ttl">Les exceptions</div>
<div class="fin-grid">
  <?php foreach (fin_anomalies() as $k => $l): $n = (int)($kpi[$k] ?? 0); ?>
  <a class="fin-alerte <?= $n === 0 ? 'zero' : '' ?> <?= $f['anomalie'] === $k ? 'actif' : '' ?>" href="<?= h($lien(['anomalie' => $f['anomalie'] === $k ? '' : $k, 'page' => ''])) ?>">
    <div class="v"><?= fin_fcfa($n) ?></div>
    <div class="l"><?= h($l) ?><?= $k === 'a_ecart' && $n ? ' · ' . fin_fcfa($kpi['mt_ecart']) . ' FCFA' : '' ?><?= $k === 'a_trop_percu' ? ', toutes dates' : '' ?></div>
  </a>
  <?php endforeach; ?>
  <a class="fin-alerte info <?= $f['anomalie'] === 'bon' ? 'actif' : '' ?>" href="<?= h($lien(['anomalie' => $f['anomalie'] === 'bon' ? '' : 'bon', 'page' => ''])) ?>">
    <div class="v"><?= fin_fcfa($kpi['n_bon'] ?? 0) ?></div>
    <div class="l">Payés par bon (réconciliés à 0)</div>
  </a>
  <a class="fin-alerte info <?= $f['anomalie'] === 'sans_chrono' ? 'actif' : '' ?>" href="<?= h($lien(['anomalie' => $f['anomalie'] === 'sans_chrono' ? '' : 'sans_chrono', 'page' => ''])) ?>">
    <div class="v"><?= fin_fcfa($kpi['n_sans_chrono'] ?? 0) ?></div>
    <div class="l">Sans chrono, toutes dates (Reimmat sans chrono : NSIIV)</div>
  </a>
</div>

<details class="fin-cov">
  <summary>Période couverte par chaque source</summary>
  <div style="margin-top:6px;color:#64748b">Une exception n'a de sens que sur les dates couvertes par toutes les sources : un dossier payé chez CIL
    en août paraît « non reçu » tant que l'export Brique d'août n'a pas été importé.</div>
  <table>
    <thead><tr><th>Source</th><th>Lignes</th><th>Du</th><th>Au</th><th>Dernier import</th></tr></thead>
    <tbody>
    <?php foreach ($couverture as $src => $c): ?>
      <tr><td><?= h(FIN_SOURCES[$src]) ?></td><td><?= fin_fcfa($c['n']) ?></td><td><?= fmt_date($c['du']) ?></td><td><?= fmt_date($c['au']) ?></td>
          <td><?= $c['dernier'] ? h(fmt_datetime($c['dernier'])) : '—' ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($peut_importer): ?><div style="margin-top:8px"><a href="imports.php">Importer un export ou synchroniser l'API CIL</a></div><?php endif; ?>
</details>
<?php endif; ?>

<div class="card" style="padding:0;overflow:hidden">
  <div style="padding:12px 16px;border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
    <div style="font-weight:800;color:var(--navy)">Dossiers <span class="fin-sub">(<?= fin_fcfa($total) ?>)</span></div>
    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
      <div class="fin-sub"><?= $toutes_dates ? 'Toutes dates (période ignorée)' : 'Date de référence : réception, sinon paiement CIL, sinon pose' ?></div>
      <?php if ($peut_exporter && $total): ?>
      <a class="btn btn-secondary btn-sm" href="<?= h($lien(['export' => 'xlsx', 'page' => ''])) ?>"
         onclick="toast('Préparation de l\'export (<?= fin_fcfa($total) ?> dossiers)…', 'info')">
        <i class="ph ph-file-xls" aria-hidden="true"></i> Exporter Excel</a>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($vue === 'tableau'): $tdb = fin_tableau_colonnes_ecran(); ?>
  <div class="fin-tdb-wrap">
  <table class="fin-tdb">
    <thead>
      <tr>
        <?php foreach ($tdb as $g): $vert = !empty($g[2]); ?>
        <th class="g-deb <?= $vert ? 'vert' : '' ?><?= !empty($g[3]) ? ' fige fige-g' : '' ?>" <?= $vert ? 'rowspan="2"' : 'colspan="' . count($g[1]) . '"' ?> scope="<?= $vert ? 'col' : 'colgroup' ?>"><?= h($g[0]) ?></th>
        <?php endforeach; ?>
      </tr>
      <tr>
        <?php foreach ($tdb as $g): if (!empty($g[2])) continue; foreach ($g[1] as $i => $c): ?>
        <th class="<?= $i === 0 ? 'g-deb' : '' ?><?= !empty($g[3]) ? ' fige fige-' . ($i + 1) : '' ?>" scope="col"><?= h($c[0]) ?></th>
        <?php endforeach; endforeach; ?>
      </tr>
    </thead>
    <tbody>
    <?php if (!$lignes): ?>
      <tr><td colspan="<?= array_sum(array_map(fn($g) => count($g[1]), $tdb)) ?>" style="text-align:center;padding:36px;color:#64748b">Aucun dossier pour ces filtres.</td></tr>
    <?php endif; ?>
    <?php foreach ($lignes as $l): ?>
      <tr class="clic" data-cle="<?= h($l['cle']) ?>" tabindex="0">
        <?php foreach ($tdb as $g): foreach ($g[1] as $i => $c):
            $v = fin_colonne_valeur($c, $l);
            $cl = trim(($i === 0 ? 'g-deb ' : '') . ($v === null || $v === '' ? 'vide' : ($c[2] === 'num' ? 'num' : '')) . (in_array($c[0], ['Chrono', 'VIN', 'VIN réconcilié', 'Immatriculation', 'Plaque avant', 'Plaque arrière'], true) ? ' fin-mono' : '')
                . (!empty($g[3]) ? ' fige fige-' . ($i + 1) : '')); ?>
        <td<?= $cl !== '' ? ' class="' . $cl . '"' : '' ?><?= !empty($g[3]) && $v !== null && $v !== '' ? ' title="' . h($v) . '"' : '' ?>><?php
            if ($c[0] === 'Situation' && $v !== null): ?><span class="fin-pill <?= fin_reliquat($l)[1] ?>"><?= h($v) ?></span><?php
            else: ?><?= $v === null || $v === '' ? '—' : ($c[2] === 'date' ? fmt_date($v) : ($c[2] === 'num' ? fin_fcfa($v) : h($v))) ?><?php endif; ?></td>
        <?php endforeach; endforeach; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="fin-table">
    <thead><tr>
      <th>Dossier</th><th>Canal / type</th><th>Genre</th>
      <th>Payé</th><th>Reçu</th><th>Posé</th>
      <th style="text-align:right">Attendu</th><th style="text-align:right">Réconcilié</th><th style="text-align:right">Écart</th>
      <th>Statut</th>
    </tr></thead>
    <tbody>
    <?php if (!$lignes): ?>
      <tr><td colspan="10" style="text-align:center;padding:36px;color:#64748b">Aucun dossier pour ces filtres.</td></tr>
    <?php endif; ?>
    <?php foreach ($lignes as $l): ?>
      <tr class="clic" data-cle="<?= h($l['cle']) ?>" tabindex="0">
        <td><div class="fin-mono"><?= h($l['vin'] ?? '—') ?></div>
            <div class="fin-sub fin-mono"><?= h(implode(' · ', array_filter([$l['chrono'], $l['chrono_reimmat'] ?? null, $l['nsiiv'], $l['immat']]))) ?></div></td>
        <td><?= h(FIN_CANAUX[$l['canal']] ?? '—') ?><div class="fin-sub"><?= h($l['type_dossier'] ?? '') ?></div></td>
        <td><?= h(fin_categorie_libelle($l['genre']) ?? '—') ?></td>
        <td><?= fmt_date($l['date_paiement'] ?? $l['date_paiement_reimmat'] ?? null) ?></td>
        <td><?= fmt_date($l['date_reception']) ?></td>
        <td><?= fmt_date($l['date_pose']) ?></td>
        <td style="text-align:right"><?= fin_fcfa($l['montant_attendu']) ?></td>
        <?php // BKE / KGO : plus de réconciliation, le client paie le reliquat en caisse.
              $hors_rec = ($l['reste_a_payer'] ?? null) !== null && $l['montant_reconcilie'] === null; ?>
        <td style="text-align:right"><?= $l['montant_reconcilie'] !== null ? fin_fcfa($l['montant_reconcilie']) : ($hors_rec ? '<span class="fin-sub">sans réconciliation</span>' : '—') ?></td>
        <td style="text-align:right" class="<?= $l['ecart'] !== null && (float)$l['ecart'] != 0 ? ((float)$l['ecart'] < 0 ? 'fin-ecart-neg' : 'fin-ecart-pos') : '' ?>">
          <?= $l['ecart'] !== null && (float)$l['ecart'] != 0 ? ((float)$l['ecart'] > 0 ? '+' : '') . fin_fcfa($l['ecart']) : '—' ?></td>
        <td><span class="fin-pill <?= h($l['etape'] ?? '') ?>"><?= h(FIN_ETAPES[$l['etape']] ?? '—') ?></span>
          <?php if ($l['paye_par_bon']): ?><span class="fin-pill bon">Bon</span><?php endif; ?>
          <?php // Reliquat BKE / KGO : reste dû au prix homologué, ou payé en caisse.
          $rq = fin_reliquat($l); $reliquat = $rq && $rq[1] === 'reliquat';
          if ($rq): ?>
          <span class="fin-pill <?= $rq[1] ?>" title="Prix homologué <?= fin_fcfa($l['montant_attendu']) ?> FCFA, déjà payé <?= fin_fcfa((float)($l['montant_paye'] ?? 0)) ?> FCFA"><?= h($rq[0]) ?><?= $reliquat ? ' : ' . fin_fcfa($l['reste_a_payer']) : '' ?></span>
          <?php endif; ?>
          <?php foreach (fin_anomalies() as $k => $al): if ($l[$k]): ?><span class="fin-pill alerte"><?= h($al) ?></span><?php endif; endforeach; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
  <?= pagination($total, $par_page, $page, $base_url) ?>
</div>

<div class="fin-modal-bg" id="fin-modal">
  <div class="fin-modal" role="dialog" aria-modal="true" aria-labelledby="fin-modal-titre">
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px">
      <div>
        <h3 id="fin-modal-titre" style="margin:0;font-family:'Plus Jakarta Sans',sans-serif;font-size:17px;font-weight:800;color:var(--navy)">Dossier</h3>
        <div class="fin-sub fin-mono" id="fin-modal-ids"></div>
      </div>
      <button type="button" class="btn btn-secondary btn-sm" onclick="finFermer()">Fermer</button>
    </div>
    <div id="fin-modal-corps"><div style="padding:30px;text-align:center;color:#64748b">Chargement…</div></div>
  </div>
</div>

<script>
const FIN_PEUT_IMPORTER = <?= $peut_importer ? 'true' : 'false' ?>;
const FIN_PEUT_MODIFIER = <?= $peut_modifier ? 'true' : 'false' ?>;
const FIN_DECISIONS_TP = <?= json_encode(FIN_DECISIONS_TROP_PERCU, JSON_UNESCAPED_UNICODE) ?>;
const FIN_ANOMALIES = <?= json_encode(fin_anomalies(), JSON_UNESCAPED_UNICODE) ?>;
const FIN_SOURCES = <?= json_encode(FIN_SOURCES, JSON_UNESCAPED_UNICODE) ?>;
// Plus longue sous-suite commune : marque les caractères propres à chaque VIN.
function finVinDiff(a, b) {
  const n = a.length, m = b.length, t = Array.from({ length: n + 1 }, () => new Array(m + 1).fill(0));
  for (let i = n - 1; i >= 0; i--) for (let j = m - 1; j >= 0; j--)
    t[i][j] = a[i] === b[j] ? t[i + 1][j + 1] + 1 : Math.max(t[i + 1][j], t[i][j + 1]);
  const ma = new Array(n).fill(true), mb = new Array(m).fill(true);
  if (t[0][0] < Math.min(n, m) / 2) return [ma, mb];   // VIN sans rapport : tout est différent
  for (let i = 0, j = 0; i < n && j < m; ) {
    if (a[i] === b[j]) { ma[i++] = false; mb[j++] = false; } else if (t[i + 1][j] >= t[i][j + 1]) i++; else j++;
  }
  return [ma, mb];
}
function finVinHtml(v, marques, cls) {
  let h = '';
  for (let i = 0; i < v.length; ) {
    let k = i; while (k < v.length && marques[k] === marques[i]) k++;
    const morceau = finEsc(v.slice(i, k)); h += marques[i] ? `<span class="${cls}">${morceau}</span>` : morceau; i = k;
  }
  return h;
}
const finEsc = s => String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const finNb = n => (n === null || n === undefined || n === '') ? '—' : Number(n).toLocaleString('fr-FR', {maximumFractionDigits: 0});
const finDate = d => d ? String(d).slice(0, 10).split('-').reverse().join('/') : '—';
function finPost(data) {
  const fd = new FormData();
  Object.entries(data).forEach(([k, v]) => fd.append(k, v));
  return fetch('dossiers.php', {method: 'POST', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd}).then(achParseJson);
}
function finFermer() { document.getElementById('fin-modal').classList.remove('open'); }
document.getElementById('fin-modal').addEventListener('click', e => { if (e.target === e.currentTarget) finFermer(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') finFermer(); });
document.querySelectorAll('tr.clic').forEach(tr => {
  tr.addEventListener('click', () => finOuvrir(tr.dataset.cle));
  tr.addEventListener('keydown', e => { if (e.key === 'Enter') finOuvrir(tr.dataset.cle); });
});

function finOuvrir(cle) {
  document.getElementById('fin-modal-titre').textContent = 'Dossier';
  document.getElementById('fin-modal-ids').textContent = '';
  document.getElementById('fin-modal-corps').innerHTML = '<div style="padding:30px;text-align:center;color:#64748b">Chargement…</div>';
  document.getElementById('fin-modal').classList.add('open');
  finPost({action: 'detail', cle}).then(r => {
    if (!r.success) { document.getElementById('fin-modal-corps').innerHTML = `<div class="alert alert-danger">${finEsc(r.message)}</div>`; return; }
    finRendre(r.data);
  });
}

function finRendre(d) {
  // Un dossier = une demande : identifié par son chrono (CIL, sinon Reimmat),
  // sinon NSIIV, sinon VIN.
  const chrono = d.chrono || d.chrono_reimmat;
  document.getElementById('fin-modal-titre').textContent = chrono ? 'Chrono ' + chrono : (d.nsiiv ? 'NSIIV ' + d.nsiiv : 'VIN ' + (d.vin || ''));
  document.getElementById('fin-modal-ids').textContent = [d.vin && 'VIN ' + d.vin, chrono && d.nsiiv && 'NSIIV ' + d.nsiiv, d.immat && 'Immat. ' + d.immat].filter(Boolean).join(' · ');
  // Reimmat : paiement connu par l'API Reimmat (pas de dossier CIL).
  const reimat = d.canal === 'REIMMAT' && 'chrono_reimmat' in d;
  const etapes = [
    reimat ? ['Payé (Reimmat)', d.chrono_reimmat ? (d.date_paiement_reimmat || true) : null,
              d.chrono_reimmat ? 'Chrono ' + d.chrono_reimmat : 'Non trouvé dans l’API Reimmat']
           : ['Payé chez CIL', d.date_paiement, d.date_ouverture ? 'ouvert le ' + finDate(d.date_ouverture) : ''],
    ['Reçu chez EMUCI', d.date_reception, d.statut_brique || ''],
    ['Réconcilié', d.est_reconcilie ? (d.date_reconciliation || true) : null, d.code_rec ? 'Code ' + d.code_rec : (d.paye_par_bon ? 'Payé par bon' : '')],
    ['Posé', d.date_pose, [d.plaque_avant && 'Avant ' + d.plaque_avant, d.plaque_arriere && 'Arrière ' + d.plaque_arriere].filter(Boolean).join(' · ')],
  ];
  const tl = etapes.map(([t, v, s]) => `<div class="fin-tl ${v ? 'fait' : ''}"><div class="t">${t}</div>
      <div class="d">${v === true ? 'Oui' : (v ? finDate(v) : '—')}</div><div class="fin-sub">${finEsc(s)}</div></div>`).join('');
  const kv = (k, v) => `<div><div class="k">${k}</div><div class="vv">${v === null || v === undefined || v === '' ? '—' : v}</div></div>`;
  const anomalies = Object.entries(FIN_ANOMALIES).filter(([k]) => d[k]).map(([, l]) => `<span class="fin-pill alerte">${finEsc(l)}</span>`).join('');
  const ecart = d.ecart !== null && Number(d.ecart) !== 0 ? `<span class="${Number(d.ecart) < 0 ? 'fin-ecart-neg' : 'fin-ecart-pos'}">${Number(d.ecart) > 0 ? '+' : ''}${finNb(d.ecart)}</span>` : '—';
  let html = `<div class="fin-timeline">${tl}</div>`;
  if (anomalies || d.paye_par_bon) html += `<div style="margin-bottom:12px">${anomalies}${d.paye_par_bon ? '<span class="fin-pill bon">Payé par bon</span>' : ''}</div>`;
  if (d.vins_autres) {
    // Caractères qui diffèrent : en vert dans le VIN retenu, en rouge dans
    // l'autre VIN (hors plus longue sous-suite commune).
    const autres = String(d.vins_autres).split(' ; ').map(x => { const i = x.indexOf(' : '); return i < 0 ? ['', x] : [x.slice(0, i), x.slice(i + 3)]; });
    const retenu = String(d.vin || ''), marqueR = new Array(retenu.length).fill(false);
    const lignes = autres.map(([src, v]) => { const [mR, mV] = finVinDiff(retenu, v); mR.forEach((m, i) => { if (m) marqueR[i] = true; });
      return `<div>${finEsc(src)} : <span class="fin-vin">${finVinHtml(v, mV, 'ko')}</span></div>`; }).join('');
    html += `<div class="fin-vins"><div>VIN retenu : <span class="fin-vin">${finVinHtml(retenu, marqueR, 'ok')}</span></div>
      <div>Autre VIN saisi pour ce chrono, à corriger dans la source :</div>${lignes}</div>`;
  }
  html += '<div class="fin-kv">'
    + kv('Canal', finEsc(d.canal_libelle)) + kv('Type de dossier', finEsc(d.type_dossier)) + kv('Type CIL', finEsc(d.type_dossier_cil))
    + kv('Genre', finEsc(d.categorie)) + kv('Client', finEsc(d.client)) + kv('Centre', finEsc(d.centre)) + kv('Site', d.site_nom ? finEsc(d.site_nom) + `<div class="fin-sub">${finEsc(d.site)}</div>` : finEsc(d.site))
    + kv('Mode de paiement', finEsc(d.mode_paiement)) + kv('N° reçu CIL', finEsc(d.numero_recu))
    + kv('Reçu PDF', d.pdf_recu && /^https:\/\//.test(d.pdf_recu) ? `<a href="${finEsc(d.pdf_recu)}" target="_blank" rel="noopener noreferrer">Ouvrir le reçu</a>` : '—')
    + kv('Montant plaques', finNb(d.mt_plaques)) + kv('Montant sécurisation pose', finNb(d.mt_secupose)) + kv('Montant du dossier', finNb(d.montant_dossier))
    + kv('Montant attendu', finNb(d.montant_attendu))
    + (d.formule_attente && d.formule_attente !== 'f' ? kv('Formule', 'En attente de la pose<div class="fin-sub">Plusieurs sites possibles : la formule et le montant attendu seront fixés par le site de pose.</div>') : '')
    + (d.formule ? kv('Formule', finEsc(d.formule) + `<div class="fin-sub">${(d.services || []).map(s => finEsc(s.libelle) + ' : '
        + (s.variable ? (d.montant_variable !== null ? finNb(d.montant_variable) : 'variable') : (s.montant_ttc !== null ? finNb(s.montant_ttc) : 'prix manquant'))).join(' · ')}</div>`) : '')
    +kv('Réconcilié (X3)', finNb(d.montant_reconcilie)) + kv('Écart', ecart)
    + kv('HT / TTC (X3)', finNb(d.montant_ht) + ' / ' + finNb(d.montant_ttc)) + kv('N° facture', finEsc(d.n_facture)) + kv('Caisse', finEsc(d.caisse_statut))
    + (d.montant_caisse != null || d.reste_a_payer != null ? kv('Payé en caisse', d.montant_caisse != null ? finNb(d.montant_caisse) + (d.date_paiement_caisse ? `<div class="fin-sub">dernier paiement le ${finDate(d.date_paiement_caisse)}</div>` : '') : '—')
        + kv('Montant payé', finNb(d.montant_paye) + `<div class="fin-sub">${d.montant_cil_presume != null
            ? 'dont ' + finNb(d.montant_cil_presume) + ' présumés payés chez CIL (dossier antérieur à l’API)' : 'API CIL + caisse'}</div>`)
        + kv('Reste à payer', finNb(d.reste_a_payer)) : '')
    + kv('Bon de commande', d.n_bon ? finEsc(d.n_bon) + `<div class="fin-sub">${[d.date_bon && 'du ' + finDate(d.date_bon), d.montant_bon != null && finNb(d.montant_bon) + ' FCFA'].filter(Boolean).join(' · ')}</div>` : '—')
    + '</div>';
  // Trop-perçu : décision à prendre (seule « à traiter » garde l'alarme).
  if (d.trop_percu != null && Number(d.trop_percu) > 0) {
    const dec = d.trop_percu_decision || {};
    const choix = Object.entries(FIN_DECISIONS_TP).map(([k, l]) => `<option value="${k}" ${k === (dec.decision || 'a_traiter') ? 'selected' : ''}>${finEsc(l)}</option>`).join('');
    html += `<div class="fin-tp"><div class="fin-ttl">Trop-perçu : ${finNb(d.trop_percu)} FCFA</div>
      <div class="fin-sub" style="margin-bottom:8px">Payé ${finNb(d.montant_paye)} pour un prix homologué de ${finNb(d.montant_attendu)}.
        ${dec.decide_le ? 'Décision du ' + finDate(dec.decide_le) + (dec.decide_par ? ' par ' + finEsc(dec.decide_par) : '') : 'Aucune décision prise.'}</div>`
      + (FIN_PEUT_MODIFIER
        ? `<div class="fin-tp-form"><select id="fin-tp-dec" aria-label="Suite à donner au trop-perçu">${choix}</select>
            <input type="text" id="fin-tp-com" maxlength="500" placeholder="Commentaire (n° de remboursement, motif…)" value="${finEsc(dec.commentaire || '')}" aria-label="Commentaire">
            <button type="button" class="btn btn-primary btn-sm" id="fin-tp-ok">Enregistrer</button></div>`
        : `<div>${finEsc(FIN_DECISIONS_TP[dec.decision || 'a_traiter'])}${dec.commentaire ? ' — ' + finEsc(dec.commentaire) : ''}</div>`)
      + '</div>';
  }
  // Seuls les dossiers CIL existent dans l'API (DGTTC et FDS portent un N° CIL sans y figurer).
  if (FIN_PEUT_IMPORTER && d.chrono && d.canal === 'CIL') {
    html += `<div style="margin-top:14px"><button type="button" class="btn btn-secondary btn-sm" id="fin-btn-cil">Actualiser depuis l'API CIL</button></div>`;
  }
  if (FIN_PEUT_IMPORTER && d.vin && d.canal === 'REIMMAT' && 'chrono_reimmat' in d) {
    html += `<div style="margin-top:14px"><button type="button" class="btn btn-secondary btn-sm" id="fin-btn-reimat">Actualiser depuis l'API Reimmat</button></div>`;
  }
  html += '<div class="fin-ttl" style="margin-top:18px">Lignes des sources</div>';
  const cache = ['cree_le', 'maj_le'];
  Object.entries(d.sources || {}).forEach(([src, rows]) => {
    const titre = `${finEsc(FIN_SOURCES[src] || src)} <span class="fin-sub">(${rows.length})</span>`;
    if (!rows.length) { html += `<div class="fin-src"><div style="font-size:13px;color:#64748b"><strong style="color:var(--navy)">${titre}</strong> : aucune ligne</div></div>`; return; }
    html += `<details class="fin-src"><summary>${titre}</summary>` + rows.map(r => '<table>' + Object.entries(r)
      .filter(([k, v]) => !cache.includes(k) && v !== null && v !== '')
      .map(([k, v]) => `<tr><td>${finEsc(k.replace(/_/g, ' '))}</td><td>${finEsc(v)}</td></tr>`).join('') + '</table>').join('<hr style="border:none;border-top:1px dashed var(--border)">') + '</details>';
  });
  document.getElementById('fin-modal-corps').innerHTML = html;
  const tp = document.getElementById('fin-tp-ok');
  if (tp) tp.addEventListener('click', () => {
    tp.disabled = true;
    finPost({action: 'trop_percu', cle: d.cle, decision: document.getElementById('fin-tp-dec').value,
             commentaire: document.getElementById('fin-tp-com').value}).then(r => {
      tp.disabled = false;
      if (!r.success) { toast(finEsc(r.message), 'danger'); return; }
      toast(finEsc(r.message)); finRendre(r.data);
    });
  });
  const br = document.getElementById('fin-btn-reimat');
  if (br) br.addEventListener('click', () => {
    br.disabled = true; br.textContent = 'Interrogation de l’API Reimmat…';
    finPost({action: 'actualiser_reimat', cle: d.cle}).then(r => {
      if (!r.success) { toast(finEsc(r.message), 'danger'); br.disabled = false; br.textContent = "Actualiser depuis l'API Reimmat"; return; }
      toast(finEsc(r.message)); finRendre(r.data);
    });
  });
  const b = document.getElementById('fin-btn-cil');
  if (b) b.addEventListener('click', () => {
    b.disabled = true; b.textContent = 'Interrogation de CIL…';
    finPost({action: 'actualiser_cil', cle: d.cle}).then(r => {
      if (!r.success) { toast(finEsc(r.message), 'danger'); b.disabled = false; b.textContent = "Actualiser depuis l'API CIL"; return; }
      toast(finEsc(r.message)); finRendre(r.data);
    });
  });
}

// Filtres appliqués dès qu'un champ change : plus besoin de cliquer sur
// « Filtrer » (le bouton reste en secours). La recherche part à Entrée, à la
// perte du focus ou au clic sur la croix, pas à chaque touche.
(function () {
  const form = document.querySelector('.fin-toolbar');
  if (!form) return;
  const go = () => { if (form.requestSubmit) form.requestSubmit(); else form.submit(); };
  form.querySelectorAll('select, input[type=date]').forEach(el => el.addEventListener('change', go));
  const q = form.querySelector('input[type=search]');
  if (q) {
    let avant = q.value;
    const envoyer = () => { if (q.value !== avant) { avant = q.value; go(); } };
    q.addEventListener('change', envoyer);
    q.addEventListener('search', envoyer);
  }
})();

// Paiements CIL récents : la tâche planifiée les synchronise ; en secours,
// l'écran s'en charge si elle n'a pas tourné depuis <?= (int)FIN_SYNC_AUTO_HEURES ?> heures. Lancée au chargement complet :
// achParseJson (utilisée par finPost) n'est définie que dans le pied de page.
document.addEventListener('DOMContentLoaded', () => finPost({action: 'sync_auto'}).then(r => {
  const b = document.getElementById('fin-bandeau');
  if (!r.success) { b.textContent = r.message; b.style.display = 'flex'; return; }
  if (r.data && r.data.synced && (r.data.ajoutees || r.data.maj)) {
    b.innerHTML = `API CIL synchronisée : ${finNb(r.data.ajoutees)} nouveau(x) paiement(s), ${finNb(r.data.maj)} mis à jour.
      <a href="${finEsc(location.href)}" class="btn btn-secondary btn-sm">Actualiser l'écran</a>`;
    b.style.display = 'flex';
  }
}).catch(() => {}));
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../templates/footer.php'; ?>
