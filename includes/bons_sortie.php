<?php
// ============================================================
//  includes/bons_sortie.php — Bons de sortie des dépôts
//
//  Le bon de sortie est la pièce du dépôt (ou du site fournisseur d'une
//  sortie diverse) qui remet la marchandise à qui l'enlève : le livreur, ou
//  le chauffeur quand l'étape livreur est en attente. Il complète le bon de
//  livraison, qui est la pièce du site destinataire.
//
//  · Un bon par dépôt et par commande : une ligne sans dépôt (équipement,
//    ligne libre) sort du stock central, qui a son propre bon.
//  · Émis — numéro réservé, lignes figées — à la première impression ou à
//    l'ouverture de la fenêtre d'enlèvement, la commande étant prête.
//  · Signé à l'enlèvement : la photo du bon signé est exigée pour chaque
//    bon, avant que le stock du dépôt ne baisse (cflux_enlever()).
//  · Annulé si son contenu ne correspond plus à la préparation (un nouveau
//    bon est alors émis), si la préparation est rouverte ou la commande
//    annulée. Un bon annulé garde son numéro : la série reste sans trou.
//
//  Numéro : BS-<code du dépôt>-<année>-<00001>, suivi par dépôt et par année.
//  Schéma : sql/migration_bons_sortie.sql.
//
//  Distribution d'articles (pages/articles.php, bs_dist_*) : même numérotation,
//  un bon par dépôt d'où sort le stock (magasin, puis entrepôt). L'impression
//  avant validation et la photo du bon signé y sont facultatives (le bon de
//  livraison reste la pièce exigée) ; le bon est enregistré à la validation.
//  Schéma : sql/migration_bons_sortie_distribution.sql.
// ============================================================

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/upload.php';
require_once __DIR__ . '/commande_flux.php';

/** Code de série du stock central (lignes sans dépôt : équipements, lignes libres). */
const BS_CODE_CENTRAL = 'CEN';

function bs_actif(): bool {
    static $ok = null;
    return $ok ??= db_colonne_existe('bons_sortie', 'empreinte') && db_colonne_existe('bons_sortie_compteurs', 'dernier');
}

/** Code d'un dépôt pour la série : lettres et chiffres du code du site, sinon S<id>. */
function bs_code_depot(?int $depot_id): string {
    if (!$depot_id) return BS_CODE_CENTRAL;
    $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)db_fetch_value("SELECT code FROM sites WHERE id=?", [$depot_id])));
    return $c !== '' ? mb_substr($c, 0, 12) : 'S' . $depot_id;
}

function bs_nom_depot(?int $depot_id): string {
    if (!$depot_id) return 'Stock central';
    return (string)(db_fetch_value("SELECT nom FROM sites WHERE id=?", [$depot_id]) ?? ('Site ' . $depot_id));
}

/**
 * Ce qui sort de chaque dépôt, d'après la préparation : [depot_id (0 =
 * stock central) => [['commande_ligne_id','libelle','unite','quantite','detail'], …]].
 */
function bs_groupes(array $cmd): array {
    $cmd_id   = (int)$cmd['id'];
    $rouleaux = function_exists('cmdbob_par_ligne') ? cmdbob_par_ligne($cmd_id) : [];
    $cartons  = function_exists('pmc_par_commande') ? pmc_par_commande($cmd_id) : [];
    $equip    = function_exists('ceq_par_commande') ? ceq_par_commande($cmd_id) : [];
    $g = [];
    foreach (db_fetch_all("SELECT * FROM commande_lignes WHERE commande_id=? ORDER BY id", [$cmd_id]) as $l) {
        if (($l['statut_ligne'] ?? '') === 'rejete') continue;
        $q = $l['quantite_livree'] !== null ? (int)$l['quantite_livree'] : 0;
        if ($q <= 0) continue;
        $lid = (int)$l['id'];
        $detail = [];
        if (!empty($rouleaux[$lid])) $detail[] = 'Rouleaux : ' . implode(', ', array_column($rouleaux[$lid], 'numero'));
        if (!empty($cartons[$lid]))  $detail[] = count($cartons[$lid]) . ' carton(s) : ' . implode(', ', array_column($cartons[$lid], 'numero'));
        if (!empty($equip[$lid]))    $detail[] = 'N° : ' . implode(', ', array_column($equip[$lid], 'numero'));
        $dep = (int)(cflux_depot_ligne($cmd, $l) ?? 0);
        $g[$dep][] = ['commande_ligne_id' => $lid, 'libelle' => (string)$l['libelle'], 'unite' => (string)($l['unite'] ?? ''),
                      'quantite' => $q, 'detail' => implode(' · ', $detail)];
    }
    ksort($g);
    return $g;
}

