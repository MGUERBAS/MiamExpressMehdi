<?php
// commandes_recues.php
session_start();
require_once 'db/config.php';
require_once __DIR__ . '/csrf_helper.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
$uid = (int)$_SESSION['user_id'];

// Vérifier si on est propriétaire
$stmt = $conn->prepare("SELECT type_compte FROM users WHERE user_id = ?");
$stmt->execute([$uid]);
$user = $stmt->fetch();
if (!$user || $user['type_compte'] !== 'proprietaire') {
    header('Location: profile.php');
    exit;
}

// Style choisi dans parametres.php (liste blanche, FoodHub par défaut)
$stmt = $conn->prepare("SELECT style_commandes FROM user_preferences WHERE user_id = ?");
$stmt->execute([$uid]);
$style_commandes = $stmt->fetchColumn() === 'eshop' ? 'eshop' : 'foodhub';

// Onglet affiché (liste blanche)
$vue = ($_GET['vue'] ?? '') === 'terminees' ? 'terminees' : 'en_cours';
$statuts_sql = $vue === 'terminees' ? "'livree','annulee'" : "'en_attente','en_preparation','en_livraison'";
$ordre_sql = $vue === 'terminees' ? 'DESC' : 'ASC';

// Commandes contenant au moins un plat d'un de mes restaurants.
// Les commandes par carte jamais payées ne sont pas montrées : il n'y a rien à préparer.
$stmt = $conn->prepare("
    SELECT c.commande_id, c.numero_utilisateur, c.date_commande, c.statut, c.mode_paiement,
           c.montant_total, c.montant_reduction, c.montant_solde_utilise,
           u.nom_user, u.telephone, u.adresse_livraison,
           SUM(cp.prix_unitaire * cp.quantite) AS sous_total_proprio
    FROM commandes c
    JOIN users u ON u.user_id = c.user_id
    JOIN commande_plats cp ON cp.commande_id = c.commande_id
    JOIN plats p ON p.plat_id = cp.plat_id
    JOIN restaurants r ON r.restaurant_id = p.restaurant_id
    WHERE r.proprietaire_id = ?
      AND c.statut IN ($statuts_sql)
      AND (
            c.mode_paiement = 'livraison'
            OR c.statut NOT IN ('en_attente','annulee')
            OR (c.statut = 'annulee' AND c.date_paiement IS NOT NULL)
          )
    GROUP BY c.commande_id
    ORDER BY c.date_commande $ordre_sql, c.commande_id $ordre_sql
    LIMIT 100
");
$stmt->execute([$uid]);
$commandes = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Plats de ces commandes : les miens sont listés, ceux des autres propriétaires sont seulement signalés
$plats_par_commande = [];
$commande_partagee = [];
if (!empty($commandes)) {
    $commande_ids = array_column($commandes, 'commande_id');
    $placeholders = implode(',', array_fill(0, count($commande_ids), '?'));
    $stmt = $conn->prepare("
        SELECT cp.commande_id, cp.quantite, cp.prix_unitaire, p.nom_plat, r.nom_restaurant, r.proprietaire_id
        FROM commande_plats cp
        JOIN plats p ON p.plat_id = cp.plat_id
        JOIN restaurants r ON r.restaurant_id = p.restaurant_id
        WHERE cp.commande_id IN ($placeholders)
        ORDER BY r.nom_restaurant, p.nom_plat
    ");
    $stmt->execute($commande_ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
        $cid = (int)$ligne['commande_id'];
        if ((int)$ligne['proprietaire_id'] === $uid) {
            $plats_par_commande[$cid][] = $ligne;
        } else {
            $commande_partagee[$cid] = true;
        }
    }
}

$statuts_labels = [
    'en_attente'     => 'En attente',
    'en_preparation' => 'En préparation',
    'en_livraison'   => 'En livraison',
    'livree'         => 'Livrée',
    'annulee'        => 'Annulée'
];
if ($style_commandes === 'foodhub') {
    // Mêmes emojis que les dernières commandes de home.php
    $statuts_labels = [
        'en_attente'     => '⏳ En attente',
        'en_preparation' => '👨‍🍳 En préparation',
        'en_livraison'   => '🚚 En livraison',
        'livree'         => '✅ Livrée',
        'annulee'        => '❌ Annulée'
    ];
}

// Texte du bouton qui fait passer au statut suivant (même ordre que update_order_status.php)
$actions_labels = [
    'en_attente'     => 'Commencer la préparation',
    'en_preparation' => 'Partie en livraison',
    'en_livraison'   => 'Marquer comme livrée'
];

// Étapes affichées dans la barre de progression
$etapes = ['en_attente', 'en_preparation', 'en_livraison', 'livree'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Commandes reçues - FoodHub</title>
  <link rel="stylesheet" href="assets/style.css">
  <?php include 'sidebar.php'; ?>
  <link rel="stylesheet" href="assets/commandes_recues_<?= $style_commandes ?>.css">
</head>
<body>
  <audio id="player" autoplay loop> <source src="https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/January 2015 - Nintendo eShop Music.mp3" type="audio/mpeg"> </audio>
  <?php include "slider_son.php"; ?>
  <style>
    #volume-slider { background: linear-gradient(135deg, #f55858ff, #f4a8a8ff); }
    #volume-button { background: linear-gradient(135deg, #f55858ff, #f7a6a6ff); }
  </style>

<main class="container commandes-recues">
  <h2>Commandes reçues 🧾</h2>

  <div class="menu-filters">
    <a href="commandes_recues.php" class="filter-btn <?= $vue === 'en_cours' ? 'active' : '' ?>">En cours</a>
    <a href="commandes_recues.php?vue=terminees" class="filter-btn <?= $vue === 'terminees' ? 'active' : '' ?>">Terminées</a>
  </div>

  <div class="error" id="erreur-statut" style="display:none;"></div>

  <?php if (empty($commandes)): ?>
    <div class="fenetre fenetre-vide"><?= $vue === 'terminees' ? 'Aucune commande terminée.' : 'Aucune commande en cours 🍃' ?></div>
  <?php else: ?>

  <div class="fenetre <?= count($commandes) > 5 ? 'fenetre-haute' : '' ?>">
  <!-- Liste des commandes à gauche (inutile s'il n'y en a qu'une) -->
  <?php if (count($commandes) > 1): ?>
  <div class="liste"><div class="liste-defile" id="liste">
    <?php foreach ($commandes as $i => $c): ?>
      <button type="button" class="ligne <?= $i === 0 ? 'choisie' : '' ?>" data-commande-id="<?= (int)$c['commande_id'] ?>">
        <span class="ligne-nom"><?= htmlspecialchars($c['nom_user']) ?></span>
        <span class="ligne-numero">#<?= (int)$c['numero_utilisateur'] ?></span>
        <span class="ligne-statut"><?= $statuts_labels[$c['statut']] ?? htmlspecialchars($c['statut']) ?></span>
      </button>
    <?php endforeach; ?>
  </div></div>
  <?php endif; ?>

  <!-- Commande choisie à droite -->
  <?php foreach ($commandes as $i => $c): ?>
    <?php $cid = (int)$c['commande_id']; ?>
    <section class="ecran" id="ecran-<?= $cid ?>" <?= $i > 0 ? 'hidden' : '' ?>>
      <div class="ecran-tete">
        <h3><?= htmlspecialchars($c['nom_user']) ?></h3>
        <span class="ecran-date">Commande #<?= (int)$c['numero_utilisateur'] ?>, le <?= date('d/m/Y à H:i', strtotime($c['date_commande'])) ?></span>
      </div>

      <?php $etape = array_search($c['statut'], $etapes, true); ?>
      <?php if ($etape === false): ?>
        <p class="etape-annulee"><?= $statuts_labels[$c['statut']] ?? htmlspecialchars($c['statut']) ?></p>
      <?php else: ?>
        <div class="etapes">
          <?php foreach ($etapes as $n => $e): ?>
            <span class="<?= $n <= $etape ? 'faite' : '' ?> <?= $n === $etape ? 'actuelle' : '' ?>"><?= $statuts_labels[$e] ?></span>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <div class="ecran-corps">
        <div class="ecran-plats">
          <?php foreach ($plats_par_commande[$cid] ?? [] as $p): ?>
            <div class="article-item">
              <span class="article-quantite">×<?= (int)$p['quantite'] ?></span>
              <span class="article-nom"><?= htmlspecialchars($p['nom_plat']) ?></span>
              <span class="article-resto">(<?= htmlspecialchars($p['nom_restaurant']) ?>)</span>
            </div>
          <?php endforeach; ?>
        </div>

        <?php if ($vue === 'en_cours'): ?>
          <!-- Coordonnées du client : affichées uniquement tant que la commande est en cours -->
          <div class="ecran-client">
            <p><?= $style_commandes === 'foodhub' ? '📍 ' : '' ?><?= htmlspecialchars($c['adresse_livraison'] ?: 'Adresse non renseignée') ?></p>
            <p><?= $style_commandes === 'foodhub' ? '📞 ' : '' ?><?= htmlspecialchars($c['telephone'] ?: 'Téléphone non renseigné') ?></p>
            <?php if ($c['mode_paiement'] === 'livraison'): ?>
              <p>À encaisser à la livraison : <strong><?= number_format($c['montant_total'] - $c['montant_solde_utilise'], 2) ?> €</strong></p>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>

      <?php if (!empty($commande_partagee[$cid])): ?>
        <p class="ecran-partage">Commande partagée avec un autre restaurant : le statut et le montant à encaisser sont communs.</p>
      <?php endif; ?>

      <div class="ecran-pied">
        <span class="prix"><?= !empty($commande_partagee[$cid]) ? 'Tes plats : ' : '' ?><?= number_format($c['sous_total_proprio'], 2) ?> €<?php if ($c['montant_reduction'] > 0): ?> <small>avant réduction</small><?php endif; ?></span>
        <?php if (isset($actions_labels[$c['statut']])): ?>
          <button type="button" class="btn-statut" data-commande-id="<?= $cid ?>"><?= $actions_labels[$c['statut']] ?></button>
        <?php endif; ?>
      </div>
    </section>
  <?php endforeach; ?>

  </div>
  <?php endif; ?>

  <p class="retour"><a href="profile_proprio.php">⬅ Retour au profil</a></p>
</main>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const erreur = document.getElementById('erreur-statut');

  function afficherErreur(texte) {
    erreur.textContent = '❌ ' + texte;
    erreur.style.display = 'block';
    erreur.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  // ── Liste : cliquer sur une commande l'affiche à droite ──
  const liste = document.getElementById('liste');
  const lignes = [...document.querySelectorAll('.ligne')];

  function choisir(ligne) {
    lignes.forEach(l => l.classList.toggle('choisie', l === ligne));
    document.querySelectorAll('section.ecran').forEach(e => {
      e.hidden = e.id !== 'ecran-' + ligne.dataset.commandeId;
    });
    // Gardé dans l'adresse pour retrouver la même commande après un rechargement
    history.replaceState(null, '', '#' + ligne.dataset.commandeId);
  }

  if (lignes.length) {
    const voulue = lignes.find(l => '#' + l.dataset.commandeId === location.hash) || lignes[0];
    choisir(voulue);
    liste.scrollTop = voulue.offsetTop - liste.clientHeight / 2 + voulue.offsetHeight / 2;
    lignes.forEach(l => l.addEventListener('click', () => choisir(l)));
  }

  document.querySelectorAll('.btn-statut').forEach(btn => {
    btn.addEventListener('click', async () => {
      const texteOriginal = btn.textContent;
      btn.disabled = true;
      btn.textContent = 'Mise à jour…';
      erreur.style.display = 'none';

      try {
        const csrfEl = document.querySelector('input[name="csrf_token"]');
        const fd = new FormData();
        fd.append('commande_id', btn.dataset.commandeId);
        if (csrfEl) fd.append('csrf_token', csrfEl.value);

        const resp = await fetch('update_order_status.php', { method: 'POST', body: fd });
        const data = await resp.json();
        if (data.success) {
          location.reload();
          return;
        }
        afficherErreur(data.message || 'Impossible de changer le statut.');
      } catch (err) {
        afficherErreur('Erreur de connexion.');
      }
      btn.disabled = false;
      btn.textContent = texteOriginal;
    });
  });
});
</script>

<script src="assets/three.min.js"></script>
<script src="assets/vanta.waves.min.js"></script>
<script>
const styleEshop = <?= $style_commandes === 'eshop' ? 'true' : 'false' ?>;
window.vantaEffect = VANTA.WAVES({
  el: "body",
  mouseControls: true,
  touchControls: true,
  gyroControls: false,
  minHeight: 1205.00,
  minWidth: 200.00,
  scale: 1.00,
  scaleMobile: 1.00,
  color: styleEshop ? 0xdba1b2 : 0xf6b26b,
  shininess: styleEshop ? 25 : 60,
  waveHeight: styleEshop ? 25 : 22,
  waveSpeed: styleEshop ? 0.9 : 0.7,
  zoom: styleEshop ? 0.9 : 1.1
});
</script>
</body>
</html>
