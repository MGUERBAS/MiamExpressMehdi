<?php
// menu.php
session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
require_once 'db/config.php';
require_once 'csrf_helper.php';
require_once 'auth_helper.php';
require_once 'musiques_menu_helper.php';
require_once __DIR__ . '/moderation_helper.php';

if (!isset($_GET['restaurant_id'])) {
    abort_404('restaurant');
}
$restaurant_id = (int)$_GET['restaurant_id'];
$uid = (int)($_SESSION['user_id'] ?? 0);

// restaurant + owner
$stmt = $conn->prepare("
  SELECT r.*, u.nom_user AS owner_name, u.user_id AS owner_id, adresse AS adresse_resto, categorie AS categorie
  FROM restaurants r
  LEFT JOIN users u ON r.proprietaire_id = u.user_id
  WHERE r.restaurant_id = ?
");
$stmt->execute([$restaurant_id]);
$restaurant = $stmt->fetch();

if (!$restaurant || !$restaurant['verified']) {
    abort_404('restaurant');
}

// instanciation d'autres var
$musique_resto_url = fh_resoudre_musique_menu($restaurant['musique_menu'] ?? null);
$musique_menu_defaut = 'https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/July 2014 Nintendo eShop Music.mp3';

$couleur_vanta_resto = $restaurant['couleur_vanta'] ?? '#dba1b2';
if (!preg_match('/^#[0-9a-fA-F]{6}$/', $couleur_vanta_resto)) {
    $couleur_vanta_resto = '#dba1b2';
}
$couleur_vanta_resto_js = '0x' . substr($couleur_vanta_resto, 1);

// plats avec type_plat
$stmt = $conn->prepare("SELECT * FROM plats WHERE restaurant_id = ? ORDER BY nom_plat");
$stmt->execute([$restaurant_id]);
$plats = $stmt->fetchAll();

// Grouper les plats par type
$plats_par_type = [];
foreach ($plats as $p) {
    $type = $p['type_plat'] ?? 'plat';
    if (!isset($plats_par_type[$type])) {
        $plats_par_type[$type] = [];
    }
    $plats_par_type[$type][] = $p;
}

// avis & moyenne
$stmt = $conn->prepare("SELECT AVG(note) AS avg_note, COUNT(*) AS cnt FROM avis WHERE restaurant_id = ?");
$stmt->execute([$restaurant_id]);
$rating = $stmt->fetch();
$stmt = $conn->prepare("
    SELECT a.*, u.nom_user, u.user_id
    FROM avis a 
    JOIN users u ON a.user_id = u.user_id 
    WHERE a.restaurant_id = ? 
    ORDER BY a.date_avis DESC
");
$stmt->execute([$restaurant_id]);
$avis = $stmt->fetchAll();

// Gestion des votes par utilisateur
$userVotes = [];
if (isset($_SESSION['user_id'])) {
    $stmt = $conn->prepare("SELECT avis_id, type FROM avis_votes WHERE user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $votes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($votes as $v) {
        $userVotes[(int)$v['avis_id']] = $v['type'];
    }
}

// Gestion POST (suppression/réponse commentaires)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // $uid est déjà défini plus haut (0 si non connecté)
    if ($uid <= 0) {
        if (isset($_POST['ajax_reply'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'Non connecté.']);
        } else {
            header('Location: login.php');
        }
        exit;
    }

    // AJAX : réponse propriétaire
    if (isset($_POST['ajax_reply'], $_POST['reply_comment_id'], $_POST['reply_text'])) {
        header('Content-Type: application/json; charset=utf-8');
        if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
            echo json_encode(['success' => false, 'error' => 'Jeton CSRF invalide.']);
            exit;
        }
        $rid_reply = (int)$_POST['reply_comment_id'];
        $reply_text = trim($_POST['reply_text']);
        if ($reply_text === '') {
            echo json_encode(['success' => false, 'error' => 'La réponse est vide.']);
            exit;
        }
        if (mb_strlen($reply_text) > 1000) {
            echo json_encode(['success' => false, 'error' => 'La réponse est trop longue (1000 caractères max).']);
            exit;
        }
        // L'avis doit exister et appartenir à un restaurant du propriétaire connecté
        $stmt2 = $conn->prepare("
            SELECT a.user_id, a.restaurant_id, a.reponse
            FROM avis a
            JOIN restaurants r ON r.restaurant_id = a.restaurant_id
            WHERE a.avis_id = ? AND r.proprietaire_id = ?
        ");
        $stmt2->execute([$rid_reply, $uid]);
        $comment = $stmt2->fetch(PDO::FETCH_ASSOC);
        if (!$comment) {
            echo json_encode(['success' => false, 'error' => 'Non autorisé.']);
            exit;
        }
        $conn->prepare("UPDATE avis SET reponse = ? WHERE avis_id = ?")->execute([$reply_text, $rid_reply]);
        // notif seulement à la première réponse (pas à chaque modification) et si auteur différent
        if (empty($comment['reponse']) && $comment['user_id'] != $uid) {
            $conn->prepare("
                INSERT INTO notifications (user_id, type, restaurant_id, avis_id, message)
                VALUES (?, 'reply', ?, ?, ?)
            ")->execute([$comment['user_id'], $comment['restaurant_id'], $rid_reply, "Le propriétaire a répondu à ton commentaire"]);
        }
        echo json_encode(['success' => true, 'reply' => nl2br(htmlspecialchars($reply_text))]);
        exit;
    }

    if (isset($_POST['delete_comment_id'])) {
      // Vérification CSRF
      if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
        $_SESSION['message'] = 'Jeton CSRF invalide.';
        header("Location: menu.php?restaurant_id=".$restaurant_id);
        exit;
      }
        $cid = (int)$_POST['delete_comment_id'];
        $stmt = $conn->prepare("SELECT user_id, restaurant_id, image_path FROM avis WHERE avis_id=?");
        $stmt->execute([$cid]);
        $comment = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($comment) {
            $stmt2 = $conn->prepare("SELECT COUNT(*) FROM restaurants WHERE restaurant_id=? AND proprietaire_id=?");
            $stmt2->execute([$comment['restaurant_id'], $uid]);
            $isOwner = $stmt2->fetchColumn() > 0;

            // Un administrateur peut aussi supprimer un avis (modération des signalements)
            $isAdmin = fh_is_admin($conn);

            if ($uid === (int)$comment['user_id'] || $isOwner || $isAdmin) {
                $stmt3 = $conn->prepare("DELETE FROM avis_votes WHERE avis_id=?");
                $stmt3->execute([$cid]);
                // On garde les notifications (historique) mais on les détache du commentaire supprimé
                $conn->prepare("UPDATE notifications SET avis_id = NULL WHERE avis_id=?")->execute([$cid]);
                $stmt4 = $conn->prepare("DELETE FROM avis WHERE avis_id=?");
                $stmt4->execute([$cid]);
                // Supprimer aussi l'image jointe (uniquement dans uploads/avis/)
                $img = (string)($comment['image_path'] ?? '');
                if ($img !== '' && strpos($img, 'uploads/avis/') === 0 && strpos($img, '..') === false) {
                    @unlink(__DIR__ . '/' . $img);
                }
                // Les signalements de cet avis n'ont plus lieu d'être : on les classe
                $conn->prepare("
                    UPDATE messages_admin SET reponse_admin = 'Avis supprimé', lu = 1
                    WHERE type_message = 'signalement' AND sujet LIKE ?
                      AND (reponse_admin IS NULL OR reponse_admin = '')
                ")->execute(['%[avis_id:' . $cid . ']%']);
                // Suppression par un administrateur : on prévient l'auteur de l'avis
                if ($isAdmin && !$isOwner && $uid !== (int)$comment['user_id']) {
                    fh_notifier_proprietaire($conn, (int)$comment['user_id'], "Ton avis sur ce restaurant a été supprimé par un administrateur.", (int)$comment['restaurant_id']);
                }
                $_SESSION['message'] = "💬 Commentaire supprimé avec succès !";
            }
        }
        header("Location: menu.php?restaurant_id=".$restaurant_id);
        exit;
    }

}

// Mapping des icônes par type
$type_icons = [
    'entree' => '🥗',
    'plat' => '🍽️',
    'accompagnement' => '🍚',
    'boisson' => '🥤',
    'dessert' => '🍰',
    'sauce' => '🧂'
];

$type_labels = [
    'entree' => 'Entrées',
    'plat' => 'Plats',
    'accompagnement' => 'Accompagnements',
    'boisson' => 'Boissons',
    'dessert' => 'Desserts',
    'sauce' => 'Sauces'
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
  <meta charset="utf-8">
  <title><?= htmlspecialchars($restaurant['nom_restaurant']) ?> - Menu</title>
    <?php
    $og_desc = trim($restaurant['description_resto'] ?? '');
    $og_desc = $og_desc !== '' ? mb_substr($og_desc, 0, 200) : 'Découvrez le menu de ' . $restaurant['nom_restaurant'] . ' sur FoodHub.';
    $og_proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $og_url = $og_proto . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
    $og_base_path = dirname($_SERVER['SCRIPT_NAME'] ?? '');
    $og_base_path = ($og_base_path === '/' || $og_base_path === '\\') ? '' : rtrim($og_base_path, '/\\');
    $og_image_path = __DIR__ . '/assets/MenuFHThumb.png';
    $og_image_version = is_file($og_image_path) ? (string)filemtime($og_image_path) : '1';
    $og_image = $og_proto . '://' . $_SERVER['HTTP_HOST'] . $og_base_path . '/assets/MenuFHThumb.png?v=' . $og_image_version;
  ?>
  <meta property="og:type" content="website">
  <meta property="og:title" content="<?= htmlspecialchars($restaurant['nom_restaurant']) ?> - FoodHub">
  <meta property="og:description" content="<?= htmlspecialchars($og_desc) ?>">
  <meta property="og:image" content="<?= htmlspecialchars($og_image) ?>">
  <meta property="og:image:secure_url" content="<?= htmlspecialchars($og_image) ?>">
  <meta property="og:image:type" content="image/png">
  <meta property="og:image:width" content="1366">
  <meta property="og:image:height" content="768">
  <meta property="og:url" content="<?= htmlspecialchars($og_url) ?>">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:image" content="<?= htmlspecialchars($og_image) ?>">
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="assets/recommandation.css">
  <?php include 'sidebar.php'; ?>
  <?php include 'slider_son.php'; ?>
</head>
<body>
  <audio id="player" autoplay loop> <source src="<?= htmlspecialchars($musique_resto_url ?: $musique_menu_defaut) ?>" type="audio/mpeg"> </audio>
 
  <style>
    #volume-slider {
    background: linear-gradient(135deg, #f55858ff, #f4a8a8ff); }
    #volume-button {
    background: linear-gradient(135deg, #f55858ff, #f7a6a6ff);
    }
    #volume-widget {
    right: 20px;
    }

    /* Surlignage temporaire du plat visé par une ancre (#plat-X) */
    .resto-card.plat-highlight {
      animation: platHighlightPulse 1.8s ease-out 2;
      box-shadow: 0 0 0 3px #ff6b6b, 0 8px 25px rgba(255, 107, 107, 0.35);
    }

    @keyframes platHighlightPulse {
      0%   { box-shadow: 0 0 0 3px rgba(255, 107, 107, 0.9), 0 8px 25px rgba(255, 107, 107, 0.5); }
      70%  { box-shadow: 0 0 0 3px rgba(255, 107, 107, 0.25), 0 8px 25px rgba(255, 107, 107, 0.15); }
      100% { box-shadow: 0 0 0 3px rgba(255, 107, 107, 0.9), 0 8px 25px rgba(255, 107, 107, 0.5); }
    }
  </style>
  
  <main class="container">

    <?php if (isset($_SESSION['message'])): ?>
      <div class="flash-message success" id="php-flash-msg">
    <?= htmlspecialchars($_SESSION['message']) ?>
      </div>
      <script>
        document.addEventListener('DOMContentLoaded', function() {
          const fm = document.getElementById('php-flash-msg');
          if (!fm) return;
          setTimeout(() => { fm.classList.add('hide'); setTimeout(() => fm.remove(), 400); }, 3000);
        });
      </script>
    <?php unset($_SESSION['message']); ?>
    <?php endif; ?>
    
    <!-- gros title-->
    <h2 style="text-shadow: 2px 2px 4px rgba(255, 107, 107, 0.3); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;"><?= htmlspecialchars($restaurant['nom_restaurant']) ?> 🍽️</h2>
    
    <p class="container-desc"><?php if(!empty(htmlspecialchars($restaurant['description_resto']))){ echo nl2br(htmlspecialchars($restaurant['description_resto'])); } else { echo htmlspecialchars("Aucune description rédigée pour ce restaurant."); }?></p>
    <p>Propriétaire : <?= htmlspecialchars($restaurant['owner_name'] ?? 'Indépendant') ?></p>
    <p>Adresse : <?= htmlspecialchars($restaurant['adresse_resto']) ?></p>
    <p>Catégorie : <?= htmlspecialchars($restaurant['categorie']) ?: "Non renseigné" ?></p>
    <p>Notation moyenne : <?= $rating['cnt'] ? round($rating['avg_note'],1) . " ★ (" . $rating['cnt'] . ")" : "Aucune note" ?></p>
    
    <!-- si resto fermé, afficher bannière -->
    <?php if (!($restaurant['ouvert'] ?? 1)): ?>
      <div class="cuisine-fermee-banner">
        🚫 Ce restaurant est temporairement fermé - les commandes ne sont pas disponibles pour le moment.
      </div>
    <?php else: ?>
    <!-- Bouton impression du menu -->
    <?php if (!empty($plats)): ?>
      <div style="text-align:left; margin: 1.5rem 0; margin-top: 5px; margin-bottom: 10px;">
          <a class="btn-publish" href="menu_print.php?restaurant_id=<?= $restaurant_id ?>"
            target="_blank">
            🖨️ Imprimer la carte
          </a>
      </div>
    <?php endif; ?>

    <!-- Filtres de type de plats -->
    <?php if (count($plats_par_type) > 1): ?>
    <div class="menu-filters">
      <button class="filter-btn active" data-filter="all">Tous</button>
      <?php foreach ($plats_par_type as $type => $items): ?>
        <button class="filter-btn" data-filter="<?= htmlspecialchars($type) ?>">
          <?= $type_icons[$type] ?? '' ?> <?= $type_labels[$type] ?? ucfirst($type) ?> (<?= count($items) ?>)
        </button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Affichage des plats par type -->
    <?php foreach ($plats_par_type as $type => $items): ?>
    <div class="menu-category" data-category="<?= htmlspecialchars($type) ?>">
      <h3 class="category-title">
        <?= $type_icons[$type] ?? '' ?> 
        <?= $type_labels[$type] ?? ucfirst($type) ?>
      </h3>
      <div class="resto-list">
        <?php foreach ($items as $p): ?>
          <div class="resto-card" id="plat-<?= (int)$p['plat_id'] ?>">
            <div class="plat-img-wrapper">
              <?php if (!empty($p['image_path']) && file_exists($p['image_path'])): ?>
                <img src="<?= htmlspecialchars($p['image_path']) ?>"
                     alt="<?= htmlspecialchars($p['nom_plat']) ?>"
                     class="plat-card-img">
              <?php else: ?>
                <img src="assets/foodhub-placeholder.png"
                     alt="Image non disponible"
                     class="plat-card-img">
              <?php endif; ?>
            </div>
            <h3 style="text-shadow: 0 1px 8px rgba(244, 67, 54, 0.47);"><?= htmlspecialchars($p['nom_plat']) ?></h3>
            <?php
              $desc_plat_brute = $p['description_plat'] ?: "Aucune description";
              $img_plat_modal  = (!empty($p['image_path']) && file_exists($p['image_path'])) ? $p['image_path'] : 'assets/foodhub-placeholder.png';
            ?>
            <p class="plat-desc-clamp"><?= nl2br(htmlspecialchars($desc_plat_brute)) ?></p>
            <button type="button" class="voir-plus-btn" style="display:none;"
              data-nom="<?= htmlspecialchars($p['nom_plat'], ENT_QUOTES) ?>"
              data-prix="<?= number_format($p['prix'], 2) ?>"
              data-desc="<?= htmlspecialchars($desc_plat_brute, ENT_QUOTES) ?>"
              data-img="<?= htmlspecialchars($img_plat_modal, ENT_QUOTES) ?>">
              Voir plus...
            </button>
            <p><strong><?= number_format($p['prix'], 2) ?> €</strong></p>
            <?php if (!($p['disponible'] ?? 1)): ?>
            <p class="plat-indisponible">⛔ Indisponible pour le moment</p>
            <?php elseif(isset($_SESSION['user_id'])): ?>
            <div class="add-to-cart" data-plat-id="<?= (int)$p['plat_id'] ?>">
              <input type="number" class="quantity-input" value="1" min="1" style="width:60px" required>
              <button class="btn add-to-cart-btn">🛒 Ajouter</button>
            </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endforeach; ?>
  <?php endif; ?>

    <!-- Section avis -->
    <h3 class="title-avis">Avis</h3>
    <?php if (empty($avis)): ?>
      <p id="no-avis-msg">Aucun avis pour le moment.</p>
    <?php endif; ?>

    <!-- affichage de chaque avis/commentaire -->
    <div id="avis-list">
  <?php foreach ($avis as $a): ?>
  <div class="resto-card comment-card" id="comment-<?= (int)$a['avis_id'] ?>" style="position:relative;">
    <div style="position:absolute; top:5px; right:10px; display:flex; gap:10px; z-index:10; pointer-events:auto;">
      <?php if ($uid === (int)$a['user_id']): ?>
        <button type="button"
        name="edit"
        class="btn btn-small edit-btn"
        data-id="<?= (int)$a['avis_id'] ?>" 
        data-comment="<?= htmlspecialchars($a['commentaire'], ENT_QUOTES) ?>">
        Modifier ✏️
        </button>
      <?php endif; ?>

      <?php if (isset($_SESSION['user_id']) && $uid !== (int)$a['user_id']): ?>
        <button
          type="button"
          class="report-btn"
          data-avis-id="<?= (int)$a['avis_id'] ?>"
          data-restaurant-id="<?= $restaurant_id ?>"
          aria-label="Signaler ce commentaire"
          title="Signaler ce commentaire">
          🚩 Signaler
        </button>
      <?php endif; ?>

      <?php if ($uid === (int)$a['user_id'] || $uid === (int)$restaurant['owner_id'] || fh_is_admin($conn)): ?>
        <form method="post" class="form" onsubmit="return confirm('Supprimer ce commentaire ?');">
          <input type="hidden" name="delete_comment_id" value="<?= (int)$a['avis_id'] ?>">
          <?= fh_csrf_field() ?>
          <button type="submit" class="btn btn-small">❌</button>
        </form>
      <?php endif; ?>
    </div>

    <div class="comment-meta">
    <a href="profil_public.php?user_id=<?= $a['user_id'] ?>" style="text-decoration: none;">
      <strong style="color: #ff6b6b;"><?= htmlspecialchars($a['nom_user']) ?></strong>
    </a>
    <span>— <?= (int)$a['note'] ?>★ —</span>
    <small><?= htmlspecialchars($a['date_avis']) ?></small>
    </div>
    
    <!-- Affichage de l'image si elle existe -->
    <?php if (!empty($a['image_path']) && file_exists($a['image_path'])): ?>
      <div class="comment-image">
        <img src="<?= htmlspecialchars($a['image_path']) ?>" alt="Photo du commentaire">
      </div>
    <?php endif; ?>

    <!-- commentaires-->
    <p><?= htmlspecialchars($a['commentaire']) ?></p>

    <form class="form edit-form ajax-edit-form" id="edit-form-<?= (int)$a['avis_id'] ?>" data-avis-id="<?= (int)$a['avis_id'] ?>" data-restaurant-id="<?= $restaurant_id ?>" style="display:none; margin-top:10px;">
    <input type="hidden" name="comment_id" value="<?= (int)$a['avis_id'] ?>">
    <input type="hidden" name="restaurant_id" value="<?= $restaurant_id ?>">
    <textarea name="new_comment" rows="3" class="form"></textarea>
    <br>
    <button type="submit" class="btn btn-small">💾 Enregistrer</button>
    <button type="button" class="btn btn-small" onclick="hideEditForm(<?= (int)$a['avis_id'] ?>)">❌ Annuler</button>
    </form>

    <?php if (!empty($a['reponse'])): ?>
      <div class="reply-container" id="reply-container-<?= (int)$a['avis_id'] ?>">
      <ul>
      <li><em>Réponse du propriétaire: <?= nl2br(htmlspecialchars($a['reponse'])) ?></em></li>
      </ul>
      </div>
    <?php else: ?>
      <div class="reply-container" id="reply-container-<?= (int)$a['avis_id'] ?>"></div>
    <?php endif; ?>

    <?php if ($uid === (int)$restaurant['owner_id'] && $uid !== (int)$a['user_id']): ?>
      <form class="form ajax-reply-form" data-avis-id="<?= (int)$a['avis_id'] ?>">
        <input type="hidden" name="reply_comment_id" value="<?= (int)$a['avis_id'] ?>">
        <input type="text" name="reply_text" placeholder="Répondre/Modifier la réponse..." value="" class="form">
        <button type="submit" class="btn btn-small">💬 Répondre</button>
      </form>
    <?php endif; ?>

    <?php
    $likes = (int)($a['likes'] ?? 0);
    $dislikes = (int)($a['dislikes'] ?? 0);
    $curAvisId = (int)$a['avis_id'];
    $userVote = $userVotes[$curAvisId] ?? null;
    ?>

    <div class="vote-buttons" data-avis-id="<?= $curAvisId ?>"
      data-csrf-token="<?= htmlspecialchars(fh_csrf_token(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
      <button class="like-btn <?= $userVote === 'like' ? 'active' : '' ?>" type="button" aria-label="Like">
        👍 <span class="count"><?= $likes ?></span>
      </button>
      <button class="dislike-btn <?= $userVote === 'dislike' ? 'active dislike' : '' ?>" type="button" aria-label="Dislike">
        👎 <span class="count"><?= $dislikes ?></span>
      </button>
    </div>

</div>

<?php endforeach; ?>
    </div><!-- #avis-list -->

    <?php if (isset($_SESSION['user_id'])): ?>
      <h4>Laisser un avis</h4>
      <form id="form-avis" class="form" enctype="multipart/form-data">
        <input type="hidden" name="restaurant_id" value="<?= $restaurant_id ?>">
        <?= fh_csrf_field() ?>
        <label>Note (1-5 étoiles)</label>
        <select name="note">
          <option>5</option><option>4</option><option>3</option><option>2</option><option>1</option>
        </select><br>
        <textarea name="commentaire" placeholder="Ton avis..." rows="4" class="form"></textarea><br>
        
        <div class="file-upload">
        <label for="image_avis" class="file-label">
          📷 Ajouter une photo (optionnel)
        </label>
        <input type="file" name="image_avis" id="image_avis" accept="image/*" class="file-input">
        <div id="image-preview-container" style="display: none; margin-top: 10px; position: relative;">
          <img id="image-preview" src="" alt="Aperçu" style="max-width: 200px; max-height: 200px; border-radius: 10px;">
          <button type="button" id="remove-image" class="btn-remove-image">❌ Supprimer</button>
        </div>
        <span id="file-name" class="file-name"></span>
        </div>

        <button class="btn-publish" type="submit" id="btn-publish-avis">Publier</button>
      </form>
    <?php else: ?>
      <p><a href="login.php">Connecte-toi</a> pour laisser un avis.</p>
    <?php endif; ?>
    <!--modal pour afficher l'image en grand -->
    <div id="imageModal" class="modal" onclick="closeImageModal()">
      <span class="close">&times;</span>
      <img class="modal-content" id="modalImage">
    </div>

    <p><a style="margin-bottom: -10px;" href="restaurants.php">⬅ Voir d'autres restaurants</a></p>
    <p><a href="<?= htmlspecialchars(fh_back_url('home.php')) ?>">⬅ Retour</a></p>

  </main>

<!-- Modal signalement — hors du container, directement sur body -->
<div id="modal-signalement" style="position:fixed;inset:0;z-index:99999;
    background:rgba(0,0,0,0.55);backdrop-filter:blur(6px);
    display:flex;align-items:center;justify-content:center;
    opacity:0;visibility:hidden;transition:opacity 0.22s ease,visibility 0.22s ease;">
  <div style="background:rgba(255,255,255,0.97);backdrop-filter:blur(20px);
              border-radius:1.5rem;padding:2rem;width:90%;max-width:480px;
              box-shadow:0 10px 50px rgba(0,0,0,0.25);animation:fadeIn 0.25s ease;
              max-height:92vh;overflow-y:auto;">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:1rem;">
      <h3 style="margin:0;color:#ff6b6b;font-size:1.25rem;">🚩 Signaler ce commentaire</h3>
      <button onclick="fermerSignalement()" style="background:linear-gradient(135deg,#ff6b6b,#ff4d4d);border:none;border-radius:12px;width:40px;height:40px;font-size:1.2rem;cursor:pointer;transition:all 0.3s ease;color:white;display:flex;align-items:center;justify-content:center;box-shadow:0 4px 15px rgba(255,77,77,0.3);font-weight:700;flex-shrink:0;" onmouseover="this.style.background='linear-gradient(135deg,#ff4d4d,#e03e3e)';this.style.transform='translateY(-2px) scale(1.05)';this.style.boxShadow='0 6px 20px rgba(255,77,77,0.5)'" onmouseout="this.style.background='linear-gradient(135deg,#ff6b6b,#ff4d4d)';this.style.transform='translateY(0) scale(1)';this.style.boxShadow='0 4px 15px rgba(255,77,77,0.3)'">❌</button>
    </div>
    <p style="color:#666;font-size:0.9rem;margin:0 0 1.2rem;">
      Ce signalement sera transmis à l'équipe FoodHub pour vérification. Merci de préciser la raison si possible.
    </p>
    <label style="display:block;font-weight:700;color:#333;margin-bottom:0.5rem;font-size:0.9rem;">
      Raison du signalement <span style="color:#aaa;font-weight:400;">(optionnel)</span>
    </label>
    <textarea id="signalement-raison" rows="4"
      placeholder="Ex : Contenu offensant, spam, hors-sujet…"
      style="width:100%;padding:0.8rem;border-radius:0.8rem;border:2px solid rgba(255,107,107,0.3);
            font-family:'HSR',sans-serif;font-size:0.95rem;resize:none;box-sizing:border-box;
            background:rgba(255,255,255,0.85);outline:none;transition:border-color 0.25s ease;"
      onfocus="this.style.borderColor='#ff6b6b'"
      onblur="this.style.borderColor='rgba(255,107,107,0.3)'"></textarea>
    <div style="display:flex;gap:0.8rem;margin-top:1.1rem;justify-content:flex-end;">
      <button type="button" onclick="fermerSignalement()"
        style="padding:0.7rem 1.4rem;border:none;border-radius:0.8rem;background:rgba(158,158,158,0.2);
              color:#555;font-weight:600;font-family:'HSR',sans-serif;cursor:pointer;transition:all 0.25s;"
        onmouseover="this.style.background='rgba(158,158,158,0.35)'"
        onmouseout="this.style.background='rgba(158,158,158,0.2)'">Annuler</button>
      <button type="button" id="signalement-submit"
        style="padding:0.7rem 1.5rem;border:none;border-radius:0.8rem;
              background:linear-gradient(135deg,#ff6b6b,#ff8c42);color:#fff;
              font-weight:700;font-family:'HSR',sans-serif;cursor:pointer;
              box-shadow:0 4px 14px rgba(255,107,107,0.35);transition:all 0.25s;">
        🚩 Envoyer le signalement
      </button>
    </div>
  </div>
</div>

<!-- Modal détail plat (photo + titre + prix + description complète) -->
<div id="modal-plat-detail" class="plat-detail-overlay" onclick="if(event.target===this) closePlatDetail()">
  <div class="plat-detail-wrapper">
    <div class="plat-detail-box">
      <div class="plat-detail-img">
        <img id="plat-detail-img" src="" alt="">
      </div>
      <div class="plat-detail-info">
        <div class="plat-detail-head">
          <h3 id="plat-detail-nom"></h3>
          <span class="plat-detail-prix" id="plat-detail-prix"></span>
        </div>
        <div class="plat-detail-desc" id="plat-detail-desc"></div>
      </div>
    </div>
    <p class="plat-detail-hint">Cliquez en dehors pour fermer</p>
  </div>
</div>

<script>
// Gestion des filtres
document.addEventListener('DOMContentLoaded', () => {

  // Afficher le bouton "Voir plus" uniquement si la description est réellement tronquée
  document.querySelectorAll('.plat-desc-clamp').forEach(desc => {
    if (desc.scrollHeight > desc.clientHeight + 1) {
      const btn = desc.nextElementSibling;
      if (btn && btn.classList.contains('voir-plus-btn')) {
        btn.style.display = 'inline-block';
      }
    }
  });

  // Ouverture du modal détail plat
  document.querySelectorAll('.voir-plus-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      document.getElementById('plat-detail-img').src = btn.dataset.img;
      document.getElementById('plat-detail-img').alt = btn.dataset.nom;
      document.getElementById('plat-detail-nom').textContent = btn.dataset.nom;
      document.getElementById('plat-detail-prix').textContent = btn.dataset.prix + ' €';

      // Reconstruction sécurisée de la description avec sauts de ligne (pas d'innerHTML pour éviter toute injection)
      const descEl = document.getElementById('plat-detail-desc');
      descEl.textContent = '';
      const lignes = btn.dataset.desc.split('\n');
      lignes.forEach((ligne, i) => {
        descEl.appendChild(document.createTextNode(ligne));
        if (i < lignes.length - 1) descEl.appendChild(document.createElement('br'));
      });

      const modalPlat = document.getElementById('modal-plat-detail');
      modalPlat.classList.remove('closing');
      modalPlat.style.display = 'flex';
    });
  });

  const filterBtns = document.querySelectorAll(".filter-btn");
  const categories = document.querySelectorAll(".menu-category");

  filterBtns.forEach(btn => {
    btn.addEventListener("click", () => {
      const filter = btn.dataset.filter;
      
      // Mise à jour boutons actifs
      filterBtns.forEach(b => b.classList.remove("active"));
      btn.classList.add("active");

      // Affich des catégories
      categories.forEach(cat => {
        if (filter === "all" || cat.dataset.category === filter) {
          cat.style.display = "block";
        } else {
          cat.style.display = "none";
        }
      });
    });
  });


  //gestion panier avec recommandations selon plat ajouté au panier
document.querySelectorAll(".add-to-cart-btn").forEach(btn => {
  btn.addEventListener("click", async (e) => {
    const container = e.target.closest(".add-to-cart");
    const platId = container.dataset.platId;
    const quantity = container.querySelector(".quantity-input").value;

    try {
      //ajt au panier
      const csrfEl = document.querySelector('input[name="csrf_token"]');
      const csrfVal = csrfEl ? encodeURIComponent(csrfEl.value) : '';
      const bodyStr = `plat_id=${encodeURIComponent(platId)}&quantite=${encodeURIComponent(quantity)}` + (csrfVal ? `&csrf_token=${csrfVal}` : '');

      const response = await fetch("panier.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/x-www-form-urlencoded",
        },
        body: bodyStr
      });

      if (response.ok) {
        showMessage("✅ Article ajouté au panier avec succès!", "success", "panier.php", "🛒 Voir le panier");
        
        //récup les recommandations
        const recoBody = `plat_id=${encodeURIComponent(platId)}` + (csrfVal ? `&csrf_token=${csrfVal}` : '');
        const recoResponse = await fetch("get_recommendations.php", {
          method: "POST",
          headers: {
            "Content-Type": "application/x-www-form-urlencoded",
          },
          body: recoBody
        });
        
        const recoData = await recoResponse.json();
        
        if (recoData.success && recoData.recommendations.length > 0) {
          showRecommendations(recoData.recommendations);
        }
      } else {
        showMessage("❌ Erreur lors de l'ajout au panier", "error");
      }
    } catch (err) {
      showMessage("❌ Erreur de connexion", "error");
      }
  });
});

  // Fonction pour afficher les recommandations
  function showRecommendations(recommendations) {
  // Supprimer l'ancienne modal si elle existe
  const oldModal = document.getElementById('recommendation-modal');
  if (oldModal) oldModal.remove();
  
  // Créer la modal
  const modal = document.createElement('div');
  modal.id = 'recommendation-modal';
  modal.className = 'recommendation-modal';
  
  let recoHTML = `
    <div class="recommendation-content">
      <button class="recommendation-close" type="button">❌</button>
      <h3>Les clients ont aussi commandé :</h3>
      <div class="recommendation-items">
  `;
  
  recommendations.forEach(reco => {
    recoHTML += `
      <div class="recommendation-item">
        <div class="reco-info">
          <h4>${escapeHtml(reco.nom_plat)}</h4>
          <p class="reco-price">${parseFloat(reco.prix).toFixed(2)} €</p>
          <p class="reco-stat">${reco.percentage}% des clients l'ont choisi</p>
        </div>
        <button class="btn-add-reco" data-plat-id="${reco.plat_id}">
          🛒 Ajouter
        </button>
      </div>
    `;
  });
  
  recoHTML += `
      </div>
    </div>
  `;
  
  modal.innerHTML = recoHTML;
  document.body.appendChild(modal);
  
  // animation
  setTimeout(() => modal.classList.add('show'), 10);
  
  // Gestionnaire pour le bouton de fermeture
  const closeBtn = modal.querySelector('.recommendation-close');
  if (closeBtn) {
    closeBtn.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      closeRecommendations();
    });
  }
  
  // Gérer les clics sur "Ajouter"
  modal.querySelectorAll('.btn-add-reco').forEach(btn => {
    btn.addEventListener('click', async (e) => {
      const platId = e.target.dataset.platId;
      
      try {
        const csrfEl = document.querySelector('input[name="csrf_token"]');
        const csrfVal = csrfEl ? encodeURIComponent(csrfEl.value) : '';
        const addRecoBody = `plat_id=${encodeURIComponent(platId)}&quantite=1` + (csrfVal ? `&csrf_token=${csrfVal}` : '');
        const response = await fetch("panier.php", {
          method: "POST",
          headers: {
            "Content-Type": "application/x-www-form-urlencoded",
          },
          body: addRecoBody
        });
        
        if (response.ok) {
          e.target.textContent = '✓ Ajouté';
          e.target.disabled = true;
          e.target.style.background = '#4CAF50';
        }
      } catch (err) {
        showMessage("❌ Erreur", "error");
      }
    });
  });
  
  // Fermer en cliquant en dehors
  modal.addEventListener('click', (e) => {
    if (e.target === modal) {
      closeRecommendations();
    }
  });
  
  // Fermer avec la touche ESC (escape)
  const escapeHandler = (e) => {
    if (e.key === 'Escape') {
      closeRecommendations();
      document.removeEventListener('keydown', escapeHandler);
    }
  };
  document.addEventListener('keydown', escapeHandler);
}

  function closeRecommendations() {
    const modal = document.getElementById('recommendation-modal');
    if (modal) {
      modal.classList.remove('show');
      setTimeout(() => modal.remove(), 300);
    }
  }

  function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
  }

  //empecher soumission vide pour commentaires et réponses proprio — remplacé par AJAX ci-dessous
});

