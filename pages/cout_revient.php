<?php
// ============================================================
//  pages/cout_revient.php — Coût de revient des films et coût des casses
//
//  Lecture financière de la production : chaque film posé ou cassé des
//  points journaliers validés est valorisé au prix de sa bobine
//  (includes/cout_revient.php). Trois lectures :
//   · coût matière par site et par type de bobine, coût par plaque posée ;
//   · coût des casses par personne, cause et étape (déclarations du point
//     journalier) ;
//   · contrôle d'une bobine contre OptoPlate (via Brique ou en direct),
//     à la demande : une bobine = un appel.
//  Les prix des bobines se saisissent ici (droit « Modifier » du module).
// ============================================================
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Style\Fill;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/notifications.php';
require_once __DIR__ . '/../includes/cout_revient.php';

require_auth();
require_permission('cout_revient', 'can_read');

$user        = current_user();
$page_title  = 'Coût de revient & casses';
$active_page = 'cout_revient';
$pret        = cr_pret();
$peut_prix   = can('cout_revient', 'can_update');

// ── AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_ajax()) {
    $action = $_POST['action'] ?? '';

    if ($action === 'prix_enregistrer') {
        if (!$peut_prix) json_response(false, "Votre profil ne permet pas de saisir les prix.");
        if (!$pret) json_response(false, "La migration sql/migration_cout_revient.sql n'est pas jouée sur cette base.");
        $type = (string)($_POST['type'] ?? '');
        $prix = (string)($_POST['prix'] ?? '');
        $date = (string)($_POST['date_effet'] ?? '');
        try {
            $quoi = cr_prix_enregistrer($type, $prix, $date, (int)$user['id']);
        } catch (InvalidArgumentException $e) { json_response(false, $e->getMessage()); }
        audit_log($user['id'], 'UPDATE', 'cout_revient', 0,
            "Prix bobine $type : " . trim($prix) . " FCFA à compter du $date (" . ($quoi === 'ajoute' ? 'ajout' : 'correction') . ')');
        json_response(true, $quoi === 'ajoute' ? 'Prix enregistré.' : 'Prix corrigé pour cette date.');
    }

    if ($action === 'controle_opto') {
        $id = (int)($_POST['bobine_id'] ?? 0);
        try {
            $r = cr_controle_optoplate($id);
        } catch (BriqueErreur $e) { json_response(false, $e->getMessage()); }
        audit_log($user['id'], 'READ', 'cout_revient', $id, "Contrôle OptoPlate de la bobine {$r['bobine']} ({$r['voie']})");
        json_response(true, $r['trouve'] ? "Réponse en {$r['duree_ms']} ms." : 'Bobine inconnue d\'OptoPlate.', $r);
    }

    json_response(false, 'Action inconnue.');
}

// ── FILTRES
$f_du   = trim($_GET['du'] ?? date('Y-m-01'));
$f_au   = trim($_GET['au'] ?? date('Y-m-d'));
$f_site = (int)($_GET['site'] ?? 0);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f_du) || !strtotime($f_du)) $f_du = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f_au) || !strtotime($f_au)) $f_au = date('Y-m-d');
if ($f_au < $f_du) [$f_du, $f_au] = [$f_au, $f_du];

$sites_list = db_fetch_all("SELECT id, nom FROM sites WHERE actif = 1 ORDER BY nom");
$site_noms  = array_column(db_fetch_all("SELECT id, nom FROM sites"), 'nom', 'id');

$prod    = cr_production($f_du, $f_au, $f_site);
$casses  = cr_casses_detail($f_du, $f_au, $f_site);
$bobines = cr_bobines_periode($f_du, $f_au, $f_site);
$types   = cr_types();
$prix    = cr_prix_tous();
$T       = $prod['total'];
$aujourdhui = date('Y-m-d');

