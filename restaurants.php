<?php
// restaurants.php
session_start();
require_once 'db/config.php';
$connected = isset($_SESSION['user_id']);
$uid = $connected ? (int)$_SESSION['user_id'] : 0;

// ── Pagination + filtres (owner_id, prix_min/prix_max) ──────────────────────
$per_page = 12;
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$filter_owner = isset($_GET['owner_id']) && $_GET['owner_id'] !== '' ? (int)$_GET['owner_id'] : null;

$filter_prix_min = null;
$filter_prix_max = null;
if (isset($_GET['prix_min']) && $_GET['prix_min'] !== '' && isset($_GET['prix_max']) && $_GET['prix_max'] !== '') {
    $filter_prix_min = (float)$_GET['prix_min'];
    $filter_prix_max = (float)$_GET['prix_max'];
}

$where = ["r.verified = 1"];
$params = [];
if ($filter_owner !== null) {
    $where[] = "r.proprietaire_id = :owner_id";
    $params[':owner_id'] = $filter_owner;
}
$whereSql = implode(' AND ', $where);

$havingParts = [];
if ($filter_prix_min !== null) {
    $havingParts[] = "(prix_moyen IS NOT NULL AND prix_moyen >= :prix_min)";
    $params[':prix_min'] = $filter_prix_min;
}
if ($filter_prix_max !== null) {
    $havingParts[] = "(prix_moyen IS NOT NULL AND prix_moyen < :prix_max)";
    $params[':prix_max'] = $filter_prix_max;
}
$havingSql = $havingParts ? ("HAVING " . implode(' AND ', $havingParts)) : "";

$baseFrom = "
  FROM restaurants r
  LEFT JOIN users u ON r.proprietaire_id = u.user_id
";

// Compte total (pour la pagination), mêmes filtres, sans LIMIT
$countSql = "
  SELECT COUNT(*) FROM (
    SELECT r.restaurant_id,
           (SELECT AVG(pl.prix) FROM plats pl WHERE pl.restaurant_id = r.restaurant_id) AS prix_moyen
    $baseFrom
    WHERE $whereSql
    $havingSql
  ) AS sub
";
$stmtCount = $conn->prepare($countSql);
$stmtCount->execute($params);
$total_restos = (int)$stmtCount->fetchColumn();
$total_pages = max(1, (int)ceil($total_restos / $per_page));
if ($page > $total_pages) $page = $total_pages;
$offset = ($page - 1) * $per_page;

// Liste paginée (pour l'affichage des cards)
$sql = "
  SELECT r.*,
         u.nom_user AS owner_name,
         u.user_id AS owner_id,
         r.ouvert,
         " . ($connected ? "CASE WHEN f.favori_id IS NOT NULL THEN 1 ELSE 0 END" : "0") . " as is_favorite,
         (SELECT AVG(pl.prix) FROM plats pl WHERE pl.restaurant_id = r.restaurant_id) AS prix_moyen
  $baseFrom
  " . ($connected ? "LEFT JOIN favoris f ON r.restaurant_id = f.restaurant_id AND f.user_id = :uid" : "") . "
  WHERE $whereSql
  $havingSql
  ORDER BY u.nom_user, r.nom_restaurant
  LIMIT :limit OFFSET :offset
";
$stmt = $conn->prepare($sql);
if ($connected) $stmt->bindValue(':uid', $uid, PDO::PARAM_INT);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$restaurants = $stmt->fetchAll();

// organiser par propriétaire (uniquement les restos de la page courante)
$grouped_restaurants = [];
foreach ($restaurants as $r) {
    $owner_id = $r['owner_id'] ?? 0;
    $grouped_restaurants[$owner_id][] = $r;
}

// Liste complète (mêmes filtres, SANS pagination) pour les marqueurs de la carte
$mapSql = "
  SELECT r.nom_restaurant, r.adresse, r.categorie, r.latitude, r.longitude,
         (SELECT AVG(pl.prix) FROM plats pl WHERE pl.restaurant_id = r.restaurant_id) AS prix_moyen
  $baseFrom
  WHERE $whereSql
  $havingSql