// ── AJAX : envoi d'avis ────────────────────────────────────────────────────
document.getElementById('form-avis')?.addEventListener('submit', async function(e) {
  e.preventDefault();
  const commentaire = this.querySelector('textarea[name="commentaire"]').value.trim();
  if (!commentaire) { showMessage('⚠️ Ton avis est vide.', 'error'); return; }

  const btn = document.getElementById('btn-publish-avis');
  btn.disabled = true;
  btn.textContent = 'Publication…';

  try {
    const fd = new FormData(this);
    fd.append('ajax_avis', '1');
    const csrfElForm = this.querySelector('input[name="csrf_token"]') || document.querySelector('input[name="csrf_token"]');
    if (csrfElForm) fd.append('csrf_token', csrfElForm.value);
    const resp = await fetch('commenter.php', { method: 'POST', body: fd });
    const data = await resp.json();
    if (data.success) {
      // Injecter le nouveau commentaire en tête de liste
      const noAvis = document.getElementById('no-avis-msg');
      if (noAvis) noAvis.remove();

      const list = document.getElementById('avis-list');
      const tmp = document.createElement('div');
      tmp.innerHTML = data.html;
      const newCard = tmp.firstElementChild;
      newCard.style.opacity = '0';
      newCard.style.transform = 'translateY(-12px)';
      list.prepend(newCard);
      requestAnimationFrame(() => {
        newCard.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
        newCard.style.opacity = '1';
        newCard.style.transform = 'translateY(0)';
      });

      // Réinitialiser le formulaire
      this.reset();
      document.getElementById('image-preview-container').style.display = 'none';
      document.getElementById('file-name').textContent = '';

      showMessage('✅ Avis publié !', 'success');
    } else {
      showMessage('⚠️ ' + (data.error ?? 'Erreur inconnue'), 'error');
    }
  } catch (err) {
    showMessage('❌ Erreur de connexion', 'error');
  } finally {
    btn.disabled = false;
    btn.textContent = 'Publier';
  }
});

