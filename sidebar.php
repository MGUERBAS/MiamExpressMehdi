<!-- sidebar.php -->
<?php
require_once 'auth_helper.php';
require_once __DIR__ . '/csrf_helper.php';
require_once 'db/config.php';
// INSERT: calcul des notifications au début (avant sortie HTML)
$notifCount = 0;
$pendingRestoCount = 0;
$totalNotifCount = 0;
$notif_forum_count = 0;

if (isset($_SESSION['user_id'])) {
    $user_id = (int)$_SESSION["user_id"];
    $is_owner = fh_is_admin($conn);

    $stmt = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0");
    $stmt->execute([$user_id]);
    $notifCount = (int)$stmt->fetchColumn();

    if ($is_owner) {
        $pQ = $conn->query("SELECT COUNT(*) FROM restaurants WHERE verified = 0 AND masque_admin = 0");
        $pendingRestoCount = (int)$pQ->fetchColumn();
    }

    $stmt_forum_badge = $conn->prepare("
        SELECT COUNT(*) FROM forum_notifs
        WHERE user_id = ? AND is_read = 0
    ");
    $stmt_forum_badge->execute([$user_id]);
    $notif_forum_count = (int)$stmt_forum_badge->fetchColumn();

    $totalNotifCount = $notifCount + $pendingRestoCount;
}

// Nombre d'articles dans le panier
$panierCount = 0;
if (isset($_SESSION['user_id'])) {
    $stmtPanier = $conn->prepare("SELECT COALESCE(SUM(quantite), 0) FROM panier WHERE user_id = ?");
    $stmtPanier->execute([$user_id]);
    $panierCount = (int)$stmtPanier->fetchColumn();
}

// ── Préférences d'affichage (zoom global + style de menu) ──
$fh_zoom = 100;
$fh_sidebar_style = 'classique';
if (isset($_SESSION['user_id'])) {
    $stmt_prefs_side = $conn->prepare("SELECT zoom_affichage, style_sidebar FROM user_preferences WHERE user_id = ?");
    $stmt_prefs_side->execute([$user_id]);
    $prefs_side = $stmt_prefs_side->fetch();
    if ($prefs_side) {
        $fh_zoom = (int)($prefs_side['zoom_affichage'] ?? 100);
        if ($fh_zoom < 80 || $fh_zoom > 150) $fh_zoom = 100; // défensif, jamais confiance en une valeur hors bornes
        $fh_sidebar_style = ($prefs_side['style_sidebar'] ?? 'classique') === 'grille' ? 'grille' : 'classique';
    }
}

// ── Construction de la liste des liens (utilisée uniquement pour la grille d'icônes,
//    le menu classique ci-dessous garde son propre HTML historique intact) ──
$fh_nav_items = [];
$fh_nav_items[] = ['icon' => '🏠', 'label' => 'Accueil', 'href' => 'home.php'];

if (isset($_SESSION['type_compte']) && $_SESSION['type_compte'] === 'proprietaire') {
    $fh_nav_items[] = ['icon' => '👤', 'label' => 'Profil', 'href' => 'profile_proprio.php'];
} elseif (isset($_SESSION['type_compte']) && $_SESSION['type_compte'] === 'client') {
    $fh_nav_items[] = ['icon' => '👤', 'label' => 'Profil', 'href' => 'profile.php'];
}

//affichés tout le temps
$fh_nav_items[] = ['icon' => '🍽️', 'label' => 'Restaurants', 'href' => 'restaurants.php'];
$fh_nav_items[] = ['icon' => '🛒', 'label' => 'Panier', 'href' => 'panier.php', 'badge' => $panierCount, 'badge_class' => 'panier-badge-dynamic'];
$fh_nav_items[] = ['icon' => '📦', 'label' => 'Suivi des commandes', 'href' => 'suivi_commande.php'];

// affiché quand déconnecté
if (!isset($_SESSION['user_id'])) {
    $fh_nav_items[] = ['icon' => '📧', 'label' => 'Contact', 'href' => 'contact_admin.php'];
}

//affiche quand user connecté
if (isset($_SESSION['user_id'])) {
    $fh_nav_items[] = ['icon' => '💿', 'label' => 'NTE OST', 'href' => 'media_player.php'];
    $fh_nav_items[] = ['icon' => '❤️', 'label' => 'Mes Favoris', 'href' => 'mes_favoris.php'];
    $fh_nav_items[] = ['icon' => '💬', 'label' => 'Discussion', 'href' => 'forum.php'];
    $fh_nav_items[] = ['icon' => '🔔', 'label' => 'Notifications', 'href' => 'notifications.php', 'badge' => $totalNotifCount];
    $fh_nav_items[] = ['icon' => '💰', 'label' => 'Mon solde', 'href' => 'approvisionnement.php'];
    $fh_nav_items[] = ['icon' => '⚙️', 'label' => 'Paramètres', 'href' => 'parametres.php'];
    // $fh_nav_items[] = ['icon' => '🗄️', 'label' => 'Lore SIO', 'href' => 'archives_sio.php'];
    // affichés que si admin
    if (fh_is_admin($conn)) {
        $fh_nav_items[] = ['icon' => '👥', 'label' => 'Utilisateurs', 'href' => 'admin_users.php'];
        $fh_nav_items[] = ['icon' => '🏪', 'label' => 'Gestion restaurants', 'href' => 'admin_restaurants.php'];
        $fh_nav_items[] = ['icon' => '📩', 'label' => 'Messages', 'href' => 'admin_messages.php'];
        $fh_nav_items[] = ['icon' => '🎟️', 'label' => 'Coupons', 'href' => 'admin_coupons.php'];
        $fh_nav_items[] = ['icon' => '📢', 'label' => 'Annonces', 'href' => 'admin_annonces.php'];
        $fh_nav_items[] = ['icon' => '🛠️', 'label' => 'Maintenance', 'href' => 'admin_maintenance.php'];
    }

    // $fh_nav_items[] = ['icon' => '⚔️', 'label' => 'Smash en direct', 'href' => 'stream_smash.php'];
    $fh_nav_items[] = ['icon' => '📧', 'label' => 'Contact', 'href' => 'contact_admin.php'];
    $fh_nav_items[] = ['icon' => '🧭', 'label' => 'À propos', 'href' => 'apropos.php'];
    $fh_nav_items[] = ['icon' => '✒️', 'label' => 'Conditions de Service', 'href' => 'tos.php'];
} else {
    $fh_nav_items[] = ['icon' => '🧭', 'label' => 'À propos', 'href' => 'apropos.php'];
    $fh_nav_items[] = ['icon' => '✒️', 'label' => 'Conditions de Service', 'href' => 'tos.php'];
}

// Bouton spécial (déconnexion / retour), traité à part dans la grille (coin bas-gauche)
$fh_nav_logout = isset($_SESSION['user_id'])
    ? ['icon' => '🚪', 'label' => 'Déconnexion', 'href' => 'logout.php']
    : ['icon' => '⬅️', 'label' => 'Retour', 'href' => 'index.php'];
?>

<!-- ── Zoom d'affichage global (site entier) ── -->
<style>
:root { --fh-zoom: <?= (int)$fh_zoom ?>%; }
html { zoom: var(--fh-zoom); }
</style>

<?php if ($fh_sidebar_style !== 'grille'): ?>
<div id="sidebar" class="sidebar no-transition">
  <a class="brand-404" href="/home.php"><span>FoodHub</span></a> 
  <br>
  <a href="home.php">🏠 Accueil</a>
  <?php if (isset($_SESSION['type_compte']) && $_SESSION['type_compte'] === 'proprietaire'): ?>
    <a href="profile_proprio.php">👤 Profil</a>
  <?php elseif (isset($_SESSION['type_compte']) && $_SESSION['type_compte'] === 'client'): ?>
    <a href="profile.php">👤 Profil</a>
  <?php endif; ?>
  <a href="restaurants.php">🍽️ Restaurants</a>
  <a href="panier.php" class="notif-link" id="panier-link">
    🛒 Panier
    <?php if ($panierCount > 0): ?>
        <span class="notif-badge panier-badge-dynamic" id="panier-badge"><?php if($panierCount < 10) { echo $panierCount; } else { echo "9+"; }?></span>
    <?php else: ?>
        <span class="notif-badge panier-badge-dynamic" id="panier-badge" style="display:none;">0</span>
    <?php endif; ?>
  </a>
  <a href="suivi_commande.php" class="sidebar-link">📦 Suivi des commandes</a>
  
    <?php if(!isset($_SESSION['user_id'])): ?>
    
    <a href="contact_admin.php">📧 Contact</a>
    <?php endif; ?>
    
  <?php if (isset($_SESSION['user_id'])): ?>
    <a id="nte" href="media_player.php">💿 NTE OST</a>
    <a href="mes_favoris.php">❤️ Mes Favoris</a>
    <a href="forum.php" class="notif-link">
        💬 Discussion
    </a>
    <a href="notifications.php" class="notif-link">
      🔔 Notifications
      <?php if ($totalNotifCount > 0): ?>
        <span class="notif-badge"><?= (int)$totalNotifCount ?></span>
      <?php endif; ?>
    </a>
    <a href="approvisionnement.php" class="sidebar-link-solde">💰 Mon solde</a>
    <a href="parametres.php">⚙️ Paramètres</a>
    
  <?php if (isset($_SESSION['user_id']) && isset($conn) && fh_is_admin($conn)): ?>
    <a href="admin_users.php">👥 Utilisateurs</a>
    <a href="admin_restaurants.php">🏪 Gestion restaurants</a>
    <a href="admin_messages.php">📩 Messages</a>
    <a href="admin_coupons.php">🎟️ Coupons</a>
    <a href="admin_annonces.php">📢 Annonces</a>
    <a href="admin_maintenance.php">🛠️ Maintenance</a>
  <?php endif; ?>
    <!-- <a href="archives_sio.php">🗄️ Lore SIO</a> -->
    <!-- <a id="smash" href="stream_smash.php">⚔️ Smash en direct</a> -->
    <a href="contact_admin.php">📧 Contact</a>
    <a href="apropos.php">🧭 À propos</a>
  <?php if (isset($_SESSION['user_id'])): ?>
    <a href="tos.php" style="margin-bottom: 35px;">✒️ Conditions de Service</a>
  <?php endif; ?>
    <a href="logout.php" class="logout">🚪 Déconnexion</a>
  <?php endif; ?>
    <?php if (!isset($_SESSION['user_id'])): ?>
      <a href="apropos.php">🧭 À propos</a>
      <a href="tos.php" style="margin-bottom: 35px;">✒️ Conditions de Service</a>
      <a href="index.php" class="logout"> ← Retour</a>
    <?php endif; ?>
</div>
<?php else: ?>
<!-- ── Mode grille d'icônes ── -->
<div id="grid-menu-overlay" class="grid-menu-overlay">
  <a class="brand-404 grid-menu-brand" href="/home.php"><span>FoodHub</span></a>
  <div class="grid-menu-panel">
    <?php foreach ($fh_nav_items as $fh_nav_i => $item): ?>
      <a href="<?= htmlspecialchars($item['href']) ?>" class="grid-menu-btn" style="--i: <?= (int)$fh_nav_i ?>;" data-tooltip="<?= htmlspecialchars($item['label']) ?>">
        <span class="grid-menu-icon"><?= $item['icon'] ?></span>
        <?php if (!empty($item['badge'])): ?>
          <span class="grid-menu-badge<?= isset($item['badge_class']) ? ' ' . $item['badge_class'] : '' ?>">
            <?= $item['badge'] > 9 ? '9+' : (int)$item['badge'] ?>
          </span>
        <?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>
  <a href="<?= htmlspecialchars($fh_nav_logout['href']) ?>" class="grid-menu-logout" style="--i: <?= count($fh_nav_items) ?>;" data-tooltip="<?= htmlspecialchars($fh_nav_logout['label']) ?>">
    <span class="grid-menu-icon"><?= $fh_nav_logout['icon'] ?></span>
  </a>
</div>
<?php endif; ?>

<button id="toggleSidebar" class="menu-btn">
    ☰
    <?php if(isset($totalNotifCount) && $totalNotifCount > 0): ?>
        <span class="menu-badge"><?= $totalNotifCount ?></span>
    <?php endif; ?>
</button>

<?php include 'vanta_freeze.php'; ?>
<!-- Champ CSRF global (caché) pour que le JS puisse le récupérer via document.querySelector -->
<div style="display:none;" id="fh-global-csrf"><?= fh_csrf_field() ?></div>

<style>
:root {
  --accent:      #ff6b6b;
  --accent2:     #ff8c42;
  --accent-pale: rgba(255, 107, 107, 0.15);
  --glass-bg:    rgba(255, 255, 255, 0.22);
  --glass-hover: rgba(255, 255, 255, 0.30);
  --border:      rgba(255, 255, 255, 0.35);
  --shadow:      0 8px 32px rgba(0, 0, 0, 0.15);
  --text-dark:   #333;
  --text-mid:    #555;
  --text-light:  #888;
}
/* barre */
.sidebar {
  position: fixed;
  top: 0;
  bottom: 0;
  left: -260px;
  width: 240px;
  padding: 25px 20px;
  backdrop-filter: blur(12px);
  background: rgba(190, 190, 190, 0.28);
  border-right: 1px solid rgba(255, 255, 255, 0.2);
  box-shadow: 4px 0 20px rgba(0, 0, 0, 0.15);
  transition: left 0.35s ease;
  z-index: 1000;
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
  overflow-y: auto;
}
.sidebar h2 {
  margin: 0px auto 0 auto;
  color: white;
}
.sidebar.open {
  left: 0;
}

.sidebar a:not(.brand-404) {
  display: block;
  font-family: 'HSR';
  font-weight: 600;
  color: #fff;
  text-decoration: none;
  margin: 12px 0;
  padding: 10px 15px;
  border-radius: 12px;
  transition: all 0.25s ease;
  background: rgba(92, 92, 92, 0.2);
}

.sidebar a:hover:not(.brand-404) {
  background: rgba(255, 107, 107, 0.25);
  color: #fff;
  transform: translateX(4px);
}

.sidebar a.logout {
  margin-top: auto;
  background: rgba(255, 80, 80, 0.2);
}

.sidebar a.logout:hover {
  background: rgba(255, 80, 80, 0.35);
}

.sidebar a.sidebar-link-solde {
  background: rgba(76, 175, 80, 0.25);
  border: 1px solid rgba(76, 175, 80, 0.35);
}

.sidebar a.sidebar-link-solde:hover {
  background: rgba(76, 175, 80, 0.4);
  transform: translateX(4px);
}

/*bouton menu */
.menu-btn {
  position: fixed;
  top: 42px;
  left: 14px;
  transform: translateY(-50%);
  font-size: 1.6rem;
  background: rgba(221, 139, 139, 0.15);
  border: none;
  color: rgba(255, 255, 255, 0.68);
  backdrop-filter: blur(10px);
  border-radius: 12px;
  padding: 8px 12px;
  cursor: pointer;
  z-index: 1100;
  transition: all 0.25s ease;
  box-shadow: 0 6px 18px rgba(0,0,0,0.12);
}

.menu-btn:hover {
  background: rgba(255, 255, 255, 0.25);
  transform: translateY(-50%) scale(1.05);
}

/* badge de notifications */
.notif-link {
  position: relative;
}

.notif-badge {
  position: absolute;
  top: 5px;
  right: 15px;
  background: #ff6b6b;
  color: white;
  border-radius: 50%;
  padding: 2px 6px;
  font-size: 12px;
  font-weight: bold;
}

.menu-badge {
  position: absolute;
  top: -5px;
  right: -5px;
  background: #ff6b6b;
  color: white;
  border-radius: 50%;
  padding: 2px 6px;
  font-size: 12px;
  font-weight: bold;
}

h2{
  font-family: 'HSR';
}

/* scrollbar personnalisée */
.sidebar::-webkit-scrollbar {
  width: 4px;
}

.sidebar::-webkit-scrollbar-track {
  background: rgba(255, 255, 255, 0.1);
  border-radius: 10px;
}

.sidebar::-webkit-scrollbar-thumb {
  background: rgba(247, 246, 246, 0.5);
  border-radius: 10px;
}

.sidebar::-webkit-scrollbar-thumb:hover {
  background: rgba(247, 246, 246, 0.7);
}

.sidebar.no-transition {
  transition: none !important;
}

.brand-404 span {
  font-family: 'HSR';
  background: linear-gradient(135deg, var(--accent), var(--accent2));
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  background-clip: text;
}
.brand-404 {
  font-family: 'HSR';
  background: #fef3ec;
  position: fixed;
  top: 1.4rem;
  left: 2rem;
  font-size: 1.7rem;
  font-weight: 700;
  color: #333;
  text-decoration: none;
  z-index: 100;
  background: var(--glass-bg);
  backdrop-filter: blur(15px);
  padding: 0.6rem 1rem;
  border-radius: 0.8rem;
  border: 1px solid var(--border);
  box-shadow: var(--shadow);
  transition: all 0.3s ease;
  margin-top: -4px;
  margin-left: 60px;
}

.brand-404:hover {
  background: var(--glass-hover);
  transform: translateY(-2px);
}

.sidebar .brand-404 {
  position: static;
  top: auto;
  left: auto;
  display: block;
  width: 70%;
  text-align: center;
}

/* ══════════════════════════════════════════════
   Mode grille d'icônes
   ══════════════════════════════════════════════ */
.grid-menu-overlay {
  position: fixed;
  inset: 0;
  z-index: 5000;
  display: none;
  align-items: center;
  justify-content: center;
  background: rgba(121, 121, 121, 0.35);
  backdrop-filter: blur(11px);
  -webkit-backdrop-filter: blur(11px);
  opacity: 0;
  transition: opacity 0.3s ease;
}

.grid-menu-overlay.open {
  opacity: 1;
}

.grid-menu-panel {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  align-content: center;
  gap: 28px;
  max-width: min(92vw, 820px);
  max-height: 80vh;
  overflow-y: auto;
  overflow-x: hidden;
  padding: 3.1rem 1.5rem 1.5rem;
}

.grid-menu-panel::-webkit-scrollbar { width: 6px; }
.grid-menu-panel::-webkit-scrollbar-track { background: transparent; }
.grid-menu-panel::-webkit-scrollbar-thumb {
  background: rgba(255, 255, 255, 0.4);
  border-radius: 10px;
}

.grid-menu-btn {
  position: relative;
  flex: 0 0 auto;
  width: 98px;
  height: 98px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 20px;
  background: var(--glass-bg);
  box-shadow: 0 16px 24px -18px rgba(0, 0, 0, 0.35);
  text-decoration: none;
  cursor: pointer;
  outline: none;
  border: none;
  transition: background 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease-in-out;
  animation: gridBtnBounce 0.45s cubic-bezier(0.34, 1.56, 0.64, 1) backwards;
  animation-delay: calc(var(--i, 0) * 45ms);
}

.grid-menu-btn:focus,
.grid-menu-btn:focus-visible {
  outline: none;
  border: none;
  box-shadow: none;
}

.grid-menu-btn:hover {
  background: var(--glass-hover);
  transform: translateY(-3px) scale(1.16);
  box-shadow: 0 20px 26px -18px rgba(0, 0, 0, 0.42);
}

.grid-menu-icon {
  font-size: 2.4rem;
  line-height: 1;
  pointer-events: none;
}

.grid-menu-logout .grid-menu-icon {
  font-size: 1.6rem;
}

/* Tooltip au survol (nom de la page) */
.grid-menu-btn::after,
.grid-menu-logout::after {
  content: attr(data-tooltip);
  position: absolute;
  bottom: calc(100% + 8px);
  left: 50%;
  transform: translateX(-50%) translateY(4px);
  background: rgba(30, 30, 30, 0.85);
  color: #fff;
  font-family: 'HSR', sans-serif;
  font-size: 0.72rem;
  font-weight: 600;
  padding: 5px 10px;
  border-radius: 8px;
  white-space: nowrap;
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.2s ease, transform 0.2s ease;
  z-index: 10;
}

.grid-menu-btn:hover::after,
.grid-menu-logout:hover::after {
  opacity: 1;
  transform: translateX(-50%) translateY(0);
}

.grid-menu-badge {
  position: absolute;
  top: -6px;
  right: -6px;
  background: #ff6b6b;
  color: #fff;
  border-radius: 50%;
  min-width: 18px;
  height: 18px;
  padding: 0 4px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 10px;
  font-weight: bold;
  box-shadow: 0 2px 6px rgba(0,0,0,0.25);
}

.grid-menu-close-btn {
  position: fixed;
  top: 24px;
  right: 24px;
  width: 42px;
  height: 42px;
  border-radius: 50%;
  border: none;
  background: var(--glass-bg);
  backdrop-filter: blur(12px);
  color: #fff;
  font-size: 1.1rem;
  cursor: pointer;
  box-shadow: var(--shadow);
  transition: all 0.25s ease;
  animation: gridBtnBounce 0.45s cubic-bezier(0.34, 1.56, 0.64, 1) both;
}

.grid-menu-close-btn:hover {
  background: rgba(255, 107, 107, 0.4);
  transform: scale(1.08) rotate(90deg);
}

.grid-menu-brand {
  zoom: 0.95;
  position: fixed;
  top: 1.4rem;
  margin-left: -10px;
  margin-top: -4px;
  z-index: 5001;
  font-size: 1.4rem;
  background: #ffffff80;
  animation: gridBtnBounce 0.35s cubic-bezier(0.34, 1.56, 0.64, 1) both;
}

.grid-menu-logout {
  position: fixed;
  bottom: 24px;
  left: 28px;
  width: 60px;
  height: 60px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 16px;
  background: rgba(255, 80, 80, 0.25);
  backdrop-filter: blur(15px);
  border: 1px solid rgba(255, 120, 120, 0.4);
  box-shadow: var(--shadow);
  text-decoration: none;
  cursor: pointer;
  transition: transform 0.2s ease, background 0.2s ease;
  animation: gridBtnBounce 0.45s cubic-bezier(0.34, 1.56, 0.64, 1) both;
  animation-delay: calc(var(--i, 0) * 45ms);
}

.grid-menu-logout:hover {
  background: rgba(255, 80, 80, 0.4);
  transform: translateY(-3px) scale(1.06);
}

@keyframes gridBtnBounce {
  0%   { opacity: 0; transform: scale(0.4); }
  60%  { opacity: 1; transform: scale(1.12); }
  100% { opacity: 1; transform: scale(1); }
}

.grid-menu-overlay.closing .grid-menu-btn,
.grid-menu-overlay.closing .grid-menu-logout,
.grid-menu-overlay.closing .grid-menu-close-btn,
.grid-menu-overlay.closing .grid-menu-brand {
  animation: gridBtnOut 0.22s ease forwards;
}

@keyframes gridBtnOut {
  from { opacity: 1; transform: scale(1); }
  to   { opacity: 0; transform: scale(0.5); }
}

@media (max-width: 500px) {
  .grid-menu-panel { gap: 14px; }
  .grid-menu-btn { width: 66px; height: 66px; border-radius: 15px; }
  .grid-menu-logout { width: 54px; height: 54px; border-radius: 14px; }
  .grid-menu-icon { font-size: 1.7rem; }
  .grid-menu-logout .grid-menu-icon { font-size: 1.35rem; }
  .grid-menu-logout { bottom: 20px; left: 20px; }
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
  const sidebarStyle = <?= json_encode($fh_sidebar_style) ?>;
  const toggle = document.getElementById('toggleSidebar');
  if (!toggle) return;

  if (sidebarStyle === 'grille') {
    // ── Mode grille d'icônes ──
    const overlay = document.getElementById('grid-menu-overlay');
    const closeBtn = document.getElementById('grid-menu-close');
    if (!overlay) return;

    let ouvert = false;

    function ouvrirGrille() {
      overlay.classList.remove('closing', 'open');
      // display:none → flex, puis on force un reflow pour que la transition
      // d'opacité (fond flou) ET les animations de scale des boutons (qui ne se
      // rejouent que si l'élément vient d'être (ré)affiché) se déclenchent bien.
      overlay.style.display = 'flex';
      void overlay.offsetWidth;
      overlay.classList.add('open');
      ouvert = true;
    }

    function fermerGrille() {
      if (!ouvert) return;
      overlay.classList.remove('open');
      overlay.classList.add('closing');
      setTimeout(() => {
        overlay.style.display = 'none';
        overlay.classList.remove('closing');
        ouvert = false;
      }, 220);
    }

    toggle.addEventListener('click', function (e) {
      e.stopPropagation();
      ouvert ? fermerGrille() : ouvrirGrille();
    });

    closeBtn?.addEventListener('click', fermerGrille);

    // Fermer en cliquant sur le fond flouté (mais pas sur un bouton)
    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) fermerGrille();
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') fermerGrille();
    });
  } else {
    // ── Mode classique (comportement original) ──
    const sidebar = document.getElementById('sidebar');
    if (!sidebar) return;

    requestAnimationFrame(() => {
      sidebar.classList.remove('no-transition');
    });

    sidebar.classList.remove('open');

    toggle.addEventListener('click', function (e) {
      e.stopPropagation();
      sidebar.classList.toggle('open');
    });

    document.addEventListener('click', function (e) {
      if (!sidebar.contains(e.target) && !toggle.contains(e.target)) {
        sidebar.classList.remove('open');
      }
    });

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') sidebar.classList.remove('open');
    });
  }
});

// Mise à jour temps réel du badge panier (classique + grille)
function updatePanierBadge() {
    fetch('get_panier_count.php')
        .then(r => r.json())
        .then(data => {
            const badges = document.querySelectorAll('.panier-badge-dynamic');
            if (!badges.length) return;
            badges.forEach(badge => {
                if (data.count > 0) {
                    badge.textContent = data.count > 9 ? '9+' : data.count;
                    badge.style.display = '';
                } else {
                    badge.style.display = 'none';
                }
            });
        })
        .catch(() => {}); // silencieux si erreur réseau
}

// Polling toutes les 5 secondes, uniquement quand l'onglet est visible
setInterval(function () {
    if (!document.hidden) updatePanierBadge();
}, 5000);

// Mise à jour immédiate si on revient sur la page (onglet redevenu actif)
document.addEventListener('visibilitychange', () => {
    if (!document.hidden) updatePanierBadge();
});
</script>