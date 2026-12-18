<?php
// ============================================================
//  pages/interventions.php — module retiré (décembre 2026)
//
//  Les pannes, demandes d'intervention et leur suivi sont gérés dans GLPI.
//  L'ERP ne garde que le déplacement physique d'un équipement envoyé en
//  réparation (Équipements → « Envoyer en maintenance », avec le n° de
//  ticket GLPI). Les interventions saisies avant restent en base
//  (interventions_maintenance) et s'exportent depuis Exports.
//  Cette page reste pour les anciens liens et favoris.
// ============================================================
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/notifications.php';

require_auth();

$user        = current_user();
$page_title  = 'Interventions';
$active_page = 'interventions';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_ajax()) {
    header('Content-Type: application/json');
    json_response(false, 'Les pannes et interventions se gèrent désormais dans GLPI.');
}

include __DIR__ . '/../templates/header.php';
?>
<div class="card" style="max-width:640px;margin:20px auto">
  <div class="card-body" style="padding:28px;text-align:center">
    <div style="font-size:36px;color:var(--blue);margin-bottom:8px"><i class="ph ph-wrench" aria-hidden="true"></i></div>
    <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:18px;font-weight:800;color:var(--navy);margin-bottom:10px">Les pannes et interventions se gèrent dans GLPI</h3>
    <p style="color:var(--muted);font-size:14px;line-height:1.6;margin-bottom:18px">
      Signalez une panne et suivez son intervention dans GLPI. Quand un équipement doit partir en réparation,
      enregistrez son départ dans l'ERP depuis la liste des équipements (« Envoyer en maintenance »),
      avec le numéro du ticket GLPI : son statut, ses mouvements et le bon de transfert suivent.
    </p>
    <a class="btn btn-primary" href="<?= APP_URL ?>/pages/equipements.php"><i class="ph ph-desktop" aria-hidden="true"></i> Aller aux équipements</a>
  </div>
</div>
<?php include __DIR__ . '/../templates/footer.php'; ?>