function bs_empreinte(int $depot_id, array $lignes): string {
    return hash('sha256', json_encode([$depot_id, $lignes], JSON_UNESCAPED_UNICODE));
}

/** Prochain numéro de la série (dépôt × année), sous verrou de son compteur. */
function bs_prochain_numero(?int $depot_id): array {
    $serie = bs_code_depot($depot_id) . '-' . date('Y');
    $pg = get_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    db_query($pg ? "INSERT INTO bons_sortie_compteurs (serie, dernier) VALUES (?, 0) ON CONFLICT (serie) DO NOTHING"
                 : "INSERT IGNORE INTO bons_sortie_compteurs (serie, dernier) VALUES (?, 0)", [$serie]);
    $seq = (int)db_fetch_value("SELECT dernier FROM bons_sortie_compteurs WHERE serie=? FOR UPDATE", [$serie]) + 1;
    db_query("UPDATE bons_sortie_compteurs SET dernier=? WHERE serie=?", [$seq, $serie]);
    return [$serie, $seq, sprintf('BS-%s-%05d', $serie, $seq)];
}

/**
 * Annule les bons émis (pas encore signés) d'une commande : préparation
 * rouverte, commande annulée, contenu modifié.
 */
function bs_annuler(int $cmd_id, string $motif, ?array $ids = null): int {
    if (!bs_actif()) return 0;
    $sql = "UPDATE bons_sortie SET statut='annule', annule_at=NOW(), annule_motif=? WHERE commande_id=? AND statut='emis'";
    $p = [mb_substr($motif, 0, 255), $cmd_id];
    if ($ids !== null) {
        if (!$ids) return 0;
        $sql .= ' AND id IN (' . implode(',', array_map('intval', $ids)) . ')';
    }
    return db_query($sql, $p)->rowCount();
}