$historique_prix = $pret ? db_fetch_all(
    "SELECT pb.type_code, pb.prix_bobine, pb.date_effet, pb.saisi_at, CONCAT(u.prenom, ' ', u.nom) AS saisi_par_nom
       FROM op_prix_bobines pb LEFT JOIN users u ON u.id = pb.saisi_par
      ORDER BY pb.saisi_at DESC, pb.id DESC LIMIT 15") : [];

$fcfa = fn(?float $v): string => $v === null ? '—' : fmt_number($v) . ' FCFA';

// ============================================================
//  EXPORT XLSX — même périmètre que l'écran.
// ============================================================
if (($_GET['export'] ?? '') === 'xlsx') {
    if (!can('cout_revient', 'can_export')) { http_response_code(403); exit('Export non autorisé pour ce profil.'); }
    $sp = new Spreadsheet();
    $entete = function ($sh, array $cols) {
        foreach ($cols as $i => $t) {
            $c = chr(65 + $i) . '1';
            $sh->setCellValue($c, $t);
            $sh->getStyle($c)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '06033A']],
            ]);
        }
        foreach (range('A', chr(64 + count($cols))) as $c) $sh->getColumnDimension($c)->setAutoSize(true);
    };
    $ligne = function ($sh, int $r, array $v) {
        foreach ($v as $i => $x) $sh->setCellValue(chr(65 + $i) . $r, $x);
    };
    $cols = ['Films posés', 'Films cassés', 'Films non conformes', 'Taux de casse (%)', 'Coût des posés (FCFA)',
             'Coût des casses (FCFA)', 'Coût des non conformes (FCFA)', 'Coût matière total (FCFA)',
             'Coût par plaque posée (FCFA)', 'Films non valorisés'];
    $vals = fn(array $a) => [$a['poses'], $a['casses'], $a['nc'], round($a['taux_casse'], 2), round($a['cout_poses']),
                             round($a['cout_casses']), round($a['cout_nc']), round($a['cout_total']),
                             $a['cout_par_plaque'] === null ? '' : round($a['cout_par_plaque']), $a['non_valorises']];

    $sh = $sp->getActiveSheet()->setTitle('Par site');
    $entete($sh, array_merge(['Site'], $cols));
    $r = 2;
    foreach ($prod['sites'] as $sid => $a) $ligne($sh, $r++, array_merge([$site_noms[$sid] ?? "Site $sid"], $vals($a)));
    $ligne($sh, $r, array_merge(['TOTAL'], $vals($T)));
    $sh->getStyle("A$r:K$r")->getFont()->setBold(true);

    $sh = $sp->createSheet()->setTitle('Par type de bobine');
    $entete($sh, array_merge(['Type', 'Libellé'], $cols));
    $r = 2;
    foreach ($prod['types'] as $code => $a) $ligne($sh, $r++, array_merge([$code, $types[$code]['libelle'] ?? ''], $vals($a)));

    $sh = $sp->createSheet()->setTitle('Casses par personne');
    $entete($sh, ['Personne', 'Films cassés déclarés', 'Coût (FCFA)']);
    $r = 2;
    foreach ($casses['personnes'] as $nom => $a) $ligne($sh, $r++, [$nom, $a['films'], round($a['cout'])]);

    $sh = $sp->createSheet()->setTitle('Casses par cause');
    $entete($sh, ['Cause', 'Films cassés déclarés', 'Coût (FCFA)']);
    $r = 2;
    foreach ($casses['causes'] as $nom => $a) $ligne($sh, $r++, [$nom, $a['films'], round($a['cout'])]);

    $sp->setActiveSheetIndex(0);
    audit_log($user['id'], 'READ', 'cout_revient', 0, "Export XLSX coût de revient ($f_du → $f_au)");
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="cout_revient_' . $f_du . '_' . $f_au . '.xlsx"');
    header('Cache-Control: max-age=0');
    (new XlsxWriter($sp))->save('php://output');
    exit;
}