// ── AJAX : modification d'avis ─────────────────────────────────────────────
document.addEventListener('submit', async function(e) {
  if (!e.target.classList.contains('ajax-edit-form')) return;
  e.preventDefault();
  const form = e.target;
  const avisId = form.dataset.avisId;
  const newText = form.querySelector('textarea[name="new_comment"]').value.trim();
  if (!newText) { showMessage('⚠️ Le commentaire est vide.', 'error'); return; }

  const saveBtn = form.querySelector('button[type="submit"]');
  saveBtn.disabled = true;
  saveBtn.textContent = 'Enregistrement…';

  try {
    const fd = new FormData(form);
    fd.append('ajax_edit_comment', '1');
    const csrfElEdit = form.querySelector('input[name="csrf_token"]') || document.querySelector('input[name="csrf_token"]');
    if (csrfElEdit) fd.append('csrf_token', csrfElEdit.value);
    const resp = await fetch('edit_comment.php', { method: 'POST', body: fd });
    const data = await resp.json();
    if (data.success) {
      // Mettre à jour le texte dans le DOM
      const card = document.getElementById('comment-' + avisId);
      if (card) {
        const commentP = card.querySelector('p:not(.reco-stat)');
        if (commentP) commentP.textContent = newText;
        // Mettre à jour le data-comment du bouton Modifier
        const editBtn = card.querySelector('.edit-btn');
        if (editBtn) editBtn.dataset.comment = newText;
      }
      hideEditForm(avisId);
      showMessage('✅ Commentaire modifié.', 'success');
    } else {
      showMessage('⚠️ ' + (data.error ?? 'Erreur'), 'error');
    }
  } catch (err) {
    showMessage('❌ Erreur de connexion', 'error');
  } finally {
    saveBtn.disabled = false;
    saveBtn.textContent = '💾 Enregistrer';
  }
});

