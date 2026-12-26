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

// Onglet affiché (liste blanche)
$vue = ($_GET['vue'] ?? '') === 'terminees' ? 'terminees' : 'en_cours';
$statuts_sql = $vue === 'terminees' ? "'livree','annulee'" : "'en_attente','en_preparation','en_livraison'";
$ordre_sql = $vue === 'terminees' ? 'DESC' : 'ASC';

// Commandes contenant au moins un plat d'un de mes restaurants.
// Les commandes par carte jamais payées ne sont pas montrées : il n'y a rien à préparer.
$stmt = $conn->prepare("
    SELECT c.commande_id, c.numero_utilisateur, c.date_commande, c.statut, c.mode_paiement,
           c.montant_total, c.montant_solde_utilise,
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
    ORDER BY c.date_commande $ordre_sql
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
    'en_attente'     => '⏳ En attente',
    'en_preparation' => '👨‍🍳 En préparation',
    'en_livraison'   => '🚚 En livraison',
    'livree'         => '✅ Livrée',
    'annulee'        => '❌ Annulée'
];

// Texte du bouton qui fait passer au statut suivant (même ordre que update_order_status.php)
$actions_labels = [
    'en_attente'     => '👨‍🍳 Commencer la préparation',
    'en_preparation' => '🚚 Partie en livraison',
    'en_livraison'   => '✅ Marquer comme livrée'
];

$modes_labels = ['carte' => '💳 Carte', 'paypal' => 'PayPal', 'livraison' => '💵 À la livraison'];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
  <meta charset="utf-8">
  <title>Commandes reçues - FoodHub</title>
  <link rel="stylesheet" href="assets/style.css">
  <?php include 'sidebar.php'; ?>
</head>
<body>
  <audio id="player" autoplay loop> <source src="https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Account Settings Wii U System Music.mp3" type="audio/mpeg"> </audio>
  <?php include "slider_son.php"; ?>
  <style>
    #volume-slider { background: linear-gradient(135deg, #33b0d2ff, #58edf5ff); }
    #volume-button { background: linear-gradient(135deg, #33b0d2ff, #58edf5ff); }
  </style>

<main class="container">
  <h2>🧾 Commandes reçues</h2>

  <div class="onglets">
    <a href="commandes_recues.php" class="onglet <?= $vue === 'en_cours' ? 'active' : '' ?>">En cours</a>
    <a href="commandes_recues.php?vue=terminees" class="onglet <?= $vue === 'terminees' ? 'active' : '' ?>">Terminées</a>
  </div>

  <div class="error" id="erreur-statut" style="display:none;"></div>

  <?php if (empty($commandes)): ?>
    <p class="aucune-commande"><?= $vue === 'terminees' ? 'Aucune commande terminée pour le moment.' : 'Aucune commande en cours pour le moment 🍃' ?></p>
  <?php endif; ?>

  <?php foreach ($commandes as $c): ?>
    <?php $cid = (int)$c['commande_id']; ?>
    <div class="commande-recue">
      <div class="commande-entete">
        <div>
          <h3>Commande #<?= (int)$c['numero_utilisateur'] ?> de <?= htmlspecialchars($c['nom_user']) ?></h3>
          <small>Reçue le <?= date('d/m/Y à H:i', strtotime($c['date_commande'])) ?></small>
        </div>
        <span class="statut statut-<?= htmlspecialchars($c['statut']) ?>"><?= $statuts_labels[$c['statut']] ?? htmlspecialchars($c['statut']) ?></span>
      </div>

      <ul>
        <?php foreach ($plats_par_commande[$cid] ?? [] as $p): ?>
          <li>
            <span><strong>×<?= (int)$p['quantite'] ?></strong> <?= htmlspecialchars($p['nom_plat']) ?> <em>(<?= htmlspecialchars($p['nom_restaurant']) ?>)</em></span>
            <span><?= number_format($p['prix_unitaire'] * $p['quantite'], 2) ?> €</span>
          </li>
        <?php endforeach; ?>
      </ul>

      <p><strong>Total de tes plats :</strong> <?= number_format($c['sous_total_proprio'], 2) ?> € <small>(avant réduction)</small></p>
      <p><strong>Paiement :</strong> <?= $modes_labels[$c['mode_paiement']] ?? htmlspecialchars((string)$c['mode_paiement']) ?></p>

      <?php if ($vue === 'en_cours'): ?>
        <?php if ($c['mode_paiement'] === 'livraison'): ?>
          <p><strong>À encaisser pour toute la commande :</strong> <?= number_format($c['montant_total'] - $c['montant_solde_utilise'], 2) ?> €</p>
        <?php endif; ?>
        <!-- Coordonnées du client : affichées uniquement tant que la commande est en cours -->
        <p><strong>Adresse :</strong> <?= htmlspecialchars($c['adresse_livraison'] ?: 'Non renseignée') ?></p>
        <p><strong>Téléphone :</strong> <?= htmlspecialchars($c['telephone'] ?: 'Non renseigné') ?></p>
      <?php endif; ?>

      <?php if (!empty($commande_partagee[$cid])): ?>
        <p class="commande-partagee">ℹ️ Cette commande contient aussi des plats d'autres restaurants. Le statut est commun à toute la commande.</p>
      <?php endif; ?>

      <?php if (isset($actions_labels[$c['statut']])): ?>
        <button type="button" class="btn-statut" data-commande-id="<?= $cid ?>"><?= $actions_labels[$c['statut']] ?></button>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>

  <p><a href="profile_proprio.php" class="back-link">← Retour au profil</a></p>