include __DIR__ . '/../templates/header.php';
?>
<style>
.cr-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-bottom:20px}
.cr-kpi{background:white;border:1px solid var(--border);border-radius:14px;padding:16px 18px}
.cr-kpi-v{font-family:'Plus Jakarta Sans',sans-serif;font-size:22px;font-weight:900;color:var(--navy);line-height:1.1}
.cr-kpi-v.rouge{color:#c0392b}
.cr-kpi-l{font-size:12px;color:#64748b;font-weight:700;text-transform:uppercase;letter-spacing:.4px;margin-top:6px}
.cr-kpi-s{font-size:12.5px;color:#64748b;margin-top:3px}
.cr-f{display:flex;gap:9px;flex-wrap:wrap;align-items:flex-end;margin-bottom:18px}
.cr-f label{display:block;font-size:11.5px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.4px;margin-bottom:4px}
.cr-f input,.cr-f select{padding:8px 11px;border:1.5px solid var(--border);border-radius:9px;font-size:13px;background:white}
.cr-h3{font-family:'Plus Jakarta Sans',sans-serif;font-size:15px;font-weight:800;color:var(--navy);margin:26px 0 10px}
.cr-note{font-size:12.5px;color:#64748b;margin:6px 0 0}
.cr-alerte{background:#fff7e6;border:1px solid #f5c26b;border-radius:10px;padding:10px 14px;font-size:13px;color:#7a4b00;margin-bottom:16px}
.cr-num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.cr-grille{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px}
.cr-prix-form{display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;padding:14px 16px;border-bottom:1px solid var(--border)}
.cr-prix-form label{display:block;font-size:11.5px;font-weight:700;color:#64748b;margin-bottom:4px}
.cr-prix-form input,.cr-prix-form select{padding:7px 10px;border:1.5px solid var(--border);border-radius:8px;font-size:13px}
.cr-res{font-size:13px;margin-left:6px}
.cr-res.ok{color:#1e7e34}.cr-res.ko{color:#c0392b}
.cr-opto{font-size:12.5px}
.cr-opto.ok{color:#1e7e34}.cr-opto.ecart{color:#b45309;font-weight:700}.cr-opto.ko{color:#c0392b}
.cr-tableau{width:100%}
.cr-tableau tfoot td{font-weight:800;background:#f1f5f9 !important}
</style>

<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;margin-bottom:18px">
  <div>
    <h2 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:18px;font-weight:800;color:var(--navy)">
      <i class="ph ph-coins" aria-hidden="true"></i> Coût de revient &amp; casses
    </h2>
    <p style="font-size:13px;color:#64748b;margin-top:4px">
      Films des points journaliers validés, valorisés au prix de leur bobine à la date du point.
    </p>
  </div>
  <?php if (can('cout_revient', 'can_export')): ?>
  <a class="btn btn-secondary btn-sm" href="?<?= h(http_build_query(array_merge($_GET, ['export' => 'xlsx']))) ?>">
    <i class="ph-duotone ph-microsoft-excel-logo" aria-hidden="true"></i> Excel
  </a>
  <?php endif; ?>
</div>

<?php if (!$pret): ?>
<div class="cr-alerte">
  La migration <code>sql/migration_cout_revient.sql</code> n'est pas jouée sur cette base : aucun prix ne peut être
  saisi et les films restent non valorisés. Les quantités ci-dessous sont exactes.
</div>
<?php elseif ($T['non_valorises'] > 0): ?>
<div class="cr-alerte">
  <?= fmt_number($T['non_valorises']) ?> film(s) de la période ne sont pas valorisés : leur type de bobine n'a pas de prix.
  <?= $peut_prix ? 'Saisissez-le dans « Prix des bobines » en bas de page.' : 'Le prix doit être saisi par la finance.' ?>
  Le coût par plaque ne tient compte que des films valorisés.
</div>
<?php endif; ?>

<form method="GET" class="cr-f">
  <div><label for="crDu">Du</label><input id="crDu" type="date" name="du" value="<?= h($f_du) ?>"></div>
  <div><label for="crAu">Au</label><input id="crAu" type="date" name="au" value="<?= h($f_au) ?>"></div>
  <div><label for="crSite">Site</label>
    <select id="crSite" name="site">
      <option value="0">Tous les sites</option>
      <?php foreach ($sites_list as $s): ?>
      <option value="<?= (int)$s['id'] ?>" <?= $f_site === (int)$s['id'] ? 'selected' : '' ?>><?= h($s['nom']) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <button class="btn btn-primary btn-sm" type="submit"><i class="ph ph-funnel" aria-hidden="true"></i> Afficher</button>
</form>

<div class="cr-kpis">
  <div class="cr-kpi">
    <div class="cr-kpi-v"><?= h($fcfa($T['cout_total'])) ?></div>
    <div class="cr-kpi-l">Coût matière films</div>
    <div class="cr-kpi-s"><?= fmt_number($T['films']) ?> films consommés</div>
  </div>
  <div class="cr-kpi">
    <div class="cr-kpi-v"><?= h($fcfa($T['cout_par_plaque'])) ?></div>
    <div class="cr-kpi-l">Coût par plaque posée</div>
    <div class="cr-kpi-s">pertes incluses · <?= fmt_number($T['poses']) ?> plaques posées</div>
  </div>
  <div class="cr-kpi">
    <div class="cr-kpi-v rouge"><?= h($fcfa($T['cout_casses'])) ?></div>
    <div class="cr-kpi-l">Coût des casses</div>
    <div class="cr-kpi-s"><?= fmt_number($T['casses']) ?> films cassés</div>
  </div>
  <?php if ($T['nc'] > 0): ?>
  <div class="cr-kpi">
    <div class="cr-kpi-v"><?= h($fcfa($T['cout_nc'])) ?></div>
    <div class="cr-kpi-l">Films non conformes</div>
    <div class="cr-kpi-s"><?= fmt_number($T['nc']) ?> films reçus défectueux, à réclamer au fournisseur</div>
  </div>
  <?php endif; ?>
  <div class="cr-kpi">
    <div class="cr-kpi-v <?= $T['taux_casse'] >= 5 ? 'rouge' : '' ?>"><?= fmt_number($T['taux_casse'], 1) ?> %</div>
    <div class="cr-kpi-l">Taux de casse</div>
    <div class="cr-kpi-s">films cassés / films consommés</div>
  </div>
</div>

<h3 class="cr-h3">Par site</h3>
<div class="card" style="padding:0;overflow:hidden">
  <div class="table-wrap" style="overflow-x:auto">
    <table class="cr-tableau" data-paginer="25">
      <thead><tr>
        <th>Site</th><th class="cr-num">Posés</th><th class="cr-num">Cassés</th><th class="cr-num">Non conformes</th><th class="cr-num">Taux de casse</th>
        <th class="cr-num">Coût des casses</th><th class="cr-num">Coût matière</th><th class="cr-num">Coût / plaque</th>
      </tr></thead>
      <tbody>
      <?php if (!$prod['sites']): ?>
        <tr><td colspan="8" style="text-align:center;padding:36px;color:#64748b">Aucun point journalier validé sur cette période.</td></tr>
      <?php else: foreach ($prod['sites'] as $sid => $a): ?>
        <tr>
          <td style="font-weight:600"><?= h($site_noms[$sid] ?? "Site $sid") ?></td>
          <td class="cr-num"><?= fmt_number($a['poses']) ?></td>
          <td class="cr-num"><?= fmt_number($a['casses']) ?></td>
          <td class="cr-num"><?= fmt_number($a['nc']) ?></td>
          <td class="cr-num"><?= fmt_number($a['taux_casse'], 1) ?> %</td>
          <td class="cr-num" style="color:#c0392b;font-weight:700"><?= h($fcfa($a['cout_casses'])) ?></td>
          <td class="cr-num"><?= h($fcfa($a['cout_total'])) ?></td>
          <td class="cr-num"><?= h($fcfa($a['cout_par_plaque'])) ?></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
      <?php if (count($prod['sites']) > 1): ?>
      <tfoot><tr>
        <td>Total</td><td class="cr-num"><?= fmt_number($T['poses']) ?></td><td class="cr-num"><?= fmt_number($T['casses']) ?></td>
        <td class="cr-num"><?= fmt_number($T['nc']) ?></td>
        <td class="cr-num"><?= fmt_number($T['taux_casse'], 1) ?> %</td><td class="cr-num"><?= h($fcfa($T['cout_casses'])) ?></td>
        <td class="cr-num"><?= h($fcfa($T['cout_total'])) ?></td><td class="cr-num"><?= h($fcfa($T['cout_par_plaque'])) ?></td>
      </tr></tfoot>
      <?php endif; ?>
    </table>
  </div>
</div>

<h3 class="cr-h3">Par type de bobine</h3>
<div class="card" style="padding:0;overflow:hidden">
  <div class="table-wrap" style="overflow-x:auto">
    <table class="cr-tableau">
      <thead><tr>
        <th>Type</th><th class="cr-num">Prix bobine actuel</th><th class="cr-num">Coût d'un film</th>
        <th class="cr-num">Posés</th><th class="cr-num">Cassés</th><th class="cr-num">Coût matière</th>
      </tr></thead>
      <tbody>
      <?php if (!$prod['types']): ?>
        <tr><td colspan="6" style="text-align:center;padding:30px;color:#64748b">—</td></tr>
      <?php else: foreach ($prod['types'] as $code => $a):
            $pa = cr_prix_a_date($prix, $code, $aujourdhui);
            $cf = cr_cout_film($prix, $code, $aujourdhui); ?>
        <tr>
          <td><b><?= h($code) ?></b> <span style="color:#64748b;font-size:12.5px"><?= h($types[$code]['libelle'] ?? '') ?></span></td>
          <td class="cr-num"><?= $pa === null ? '<span style="color:#b45309">sans prix</span>' : h($fcfa($pa)) ?></td>
          <td class="cr-num"><?= h($fcfa($cf)) ?></td>
          <td class="cr-num"><?= fmt_number($a['poses']) ?></td>
          <td class="cr-num"><?= fmt_number($a['casses']) ?></td>
          <td class="cr-num"><?= $a['non_valorises'] > 0 && $a['cout_total'] == 0 ? '—' : h($fcfa($a['cout_total'])) ?></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<h3 class="cr-h3">Casses déclarées</h3>
<p class="cr-note" style="margin:-4px 0 10px">
  Détail saisi dans le point journalier (une déclaration par film) :
  <?= fmt_number($casses['films']) ?> film(s) justifié(s) sur <?= fmt_number($T['casses']) ?> cassé(s).
</p>
<div class="cr-grille">
  <?php foreach (['personnes' => 'Par personne', 'causes' => 'Par cause', 'etapes' => 'Par étape'] as $axe => $titre): ?>
  <div class="card" style="padding:0;overflow:hidden">
    <table class="cr-tableau">
      <thead><tr><th><?= h($titre) ?></th><th class="cr-num">Films</th><th class="cr-num">Coût</th></tr></thead>
      <tbody>
      <?php if (!$casses[$axe]): ?>
        <tr><td colspan="3" style="text-align:center;padding:24px;color:#64748b">Aucune déclaration.</td></tr>
      <?php else: foreach (array_slice($casses[$axe], 0, 10, true) as $nom => $a): ?>
        <tr>
          <td><?= h((string)$nom) ?></td>
          <td class="cr-num"><?= fmt_number($a['films']) ?></td>
          <td class="cr-num" style="color:#c0392b"><?= h($fcfa($a['cout'])) ?></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <?php endforeach; ?>
</div>

<h3 class="cr-h3">Contrôle OptoPlate des bobines</h3>
<p class="cr-note" style="margin:-4px 0 10px">
  Compare les totaux de l'ERP depuis l'ouverture de la bobine aux plaques qu'OptoPlate lui rattache.
  Un clic = une interrogation d'OptoPlate.
</p>
<div class="card" style="padding:0;overflow:hidden">
  <?php if ($bobines): ?>
  <div style="padding:10px 14px;border-bottom:1px solid var(--border);display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <button type="button" class="btn btn-secondary btn-sm" id="crToutControler">
      <i class="ph ph-arrows-clockwise" aria-hidden="true"></i> Contrôler les <?= count($bobines) ?> bobines
    </button>
    <span class="cr-note" id="crProgres" style="margin:0" aria-live="polite"><?= count($bobines) >= 300 ? 'Liste limitée aux 300 premières bobines : réduisez la période ou choisissez un site.' : '' ?></span>
  </div>
  <?php endif; ?>
  <div class="table-wrap" style="overflow-x:auto">
    <table class="cr-tableau" data-paginer="25">
      <thead><tr>
        <th>Bobine</th><th>Site</th><th class="cr-num">Posés ERP</th><th class="cr-num">Cassés ERP</th>
        <th class="cr-num">Posés OptoPlate</th><th class="cr-num">Cassés OptoPlate</th><th>Résultat</th><th></th>
      </tr></thead>
      <tbody>
      <?php if (!$bobines): ?>
        <tr><td colspan="8" style="text-align:center;padding:30px;color:#64748b">Aucune bobine consommée sur cette période.</td></tr>
      <?php else: foreach ($bobines as $b): ?>
        <tr data-bobine="<?= (int)$b['id'] ?>">
          <td style="font-family:monospace;font-weight:700;color:var(--navy)"><?= h($b['numero']) ?>
            <span style="color:#64748b;font-family:inherit;font-weight:400;font-size:12px"><?= h($b['type_code']) ?></span></td>
          <td style="font-size:12.5px"><?= h($b['site_nom'] ?? '—') ?></td>
          <td class="cr-num"><?= fmt_number((int)$b['films_utilises']) ?></td>
          <td class="cr-num"><?= fmt_number((int)$b['films_endommages']) ?></td>
          <td class="cr-num" data-o="poses">—</td>
          <td class="cr-num" data-o="casses">—</td>
          <td data-o="res" class="cr-opto"></td>
          <td><button type="button" class="btn btn-secondary btn-sm" data-controler="<?= (int)$b['id'] ?>">Contrôler</button></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<h3 class="cr-h3">Prix des bobines</h3>
<div class="card" style="padding:0;overflow:hidden">
  <?php if ($peut_prix && $pret): ?>
  <form class="cr-prix-form" id="crPrixForm">
    <div><label for="crType">Type de bobine</label>
      <select id="crType" required>
        <?php foreach ($types as $code => $t): if (!$t['actif']) continue; ?>
        <option value="<?= h($code) ?>"><?= h($code . ' — ' . $t['libelle']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><label for="crPrix">Prix d'une bobine (FCFA)</label><input id="crPrix" inputmode="decimal" required style="width:150px"></div>
    <div><label for="crDate">À compter du</label><input id="crDate" type="date" value="<?= h(date('Y-m-d')) ?>" required></div>
    <button class="btn btn-primary btn-sm" type="submit"><i class="ph ph-floppy-disk" aria-hidden="true"></i> Enregistrer</button>
    <span class="cr-res" id="crPrixRes" aria-live="polite"></span>
  </form>
  <?php endif; ?>
  <div class="table-wrap" style="overflow-x:auto">
    <table class="cr-tableau">
      <thead><tr><th>Type</th><th class="cr-num">Films / bobine</th><th class="cr-num">Prix en vigueur</th><th class="cr-num">Coût d'un film</th><th>Depuis le</th></tr></thead>
      <tbody>
      <?php foreach ($types as $code => $t): if (!$t['actif'] && empty($prix[$code])) continue;
            $pa = cr_prix_a_date($prix, $code, $aujourdhui);
            $depuis = null;
            foreach ($prix[$code] ?? [] as [$d, $v]) if ($d <= $aujourdhui) $depuis = $d; ?>
        <tr>
          <td><b><?= h($code) ?></b> <span style="color:#64748b;font-size:12.5px"><?= h($t['libelle']) ?></span></td>
          <td class="cr-num"><?= fmt_number($t['films']) ?></td>
          <td class="cr-num"><?= $pa === null ? '<span style="color:#b45309">sans prix</span>' : h($fcfa($pa)) ?></td>
          <td class="cr-num"><?= h($fcfa(cr_cout_film($prix, $code, $aujourdhui))) ?></td>
          <td><?= $depuis ? h(fmt_date($depuis)) : ($pa !== null ? 'à venir' : '—') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($historique_prix): ?>
  <details style="padding:10px 16px;border-top:1px solid var(--border)">
    <summary style="cursor:pointer;font-size:13px;font-weight:700;color:var(--navy)">Dernières saisies</summary>
    <table class="cr-tableau" style="margin-top:8px">
      <thead><tr><th>Type</th><th class="cr-num">Prix</th><th>À compter du</th><th>Saisi le</th><th>Par</th></tr></thead>
      <tbody>
      <?php foreach ($historique_prix as $hp): ?>
        <tr>
          <td><?= h($hp['type_code']) ?></td>
          <td class="cr-num"><?= h($fcfa((float)$hp['prix_bobine'])) ?></td>
          <td><?= h(fmt_date($hp['date_effet'])) ?></td>
          <td><?= h(fmt_datetime($hp['saisi_at'])) ?></td>
          <td><?= h(trim((string)$hp['saisi_par_nom']) ?: '—') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </details>
  <?php endif; ?>
</div>
<p class="cr-note">
  Ne sont comptés que les points journaliers validés (point 18h et historique). Les sorties de films saisies à la main
  hors point journalier n'y figurent pas. Pour corriger un prix, ressaisissez-le avec la même date d'effet.
</p>

<script>
function crAppel(donnees) {
  const fd = new FormData();
  Object.entries(donnees).forEach(([k, v]) => fd.append(k, v));
  return fetch(window.location.pathname, {method: 'POST', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
    .then(r => r.json())
    .catch(() => ({success: false, message: 'Erreur réseau.'}));
}
const crNb = n => Number(n).toLocaleString('fr-FR');

async function crControler(id) {
  const tr = document.querySelector('tr[data-bobine="' + id + '"]');
  if (!tr) return;
  const res = tr.querySelector('[data-o="res"]');
  const btn = tr.querySelector('[data-controler]');
  btn.disabled = true;
  res.className = 'cr-opto';
  res.textContent = 'Interrogation…';
  const d = await crAppel({action: 'controle_opto', bobine_id: id});
  btn.disabled = false;
  if (!d.success) { res.className = 'cr-opto ko'; res.textContent = d.message || 'Échec.'; return false; }
  const r = d.data;
  if (!r.trouve) { res.className = 'cr-opto ecart'; res.textContent = 'Inconnue d\'OptoPlate'; return true; }
  tr.querySelector('[data-o="poses"]').textContent = crNb(r.opto_poses);
  tr.querySelector('[data-o="casses"]').textContent = crNb(r.opto_casses);
  const ecarts = [];
  if (r.opto_poses !== r.erp_poses) ecarts.push('posés ' + (r.opto_poses > r.erp_poses ? '+' : '') + crNb(r.opto_poses - r.erp_poses));
  if (r.opto_casses !== r.erp_casses) ecarts.push('cassés ' + (r.opto_casses > r.erp_casses ? '+' : '') + crNb(r.opto_casses - r.erp_casses));
  if (Array.isArray(r.non_declarees) && r.non_declarees.length)
    ecarts.push(r.non_declarees.length + ' casse(s) OptoPlate non déclarée(s) : ' + r.non_declarees.slice(0, 5).join(', ') + (r.non_declarees.length > 5 ? '…' : ''));
  res.className = 'cr-opto ' + (ecarts.length ? 'ecart' : 'ok');
  res.textContent = ecarts.length ? 'Écart : ' + ecarts.join(' · ') : 'Concorde';
  res.title = 'États OptoPlate : ' + Object.entries(r.etats).map(([k, v]) => k + ' ' + v).join(', ') + ' (voie ' + r.voie + ')';
  return true;
}

document.querySelectorAll('[data-controler]').forEach(b =>
  b.addEventListener('click', () => crControler(b.dataset.controler)));

const crTout = document.getElementById('crToutControler');
if (crTout) crTout.addEventListener('click', async () => {
  const ids = [...document.querySelectorAll('tr[data-bobine]')].map(tr => tr.dataset.bobine);
  const prog = document.getElementById('crProgres');
  crTout.disabled = true;
  let echecs = 0;
  for (let i = 0; i < ids.length; i++) {
    prog.textContent = 'Bobine ' + (i + 1) + ' sur ' + ids.length + '…';
    if (await crControler(ids[i]) === false && ++echecs >= 3) { prog.textContent = 'Arrêt : OptoPlate ne répond pas (voir le message sur les lignes).'; crTout.disabled = false; return; }
  }
  prog.textContent = 'Contrôle terminé.';
  crTout.disabled = false;
});

const crForm = document.getElementById('crPrixForm');
if (crForm) crForm.addEventListener('submit', async e => {
  e.preventDefault();
  const out = document.getElementById('crPrixRes');
  out.className = 'cr-res'; out.textContent = 'Enregistrement…';
  const d = await crAppel({action: 'prix_enregistrer', type: document.getElementById('crType').value,
    prix: document.getElementById('crPrix').value, date_effet: document.getElementById('crDate').value});
  out.className = 'cr-res ' + (d.success ? 'ok' : 'ko');
  out.textContent = d.message || (d.success ? 'Fait.' : 'Échec.');
  if (d.success) setTimeout(() => window.location.reload(), 700);
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