// aJAX : réponse propriétaire 
document.addEventListener('submit', async function(e) {
  if (!e.target.classList.contains('ajax-reply-form')) return;
  e.preventDefault();
  const form = e.target;
  const avisId = form.dataset.avisId;
  const replyInput = form.querySelector('input[name="reply_text"]');
  const replyText = replyInput.value.trim();
  if (!replyText) { showMessage('⚠️ Tu dois écrire une réponse avant d\'envoyer.', 'error'); return; }

  const btn = form.querySelector('button[type="submit"]');
  btn.disabled = true;
  btn.textContent = 'Envoi…';

  try {
    const fd = new FormData();
    fd.append('ajax_reply', '1');
    fd.append('reply_comment_id', avisId);
    fd.append('reply_text', replyText);
    const csrfElReply = document.querySelector('input[name="csrf_token"]');
    if (csrfElReply) fd.append('csrf_token', csrfElReply.value);
    const resp = await fetch('menu.php?restaurant_id=<?= $restaurant_id ?>', { method: 'POST', body: fd });
    const data = await resp.json();
    if (data.success) {
      // Mettre à jour ou créer la zone de réponse
      const replyContainer = document.getElementById('reply-container-' + avisId);
      if (replyContainer) {
        replyContainer.innerHTML = `<ul><li><em>Réponse du propriétaire: ${data.reply}</em></li></ul>`;
      }
      replyInput.value = '';
      showMessage('✅ Réponse publiée.', 'success');
    } else {
      showMessage('⚠️ ' + (data.error ?? 'Erreur'), 'error');
    }
  } catch (err) {
    showMessage('❌ Erreur de connexion', 'error');
  } finally {
    btn.disabled = false;
    btn.textContent = '💬 Répondre';
  }
});