</main>

<script>
document.addEventListener('DOMContentLoaded', () => {
  const erreur = document.getElementById('erreur-statut');

  function afficherErreur(texte) {
    erreur.textContent = '❌ ' + texte;
    erreur.style.display = 'block';
    erreur.scrollIntoView({ behavior: 'smooth', block: 'center' });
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

<style>
.container {
  max-width: 900px;
  backdrop-filter: blur(15px);
  background: rgba(255, 255, 255, 0.25);
  border-radius: 1.5rem;
}

.container h2 {
  text-align: center;
  color: #ff6b6b;
}

.onglets {
  display: flex;
  justify-content: center;
  gap: 0.8rem;
  margin-bottom: 1.5rem;
}

.onglet {
  padding: 0.7rem 1.4rem;
  border-radius: 25px;
  border: 2px solid rgba(255, 107, 107, 0.3);
  background: rgba(255, 255, 255, 0.3);
  color: #333;
  font-weight: 600;
  text-decoration: none;
  transition: all 0.3s ease;
}

.onglet:hover {
  transform: translateY(-2px);
  border-color: #ff6b6b;
}

.onglet.active {
  background: linear-gradient(135deg, #ff6b6b, #ff8c42);
  border-color: #ff6b6b;
  color: #fff;
}

.aucune-commande {
  text-align: center;
}

.commande-recue {
  background: rgba(255, 255, 255, 0.35);
  border-radius: 1.2rem;
  padding: 1.5rem;
  margin-bottom: 1.3rem;
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12);
  overflow-wrap: anywhere;
}

.commande-recue p {
  margin: 0.4rem 0;
}

.commande-entete {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  flex-wrap: wrap;
  gap: 0.8rem;
}

.commande-entete h3 {
  margin: 0;
  color: #333;
}

.commande-recue ul {
  list-style: none;
  padding: 0;
  margin: 1rem 0;
}

.commande-recue li {
  display: flex;
  justify-content: space-between;
  gap: 1rem;
  background: rgba(255, 255, 255, 0.5);
  border-radius: 0.6rem;
  padding: 0.6rem 1rem;
  margin-bottom: 0.5rem;
}

.commande-recue li span:last-child {
  white-space: nowrap;
}

.statut {
  padding: 0.3rem 0.8rem;
  border-radius: 0.6rem;
  font-weight: 600;
  white-space: nowrap;
}

.statut-en_attente { background: #ffe7a1; color: #8b6b00; }
.statut-en_preparation { background: #ffce8b; color: #8a4800; }
.statut-en_livraison { background: #a1c4ff; color: #00458b; }
.statut-livree { background: #c5f5c0; color: #176b00; }
.statut-annulee { background: #ffc9c9; color: #a10000; }

.commande-partagee {
  padding: 0.7rem 1rem;
  background: rgba(255, 193, 7, 0.15);
  border-left: 4px solid #FFC107;
  border-radius: 8px;
  color: #856404;
}

.btn-statut {
  margin-top: 0.8rem;
  padding: 0.8rem 1.5rem;
  font-family: 'HSR', sans-serif;
  font-size: 1rem;
  font-weight: 600;
  color: #fff;
  background: linear-gradient(135deg, #ff6b6b, #ffc342);
  border: none;
  border-radius: 12px;
  cursor: pointer;
  transition: all 0.3s ease;
}

.btn-statut:hover {
  transform: translateY(-2px);
  box-shadow: 0 6px 20px rgba(255, 107, 107, 0.4);
}

.btn-statut:disabled {
  opacity: 0.6;
  cursor: not-allowed;
  transform: none;
}
</style>

<script src="assets/three.min.js"></script>
<script src="assets/vanta.waves.min.js"></script>
<script>
window.vantaEffect = VANTA.WAVES({
  el: "body",
  mouseControls: true,
  touchControls: true,
  gyroControls: false,
  minHeight: 885.00,
  minWidth: 200.00,
  scale: 1.00,
  scaleMobile: 1.00,
  color: 0x7cc6e6,
  shininess: 25,
  waveHeight: 25,
  waveSpeed: 0.9,
  zoom: 0.9
});
</script>
</body>
</html>