";
$stmtMap = $conn->prepare($mapSql);
$stmtMap->execute($params);
$map_restaurants = $stmtMap->fetchAll(PDO::FETCH_ASSOC);

// Liste complète des proprios (indépendante de la pagination/filtres actifs)
$stmtOwners = $conn->query("
    SELECT DISTINCT u.user_id, u.nom_user
    FROM restaurants r
    JOIN users u ON r.proprietaire_id = u.user_id
    WHERE r.verified = 1
    ORDER BY u.nom_user
");
$all_owners = $stmtOwners->fetchAll(PDO::FETCH_ASSOC);

// Clé du range de prix actif (pour marquer l'option <select> sélectionnée)
$current_prix_key = ($filter_prix_min !== null && $filter_prix_max !== null)
    ? ((int)$filter_prix_min) . '-' . ((int)$filter_prix_max)
    : 'all';

/**
 * Construit une URL vers restaurants.php en conservant les filtres GET actifs,
 * avec possibilité de surcharger/retirer certains paramètres.
 * Passer null en valeur retire le paramètre de l'URL.
 */
function fh_filter_url(array $overrides = []): string {
    $params = $_GET;
    unset($params['ajax']); // jamais propagé dans les liens générés
    foreach ($overrides as $k => $v) {
        if ($v === null) {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    foreach ($params as $k => $v) {
        if ($v === '') unset($params[$k]);
    }
    $qs = http_build_query($params);
    return 'restaurants.php' . ($qs !== '' ? '?' . $qs : '');
}

/**
 * Calcule la liste des numéros de page à afficher, avec "…" pour les trous
 * (ex: 1 … 4 5 [6] 7 8 … 24).
 */
function fh_pagination_range(int $page, int $total_pages, int $delta = 2): array {
    $range = [];
    for ($i = 1; $i <= $total_pages; $i++) {
        if ($i === 1 || $i === $total_pages || ($i >= $page - $delta && $i <= $page + $delta)) {
            $range[] = $i;
        } elseif (end($range) !== '...') {
            $range[] = '...';
        }
    }
    return $range;
}

/**
 * Affiche le contenu de la liste des restaurants (sections par proprio + pagination).
 * Utilisée à la fois pour le rendu initial de la page ET pour la réponse AJAX,
 * afin de ne jamais dupliquer la logique d'affichage.
 */
function fh_render_resto_list(array $grouped_restaurants, bool $connected, int $page, int $total_pages, int $total_restos): void {
    if (empty($grouped_restaurants)) {
        echo '<div class="filter-no-results visible">Aucun restaurant ne correspond à ces filtres.</div>';
    }

    foreach ($grouped_restaurants as $owner_id => $restos):
        ?>
        <div class="owner-section">
          <div class="owner-title"><?= htmlspecialchars($restos[0]['owner_name'] ?? 'Indépendant') ?></div>
          <div class="resto-list">
            <?php foreach ($restos as $r):
              $is_ferme = !($r['ouvert'] ?? 1);
              $is_owner = $connected && (int)$_SESSION['user_id'] === (int)$r['owner_id'];
              ?>
              <div class="resto-card <?= $is_ferme ? 'resto-ferme' : '' ?>"
                   id="resto-<?= (int)$r['restaurant_id'] ?>"
                   data-prix-moyen="<?= $r['prix_moyen'] !== null ? htmlspecialchars(number_format((float)$r['prix_moyen'], 2, '.', '')) : '' ?>">
                <?php if ($is_ferme): ?>
                  <div class="overlay-controls">
                    <span class="overlay-ferme-text">🚫 Fermé</span>
                    <?php if ($is_owner): ?>
                      <a class="btn btn-modifier-ferme" href="vendor_edit_restaurant.php?restaurant_id=<?= (int)$r['restaurant_id'] ?>">Modifier</a>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>

                <div class="card-content <?= $is_ferme ? 'card-dimmed' : '' ?>">
                  <div style="display: flex; justify-content: space-between; align-items: flex-start;">
                    <h3><?= htmlspecialchars($r['nom_restaurant']) ?></h3>
                      <?php if ($connected): ?>
                        <button class="btn-favorite <?= $r['is_favorite'] ? 'active' : '' ?>"
                          data-restaurant-id="<?= $r['restaurant_id'] ?>"
                          title="<?= $r['is_favorite'] ? 'Retirer des favoris' : 'Ajouter aux favoris' ?>">
                        <span class="favorite-icon"><?= $r['is_favorite'] ? '❤️' : '🤍' ?></span>
                      </button>
                    <?php endif; ?>
                  </div>
                  <p><?= htmlspecialchars($r['adresse']) ?></p>
                  <p><strong><?= htmlspecialchars($r['categorie']) ?></strong></p>
                  <p><?= htmlspecialchars(substr($r['description_resto'], 0, 80)) ?>...</p>
                  <?php if (!$is_ferme): ?>
                    <a class="btn" href="menu.php?restaurant_id=<?= (int)$r['restaurant_id'] ?>">Voir le menu</a>
                    <?php if ($is_owner): ?>
                      <a class="btn" href="vendor_edit_restaurant.php?restaurant_id=<?= (int)$r['restaurant_id'] ?>">Modifier</a>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>

                <?php if ($is_ferme): ?>
                  <div class="overlay-ferme"></div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php
    endforeach;

    if ($total_pages > 1):
        ?>
        <nav class="resto-pager" aria-label="Pagination des restaurants">
          <a href="<?= htmlspecialchars(fh_filter_url(['page' => max(1, $page - 1)])) ?>"
             class="resto-pager-arrow <?= $page <= 1 ? 'disabled' : '' ?>"
             aria-label="Page précédente" <?= $page <= 1 ? 'aria-disabled="true"' : '' ?>>‹</a>

          <?php foreach (fh_pagination_range($page, $total_pages) as $item): ?>
            <?php if ($item === '...'): ?>
              <span class="resto-pager-ellipsis">…</span>
            <?php else: ?>
              <a href="<?= htmlspecialchars(fh_filter_url(['page' => $item])) ?>"
                 class="resto-pager-num <?= $item === $page ? 'active' : '' ?>"><?= $item ?></a>
            <?php endif; ?>
          <?php endforeach; ?>

          <a href="<?= htmlspecialchars(fh_filter_url(['page' => min($total_pages, $page + 1)])) ?>"
             class="resto-pager-arrow <?= $page >= $total_pages ? 'disabled' : '' ?>"
             aria-label="Page suivante" <?= $page >= $total_pages ? 'aria-disabled="true"' : '' ?>>›</a>
        </nav>
        <p class="resto-pager-info"><?= $total_restos ?> restaurant<?= $total_restos > 1 ? 's' : '' ?> trouvé<?= $total_restos > 1 ? 's' : '' ?></p>
        <?php
    endif;
}

// ── Endpoint AJAX : renvoie uniquement le HTML de la liste + les données pour la carte ──
if (isset($_GET['ajax']) && $_GET['ajax'] === 'list') {
    header('Content-Type: application/json; charset=utf-8');
    ob_start();
    fh_render_resto_list($grouped_restaurants, $connected, $page, $total_pages, $total_restos);
    $html = ob_get_clean();

    echo json_encode([
        'success'         => true,
        'html'            => $html,
        'map_restaurants' => $map_restaurants,
        'page'            => $page,
        'total_pages'     => $total_pages,
        'total'           => $total_restos,
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
  <meta charset="utf-8">
  <title>Restaurants - FoodHub</title>
  <audio autoplay> <source src="https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/00259 - WAV_259_GUESS_BANK_MEN.wav" type="audio/wav"> </audio>
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="restaurants.css">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />

  <?php include 'sidebar.php'; ?>
  <?php include "slider_son.php"; ?>
<audio id="player"></audio>
<div id="music-controls">
  <button id="prev-track" class="music-btn" title="Piste précédente">⏮️</button>
  <button id="next-track" class="music-btn" title="Piste suivante">⏭️</button>
</div>

  <style>
  #map {
  height: 450px;
  width: 100%;
  margin-bottom: 2rem;
  border-radius: 15px;
  position: relative;
  z-index: -10000000000;
  }

  #volume-slider {
    background: linear-gradient(135deg, #935cf2ff, #b88effff);
  }
  #volume-button {
    background: linear-gradient(135deg, #935cf2ff, #b88effff);
    }
  
  #music-controls {
    position: fixed;
  top: 82.5px;
  right: 90px;
  z-index: 99998;
  background: rgba(255, 255, 255, 0.15);
  backdrop-filter: blur(15px);
  padding: 0.4rem 0.4rem;
  border-radius: 1rem;
  display: flex;
  align-items: center;
  gap: 10px;
  box-shadow: 0 6px 18px rgba(0,0,0,0.18);
  animation: fadeIn 0.4s ease forwards;
}

  .music-btn {
  display: flex;
  justify-content: center;
  align-items: center;
  width: 10px;
  height: 20px;
  font-size: 0.7rem;
  background: linear-gradient(135deg, #935cf2ff, #b88effff);
  border: none;
  border-radius: 10px;
  cursor: pointer;
  transition: all 0.3s ease;
  box-shadow: 0 4px 12px rgba(0,0,0,0.15);
}

  .music-btn:hover {
  background: linear-gradient(135deg, #935cf2ff, #b88effff);
  transform: scale(1.10);
  box-shadow: 0 6px 18px rgba(0,0,0,0.25);
}

  @keyframes fadeIn {
  from { opacity: 0; transform: translateY(-10px); }
  to { opacity: 1; transform: translateY(0); }
}
</style>

</head>
<body>
  <main class="container">
    <h1>Restaurants</h1>

    <!-- carte -->
    <div id="map" style="z-index:-100;"></div>

    <!-- ══════════════════════════════════════════════
         Panneau de filtres (recherche AJAX / prix / proprio)
         Recherche = AJAX (search_restaurants.php), inchangée.
         Prix + Proprio = AJAX (recharge uniquement #resto-list-wrapper + la carte)
         ══════════════════════════════════════════════ -->
    <div class="filter-wrapper">
      <h3 class="filter-title">Rechercher & filtrer</h3>

      <div class="filter-search-box">
        <input type="text" id="resto-search-input" class="filter-search-input"
               placeholder="🔎 Restaurant, plat, catégorie..." autocomplete="off">
      </div>

      <div class="filter-subtitle">💶 Prix moyen</div>
      <select id="filter-prix" class="filter-select">
        <option value="<?= htmlspecialchars(fh_filter_url(['prix_min' => null, 'prix_max' => null, 'page' => null])) ?>"
          <?= $current_prix_key === 'all' ? 'selected' : '' ?>>Tous les prix</option>
        <option value="<?= htmlspecialchars(fh_filter_url(['prix_min' => 0, 'prix_max' => 10, 'page' => null])) ?>"
          <?= $current_prix_key === '0-10' ? 'selected' : '' ?>>Moins de 10 €</option>
        <option value="<?= htmlspecialchars(fh_filter_url(['prix_min' => 10, 'prix_max' => 20, 'page' => null])) ?>"
          <?= $current_prix_key === '10-20' ? 'selected' : '' ?>>10 € - 20 €</option>
        <option value="<?= htmlspecialchars(fh_filter_url(['prix_min' => 20, 'prix_max' => 30, 'page' => null])) ?>"
          <?= $current_prix_key === '20-30' ? 'selected' : '' ?>>20 € - 30 €</option>
        <option value="<?= htmlspecialchars(fh_filter_url(['prix_min' => 30, 'prix_max' => 999999, 'page' => null])) ?>"
          <?= $current_prix_key === '30-999999' ? 'selected' : '' ?>>30 € et plus</option>
      </select>

      <div class="filter-subtitle">🏪 Propriétaire</div>
      <div class="filter-owner-scroll">
        <div class="filter-owner-buttons">
          <a href="<?= htmlspecialchars(fh_filter_url(['owner_id' => null, 'page' => null])) ?>"
             class="filter-btn <?= $filter_owner === null ? 'active' : '' ?>">Tous</a>
          <?php foreach ($all_owners as $owner): ?>
            <a href="<?= htmlspecialchars(fh_filter_url(['owner_id' => $owner['user_id'], 'page' => null])) ?>"
               class="filter-btn <?= $filter_owner === (int)$owner['user_id'] ? 'active' : '' ?>">
              <?= htmlspecialchars($owner['nom_user']) ?>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <div id="resto-list-wrapper">
      <?php fh_render_resto_list($grouped_restaurants, $connected, $page, $total_pages, $total_restos); ?>
    </div>

  <p><a class="back-link" href="<?= $connected ? 'home.php' : 'index.php' ?>">⬅ Retour</a></p>
</main>

  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script>
    // Marqueurs de la carte : liste COMPLÈTE (filtres owner/prix appliqués, mais pas la pagination)
    const initialRestos = <?= json_encode($map_restaurants, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?>;
    let center = [48.8566, 2.3522];
    if (initialRestos.length > 0 && initialRestos[0].latitude && initialRestos[0].longitude) {
      center = [parseFloat(initialRestos[0].latitude), parseFloat(initialRestos[0].longitude)];
    }
    const map = L.map('map').setView(center, 13);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap contributors' }).addTo(map);

    // Groupe de marqueurs dédié : permet de tout effacer/re-remplir facilement
    // quand les filtres changent en AJAX, sans recréer la carte.
    const restoMarkersLayer = L.layerGroup().addTo(map);

    function escapeHtml(str) {
      if (!str) return '';
      return String(str).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#39;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }

    function renderRestoMarkers(restos) {
      restoMarkersLayer.clearLayers();
      restos.forEach(r => {
        const lat = parseFloat(r.latitude);
        const lng = parseFloat(r.longitude);
        if (!isNaN(lat) && !isNaN(lng)) {
          const marker = L.marker([lat, lng]);
          const popup = `<strong>${escapeHtml(r.nom_restaurant)}</strong><br>${escapeHtml(r.adresse)}<br><em>${escapeHtml(r.categorie || '')}</em>`;
          marker.bindPopup(popup);
          marker.addTo(restoMarkersLayer);
        }
      });
    }

    renderRestoMarkers(initialRestos);

    // Exposée pour le script de pagination/filtres AJAX ci-dessous
    window.__updateRestoMarkers = renderRestoMarkers;
</script>

<script src="assets/three.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/vanta/dist/vanta.fog.min.js"></script>
<script>
  window.vantaEffect = VANTA.FOG({
    el: "body",
    mouseControls: true,
    touchControls: true,
    gyroControls: true,
    minHeight: 890.00,      
    minWidth: 500.00,
    highlightColor: 0xb4a7d6,
    midtoneColor: 0x9e8fcb,
    lowlightColor: 0x8e7cc3,
    baseColor: 0xffffff,
    blurFactor: 0.5,
    speed: 1.8,
    zoom: 2
  })
</script>

<!-- Recherche AJAX (restaurants / plats / catégories) — indépendante de la pagination/filtres prix/proprio -->
<script>
document.addEventListener("DOMContentLoaded", () => {
  const searchBox = document.querySelector(".filter-search-box");
  const searchInput = document.getElementById("resto-search-input");

  const searchResults = document.createElement("div");
  searchResults.id = "resto-search-results";
  searchResults.className = "filter-search-results";
  document.body.appendChild(searchResults);

  function positionSearchResults() {
    if (!searchInput) return;
    const rect = searchInput.getBoundingClientRect();
    searchResults.style.top   = (rect.bottom + 4) + "px";
    searchResults.style.left  = rect.left + "px";
    searchResults.style.width = rect.width + "px";
  }

  function escapeHtmlJs(str) {
    if (!str) return '';
    return String(str).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#39;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
  }

  function renderSearchResults(results) {
    if (results.length === 0) {
      searchResults.innerHTML = `<div class="search-result-empty">Aucun résultat</div>`;
    } else {
      searchResults.innerHTML = results.map(r => `
        <a href="${r.url}" class="search-result-item">
          <span class="search-result-icon">${r.type === 'plat' ? '🍽️' : '🏪'}</span>
          <span class="search-result-text">
            <span class="search-result-label">${escapeHtmlJs(r.label)}</span>
            <span class="search-result-sublabel">${escapeHtmlJs(r.sublabel)}</span>
          </span>
        </a>
      `).join("");
    }
    positionSearchResults();
    searchResults.classList.add("open");
  }

  let searchTimer = null;
  searchInput?.addEventListener("input", () => {
    const q = searchInput.value.trim();
    clearTimeout(searchTimer);

    if (q.length < 2) {
      searchResults.classList.remove("open");
      searchResults.innerHTML = "";
      return;
    }

    searchTimer = setTimeout(async () => {
      try {
        const resp = await fetch("search_restaurants.php?q=" + encodeURIComponent(q));
        const data = await resp.json();
        renderSearchResults(data.results || []);
      } catch (err) {
        console.error(err);
      }
    }, 300);
  });

  window.addEventListener("resize", positionSearchResults);

  document.addEventListener("click", (e) => {
    if (searchBox && !searchBox.contains(e.target) && !searchResults.contains(e.target)) {
      searchResults.classList.remove("open");
    }
  });
});
</script>

<!-- Pagination + filtres prix/proprio en AJAX -->
<script>
document.addEventListener("DOMContentLoaded", () => {
  const listWrapper = document.getElementById('resto-list-wrapper');
  const prixSelect = document.getElementById('filter-prix');
  const ownerButtonsBox = document.querySelector('.filter-owner-buttons');

  // ── Skeleton loaders : remplace l'ancien fade à opacité 0.35 ──
  function buildSkeletonCard() {
    return `
      <div class="skeleton-card">
        <div class="skeleton-line skeleton-title"></div>
        <div class="skeleton-line skeleton-short"></div>
        <div class="skeleton-line"></div>
        <div class="skeleton-line skeleton-short"></div>
        <div class="skeleton-line skeleton-btn"></div>
      </div>
    `;
  }

  function buildSkeletonHTML(groups = 2, cardsPerGroup = 3) {
    let html = '';
    for (let g = 0; g < groups; g++) {
      html += '<div class="skeleton-group">';
      html += '<div class="skeleton-owner-title"></div>';
      html += '<div class="skeleton-resto-list">';
      for (let c = 0; c < cardsPerGroup; c++) html += buildSkeletonCard();
      html += '</div></div>';
    }
    return html;
  }

  function showSkeleton() {
    if (!listWrapper) return;
    // Verrouiller la hauteur actuelle AVANT de remplacer le contenu : le skeleton
    // (2 groupes × 3 cartes fixes) est presque toujours plus court que la vraie
    // liste. Sans ce verrou, la page s'effondre puis se redéploie d'un coup au
    // retour des données → flash brutal vers le haut de page pendant le chargement.
    listWrapper.style.minHeight = listWrapper.offsetHeight + 'px';
    listWrapper.style.opacity = '1';
    listWrapper.style.pointerEvents = 'none';
    listWrapper.innerHTML = buildSkeletonHTML();
  }

  async function loadRestaurants(url, { pushState = true } = {}) {
    if (!listWrapper) { location.href = url; return; }
    const previousHTML = listWrapper.innerHTML;
    showSkeleton();
    try {
      const sep = url.includes('?') ? '&' : '?';
      const resp = await fetch(url + sep + 'ajax=list');
      if (!resp.ok) throw new Error('HTTP ' + resp.status);
      const data = await resp.json();
      if (!data.success) throw new Error('Réponse invalide');

      listWrapper.innerHTML = data.html;
      listWrapper.style.pointerEvents = 'auto';
      listWrapper.style.minHeight = '';
      if (typeof window.__updateRestoMarkers === 'function') {
        window.__updateRestoMarkers(data.map_restaurants || []);
      }

      if (pushState) {
        history.pushState({ restoAjax: true }, '', url);
      }

      listWrapper.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (err) {
      console.error('Erreur chargement restaurants (AJAX):', err);
      // Fallback robuste : navigation classique si l'AJAX échoue
      listWrapper.innerHTML = previousHTML;
      listWrapper.style.pointerEvents = 'auto';
      listWrapper.style.minHeight = '';
      location.href = url;
    }
  }

  // Clics sur les numéros de page / flèches (délégation : le contenu est
  // régénéré à chaque réponse AJAX, donc les listeners directs seraient perdus)
  document.addEventListener('click', (e) => {
    const link = e.target.closest('.resto-pager-num, .resto-pager-arrow');
    if (!link || link.classList.contains('disabled')) return;
    e.preventDefault();
    loadRestaurants(link.getAttribute('href'));
  });

  // Clics sur les boutons "Propriétaire" — état actif mis à jour immédiatement
  // côté client (on sait déjà lequel a été cliqué, pas besoin d'attendre le serveur)
  if (ownerButtonsBox) {
    ownerButtonsBox.addEventListener('click', (e) => {
      const link = e.target.closest('a.filter-btn');
      if (!link) return;
      e.preventDefault();
      ownerButtonsBox.querySelectorAll('.filter-btn').forEach(b => b.classList.remove('active'));
      link.classList.add('active');
      loadRestaurants(link.getAttribute('href'));
    });
  }

  // Changement du filtre prix
  if (prixSelect) {
    prixSelect.addEventListener('change', () => {
      if (prixSelect.value) loadRestaurants(prixSelect.value);
    });
  }

  // Navigation arrière/avant du navigateur : l'URL a été tenue à jour à chaque
  // étape AJAX, un simple rechargement suffit à resynchroniser l'affichage.
  window.addEventListener('popstate', () => location.reload());
});
</script>

<!-- sons hover et click sur les boutons de filtre -->
<script>
document.addEventListener("DOMContentLoaded", () => {
  const hoverSound = new Audio('https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/00240 - WAV_240_GUESS_BANK_MEN.wav');
  const clickSound = new Audio('https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/00254 - WAV_254_GUESS_BANK_MEN.wav');

  function attachHoverSound(buttons) {
    buttons.forEach(btn => {
      if (btn.classList.contains('filter-btn') || btn.classList.contains('resto-pager-num') || btn.classList.contains('resto-pager-arrow')) {
        btn.addEventListener('mouseenter', () => {
          hoverSound.currentTime = 0;
          const sfxFactor = window.fhGetSfxVolumeFactor ? window.fhGetSfxVolumeFactor() : 1;
          hoverSound.volume = 0.6 * sfxFactor;
          hoverSound.play().catch(() => {});
        });
      }
    });
  }

  function attachClickSoundToFilters(buttons) {
    buttons.forEach(btn => {
      if (btn.classList.contains('filter-btn') || btn.classList.contains('resto-pager-num') || btn.classList.contains('resto-pager-arrow')) {
        btn.addEventListener('click', () => {
          clickSound.currentTime = 0;
          clickSound.volume = window.fhGetSfxVolumeFactor ? window.fhGetSfxVolumeFactor() : 1;
          clickSound.play().catch(() => {});
        });
      }
    });
  }

  const selector = 'button, .btn, .filter-btn, .resto-pager-num, .resto-pager-arrow';
  const allButtons = document.querySelectorAll(selector);
  attachHoverSound(allButtons);
  attachClickSoundToFilters(allButtons);

  //surveille les nouveaux boutons ajoutés dynamiquement (pagination régénérée en AJAX incluse)
  const observer = new MutationObserver(mutations => {
    mutations.forEach(mutation => {
      mutation.addedNodes.forEach(node => {
        if (node.nodeType === 1) {
          if (node.matches(selector)) {
            attachHoverSound([node]);
            attachClickSoundToFilters([node]);
          } else if (node.querySelectorAll) {
            const newBtns = node.querySelectorAll(selector);
            if (newBtns.length > 0) {
              attachHoverSound(newBtns);
              attachClickSoundToFilters(newBtns);
            }
          }
        }
      });
    });
  });

  observer.observe(document.body, { childList: true, subtree: true });
});
</script>

<audio id="player" autoplay></audio>
<!-- musique -->
<script>
window.addEventListener('load', function() {
  const playlist = [
  "https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/June 2015 - Nintendo eShop Music.mp3",
  "https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/September 2015 Nintendo eShop Music.mp3",
  "https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/23. May 2019 (3DS & Wii U).mp3",
  "https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/nte_gw_bgm_20250514.mp3",
  "https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/08. June 2011 (3DS).mp3",
];

  const trackNames = [
    "",
    "",
    "",
    "",
    "",
    ""
  ];

  let current = 0;
  const player = document.getElementById("player");
  const trackNameEl = document.getElementById("track-name");
  const nextBtn = document.getElementById("next-track");
  const prevBtn = document.getElementById("prev-track");

  if (!player || !nextBtn || !prevBtn) {
    console.error('❌ Éléments manquants');
    return;
  }

  function playTrack() {
    player.src = playlist[current];
    player.load();
    
    if (trackNameEl) {
      trackNameEl.textContent = trackNames[current];
    }
    
    player.play().catch(err => {
      console.log('En attente interaction utilisateur');
    });
  }

  // btn suivant
  nextBtn.onclick = function() {
    current = (current + 1) % playlist.length;
    playTrack();
  };

  // btnouton précédent
  prevBtn.onclick = function() {
    current = (current - 1 + playlist.length) % playlist.length;
    playTrack();
  };

  // Piste terminée = suivante
  player.onended = function() {
    current = (current + 1) % playlist.length;
    playTrack();
  };
  
  // Mélanger la playlist aléatoirement à chaque chargement de page (Fisher-Yates)
  for (let i = playlist.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1));
    [playlist[i], playlist[j]]     = [playlist[j], playlist[i]];
    [trackNames[i], trackNames[j]] = [trackNames[j], trackNames[i]];
  }
  
  // jouer la piste
  playTrack();
});
// Relancer la musique si on revient via les flèches du navigateur
window.addEventListener('pageshow', function(event) {
    if (event.persisted) {
        playTrack();
    }
});
</script>
<!-- gestion des favoris (délégation sur le body, car les cards sont régénérées en AJAX) -->
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.body.addEventListener('click', async (e) => {
        const btn = e.target.closest('.btn-favorite');
        if (!btn) return;

        e.preventDefault();
        e.stopPropagation();

        const restaurantId = btn.dataset.restaurantId;

        try {
            const csrfEl = document.querySelector('input[name="csrf_token"]');
            const csrfVal = csrfEl ? encodeURIComponent(csrfEl.value) : '';
            const bodyStr = `restaurant_id=${encodeURIComponent(restaurantId)}` + (csrfVal ? `&csrf_token=${csrfVal}` : '');
            const response = await fetch('toggle_favori.php', {
              method: 'POST',
              headers: {'Content-Type': 'application/x-www-form-urlencoded'},
              body: bodyStr
            });

            const data = await response.json();

            if (data.success) {
                btn.classList.toggle('active');
                const icon = btn.querySelector('.favorite-icon');
                icon.textContent = data.is_favorite ? '❤️' : '🤍';
                btn.title = data.is_favorite ? 'Retirer des favoris' : 'Ajouter aux favoris';

                // Animation
                btn.style.transform = 'scale(1.3)';
                setTimeout(() => btn.style.transform = 'scale(1)', 200);

                // Message flash
                showMessage(
                    data.is_favorite ? '❤️ Ajouté aux favoris !' : '💔 Retiré des favoris',
                    'success'
                );
            } else if (data.error === 'not_logged') {
                alert('Connecte-toi pour ajouter des favoris !');
            }
        } catch (err) {
            console.error(err);
            showMessage('❌ Erreur de connexion', 'error');
        }
    });
});

function showMessage(text, type = 'success') {
    const oldMsg = document.querySelector('.flash-message');
    if (oldMsg) oldMsg.remove();
    
    const msg = document.createElement('div');
    msg.className = `flash-message ${type}`;
    msg.textContent = text;
    document.body.appendChild(msg);
    
    setTimeout(() => {
        msg.classList.add('hide');
        setTimeout(() => msg.remove(), 400);
    }, 3000);
}
</script>
</body>
</html>