function showMessage(text, type = "success", buttonUrl = null, buttonText = null) {
  const oldMsg = document.querySelector(".flash-message");
  if (oldMsg) oldMsg.remove();

  const msg = document.createElement("div");
  msg.className = `flash-message ${type}`;
  
  if (buttonUrl && buttonText) {
    msg.innerHTML = `
      <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px;">
        <span>${text}</span>
        <a href="${buttonUrl}" class="flash-btn">${buttonText}</a>
      </div>
    `;
  } else {
    msg.textContent = text;
  }
  
  document.body.appendChild(msg);

  setTimeout(() => {
    msg.classList.add("hide");
    setTimeout(() => msg.remove(), 400);
  }, 3000);
}

document.addEventListener("click", function(e) {
  if (e.target.classList.contains("edit-btn")) {
    const id = e.target.dataset.id;
    const text = e.target.dataset.comment;
    const form = document.getElementById(`edit-form-${id}`);
    const textarea = form.querySelector("textarea");

    form.style.display = "block";
    textarea.value = text;

    setTimeout(() => {
      textarea.style.height = 'auto';
      textarea.style.height = textarea.scrollHeight + 'px';
    }, 0);
  }
});
</script>

<style>
.container {
  backdrop-filter: blur(5px);
}

/* Filtres de menu */
.menu-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 0.8rem;
  margin: 2rem 0;
  margin-top: 10px;
  justify-content: center;
  margin-bottom: 15px;
}

.filter-btn {
  padding: 0.7rem 1.2rem;
  border-radius: 25px;
  border: 2px solid rgba(255, 107, 107, 0.3);
  background: rgba(255, 255, 255, 0.2);
  backdrop-filter: blur(10px);
  color: #333;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.3s ease;
  font-family: 'HSR', sans-serif;
}

.filter-btn:hover {
  transform: translateY(-2px);
  background: rgba(255, 107, 107, 0.2);
  border-color: #ff6b6b;
}

