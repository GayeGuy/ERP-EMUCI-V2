<?php
// ============================================================
//  pages/admin/reglages.php — Réglages de l'application
//  (sql/migration_app_parametres.sql). Premier réglage : la connexion à
//  Brique (includes/brique.php) — adresse, compte de service, test de
//  connexion et essai de consultation, réponse brute affichée. Aussi :
//  l'étape livreur des commandes, mise en attente ou remise en service sans
//  intervention sur le serveur (réglage commandes_livreur).
// ============================================================
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/optoplate_direct.php';
require_once __DIR__ . '/../../includes/commande_flux.php';

require_auth();

$user = current_user();
// Réservé aux administrateurs : ces réglages valent pour toute l'application.
if (!in_array($user['role_slug'] ?? '', ['admin', 'superadmin'], true)) {
    http_response_code(403);
    include __DIR__ . '/../../templates/403.php';
    exit;
}
$page_title  = 'Réglages';
$active_page = 'reglages';
$pret        = app_parametres_pret();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && is_ajax()) {
    header('Content-Type: application/json');
    if (!$pret) json_response(false, "La migration des réglages (sql/migration_app_parametres.sql) n'est pas jouée sur cette base.");
    $action = $_POST['action'] ?? '';

    // ── Étape livreur des commandes (mise en attente / remise en service)
    if ($action === 'livreur') {
        if (!cflux_actif()) json_response(false, "Le circuit préparation / livreur n'est pas installé sur cette base.");
        $actif = ($_POST['valeur'] ?? '') === '1';
        $avant = app_param('commandes_livreur') !== '0';
        app_param_set('commandes_livreur', $actif ? '1' : '0', (int)$user['id']);
        audit_log($user['id'], 'UPDATE', 'app_parametres', 0,
            $actif ? 'Livraison des commandes par livreur remise en service' : 'Livraison des commandes par livreur mise en attente');
        // Mise en attente : les commandes déjà prêtes sans livreur n'avaient
        // jamais fait l'objet d'une demande d'accord (elle partait à la
        // désignation du livreur) — on la fait maintenant.
        $demandes = 0;
        if (!$actif && $avant && cflux_autorisation_active()) {
            foreach (db_fetch_all("SELECT * FROM commandes WHERE statut='prete_enlevement' AND livreur_id IS NULL
                                      AND enlevement_autorise_at IS NULL AND enlevement_refuse_at IS NULL") as $_c) {
                cflux_demander_autorisation_expedition($_c);
                $demandes++;
            }
        }
        json_response(true, $actif
            ? 'Livraison par livreur remise en service : le gestionnaire de stock désigne de nouveau un livreur pour chaque commande prête.'
            : 'Livraison par livreur en attente : le gestionnaire de stock expédie lui-même les commandes prêtes, le site les réceptionne.'
              . ($demandes ? " Autorisation demandée pour $demandes commande(s) déjà prête(s)." : ''));
    }
    // ── Enregistrer la connexion à Brique
    if ($action === 'brique_enregistrer') {
        $url   = rtrim(trim((string)($_POST['url'] ?? '')), '/');
        $util  = trim((string)($_POST['utilisateur'] ?? ''));
        $mdp   = (string)($_POST['mdp'] ?? '');
        $delai = (int)($_POST['delai'] ?? 20);
        $actif = ($_POST['actif'] ?? '') === '1';
        if ($url !== '' && !brique_url_valide($url)) json_response(false, "Adresse invalide : par exemple https://rbadd.digimmat.ci");
        if (mb_strlen($util) > 120) json_response(false, 'Identifiant trop long.');
        if (mb_strlen($mdp) > 200) json_response(false, 'Mot de passe trop long.');
        if ($delai < 5 || $delai > 120) json_response(false, "Délai d'attente : entre 5 et 120 secondes.");
        $avant = brique_config();
        if ($actif && ($url === '' || $util === '' || ($mdp === '' && !$avant['mdp'])))
            json_response(false, "Pour activer la connexion, renseignez l'adresse, l'identifiant et le mot de passe.");
        db_begin();
        try {
            app_param_set('brique_url', $url, (int)$user['id']);
            app_param_set('brique_utilisateur', $util, (int)$user['id']);
            app_param_set('brique_delai', (string)$delai, (int)$user['id']);
            app_param_set('brique_actif', $actif ? '1' : '0', (int)$user['id']);
            // Mot de passe laissé vide : on garde celui enregistré.
            if ($mdp !== '') app_param_set('brique_mdp', app_secret_chiffrer($mdp), (int)$user['id']);
            // Compte ou adresse changés : le jeton en cours ne vaut plus.
            if ($mdp !== '' || $url !== $avant['url'] || $util !== $avant['utilisateur']) {
                app_param_set('brique_jeton', '', null);
                app_param_set('brique_jeton_exp', '0', null);
            }
            audit_log($user['id'], 'UPDATE', 'app_parametres', 0,
                "Connexion à Brique : $url, compte « $util », " . ($actif ? 'active' : 'désactivée')
                . ($mdp !== '' ? ', mot de passe changé' : ''));
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, 'Réglages Brique enregistrés.' . ($actif ? ' Testez la connexion.' : ''));
    }

    // ── Tester la connexion avec ce qui est saisi dans le formulaire (mot de
    //    passe enregistré si le champ est vide), active ou non, sans rien
    //    enregistrer.
    if ($action === 'brique_tester') {
        $enr = brique_config();
        $mdp = (string)($_POST['mdp'] ?? '');
        $c = [
            'url'         => rtrim(trim((string)($_POST['url'] ?? $enr['url'])), '/'),
            'utilisateur' => trim((string)($_POST['utilisateur'] ?? $enr['utilisateur'])),
            'mdp'         => $mdp !== '' ? $mdp : (string)$enr['mdp'],
            'delai'       => max(5, min(120, (int)($_POST['delai'] ?? $enr['delai']))),
        ];
        try {
            $j = brique_authentifier($c);
        } catch (BriqueErreur $e) { json_response(false, $e->getMessage()); }
        $a_faire = !$enr['actif'] || $mdp !== '' || $c['url'] !== $enr['url'] || $c['utilisateur'] !== $enr['utilisateur'];
        json_response(true, 'Connexion à Brique réussie : jeton valable jusqu\'au ' . date('d/m/Y à H:i', $j['expire']) . '.'
            . ($a_faire ? ' Cochez « Connexion active » et cliquez sur Enregistrer pour que l\'ERP l\'utilise.' : ''));
    }

    // ── Essai d'une consultation : réponse brute, pour voir ce que Brique renvoie
    if ($action === 'brique_essai') {
        $source = (string)($_POST['source'] ?? '');
        $type   = (string)($_POST['type'] ?? '');
        $valeur = (string)($_POST['valeur'] ?? '');
        $dates  = isset(BRIQUE_PERIODES[$type]);   // recherche entre deux dates
        try {
            if ($dates) {
                ini_set('memory_limit', '256M');   // une période renvoie beaucoup de lignes
                $du = (string)($_POST['du'] ?? '');
                $au = (string)($_POST['au'] ?? '');
                $r  = brique_consulter_periode($source, $type, $du, $au, (string)($_POST['format'] ?? 'iso'));
                $valeur = "du $du au $au";
            } else {
                $r = brique_consulter($source, $type, $valeur);
            }
        } catch (BriqueErreur $e) { json_response(false, $e->getMessage()); }
        audit_log($user['id'], 'READ', 'app_parametres', 0, "Essai Brique : $source / $type / " . mb_substr(trim($valeur), 0, 100));
        $res = $r['trouve'] ? brique_resume($r['donnees']) : ['lignes' => null, 'champs' => []];
        json_response(true, $r['trouve'] ? "Réponse reçue en {$r['duree_ms']} ms." : "Rien ne correspond (404), réponse en {$r['duree_ms']} ms.",
            ['code' => $r['code'], 'donnees' => $r['donnees'], 'brut' => $r['donnees'] === null ? $r['brut'] : null] + $res);
    }
    // ── OptoPlate en direct : enregistrer
    if ($action === 'opto_enregistrer') {
        $url   = rtrim(trim((string)($_POST['url'] ?? '')), '/');
        $util  = trim((string)($_POST['utilisateur'] ?? ''));
        $mdp   = (string)($_POST['mdp'] ?? '');
        $delai = (int)($_POST['delai'] ?? 20);
        $actif = ($_POST['actif'] ?? '') === '1';
        if ($url !== '' && !optoplate_url_valide($url)) json_response(false, "Adresse invalide (https obligatoire) : par exemple https://reditfront.digimmat.ci/FR/external-api");
        if (mb_strlen($util) > 120) json_response(false, 'Identifiant trop long.');
        if (mb_strlen($mdp) > 200) json_response(false, 'Mot de passe trop long.');
        if ($delai < 5 || $delai > 120) json_response(false, "Délai d'attente : entre 5 et 120 secondes.");
        $avant = optoplate_config();
        if ($actif && ($url === '' || $util === '' || ($mdp === '' && !$avant['mdp'])))
            json_response(false, "Pour activer la connexion, renseignez l'adresse, l'identifiant et le mot de passe.");
        db_begin();
        try {
            app_param_set('optoplate_url', $url, (int)$user['id']);
            app_param_set('optoplate_utilisateur', $util, (int)$user['id']);
            app_param_set('optoplate_delai', (string)$delai, (int)$user['id']);
            app_param_set('optoplate_actif', $actif ? '1' : '0', (int)$user['id']);
            if ($mdp !== '') app_param_set('optoplate_mdp', app_secret_chiffrer($mdp), (int)$user['id']);
            audit_log($user['id'], 'UPDATE', 'app_parametres', 0,
                "Connexion directe à OptoPlate : $url, identifiant « $util », " . ($actif ? 'active' : 'désactivée')
                . ($mdp !== '' ? ', mot de passe changé' : ''));
            db_commit();
        } catch (Exception $e) { db_rollback(); json_response(false, $e->getMessage()); }
        json_response(true, 'Réglages OptoPlate enregistrés.'
            . ($actif ? ' Les recherches OptoPlate de l\'ERP passeront en direct, sans Brique.' : ''));
    }

    // ── OptoPlate en direct : tester ce qui est saisi (sans enregistrer).
    //    Une recherche de bobine fictive : 401 = identifiants refusés ; toute
    //    autre réponse (404, 200…) prouve que l'authentification passe.
    if ($action === 'opto_tester') {
        $enr = optoplate_config();
        $mdp = (string)($_POST['mdp'] ?? '');
        $c = [
            'url'         => rtrim(trim((string)($_POST['url'] ?? $enr['url'])), '/'),
            'utilisateur' => trim((string)($_POST['utilisateur'] ?? $enr['utilisateur'])),
            'mdp'         => $mdp !== '' ? $mdp : (string)$enr['mdp'],
            'delai'       => max(5, min(120, (int)($_POST['delai'] ?? $enr['delai']))),
        ];
        try {
            $r = optoplate_get($c, optoplate_chemin('bobine', 'ERP-TEST-CONNEXION'));
            $msg = "réponse HTTP {$r['code']} en {$r['duree_ms']} ms";
        } catch (BriqueErreur $e) {
            // Saisie invalide, pas de réponse ou identifiants refusés : échec.
            // Toute autre erreur (ex. 500 sur cette bobine fictive) prouve que
            // l'authentification passe.
            if (in_array($e->getCode(), [-1, 0, 401], true)) json_response(false, $e->getMessage());
            $msg = $e->getMessage();
        }
        $a_faire = !$enr['actif'] || $mdp !== '' || $c['url'] !== $enr['url'] || $c['utilisateur'] !== $enr['utilisateur'];
        json_response(true, "Authentification OptoPlate acceptée ($msg)."
            . ($a_faire ? ' Cochez « Connexion active » et cliquez sur Enregistrer pour que l\'ERP l\'utilise.' : ''));
    }

    // ── OptoPlate en direct : essai d'une recherche (connue ou chemin libre)
    if ($action === 'opto_essai') {
        $type   = (string)($_POST['type'] ?? '');
        $valeur = (string)($_POST['valeur'] ?? '');
        try {
            if (($pb = optoplate_indisponible()) !== null) throw new BriqueErreur($pb);
            $chemin = $type === 'chemin' ? optoplate_chemin_libre($valeur) : optoplate_chemin($type, $valeur);
            $r = optoplate_get(optoplate_config(), $chemin);
        } catch (BriqueErreur $e) { json_response(false, $e->getMessage()); }
        audit_log($user['id'], 'READ', 'app_parametres', 0, "Essai OptoPlate direct : $chemin");
        json_response(true, ($r['trouve'] ? "Réponse reçue (HTTP {$r['code']})" : 'Rien ne correspond (404)') . " en {$r['duree_ms']} ms.",
            ['code' => $r['code'], 'donnees' => $r['donnees'], 'brut' => $r['donnees'] === null ? $r['brut'] : null]);
    }
    json_response(false, 'Action inconnue.');
}

$o = $pret ? optoplate_config() : ['actif' => false, 'url' => '', 'utilisateur' => '', 'mdp' => '', 'delai' => 20];
$c   = $pret ? brique_config() : ['actif' => false, 'url' => '', 'utilisateur' => '', 'mdp' => '', 'delai' => 20];
$mdp_illisible = $pret && $c['mdp'] === null;
$maj = $pret ? db_fetch_one(
    "SELECT MAX(p.modifie_le) AS le, (SELECT u.prenom || ' ' || u.nom FROM app_parametres q JOIN users u ON u.id = q.modifie_par
                                    WHERE q.cle LIKE 'brique\\_%' AND q.modifie_par IS NOT NULL ORDER BY q.modifie_le DESC LIMIT 1) AS par
       FROM app_parametres p WHERE p.cle LIKE 'brique\\_%' AND p.modifie_par IS NOT NULL") : null;
$jeton_exp = $pret ? (int)app_param('brique_jeton_exp') : 0;
$livreur = $pret ? app_param('commandes_livreur') !== '0' : true;
$maj_livreur = $pret ? db_fetch_one(
    "SELECT p.modifie_le, u.prenom || ' ' || u.nom AS par
       FROM app_parametres p LEFT JOIN users u ON u.id = p.modifie_par
      WHERE p.cle = 'commandes_livreur' AND p.modifie_par IS NOT NULL") : null;
// Commandes déjà confiées à un livreur : ce que la bascule change pour elles.
$en_cours = cflux_actif() ? db_fetch_one(
    "SELECT SUM(CASE WHEN statut='prete_enlevement' AND livreur_id IS NOT NULL THEN 1 ELSE 0 END) AS a_recuperer,
            SUM(CASE WHEN statut='en_cours_livraison' AND livreur_id IS NOT NULL THEN 1 ELSE 0 END) AS en_route,
            SUM(CASE WHEN statut='prete_enlevement' AND livreur_id IS NULL THEN 1 ELSE 0 END) AS pretes_sans
       FROM commandes") : null;


include __DIR__ . '/../../templates/header.php';
?>
<style>
.rg-ligne{display:flex;gap:24px;align-items:flex-start;flex-wrap:wrap;padding:18px}
.rg-texte{flex:1;min-width:280px;max-width:62ch;font-size:13.5px;line-height:1.55;color:#334155}
.rg-texte h4{font-size:15px;margin:0 0 6px;color:var(--navy);display:flex;gap:8px;align-items:center}
.rg-etat{font-size:12px;font-weight:700;padding:3px 10px;border-radius:12px;white-space:nowrap}
.rg-etat.on{background:#d5f5e3;color:#1e8449}
.rg-etat.off{background:#fef3c7;color:#92400e}
.rg-form{flex:1;min-width:300px;max-width:520px;display:grid;gap:12px}
.rg-form label{font-size:12.5px;font-weight:700;color:var(--navy);display:block;margin-bottom:4px}
.rg-aide{font-size:12px;color:#64748b;margin-top:3px}
.rg-note{margin-top:10px;font-size:12.5px;color:#475569;background:#f8fafc;border:1px solid var(--border);border-radius:9px;padding:10px 12px}
.rg-note ul{margin:4px 0 0 18px;padding:0}
.rg-alerte{border-radius:10px;padding:12px 16px;margin-bottom:14px;font-size:13px;background:#fdedec;color:#922b21;border:1px solid #f5b7b1}
.rg-res{margin-top:12px;font-size:13px;border-radius:9px;padding:10px 12px;display:none}
.rg-res.ok{display:block;background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0}
.rg-res.ko{display:block;background:#fef2f2;color:#991b1b;border:1px solid #fecaca}
.rg-json{max-height:460px;overflow:auto;background:#0f172a;color:#e2e8f0;border-radius:9px;padding:12px;font-size:12px;line-height:1.45;white-space:pre;margin-top:10px}
.rg-essai{display:grid;grid-template-columns:150px 220px 1fr auto;gap:10px;align-items:end}
.rg-dates{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.rg-dates[hidden]{display:none}
@media (max-width:760px){.rg-essai{grid-template-columns:1fr 1fr}.rg-essai .rg-saisie{grid-column:1/-1}}
@media (max-width:460px){.rg-dates{grid-template-columns:1fr 1fr}.rg-dates>:last-child{grid-column:1/-1}}
.rg-champs{margin-top:10px;font-size:13px;line-height:1.6;overflow-wrap:anywhere}
</style>

<?php if (!$pret): ?>
<div class="rg-alerte"><i class="ph ph-warning" aria-hidden="true"></i>
  La migration des réglages (<code>sql/migration_app_parametres.sql</code>) n'est pas jouée sur cette base : les réglages gardent leur valeur par défaut et la connexion à Brique reste désactivée.</div>
<?php endif; ?>

<div class="card" style="margin-bottom:18px">
  <div class="card-header"><h3><i class="ph ph-truck" aria-hidden="true"></i> Commandes</h3></div>
  <div class="rg-ligne">
    <div class="rg-texte">
      <h4>Livraison par un livreur
        <span class="rg-etat <?= $livreur ? 'on' : 'off' ?>"><?= $livreur ? 'En service' : 'En attente' ?></span></h4>
      <?php if ($livreur): ?>
      Une commande prête est confiée à un livreur : le gestionnaire de stock le désigne, un N+1 de l'Administration autorise l'enlèvement, le livreur récupère puis livre au site, qui réceptionne.
      <?php else: ?>
      Le gestionnaire de stock expédie lui-même la commande prête, après l'autorisation d'un N+1 de l'Administration. Le stock des dépôts est débité à l'expédition et le site réceptionne directement, avec le bon de livraison signé.
      <?php endif; ?>
      <?php if ($maj_livreur): ?>
      <div style="font-size:12px;color:var(--muted);margin-top:6px">Modifié le <?= h(fmt_datetime($maj_livreur['modifie_le'])) ?> par <?= h($maj_livreur['par'] ?? '—') ?></div>
      <?php endif; ?>
      <?php if ($en_cours): ?>
      <div class="rg-note">
        <?php if ($livreur): ?>
        <strong>Si vous mettez le livreur en attente :</strong>
        <ul>
          <li><?= (int)$en_cours['pretes_sans'] ?> commande(s) prête(s) sans livreur : l'autorisation d'enlèvement est demandée tout de suite aux N+1 de l'Administration, puis le gestionnaire de stock les expédie ;</li>
          <li><?= (int)$en_cours['a_recuperer'] ?> commande(s) confiée(s) à un livreur, pas encore récupérée(s) : le gestionnaire de stock les expédie (le livreur est prévenu qu'il ne doit plus les récupérer) ;</li>
          <li><?= (int)$en_cours['en_route'] ?> commande(s) en route avec un livreur : le site peut les réceptionner sans attendre la confirmation du livreur ;</li>
          <li>les livreurs gardent leur compte, sans nouvelle commande.</li>
        </ul>
        <?php else: ?>
        <strong>Si vous remettez le livreur en service :</strong>
        <ul>
          <li><?= (int)$en_cours['pretes_sans'] ?> commande(s) prête(s), pas encore expédiée(s) : le gestionnaire de stock leur désigne un livreur ; l'autorisation déjà donnée est gardée pour ce premier livreur, elle n'est redemandée que si l'on change ensuite de livreur ;</li>
          <li>les commandes déjà expédiées sans livreur restent réceptionnables directement par le site.</li>
        </ul>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($pret && cflux_actif()): ?>
    <button class="btn <?= $livreur ? 'btn-secondary' : 'btn-primary' ?>" onclick="basculerLivreur(<?= $livreur ? 0 : 1 ?>)">
      <i class="ph <?= $livreur ? 'ph-pause' : 'ph-play' ?>" aria-hidden="true"></i>
      <?= $livreur ? 'Mettre le livreur en attente' : 'Remettre le livreur en service' ?></button>
    <?php endif; ?>
  </div>
</div>

<script>
function basculerLivreur(valeur) {
  if (!confirm(valeur
      ? 'Remettre la livraison par livreur en service ? Les commandes prêtes devront de nouveau être confiées à un livreur.'
      : 'Mettre la livraison par livreur en attente ? Le gestionnaire de stock expédiera lui-même les commandes prêtes.')) return;
  const fd = new FormData();
  fd.append('action', 'livreur');
  fd.append('valeur', valeur);
  fetch(window.location.pathname, {method: 'POST', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
    .then(r => r.json())
    .then(d => { alert(d.message || (d.success ? 'Fait.' : 'Échec.')); if (d.success) location.reload(); })
    .catch(() => alert('Erreur réseau.'));
}
</script>

<div class="card">
  <div class="card-header"><h3><i class="ph ph-plugs-connected" aria-hidden="true"></i> Connexion à Brique</h3></div>
  <div class="rg-ligne">
    <div class="rg-texte">
      <h4>Consultations Brique
        <span class="rg-etat <?= $c['actif'] ? 'on' : 'off' ?>"><?= $c['actif'] ? 'Active' : 'Désactivée' ?></span></h4>
      L'ERP interroge Brique en lecture seule : bobines et consommables (OptoPlate, Optotrace), véhicules par chrono, VIN ou immatriculation (CGI, Brique, OptoPlate). Il ne crée jamais de plaque.
      <div class="rg-aide" style="margin-top:8px">Utilisez un compte de service dédié à l'ERP, sans les rôles de création de plaques. Le mot de passe est chiffré en base et n'est jamais réaffiché.</div>
      <?php if ($maj && $maj['le']): ?>
      <div class="rg-aide">Modifié le <?= h(fmt_datetime($maj['le'])) ?> par <?= h($maj['par'] ?? '—') ?></div>
      <?php endif; ?>
      <?php if ($jeton_exp > time()): ?>
      <div class="rg-aide">Connecté : jeton valable jusqu'au <?= h(date('d/m/Y à H:i', $jeton_exp)) ?></div>
      <?php endif; ?>
    </div>
    <form class="rg-form" id="formBrique" onsubmit="enregistrerBrique(event)" autocomplete="off">
      <div>
        <label for="bUrl">Adresse de Brique</label>
        <input type="url" id="bUrl" class="form-control" value="<?= h($c['url']) ?>" placeholder="https://rbadd.digimmat.ci" <?= $pret ? '' : 'disabled' ?>>
      </div>
      <div>
        <label for="bUtil">Identifiant du compte de service</label>
        <input type="text" id="bUtil" class="form-control" value="<?= h($c['utilisateur']) ?>" autocomplete="off" <?= $pret ? '' : 'disabled' ?>>
      </div>
      <div>
        <label for="bMdp">Mot de passe</label>
        <input type="password" id="bMdp" class="form-control" autocomplete="new-password"
               placeholder="<?= $c['mdp'] ? 'Enregistré : laisser vide pour le garder' : 'Aucun mot de passe enregistré' ?>" <?= $pret ? '' : 'disabled' ?>>
        <?php if ($mdp_illisible): ?>
        <div class="rg-aide" style="color:#b91c1c">Le mot de passe enregistré ne se lit plus (clé de chiffrement changée) : ressaisissez-le.</div>
        <?php endif; ?>
      </div>
      <div style="display:flex;gap:16px;align-items:end;flex-wrap:wrap">
        <div>
          <label for="bDelai">Délai d'attente (s)</label>
          <input type="number" id="bDelai" class="form-control" value="<?= (int)$c['delai'] ?>" min="5" max="120" style="width:110px" <?= $pret ? '' : 'disabled' ?>>
        </div>
        <label style="display:flex;gap:8px;align-items:center;font-weight:600;margin-bottom:10px;cursor:pointer">
          <input type="checkbox" id="bActif" <?= $c['actif'] ? 'checked' : '' ?> <?= $pret ? '' : 'disabled' ?>> Connexion active
        </label>
      </div>
      <?php if ($pret): ?>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <button type="submit" class="btn btn-primary"><i class="ph ph-floppy-disk" aria-hidden="true"></i> Enregistrer</button>
        <button type="button" class="btn btn-secondary" onclick="testerBrique(this)"><i class="ph ph-plugs" aria-hidden="true"></i> Tester la connexion</button>
      </div>
      <?php endif; ?>
      <div id="resBrique" class="rg-res" role="status" aria-live="polite"></div>
    </form>
  </div>
</div>

<div class="card" style="margin-top:18px">
  <div class="card-header"><h3><i class="ph ph-film-strip" aria-hidden="true"></i> OptoPlate en direct</h3></div>
  <div class="rg-ligne">
    <div class="rg-texte">
      <h4>Sans passer par Brique
        <span class="rg-etat <?= $o['actif'] ? 'on' : 'off' ?>"><?= $o['actif'] ? 'Active' : 'Désactivée' ?></span></h4>
      Brique relaie les recherches OptoPlate (bobines, consommables). Si ce relais est en panne, l'ERP peut interroger l'API externe d'OptoPlate lui-même, en lecture seule.
      <div class="rg-aide" style="margin-top:8px">Active, cette voie remplace Brique pour les recherches OptoPlate de l'ERP. Le serveur d'OptoPlate est protégé par un identifiant et un mot de passe (authentification Basic), demandés à l'équipe OptoPlate. Le mot de passe est chiffré en base et n'est jamais réaffiché.</div>
    </div>
    <form class="rg-form" onsubmit="enregistrerOpto(event)" autocomplete="off">
      <div>
        <label for="oUrl">Adresse de l'API externe</label>
        <input type="url" id="oUrl" class="form-control" value="<?= h($o['url']) ?>" placeholder="https://reditfront.digimmat.ci/FR/external-api" <?= $pret ? '' : 'disabled' ?>>
      </div>
      <div>
        <label for="oUtil">Identifiant</label>
        <input type="text" id="oUtil" class="form-control" value="<?= h($o['utilisateur']) ?>" autocomplete="off" <?= $pret ? '' : 'disabled' ?>>
      </div>
      <div>
        <label for="oMdp">Mot de passe</label>
        <input type="password" id="oMdp" class="form-control" autocomplete="new-password"
               placeholder="<?= $o['mdp'] ? 'Enregistré : laisser vide pour le garder' : 'Aucun mot de passe enregistré' ?>" <?= $pret ? '' : 'disabled' ?>>
        <?php if ($pret && $o['mdp'] === null): ?>
        <div class="rg-aide" style="color:#b91c1c">Le mot de passe enregistré ne se lit plus (clé de chiffrement changée) : ressaisissez-le.</div>
        <?php endif; ?>
      </div>
      <div style="display:flex;gap:16px;align-items:end;flex-wrap:wrap">
        <div>
          <label for="oDelai">Délai d'attente (s)</label>
          <input type="number" id="oDelai" class="form-control" value="<?= (int)$o['delai'] ?>" min="5" max="120" style="width:110px" <?= $pret ? '' : 'disabled' ?>>
        </div>
        <label style="display:flex;gap:8px;align-items:center;font-weight:600;margin-bottom:10px;cursor:pointer">
          <input type="checkbox" id="oActif" <?= $o['actif'] ? 'checked' : '' ?> <?= $pret ? '' : 'disabled' ?>> Connexion active
        </label>
      </div>
      <?php if ($pret): ?>
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <button type="submit" class="btn btn-primary"><i class="ph ph-floppy-disk" aria-hidden="true"></i> Enregistrer</button>
        <button type="button" class="btn btn-secondary" onclick="testerOpto(this)"><i class="ph ph-plugs" aria-hidden="true"></i> Tester la connexion</button>
      </div>
      <?php endif; ?>
      <div id="resOpto" class="rg-res" role="status" aria-live="polite"></div>
    </form>
  </div>
</div>

<?php if ($pret): ?>
<div class="card" style="margin-top:18px">
  <div class="card-header"><h3><i class="ph ph-magnifying-glass" aria-hidden="true"></i> Essai d'une consultation</h3></div>
  <div style="padding:18px">
    <div class="rg-aide" style="margin:0 0 12px;max-width:80ch">Interroge Brique (ou OptoPlate en direct) comme le fera l'ERP et affiche la réponse telle quelle. Elle peut contenir des données personnelles : ne la partagez qu'avec qui doit la voir.
      Source « optoplate (direct) », recherche « chemin » : un chemin libre après l'adresse réglée, par exemple <code>consumables/bobine/H9913-12-1-B-69</code>.
      Recherches « période » et « consommables modifiés » : tout ce que la source renvoie entre deux dates, <?= BRIQUE_PERIODE_JOURS_MAX ?> jours au plus. Commencez par une seule journée.</div>
    <form class="rg-essai" onsubmit="essaiBrique(event)">
      <div>
        <label for="eSource" style="font-size:12.5px;font-weight:700;color:var(--navy)">Source</label>
        <select id="eSource" class="form-control" onchange="majTypes()">
          <?php foreach (array_keys(BRIQUE_SOURCES) as $s): ?><option value="<?= h($s) ?>"><?= h($s) ?></option><?php endforeach; ?>
          <option value="optoplate_direct">optoplate (direct)</option>
        </select>
      </div>
      <div>
        <label for="eType" style="font-size:12.5px;font-weight:700;color:var(--navy)">Recherche par</label>
        <select id="eType" class="form-control" onchange="majSaisie()"></select>
      </div>
      <div class="rg-saisie">
        <div id="blocValeur">
          <label for="eValeur" style="font-size:12.5px;font-weight:700;color:var(--navy)">Valeur</label>
          <input type="text" id="eValeur" class="form-control" maxlength="200" placeholder="N° de bobine, code, chrono, VIN, immatriculation, site…" required>
        </div>
        <div id="blocDates" class="rg-dates" hidden>
          <div>
            <label for="eDu" style="font-size:12.5px;font-weight:700;color:var(--navy)">Du</label>
            <input type="date" id="eDu" class="form-control" value="<?= date('Y-m-d', strtotime('-1 day')) ?>" disabled required>
          </div>
          <div>
            <label for="eAu" style="font-size:12.5px;font-weight:700;color:var(--navy)">Au</label>
            <input type="date" id="eAu" class="form-control" value="<?= date('Y-m-d', strtotime('-1 day')) ?>" disabled required>
          </div>
          <div>
            <label for="eFormat" style="font-size:12.5px;font-weight:700;color:var(--navy)" title="La documentation de Brique ne précise pas le format attendu : si un format est refusé, essayez le suivant.">Format envoyé</label>
            <select id="eFormat" class="form-control">
              <?php foreach (BRIQUE_FORMATS_DATE as $k => $f): ?><option value="<?= h($k) ?>"><?= h($f[0]) ?></option><?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>
      <button type="submit" class="btn btn-primary" id="eBtn"><i class="ph ph-paper-plane-tilt" aria-hidden="true"></i> Interroger</button>
    </form>
    <div id="resEssai" class="rg-res" role="status" aria-live="polite"></div>
    <div id="blocJson" style="display:none">
      <div id="resumeJson" class="rg-champs"></div>
      <div style="display:flex;gap:8px;margin-top:10px">
        <button type="button" class="btn btn-secondary btn-sm" onclick="copierJson()"><i class="ph ph-copy" aria-hidden="true"></i> Copier</button>
        <button type="button" class="btn btn-secondary btn-sm" onclick="telechargerJson()"><i class="ph ph-download-simple" aria-hidden="true"></i> Télécharger (.json)</button>
      </div>
      <pre id="sortieJson" class="rg-json"></pre>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
const BRIQUE_SOURCES = <?= json_encode(BRIQUE_SOURCES + ['optoplate_direct' => array_merge(array_keys(OPTOPLATE_CHEMINS), ['chemin'])]) ?>;
const BRIQUE_PERIODES = <?= json_encode(BRIQUE_PERIODES) ?>;
const LIBELLES_TYPES = {'periode': 'période', 'consommables/updated': 'consommables modifiés'};
const JSON_AFFICHE_MAX = 200000;   // au-delà, l'écran ne montre que le début
let dernierJson = '', dernierNom = '';

function appel(donnees) {
  const fd = new FormData();
  Object.entries(donnees).forEach(([k, v]) => fd.append(k, v));
  return fetch(window.location.pathname, {method: 'POST', headers: {'X-Requested-With': 'XMLHttpRequest'}, body: fd})
    .then(r => r.json())
    .catch(() => ({success: false, message: 'Erreur réseau.'}));
}
function resultat(id, d) {
  const el = document.getElementById(id);
  el.className = 'rg-res ' + (d.success ? 'ok' : 'ko');
  el.textContent = d.message || (d.success ? 'Fait.' : 'Échec.');
}
async function enregistrerBrique(e) {
  e.preventDefault();
  const d = await appel({
    action: 'brique_enregistrer',
    url: document.getElementById('bUrl').value,
    utilisateur: document.getElementById('bUtil').value,
    mdp: document.getElementById('bMdp').value,
    delai: document.getElementById('bDelai').value,
    actif: document.getElementById('bActif').checked ? '1' : '0',
  });
  resultat('resBrique', d);
  if (d.success) { document.getElementById('bMdp').value = ''; setTimeout(() => location.reload(), 1200); }
}
async function testerBrique(btn) {
  btn.disabled = true;
  resultat('resBrique', {success: true, message: 'Connexion en cours…'});
  const d = await appel({
    action: 'brique_tester',
    url: document.getElementById('bUrl').value,
    utilisateur: document.getElementById('bUtil').value,
    mdp: document.getElementById('bMdp').value,
    delai: document.getElementById('bDelai').value,
  });
  btn.disabled = false;
  resultat('resBrique', d);
}
function saisieOpto() {
  return {
    url: document.getElementById('oUrl').value,
    utilisateur: document.getElementById('oUtil').value,
    mdp: document.getElementById('oMdp').value,
    delai: document.getElementById('oDelai').value,
  };
}
async function enregistrerOpto(e) {
  e.preventDefault();
  const d = await appel({action: 'opto_enregistrer', ...saisieOpto(), actif: document.getElementById('oActif').checked ? '1' : '0'});
  resultat('resOpto', d);
  if (d.success) { document.getElementById('oMdp').value = ''; setTimeout(() => location.reload(), 1500); }
}
async function testerOpto(btn) {
  btn.disabled = true;
  resultat('resOpto', {success: true, message: 'Connexion en cours…'});
  const d = await appel({action: 'opto_tester', ...saisieOpto()});
  btn.disabled = false;
  resultat('resOpto', d);
}
function majTypes() {
  const s = document.getElementById('eSource').value;
  const types = (BRIQUE_SOURCES[s] || []).concat(Object.keys(BRIQUE_PERIODES).filter(p => BRIQUE_PERIODES[p].includes(s)));
  document.getElementById('eType').innerHTML = types.map(t => `<option value="${t}">${LIBELLES_TYPES[t] || t}</option>`).join('');
  majSaisie();
}
// Une valeur, ou deux dates : les champs masqués sont désactivés pour ne pas
// bloquer l'envoi du formulaire (required).
function majSaisie() {
  const dates = !!BRIQUE_PERIODES[document.getElementById('eType').value];
  document.getElementById('blocValeur').hidden = dates;
  document.getElementById('blocDates').hidden = !dates;
  document.getElementById('eValeur').disabled = dates;
  ['eDu', 'eAu'].forEach(i => document.getElementById(i).disabled = !dates);
}
async function essaiBrique(e) {
  e.preventDefault();
  const btn = document.getElementById('eBtn'), source = document.getElementById('eSource').value,
        type = document.getElementById('eType').value, periode = !!BRIQUE_PERIODES[type],
        du = document.getElementById('eDu').value, au = document.getElementById('eAu').value,
        valeur = periode ? `${du}_${au}` : document.getElementById('eValeur').value.trim();
  btn.disabled = true;
  const direct = source === 'optoplate_direct';
  resultat('resEssai', {success: true, message: direct ? 'Interrogation d\'OptoPlate…' : 'Interrogation de Brique…'});
  document.getElementById('blocJson').style.display = 'none';
  const d = await appel(direct ? {action: 'opto_essai', type, valeur}
    : periode ? {action: 'brique_essai', source, type, du, au, format: document.getElementById('eFormat').value}
    : {action: 'brique_essai', source, type, valeur});
  btn.disabled = false;
  resultat('resEssai', d);
  if (!d.success || !d.data) return;
  dernierJson = d.data.donnees !== null ? JSON.stringify(d.data.donnees, null, 2) : (d.data.brut || '');
  dernierNom  = `brique_${source}_${type.replace('/', '_')}_${valeur.replace(/[^A-Za-z0-9_-]/g, '_')}.json`;
  const lignes = d.data.lignes ?? null, champs = d.data.champs || [];
  document.getElementById('resumeJson').textContent =
    (lignes !== null ? `${lignes.toLocaleString('fr-FR')} ligne${lignes > 1 ? 's' : ''}. ` : '')
    + (champs.length ? `Champs (${champs.length}) : ${champs.join(', ')}.` : '');
  document.getElementById('sortieJson').textContent = !dernierJson ? '(réponse vide)'
    : dernierJson.length > JSON_AFFICHE_MAX
      ? dernierJson.slice(0, JSON_AFFICHE_MAX) + '\n… (début seulement : téléchargez le fichier pour tout avoir)'
      : dernierJson;
  document.getElementById('blocJson').style.display = '';
}
function copierJson() {
  navigator.clipboard.writeText(dernierJson).then(() => resultat('resEssai', {success: true, message: 'Réponse copiée.'}));
}
function telechargerJson() {
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([dernierJson], {type: 'application/json'}));
  a.download = dernierNom;
  a.click();
  URL.revokeObjectURL(a.href);
}
if (document.getElementById('eSource')) majTypes();
</script>

<?php include __DIR__ . '/../../templates/footer.php'; ?>