/** Bons d'une commande (les annulés en dernier), avec le nom du dépôt. Range au passage ceux devenus caducs. */
function bs_bons_commande(array $cmd, bool $avec_annules = true): array {
    if (!bs_actif()) return [];
    $cmd_id = (int)$cmd['id'];
    // Un bon émis n'a de sens que pour une commande prête à enlever.
    if (in_array($cmd['statut'], ['en_attente', 'modification_demandee', 'en_attente_livraison'], true))
        bs_annuler($cmd_id, 'Préparation rouverte');
    elseif (in_array($cmd['statut'], ['annule', 'rejete'], true))
        bs_annuler($cmd_id, 'Commande annulée');
    $bons = db_fetch_all(
        "SELECT b.*, s.nom AS depot_nom, CONCAT(us.prenom,' ',us.nom) AS signe_par_nom,
                (SELECT COUNT(*) FROM bons_sortie_lignes bl WHERE bl.bon_id = b.id) AS nb_lignes
           FROM bons_sortie b
           LEFT JOIN sites s  ON s.id  = b.depot_id
           LEFT JOIN users us ON us.id = b.signe_par
          WHERE b.commande_id=?" . ($avec_annules ? '' : " AND b.statut <> 'annule'") . "
          ORDER BY CASE WHEN b.statut='annule' THEN 1 ELSE 0 END, b.depot_id, b.id", [$cmd_id]);
    foreach ($bons as &$b) $b['depot_nom'] = $b['depot_nom'] ?? bs_nom_depot(null);
    unset($b);
    return $bons;
}

/**
 * Bons de sortie à jour pour une commande prête à enlever (appelant : dans
 * une transaction, la commande verrouillée). Émet les bons manquants,
 * remplace ceux dont le contenu a changé. → bons actifs (émis ou signés).
 */
function bs_emettre(array $cmd, int $uid): array {
    if (!bs_actif() || $cmd['statut'] !== 'prete_enlevement') return bs_bons_commande($cmd, false);
    $cmd_id  = (int)$cmd['id'];
    $groupes = bs_groupes($cmd);
    $emis = [];
    foreach (db_fetch_all("SELECT id, depot_id, empreinte FROM bons_sortie WHERE commande_id=? AND statut='emis'", [$cmd_id]) as $b)
        $emis[(int)($b['depot_id'] ?? 0)][] = $b;
    $perimes = [];
    foreach ($emis as $dep => $liste) {
        $garde = false;
        foreach ($liste as $b) {
            $ok = isset($groupes[$dep]) && !$garde && $b['empreinte'] === bs_empreinte($dep, $groupes[$dep]);
            if ($ok) $garde = true; else $perimes[] = (int)$b['id'];
        }
        if ($garde) unset($groupes[$dep]);
    }
    if ($perimes) bs_annuler($cmd_id, 'Contenu modifié depuis l\'impression : remplacé par un nouveau bon', $perimes);
    foreach ($groupes as $dep => $lignes) {
        [$serie, $seq, $numero] = bs_prochain_numero($dep ?: null);
        db_query("INSERT INTO bons_sortie (numero, serie, sequence, origine, commande_id, depot_id, statut, empreinte, emis_par)
                  VALUES (?,?,?,'commande',?,?,'emis',?,?)",
            [$numero, $serie, $seq, $cmd_id, $dep ?: null, bs_empreinte($dep, $lignes), $uid]);
        $bid = (int)db_last_id();
        foreach ($lignes as $l)
            db_query("INSERT INTO bons_sortie_lignes (bon_id, commande_ligne_id, libelle, unite, quantite, detail) VALUES (?,?,?,?,?,?)",
                [$bid, $l['commande_ligne_id'], mb_substr($l['libelle'], 0, 255), mb_substr($l['unite'], 0, 40), $l['quantite'], $l['detail'] ?: null]);
    }
    return bs_bons_commande($cmd, false);
}

/**
 * Contrôle, avant le débit du stock, que les bons émis correspondent encore
 * à la préparation et qu'une photo du bon signé est jointe pour chacun
 * (photos : bon_id => nom du fichier). → bons à signer.
 * Un bon manquant ou périmé : exception (l'appelant annule la transaction,
 * les numéros ne sont donc pas consommés ; la fenêtre d'enlèvement les émet).
 */
function bs_controler(array $cmd, int $uid, array $photos): array {
    if (!bs_actif()) return [];
    // L'accord du N+1 d'abord : son absence est la vraie raison du refus.
    if (!cflux_enlevement_autorise($cmd))
        throw new Exception("L'enlèvement n'est pas encore autorisé par un N+1 de l'Administration : attendez son accord.");
    $ids = fn(array $l) => array_map('intval', array_column(array_filter($l, fn($b) => $b['statut'] === 'emis'), 'id'));
    $avant = $ids(db_fetch_all("SELECT id, statut FROM bons_sortie WHERE commande_id=? AND statut='emis'", [(int)$cmd['id']]));
    $bons  = array_values(array_filter(bs_emettre($cmd, $uid), fn($b) => $b['statut'] === 'emis'));
    $apres = $ids($bons);
    sort($avant); sort($apres);
    if (!$avant && $apres)
        throw new Exception("Imprimez d'abord les bons de sortie, faites-les signer et joignez leur photo.");
    if ($avant !== $apres)
        throw new Exception("La préparation a changé depuis l'impression des bons de sortie : rouvrez la fenêtre d'enlèvement, "
            . "imprimez les nouveaux bons et faites-les signer.");
    foreach ($bons as $b)
        if (empty($photos[(int)$b['id']]))
            throw new Exception("Joignez la photo du bon de sortie " . $b['numero'] . " (" . $b['depot_nom'] . ") signé.");
    return $bons;
}

/** Marque les bons signés (après le débit du stock, dans la même transaction). */
function bs_signer(array $bons, array $photos, int $uid, ?string $remis_a): void {
    foreach ($bons as $b)
        db_query("UPDATE bons_sortie SET statut='signe', photo=?, signe_par=?, signe_at=NOW(), remis_a=? WHERE id=? AND statut='emis'",
            [$photos[(int)$b['id']], $uid, $remis_a !== null && $remis_a !== '' ? mb_substr($remis_a, 0, 150) : null, (int)$b['id']]);
}

/**
 * Photos des bons signés envoyées avec l'enlèvement (champs photo_bs_<id>).
 * → [bon_id => nom du fichier], ou exception (fichiers déjà reçus supprimés).
 */
function bs_recevoir_photos(int $ref_id, string $prefixe = 'bs_cmd_'): array {
    $photos = [];
    foreach (array_keys($_FILES) as $champ) {
        if (!preg_match('/^photo_bs_(\d+)$/', $champ, $m)) continue;
        if (($_FILES[$champ]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $up = upload_document($champ, 'bl', $prefixe . $ref_id . '_' . $m[1], true);
        if (!$up['success']) {
            bs_supprimer_photos($photos);
            throw new Exception('Photo du bon de sortie : ' . $up['message']);
        }
        $photos[(int)$m[1]] = $up['filename'];
    }
    return $photos;
}

function bs_supprimer_photos(array $photos): void {
    foreach ($photos as $f) if ($f) upload_delete($f, 'bl');
}

// ── Distribution d'articles ─────────────────────────────────

function bs_dist_actif(): bool {
    static $ok = null;
    return $ok ??= bs_actif() && db_colonne_existe('bons_sortie', 'destinataire_id');
}

/**
 * D'où sortira la quantité distribuée : [depot_id (0 = stock central) => qté].
 * Même ordre que le débit (ach_debiter_stock_magasin puis l'entrepôt,
 * pages/articles.php) : magasins puis entrepôts, du plus fourni au moins
 * fourni ; ce que les dépôts ne couvrent pas sort du stock central.
 * $verrou : dans la transaction de la distribution, lignes de stock verrouillées.
 */
function bs_dist_repartition(int $article_id, int $qte, bool $verrou = false): array {
    $r = []; $reste = $qte;
    foreach (['magasin', 'entrepot'] as $type) {
        if ($reste <= 0) break;
        foreach (db_fetch_all(
            "SELECT ss.site_id, ss.quantite FROM stock_site ss JOIN sites s ON s.id = ss.site_id
              WHERE ss.article_id = ? AND s.type = ? AND s.actif = 1 AND ss.quantite > 0
              ORDER BY ss.quantite DESC, ss.site_id" . ($verrou ? ' FOR UPDATE OF ss' : ''), [$article_id, $type]) as $st) {
            if ($reste <= 0) break;
            $q = min($reste, (int)$st['quantite']);
            $r[(int)$st['site_id']] = $q;
            $reste -= $q;
        }
    }
    if ($reste > 0) $r[0] = $reste;
    return $r;
}

/** Ce que porte chaque bon : [depot_id => ['empreinte' => …, 'lignes' => [une ligne]]]. */
function bs_dist_groupes(array $article, int $site_id, int $qte, bool $verrou = false): array {
    $g = [];
    foreach (bs_dist_repartition((int)$article['id'], $qte, $verrou) as $dep => $q) {
        $lignes = [['commande_ligne_id' => null,
                    'libelle'  => trim('[' . $article['code'] . '] ' . $article['libelle']),
                    'unite'    => (string)($article['unite'] ?? ''),
                    'quantite' => $q, 'detail' => '']];
        $g[$dep] = ['empreinte' => bs_empreinte($dep, ['site' => $site_id, 'article' => (int)$article['id'], 'lignes' => $lignes]),
                    'lignes' => $lignes];
    }
    return $g;
}

/** Annule les bons de distribution émis et pas encore utilisés par cet utilisateur. */
function bs_dist_annuler_emis(int $uid, string $motif, array $sauf = []): void {
    db_query("UPDATE bons_sortie SET statut='annule', annule_at=NOW(), annule_motif=?
               WHERE origine='distribution' AND statut='emis' AND emis_par=?"
             . ($sauf ? ' AND id NOT IN (' . implode(',', array_map('intval', $sauf)) . ')' : ''),
             [mb_substr($motif, 0, 255), $uid]);
}

function bs_dist_inserer(int $dep, array $grp, array $article, int $site_id, int $uid): int {
    [$serie, $seq, $numero] = bs_prochain_numero($dep ?: null);
    db_query("INSERT INTO bons_sortie (numero, serie, sequence, origine, depot_id, destinataire_id, article_id, statut, empreinte, emis_par)
              VALUES (?,?,?,'distribution',?,?,?,'emis',?,?)",
        [$numero, $serie, $seq, $dep ?: null, $site_id, (int)$article['id'], $grp['empreinte'], $uid]);
    $bid = (int)db_last_id();
    foreach ($grp['lignes'] as $l)
        db_query("INSERT INTO bons_sortie_lignes (bon_id, commande_ligne_id, libelle, unite, quantite, detail) VALUES (?,?,?,?,?,?)",
            [$bid, null, mb_substr($l['libelle'], 0, 255), mb_substr($l['unite'], 0, 40), $l['quantite'], null]);
    return $bid;
}

/** Bons (id, numéro, dépôt, statut, photo) par identifiants. */
function bs_dist_lister(array $ids): array {
    if (!$ids) return [];
    $bons = db_fetch_all(
        "SELECT b.id, b.numero, b.depot_id, b.statut, b.photo, b.empreinte, s.nom AS depot_nom,
                (SELECT SUM(bl.quantite) FROM bons_sortie_lignes bl WHERE bl.bon_id = b.id) AS quantite
           FROM bons_sortie b LEFT JOIN sites s ON s.id = b.depot_id
          WHERE b.id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY b.id");
    foreach ($bons as &$b) $b['depot_nom'] = $b['depot_nom'] ?? bs_nom_depot(null);
    unset($b);
    return $bons;
}

/**
 * Impression avant validation (appelant : dans une transaction). Remplace
 * les bons que cet utilisateur avait imprimés sans les utiliser. → bons émis.
 */
function bs_dist_emettre(array $article, int $site_id, int $qte, int $uid): array {
    bs_dist_annuler_emis($uid, 'Remplacé par une nouvelle impression');
    $ids = [];
    foreach (bs_dist_groupes($article, $site_id, $qte) as $dep => $grp)
        $ids[] = bs_dist_inserer($dep, $grp, $article, $site_id, $uid);
    return bs_dist_lister($ids);
}

/**
 * À la validation de la distribution, avant le débit du stock (dans sa
 * transaction). $imprimes : bons imprimés et présentés avec le formulaire ;
 * ils doivent correspondre exactement à ce qui va sortir, sinon exception
 * (le papier signé porterait d'autres quantités). Sans impression, les bons
 * sont émis maintenant. → bons à enregistrer.
 */
function bs_dist_preparer(array $article, int $site_id, int $qte, int $uid, array $imprimes): array {
    $groupes = bs_dist_groupes($article, $site_id, $qte, true);
    if ($imprimes) {
        $bons = db_fetch_all("SELECT id, depot_id, empreinte, statut FROM bons_sortie
                               WHERE origine='distribution' AND id IN (" . implode(',', array_map('intval', $imprimes)) . ") FOR UPDATE");
        $attendu = []; foreach ($groupes as $dep => $grp) $attendu[] = $dep . ':' . $grp['empreinte'];
        $recu = [];    foreach ($bons as $b) if ($b['statut'] === 'emis') $recu[] = (int)($b['depot_id'] ?? 0) . ':' . $b['empreinte'];
        sort($attendu); sort($recu);
        if (count($bons) !== count($imprimes) || $attendu !== $recu)
            throw new Exception("Les bons de sortie imprimés ne correspondent plus à cette distribution (article, site, quantité "
                . "ou stock des dépôts modifiés) : réimprimez-les.");
        $ids = array_map('intval', array_column($bons, 'id'));
    } else {
        $ids = [];
        foreach ($groupes as $dep => $grp) $ids[] = bs_dist_inserer($dep, $grp, $article, $site_id, $uid);
    }
    // Bons imprimés pour une autre saisie et jamais utilisés.
    bs_dist_annuler_emis($uid, 'Non utilisé : distribution validée sans ce bon', $ids);
    return bs_dist_lister($ids);
}

/** Enregistre les bons de la distribution validée (photo facultative). */
function bs_dist_enregistrer(array $bons, array $photos, int $uid, ?string $remis_a, ?int $distribution_id): void {
    foreach ($bons as $b)
        db_query("UPDATE bons_sortie SET statut='signe', photo=?, signe_par=?, signe_at=NOW(), remis_a=?, distribution_id=?
                   WHERE id=? AND statut='emis'",
            [$photos[(int)$b['id']] ?? null, $uid, $remis_a !== null && $remis_a !== '' ? mb_substr($remis_a, 0, 150) : null,
             $distribution_id, (int)$b['id']]);
}

/** Bon et lignes, pour le PDF. */
function bs_lire(int $bon_id): ?array {
    if (!bs_actif()) return null;
    $b = db_fetch_one(
        "SELECT b.*, s.nom AS depot_nom, s.type AS depot_type,
                c.numero_commande, c.site_id, c.site_source_id, c.statut AS commande_statut, c.livreur_id, c.chauffeur,
                d.nom AS destinataire_nom,
                CONCAT(ue.prenom,' ',ue.nom) AS emis_par_nom, CONCAT(us.prenom,' ',us.nom) AS signe_par_nom,
                CONCAT(ul.prenom,' ',ul.nom) AS livreur_nom
           FROM bons_sortie b
           LEFT JOIN commandes c ON c.id = b.commande_id
           LEFT JOIN sites s  ON s.id  = b.depot_id
           LEFT JOIN sites d  ON d.id  = " . (bs_dist_actif() ? "COALESCE(c.site_id, b.destinataire_id)" : "c.site_id") . "
           LEFT JOIN users ue ON ue.id = b.emis_par
           LEFT JOIN users us ON us.id = b.signe_par
           LEFT JOIN users ul ON ul.id = c.livreur_id
          WHERE b.id=?", [$bon_id]);
    if (!$b) return null;
    $b['depot_nom'] = $b['depot_nom'] ?? bs_nom_depot(null);
    $b['lignes'] = db_fetch_all("SELECT * FROM bons_sortie_lignes WHERE bon_id=? ORDER BY id", [$bon_id]);
    // Qui a préparé ce qui sort de ce dépôt.
    $ids = array_filter(array_map('intval', array_column($b['lignes'], 'commande_ligne_id')));
    $b['preparateurs'] = !$ids && ($b['origine'] ?? '') === 'distribution' ? array_filter([trim((string)$b['emis_par_nom'])])
        : ($ids ? array_column(db_fetch_all(
        "SELECT DISTINCT CONCAT(u.prenom,' ',u.nom) AS nom FROM commande_lignes cl JOIN users u ON u.id = cl.prepare_par
          WHERE cl.id IN (" . implode(',', $ids) . ") ORDER BY 1"), 'nom') : []);
    if (cflux_autorisation_active() && $b['commande_id']) {
        $a = db_fetch_one("SELECT c.enlevement_autorise_at, CONCAT(u.prenom,' ',u.nom) AS nom FROM commandes c
                            LEFT JOIN users u ON u.id = c.enlevement_autorise_par WHERE c.id=?", [(int)$b['commande_id']]);
        $b['autorise_nom'] = $a['enlevement_autorise_at'] ? $a['nom'] : null;
        $b['autorise_at']  = $a['enlevement_autorise_at'] ?? null;
    }
    return $b;
}

/** PDF du bon de sortie (A4), envoyé au navigateur. */
function bs_pdf(array $b): void {
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) { header('Content-Type: text/plain'); echo 'Dompdf non installé.'; exit; }
    require_once $autoload;
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $inter = !empty($b['site_source_id']);
    $dist  = ($b['origine'] ?? '') === 'distribution';
    $th = "background:#06033A;color:white;padding:8px 9px;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;border:1px solid #1a1060";
    $td = "padding:7px 9px;border:1px solid #d1d5db;vertical-align:middle";
    $rows = ''; $n = 0;
    foreach ($b['lignes'] as $l) {
        $bg = $n % 2 ? '#f0f4ff' : '#ffffff'; $n++;
        $rows .= "<tr>
            <td style='background:$bg;$td;text-align:center;color:#555'>$n</td>
            <td style='background:$bg;$td'><strong>" . $e($l['libelle']) . "</strong>"
              . ($l['detail'] ? "<div style='font-size:9px;color:#555;margin-top:2px'>" . $e($l['detail']) . "</div>" : '') . "</td>
            <td style='background:$bg;$td;text-align:center;color:#555'>" . $e($l['unite']) . "</td>
            <td style='background:$bg;$td;text-align:center;font-weight:800;font-size:13px;color:#06033A'>" . (int)$l['quantite'] . "</td>
            <td style='background:$bg;$td;width:80px'></td>
        </tr>";
    }
    $info = fn(string $k, string $v, string $w = '33%') => "<td width='$w' style='background:#f8f9fa;border:1px solid #e2e8f0;padding:8px 12px'>
        <div style='font-size:9px;text-transform:uppercase;color:#888;font-weight:bold;letter-spacing:.5px'>$k</div>
        <div style='font-size:12px;font-weight:bold;color:#06033A;margin-top:3px'>$v</div></td>";
    $case = fn(string $titre, string $corps) => "<td width='50%' style='border:1.5px solid #1B75BC;padding:12px 14px;vertical-align:top'>
        <div style='font-size:11px;font-weight:bold;color:#06033A;border-bottom:1px solid #e2e8f0;padding-bottom:6px;margin-bottom:10px'>$titre</div>$corps</td>";
    $champ = fn(string $k, string $v = '') => "<div style='font-size:9px;color:#888'>$k :</div>"
        . ($v !== '' ? "<div style='font-size:12px;font-weight:700;color:#06033A;margin-bottom:8px'>" . $e($v) . "</div>"
                     : "<div style='border-bottom:1px solid #ccc;height:18px;margin-bottom:8px'></div>");
    $remis_par = $b['preparateurs'] ? implode(', ', $b['preparateurs']) : '';
    $recu_par  = trim((string)($b['remis_a'] ?? '')) ?: trim((string)($b['livreur_nom'] ?? '')) ?: trim((string)($b['chauffeur'] ?? ''));
    $etat = match ($b['statut']) {
        'signe'  => "<div style='background:#f0fdf4;border:1px solid #bbf7d0;padding:7px 13px;margin-bottom:14px;font-size:10.5px'><b style='color:#15803d'>"
                    . ($dist ? ($b['photo'] ? 'Signé' : 'Sortie enregistrée') . "</b> — distribution validée le " : "Signé</b> — enlèvement enregistré le ")
                    . date('d/m/Y à H:i', strtotime($b['signe_at'])) . ' par ' . $e($b['signe_par_nom']) . ($recu_par !== '' ? ', marchandise remise à ' . $e($recu_par) : '') . ".</div>",
        'annule' => "<div style='background:#fef2f2;border:1px solid #fecaca;padding:7px 13px;margin-bottom:14px;font-size:10.5px'><b style='color:#b91c1c'>ANNULÉ</b> le "
                    . date('d/m/Y à H:i', strtotime($b['annule_at'])) . ($b['annule_motif'] ? ' — ' . $e($b['annule_motif']) : '') . ". Ce bon ne vaut pas sortie de stock.</div>",
        default  => '',
    };
    $html = "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>" . $e($b['numero']) . "</title>
    <style>@page { margin: 1.5cm 1.5cm 2cm 1.5cm; } * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #1a1a2e; }</style></head><body>"
    . ($b['statut'] === 'annule' ? "<div style='position:fixed;top:300px;left:0;right:0;text-align:center;font-size:90px;font-weight:bold;color:rgba(185,28,28,.12);transform:rotate(-30deg)'>ANNULÉ</div>" : '') . "
    <table width='100%' style='border-collapse:collapse;background-color:#06033A'><tr>
      <td style='padding:14px 18px;vertical-align:middle;width:110px'><div style='background:white;border-radius:6px;padding:5px 8px;display:inline-block'>" . pdf_logo_img('38px') . "</div></td>
      <td style='padding:14px 18px;vertical-align:middle'>
        <div style='color:white;font-size:17px;font-weight:bold'>BON DE SORTIE</div>
        <div style='color:rgba(255,255,255,0.65);font-size:10px;margin-top:3px'>Express Multiservices CI &mdash; EMUCI &nbsp;|&nbsp; "
          . ($dist ? "Distribution d'articles" : ($inter ? 'Sortie diverse' : 'Commande interne') . ' ' . $e($b['numero_commande'])) . "</div></td>
      <td align='right' style='padding:14px 18px;vertical-align:middle'><div style='color:#00AEEF;font-size:17px;font-weight:bold;letter-spacing:1px'>" . $e($b['numero']) . "</div></td>
    </tr></table>
    <div style='height:5px;background-color:#1B75BC;margin-bottom:16px'></div>
    $etat
    <table width='100%' style='border-collapse:collapse;margin-bottom:14px'>
      <tr>" . $info($inter ? 'Site fournisseur' : 'Dépôt (émetteur)', $e($b['depot_nom'])) . $info('Destination', $e($b['destinataire_nom'] ?? '-'))
            . $info("Date d'émission", date('d/m/Y H:i', strtotime($b['emis_at']))) . "</tr>
      <tr>" . $info('Préparé par', $e($remis_par ?: '-')) . $info('Enlevé par', $e($recu_par ?: '-'))
            . ($dist ? $info('Validé le', $b['signe_at'] ? date('d/m/Y H:i', strtotime($b['signe_at'])) : '-') : $info('Lignes', (string)count($b['lignes']))) . "</tr>
    </table>"
    . (!empty($b['autorise_nom']) ? "<div style='background:#f0fdf4;border:1px solid #bbf7d0;padding:7px 13px;margin-bottom:14px;font-size:10.5px'>
        <b style='color:#15803d'>Enlèvement autorisé</b> par " . $e($b['autorise_nom']) . " le " . date('d/m/Y à H:i', strtotime($b['autorise_at'])) . "</div>" : '') . "
    <table width='100%' style='border-collapse:collapse;margin-bottom:12px'>
      <thead><tr>
        <th style='$th;text-align:center;width:24px'>#</th><th style='$th;text-align:left'>Article</th>
        <th style='$th;text-align:center'>Unité</th><th style='$th;text-align:center'>Qté sortie</th>
        <th style='$th;text-align:center'>Contrôle</th>
      </tr></thead>
      <tbody>$rows</tbody>
    </table>
    <div style='font-size:9px;color:#666;margin-bottom:6px'>Le " . ($inter ? 'site fournisseur' : 'dépôt') . " remet la marchandise ci-dessus ; les deux parties la contrôlent et signent ce bon.
      " . ($dist ? "Le bon signé peut être photographié et joint à la distribution dans l'ERP, avec le bon de livraison."
                 : "Le bon signé est photographié et joint à l'enlèvement dans l'ERP : sans lui, le stock ne sort pas.") . "</div>
    <table width='100%' style='border-collapse:separate;border-spacing:10px 0;margin-top:22px'><tr>"
      . $case($inter ? 'Remis par (site fournisseur)' : 'Remis par (dépôt)', $champ('Nom', $remis_par) . $champ('Date et heure') . "<div style='font-size:9px;color:#888'>Signature :</div><div style='height:44px'></div>")
      . $case('Reçu par (' . ($dist ? 'personne qui emporte' : (!empty($b['livreur_id']) ? 'livreur' : 'chauffeur / transporteur')) . ')', $champ('Nom', $recu_par) . $champ('Date et heure') . "<div style='font-size:9px;color:#888'>Signature :</div><div style='height:44px'></div>") . "
    </tr></table>
    </body></html>";

    $options = new \Dompdf\Options();
    $options->set('defaultFont', 'Helvetica');
    $options->set('isRemoteEnabled', false);
    $dompdf = new \Dompdf\Dompdf($options);
    $dompdf->loadHtml($html);
    $dompdf->setPaper('A4', 'portrait');
    $dompdf->render();
    $dompdf->stream(preg_replace('/[^a-zA-Z0-9_-]/', '', $b['numero']) . '.pdf', ['Attachment' => false]);
    exit;
}