.filter-btn.active {
  background: linear-gradient(135deg, #ff6b6b, #ff8c42);
  color: white;
  border-color: #ff6b6b;
  box-shadow: 0 4px 15px rgba(255, 107, 107, 0.4);
}

/* Titres de catégories */
.category-title {
  font-size: 1.8rem;
  color: #ff6b6b;
  margin: 2rem 0 1rem 0;
  text-align: center;
  font-weight: 700;
  margin-top: 5px;
}

.flash-message {
  position: fixed;
  top: 20px;
  left: 50%;
  transform: translateX(-50%);
  background: rgba(255, 255, 255, 0.2);
  backdrop-filter: blur(10px);
  color: #727272ff;
  padding: 12px 20px;
  border-radius: 12px;
  font-family: 'HSR', sans-serif;
  box-shadow: 0 4px 20px rgba(0,0,0,0.3);
  animation: fadeIn 0.3s ease forwards;
  z-index: 999999999;
}

.flash-message.success { border: 1px solid #7fff7f; }
.flash-message.error   { border: 1px solid #ff6b6b; }
.flash-message.hide { animation: flashOut 0.4s ease forwards; }

@keyframes flashOut {
  from { opacity: 1; transform: translate(-50%, 0px) scale(1); }
  to   { opacity: 0; transform: translate(-50%, -10px) scale(0.97); }
}
.flash-btn {
  padding: 0.4rem 0.8rem;
  background: rgba(255, 255, 255, 0.3);
  color: #333;
  border-radius: 8px;
  text-decoration: none;
  font-weight: 600;
  font-size: 0.9rem;
  transition: all 0.3s ease;
  white-space: nowrap;
  border: 1px solid rgba(255, 255, 255, 0.5);
}

.flash-btn:hover {
  background: rgba(255, 255, 255, 0.5);
  transform: scale(1.05);
  color: #41cf64ff;
}

@keyframes fadeIn {
  from { opacity: 0; transform: translate(-50%, -8px) scale(0.98); }
  to   { opacity: 1; transform: translate(-50%,  0px) scale(1); }
}

.container-desc {
  backdrop-filter: blur(12px);
  background: rgba(249, 249, 249, 0.81);
  max-width: 1000px;
  margin: 20px auto;
  padding: 30px;
  border-radius: 15px;
  box-shadow: 0 8px 25px var(--shadow);
}

.comment-card {
  margin-top: 15px;
  padding-top: 25px;
  position: relative;
  overflow-wrap: break-word;
  transition: all 0.3s ease;
}

.comment-card > div[style*="position:absolute"] {
  pointer-events: none;
}

.comment-card > div[style*="position:absolute"] button {
  pointer-events: auto; 
}
.comment-card > div[style*="position:absolute"] button:hover {
  background: rgba(211, 67, 67, 0.58); 
}
.comment-card p {
  margin-top: 10px;
  margin-bottom: 10px;
  line-height: 1.5;
  word-wrap: break-word;
  white-space: pre-line;
}

.comment-card:hover {
  transform: translateY(-3px);
  background: rgba(255, 255, 255, 0.31);
}

.comment-card strong,
.comment-card small {
  font-size: 1.1rem;
}

.comment-card .comment-meta {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 1.15rem;
  font-weight: 600;
  color: #333;
  margin-top: -6px;
  margin-bottom: 5px;
  overflow: hidden;
  min-width: 0;
  /* laisser de la place aux boutons absolus en haut à droite */
  padding-right: 170px;
}

.comment-meta > a,
.comment-meta > strong {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
  flex-shrink: 1;
}

.comment-meta > span,
.comment-meta > small {
  flex-shrink: 0;
  white-space: nowrap;
}

.comment-card {
  position: relative; 
  z-index: 1;
}

.comment-card > div[style*="position:absolute"] {
  z-index: 2;
}

.container .resto-card:hover {
  background: rgba(255, 255, 255, 0.39);
  transition: all 0.3s ease;
}

.container .resto-card {
  transition: all 0.3s ease;
}

textarea[name="commentaire"] {
  resize: none;       
  overflow-y: hidden; 
  min-height: 80px;
}


form textarea[name="commentaire"]:focus{
  background: rgba(255, 255, 255, 0.35);
  transform: scale(1.02);
  transition: 0.3s all ease;
}


textarea[name="new_comment"] {
  resize: none;       
  overflow-y: hidden; 
}
textarea[name="new_comment"]:focus {
  resize: none;       
  overflow-y: hidden; 
  background: rgba(255, 255, 255, 0.52);
}
form label:focus{
  background: rgba(255, 255, 255, 0.35);
  transform: scale(1.02);
  transition: 0.3s all ease;
}

.btn [name="edit"]:hover{
    background: rgba(209, 66, 66, 0.56);
}
h4 {
  font-size: 1.25rem;
  margin-bottom: 19px;
}

button.btn-publish {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  padding: 1rem 1.8rem;
  font-size: 1rem;
  font-weight: 600;
  color: #fff;
  background: linear-gradient(135deg, #ff6b6b, #ffc342ff);
  border: none;
  border-radius: 14px;
  cursor: pointer;
  text-decoration: none;
  box-shadow: 0 6px 18px rgba(0,0,0,0.18);
  transition: all 0.35s ease;
  overflow: hidden;
  text-align: center;
  margin-top: 7px;
}

button.btn-publish::after {
  content: "";
  position: absolute;
  top: 0; left: -100%;
  width: 100%;
  height: 100%;
  background: rgba(255,255,255,0.25);
  transition: all 0.4s ease;
  border-radius: 14px;
}

button.btn-publish:hover::after,
a.btn-publish:hover::after { 
  left: 0; 
}

button.btn-publish:hover,
a.btn-publish:hover { 
  transform: translateY(-4px) scale(1.03); 
  box-shadow: 0 12px 25px rgba(0,0,0,0.25); 
  background: linear-gradient(135deg, #ff8c42, #ff6b6b);
}

a.btn-publish::after {
  content: "";
  position: absolute;
  top: 0; left: -100%;
  width: 100%;
  height: 100%;
  background: rgba(255,255,255,0.25);
  transition: all 0.4s ease;
  border-radius: 14px;
}

a.btn-publish {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  padding: 0.7rem 1.3rem;
  font-size: 1rem;
  font-weight: 600;
  color: #fff;
  background: linear-gradient(135deg, #ff6b6b, #ffc342ff);
  border: none;
  border-radius: 14px;
  cursor: pointer;
  text-decoration: none;
  box-shadow: 0 6px 18px rgba(0,0,0,0.18);
  transition: all 0.35s ease;
  overflow: hidden;
  text-align: center;
}

.vote-buttons {
  display: flex;
  gap: 10px;
  margin-top: 10px;
}

.vote-buttons button {
  background: rgba(255,255,255,0.04);
  border: 1px solid rgba(255,255,255,0.06);
  color: inherit;
  padding: 6px 10px;
  border-radius: 10px;
  cursor: pointer;
  font-weight: 600;
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.vote-buttons .count { font-weight: 700; margin-left: 4px; }
.vote-buttons button:hover { transform: translateY(-2px); }

.vote-buttons button.active {
  background-color: #4f9cff;
  color: #fff;
  border-color: #4f9cff;
}

.vote-buttons button.active.dislike {
  background-color: #ff6b6b;
  border-color: #ff6b6b;
}

/* Styles pour les images */

.comment-image {
  margin: 1rem 0;
  border-radius: 0.8rem;
  overflow: hidden;
  max-width: 100%;
}

.comment-image img {
  width: 100%;
  max-width: 500px;
  height: auto;
  border-radius: 0.8rem;
  cursor: pointer;
  transition: all 0.3s ease;
  box-shadow: 0 4px 15px rgba(0, 0, 0, 0.2);
}

.comment-image img:hover {
  transform: scale(1.02);
  box-shadow: 0 6px 20px rgba(0, 0, 0, 0.3);
}

.file-upload {
  margin: 1rem 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.file-label {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  padding: 0.9rem 1.8rem;
  font-size: 1rem;
  font-weight: 600;
  color: #fff;
  background: linear-gradient(135deg, #ff6b6b, #ffc342ff);
  border: none;
  border-radius: 14px;
  cursor: pointer;
  text-decoration: none;
  box-shadow: 0 6px 18px rgba(0,0,0,0.18);
  transition: all 0.35s ease;
  overflow: hidden;
  text-align: center;
  position: relative;
  width: fit-content;
  margin-top: -10px;
  margin-bottom: -13px;
}

.file-label:hover {
  transform: translateY(-4px) scale(1.03);
  box-shadow: 0 12px 25px rgba(0,0,0,0.25);
  background: linear-gradient(135deg, #ff8c42, #ff6b6b);
}

.file-label::after {
  content: "";
  position: absolute;
  top: 0; left: -100%;
  width: 100%;
  height: 100%;
  background: rgba(255,255,255,0.25);
  transition: all 0.4s ease;
  border-radius: 14px;
}

.file-label:hover::after {
  left: 0;
}
.file-input {
  display: none;
}

.file-name {
  color: #666;
  font-size: 0.9rem;
  font-style: italic;
}

/* Modal pour agrandir l'image */
.modal {
  display: none;
  position: fixed;
  z-index: 9999;
  padding-top: 60px;
  left: 0;
  top: 0;
  width: 100%;
  height: 100%;
  overflow: auto;
  background-color: rgba(0,0,0,0.9);
  backdrop-filter: blur(10px);
}

.modal-content {
  margin: auto;
  display: block;
  width: 80%;
  max-width: 900px;
  border-radius: 0.8rem;
  animation: zoom 0.3s;
}

@keyframes zoom {
  from {transform: scale(0.7)}
  to {transform: scale(1)}
}

.close {
  position: absolute;
  top: 15px;
  right: 35px;
  color: #f1f1f1;
  font-size: 40px;
  font-weight: bold;
  transition: 0.3s;
  cursor: pointer;
}

.close:hover,
.close:focus {
  color: #bbb;
}

/* Images dans les commentaires */
.comment-image {
  margin: 1rem 0;
  border-radius: 0.8rem;
  overflow: hidden;
  max-width: 100%;
}

.comment-image img {
  width: 100%;
  max-width: fit-content;
  max-height: 200px;
  object-fit: contain;
  border-radius: 0.8rem;
  box-shadow: 0 4px 15px rgba(0, 0, 0, 0.2);
  display: block;
  cursor: default;
  pointer-events: none;
}

/* Preview de l'image */
#image-preview-container {
  background: rgba(255, 255, 255, 0.78);
  padding: 1rem;
  border-radius: 10px;
  display: inline-block; 
  backdrop-filter: blur(25px);
  margin-top: 50px;
  border: 1px solid rgba(117, 117, 117, 0.3);
}

#image-preview {
  display: block;
  margin-bottom: 0.5rem;
  border: 1px solid rgba(255, 255, 255, 0.3);
}

.btn-remove-image {
  background: rgba(255, 77, 77, 0.8);
  color: white;
  border: none;
  padding: 0.5rem 1rem;
  border-radius: 8px;
  cursor: pointer;
  font-weight: 600;
  transition: all 0.3s ease;
  display: block;
  margin-top: 13px;
}

.btn-remove-image:hover {
  background: #ff4d4d;
  transform: scale(1.02);
}

/* style réponse proprio: */
ul {
      list-style: none;
      padding: 0;
      margin: 20px 0 30px;
    }

  ul li {
    background: rgba(224, 119, 124, 0.38);
    border: 1px solid rgba(225, 131, 131, 0.25);
    border-radius: 12px;
    padding: 12px 18px;
    text-align: left;
    margin-top: -10px;
    margin-bottom: -23px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    transition: all 0.3s ease;
    color: rgba(53, 53, 53, 0.85);  
    width: 100%;
  }

  ul li:hover {
    background: rgba(224, 119, 124, 0.5);;
    transform: translateY(-2px);
}

/* styles images plats */
.plat-img-wrapper {
  width: calc(100% + 30px);
  height: 130px;
  border-radius: 0.6rem 0.6rem 0 0;
  overflow: hidden;
  margin-top: -10px;
  margin-left: -15px;
  margin-right: -15px;
  margin-bottom: 0.8rem;
  flex-shrink: 0;
}

.plat-card-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: center;
  display: block;
  transition: transform 0.35s ease;
}

.resto-card:hover .plat-card-img {
  transform: scale(1.05);
}

/* Plat indisponible (désactivé par le propriétaire) */
.plat-indisponible {
  display: inline-block;
  margin: 4px 0 8px;
  padding: 6px 12px;
  border-radius: 10px;
  background: rgba(158, 158, 158, 0.3);
  color: #555;
  font-weight: 700;
  font-size: 0.9rem;
}

/* Description de plat tronquée à 5 lignes (avec ou sans sauts de ligne) */
.plat-desc-clamp {
  display: -webkit-box;
  -webkit-line-clamp: 5;
  -webkit-box-orient: vertical;
  overflow: hidden;
  text-overflow: ellipsis;
}

.voir-plus-btn {
  background: none;
  border: none;
  color: #ff6b6b;
  font-weight: 700;
  font-family: 'HSR', sans-serif;
  font-size: 1rem;
  cursor: pointer;
  padding: 0;
  margin: -8px 0 8px;
  transition: all 0.25s ease;
  transform: none;
  text-decoration: none;
}

.voir-plus-btn:hover {
  text-decoration: underline;
  opacity: 0.85;
  background: none;
  border: none;
  padding: 0;
  transform: none;
}

/* Modal détail plat */
.plat-detail-overlay {
  zoom: 1;
  display: none;
  position: fixed;
  inset: 0;
  z-index: 100000;
  background: rgba(0,0,0,0.6);
  backdrop-filter: blur(8px);
  align-items: center;
  justify-content: center;
  padding: 2rem;
  animation: platDetailOverlayIn 0.25s ease;
}

.plat-detail-overlay.closing {
  animation: platDetailOverlayOut 0.22s ease forwards;
}

.plat-detail-wrapper {
  display: flex;
  zoom: 1;
  flex-direction: column;
  align-items: center;
  max-width: 95vw;
  max-height: 90vh;
}

.plat-detail-box {
  zoom: 1;
  display: flex;
  align-items: stretch;
  width: fit-content;
  max-width: 95vw;
  max-height: calc(90vh - 2.2rem);
  background: rgba(255,255,255,0.97);
  backdrop-filter: blur(20px);
  border-radius: 1.5rem;
  overflow: hidden;
  box-shadow: 0 10px 50px rgba(0,0,0,0.35);
  animation: platDetailBoxIn 0.25s ease;
}

.plat-detail-overlay.closing .plat-detail-box {
  animation: platDetailBoxOut 0.22s ease forwards;
}

@keyframes platDetailOverlayIn {
  from { opacity: 0; }
  to   { opacity: 1; }
}

@keyframes platDetailOverlayOut {
  from { opacity: 1; }
  to   { opacity: 0; }
}

@keyframes platDetailBoxIn {
  from { opacity: 0; transform: scale(0.94); }
  to   { opacity: 1; transform: scale(1); }
}

@keyframes platDetailBoxOut {
  from { opacity: 1; transform: scale(1); }
  to   { opacity: 0; transform: scale(0.94); }
}

.plat-detail-img {
  zoom: 1;;
  flex: 0 1 auto;
  max-width: min(60vw, 620px);
  max-height: calc(90vh - 2.2rem);
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(0,0,0,0.04);
}

.plat-detail-img img {
  zoom: 1;;
  display: block;
  max-width: min(60vw, 620px);
  max-height: calc(90vh - 2.2rem);
  width: auto;
  height: auto;
  object-fit: contain;
}

.plat-detail-info {
  zoom: 1;;
  flex: 1 1 320px;
  min-width: 280px;
  max-width: 420px;
  padding: 2rem;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
}

.plat-detail-head {
  zoom: 1;;
  margin-bottom: 1rem;
  padding-bottom: 1rem;
  border-bottom: 2px solid rgba(255,107,107,0.2);
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.7rem;
}

.plat-detail-head h3 {
  margin: 0;
  color: #ff6b6b;
  font-size: 1.4rem;
  text-shadow: 0 1px 6px rgba(244, 67, 54, 0.3);
}

.plat-detail-prix {
  zoom: 1;;
  display: inline-block;
  font-weight: 700;
  font-size: 1.1rem;
  color: #fff;
  background: linear-gradient(135deg, #ff6b6b, #ff8c42);
  padding: 0.35rem 0.9rem;
  border-radius: 12px;
}

.plat-detail-desc {
  zoom: 1;;
  color: #333;
  line-height: 1.6;
  white-space: pre-line;
  font-size: 0.98rem;
}

.plat-detail-hint {
  zoom: 1;;
  margin-top: 0.9rem;
  color: rgba(255,255,255,0.85);
  font-size: 0.8rem;
  font-family: 'HSR', sans-serif;
  text-align: center;
  pointer-events: none;
  cursor: none;
}

@media (max-width: 640px) {
  .plat-detail-box {
    flex-direction: column;
    max-height: 85vh;
    width: 100%;
  }
  .plat-detail-img,
  .plat-detail-img img {
    max-width: 100%;
    max-height: 45vh;
  }
  .plat-detail-info {
    max-width: 100%;
    padding: 1.4rem;
  }
}

.cuisine-fermee-banner {
    background: linear-gradient(135deg, rgba(244,67,54,0.2), rgba(255,107,107,0.15));
    border-left: 5px solid #f44336;
    border-radius: 1rem;
    padding: 1rem 1.5rem;
    margin-bottom: 1.5rem;
    margin-top: 1.5rem;
    color: #b71c1c;
    font-weight: 700;
    font-size: 1.05rem;
    box-shadow: 0 4px 14px rgba(244,67,54,0.15);
}

.title-avis {
  font-size: 1.9rem;
  margin-bottom: 0px;
  text-shadow: 0 6px 14px rgba(244, 67, 54, 0.27);
  color: #ff6b6b;
}

/* section signalement */
.report-btn {
  background: none;
  border: 1px solid rgba(255, 107, 107, 0.25);
  color: #999;
  padding: 4px 8px;
  border-radius: 11px;
  cursor: pointer;
  margin-top: 7.5px;
  font-size: 0.84rem;
  font-weight: 600;
  font-family: 'HSR', sans-serif;
  transition: all 0.25s ease;
}
.report-btn:hover {
  background: rgba(255, 107, 107, 0.1);
  border-color: #ff6b6b;
  color: #ff6b6b;
  transform: translateY(-1px);
}
.report-btn.reported {
  color: #ff6b6b;
  border-color: #ff6b6b;
  pointer-events: none;
}

.plat-detail-info::-webkit-scrollbar {
  width: 7px;
}

.plat-detail-info::-webkit-scrollbar-track {
  background: rgba(196, 115, 115, 0.1); 
  border-radius: 20px;
}

.plat-detail-info::-webkit-scrollbar-thumb {
  background: rgba(243, 123, 123, 0.5);
  border-radius: 20px;
  transition: all ease 0.2s;
}

.plat-detail-info::-webkit-scrollbar-thumb:hover {
  background: rgba(188, 85, 85, 0.78);
  transition: all ease 0.2s;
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
  minHeight: 1000.00,
  minWidth: 300.00,
  scale: 1.00,
  scaleMobile: 1.00,
  color: <?= $couleur_vanta_resto_js ?>,
  shininess: 25,
  waveHeight: 25,
  waveSpeed: 0.9,
  zoom: 0.9
})
</script>

<script>
// affiche le nom du fichier sélectionné
document.getElementById('image_avis')?.addEventListener('change', function(e) {
  const fileName = e.target.files[0]?.name || 'Aucun fichier choisi';
  document.getElementById('file-name').textContent = fileName;
});

// Script pour la gestion de limage
document.addEventListener('DOMContentLoaded', () => {
  
  const fileInput = document.getElementById('image_avis');
  const previewContainer = document.getElementById('image-preview-container');
  const preview = document.getElementById('image-preview');
  const removeBtn = document.getElementById('remove-image');
  const fileName = document.getElementById('file-name');

  if (fileInput) {
    fileInput.addEventListener('change', function(e) {
      const file = e.target.files[0];
      
      if (file) {
        //vérifier la taille (5MB max)
        if (file.size > 5242880) {
          showMessage('⚠️ L\'image est trop volumineuse (max 5MB)', 'error');
          fileInput.value = '';
          return;
        }

        //vérifier le type
        const allowedTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'];
        if (!allowedTypes.includes(file.type)) {
          showMessage('⚠️ Format non supporté (jpg, png, gif, webp uniquement)', 'error');
          fileInput.value = '';
          return;
        }

        //     afficher l'aperçu
        const reader = new FileReader();
        reader.onload = function(e) {
          preview.src = e.target.result;
          previewContainer.style.display = 'block';
          fileName.textContent = file.name;
        };
        reader.readAsDataURL(file);
      }
    });

    //bouton pour supprimer
    removeBtn?.addEventListener('click', function() {
      fileInput.value = '';
      previewContainer.style.display = 'none';
      preview.src = '';
      fileName.textContent = '';
    });
  }

  // === Signalement d'avis ===
  document.querySelectorAll('.report-btn').forEach(btn => {
    btn.addEventListener('click', () => {
      _signalementAvisId  = btn.dataset.avisId;
      _signalementRestoId = btn.dataset.restaurantId;
      document.getElementById('signalement-raison').value = '';
      const modal = document.getElementById('modal-signalement');
      modal.style.visibility = 'visible';
      modal.style.opacity    = '1';
      setTimeout(() => document.getElementById('signalement-raison').focus(), 120);
    });
  });

  document.getElementById('signalement-submit')?.addEventListener('click', async () => {
    const raison = document.getElementById('signalement-raison').value.trim();
    const btn    = document.getElementById('signalement-submit');
    btn.disabled    = true;
    btn.textContent = 'Envoi…';

    try {
      const csrfEl = document.querySelector('input[name="csrf_token"]');
      const csrfVal = csrfEl ? encodeURIComponent(csrfEl.value) : '';
      const bodyStr = `avis_id=${encodeURIComponent(_signalementAvisId)}&restaurant_id=${encodeURIComponent(_signalementRestoId)}&raison=${encodeURIComponent(raison)}` + (csrfVal ? `&csrf_token=${csrfVal}` : '');

      const res  = await fetch('signaler_avis.php', {
        method:  'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body:    bodyStr
      });
      const data = await res.json();
      fermerSignalement();

      if (data.success) {
        const reportBtn = document.querySelector(`.report-btn[data-avis-id="${_signalementAvisId}"]`);
        if (reportBtn) {
          reportBtn.textContent = '🚩 Signalé';
          reportBtn.classList.add('reported');
        }
        showMessage("✅ Signalement envoyé à l'administrateur.", 'success');
      } else {
        showMessage('⚠️ ' + (data.error ?? 'Erreur inconnue'), 'error');
      }
    } catch {
      fermerSignalement();
      showMessage('❌ Erreur de connexion', 'error');
    } finally {
      btn.disabled    = false;
      btn.textContent = '🚩 Envoyer le signalement';
    }
  });

  document.getElementById('modal-signalement')?.addEventListener('click', e => {
    if (e.target === document.getElementById('modal-signalement')) fermerSignalement();
  });

}); //fermeture du DOMContentLoaded existant

// Globales signalement
let _signalementAvisId  = null;
let _signalementRestoId = null;

function fermerSignalement() {
  const modal = document.getElementById('modal-signalement');
  modal.style.opacity    = '0';
  modal.style.visibility = 'hidden';
}
</script>
<script>
//ouvrir l'image en modal
function openImageModal(src) {
  const modal = document.getElementById('imageModal');
  const modalImg = document.getElementById('modalImage');
  modal.style.display = 'block';
  modalImg.src = src;
}

//fermer le modal d'image
function closeImageModal() {
  document.getElementById('imageModal').style.display = 'none';
}

//fermer le modal de plat (avec petite animation de sortie)
function closePlatDetail() {
  const modalPlat = document.getElementById('modal-plat-detail');
  if (modalPlat.style.display !== 'flex') return;
  modalPlat.classList.add('closing');
  setTimeout(() => {
    modalPlat.style.display = 'none';
    modalPlat.classList.remove('closing');
  }, 220);
}

//fermer avec la touche Escape
document.addEventListener('keydown', function(e) {
  if (e.key === 'Escape') {
    closeImageModal();
    fermerSignalement();
    closePlatDetail();
  }
});
</script>

<script>
function showEditForm(id, oldText) {
  const form = document.getElementById(`edit-form-${id}`);
  if (form) {
    form.style.display = "block";
    form.querySelector("textarea").value = oldText;
  }
}

function hideEditForm(id) {
  const form = document.getElementById(`edit-form-${id}`);
  if (form) {
    form.style.display = "none";
  }
}
</script>

<script>
  // auto resize textarea (utilisé dans d'autres pages aussi)
(function(){
  const adjustHeight = el => {
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = el.scrollHeight + 'px';
  };

  const attachAutoResize = el => {
    if (!el) return;
    if (el.__autoResizeAttached) return;
    el.__autoResizeAttached = true;
    adjustHeight(el);
    el.addEventListener('input', () => adjustHeight(el));
  };

  document.querySelectorAll('textarea').forEach(attachAutoResize);

  const addPlatBtn = document.getElementById('add-plat');
  if (addPlatBtn) {
    addPlatBtn.addEventListener('click', () => {
      setTimeout(() => {
        document.querySelectorAll('#plats-container textarea').forEach(attachAutoResize);
      }, 0);
    });
  }
})();
</script>

<script>
// Scroll + surlignage temporaire du plat visé par une ancre (ex: menu.php?restaurant_id=X#plat-Y)
// utilisé par la recherche AJAX de restaurants.php
document.addEventListener('DOMContentLoaded', () => {
  if (!location.hash || !location.hash.startsWith('#plat-')) return;

  const target = document.querySelector(location.hash);
  if (!target) return;

  // Laisse le temps aux autres scripts (Vanta, filtres...) de finir leur mise en page
  setTimeout(() => {
    target.scrollIntoView({ behavior: 'smooth', block: 'center' });
    target.classList.add('plat-highlight');
    setTimeout(() => target.classList.remove('plat-highlight'), 3600);
  }, 300);
});
</script>

<script src="assets/update_vote.js"></script>
</body>
</html>