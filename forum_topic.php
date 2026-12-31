<?php
// forum_topic.php
session_start();

// ── Bots de prévisualisation (Discord, WhatsApp, etc.) : on les laisse
// passer sans connexion, mais on ne leur sert qu'un aperçu minimal (OG tags),
// jamais la page complète ni son contenu authentifié. ──
$fh_ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$fh_is_crawler = (bool) preg_match('/facebookexternalhit|Discordbot|WhatsApp|Twitterbot|Slackbot|TelegramBot|LinkedInBot|SkypeUriPreview/i', $fh_ua);

if (!isset($_SESSION['user_id'])) {
    if (!$fh_is_crawler) {
        header("Location: login.php");
        exit;
    }

    // Aperçu minimal pour le bot : uniquement les meta OG, aucun contenu authentifié
    require_once 'db/config.php';
    $topic_id_preview = isset($_GET['topic_id']) ? (int) $_GET['topic_id'] : 0;
    $stmt_preview = $conn->prepare("
        SELECT ft.titre,
               (SELECT contenu FROM forum_messages WHERE topic_id = ft.topic_id ORDER BY date_message ASC LIMIT 1) AS premier_message
        FROM forum_topics ft
        WHERE ft.topic_id = ?
    ");
    $stmt_preview->execute([$topic_id_preview]);
    $preview = $stmt_preview->fetch(PDO::FETCH_ASSOC);

    if (!$preview) {
        http_response_code(404);
        exit;
    }

    $og_titre = $preview['titre'];
    $og_desc  = trim($preview['premier_message'] ?? '');
    $og_desc  = $og_desc !== '' ? mb_substr($og_desc, 0, 200) : 'Rejoins la discussion sur le forum FoodHub.';
    $og_proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $og_url   = $og_proto . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
    $og_base_path = dirname($_SERVER['SCRIPT_NAME'] ?? '');
    $og_base_path = ($og_base_path === '/' || $og_base_path === '\\') ? '' : rtrim($og_base_path, '/\\');
    $og_image = $og_proto . '://' . $_SERVER['HTTP_HOST'] . $og_base_path . '/assets/ForumFHThumb.png';
    ?>
    <!DOCTYPE html>
    <html lang="fr">
    <head>
        <meta charset="utf-8">
        <title><?= htmlspecialchars($og_titre) ?> - Forum FoodHub</title>
        <meta property="og:type" content="article">
        <meta property="og:title" content="<?= htmlspecialchars($og_titre) ?> - Forum FoodHub">
        <meta property="og:description" content="<?= htmlspecialchars($og_desc) ?>">
        <meta property="og:image" content="<?= htmlspecialchars($og_image) ?>">
        <meta property="og:url" content="<?= htmlspecialchars($og_url) ?>">
        <meta name="twitter:card" content="summary_large_image">
        <meta http-equiv="refresh" content="0; url=login.php">
    </head>
    <body></body>
    </html>
    <?php
    exit;
}


if (!isset($_SESSION['user_id'])) {
  header("Location: login.php");
  exit;
}
require_once 'db/config.php';
require_once __DIR__ . '/csrf_helper.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/upload_helper.php';
require_once __DIR__ . '/rate_limit_helper.php';
require_once __DIR__ . '/moderation_helper.php';

// Dossier de stockage des images du forum (chemin disque + chemin web relatif)
define('FH_FORUM_UPLOAD_DIR', __DIR__ . '/uploads/forum');
define('FH_FORUM_UPLOAD_WEB', 'uploads/forum');

// Durée pendant laquelle on peut modifier son message (en secondes)
define('FH_FORUM_DELAI_MODIF', 900);

function truncate_words(string $text, int $max_words = 6): string {
    $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
    if (count($words) <= $max_words) return $text;
    return implode(' ', array_slice($words, 0, $max_words)) . '…';
}

// Texte d'aperçu pour un message référencé : le contenu tronqué,
// ou "📷 Image" / "📷 X images" si le message ne contient QUE des images.
function forum_preview_text(string $contenu, int $nb_images): string {
    $contenu = trim($contenu);
    if ($contenu !== '') {
        return truncate_words($contenu);
    }
    if ($nb_images > 0) {
        return $nb_images > 1 ? "📷 {$nb_images} images" : "📷 Image";
    }
    return '';
}

/**
 * Supprime du disque les fichiers images liées à un message forum.
 * Les lignes en BDD partent ensuite via ON DELETE CASCADE.
 */
function fh_delete_forum_message_images(PDO $conn, int $message_id): void {
    $stmt = $conn->prepare("SELECT chemin_image FROM forum_message_images WHERE message_id = ?");
    $stmt->execute([$message_id]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $chemin) {
        $full = __DIR__ . '/' . $chemin;
        if ($chemin !== '' && file_exists($full)) {
            @unlink($full);
        }
    }
}

/**
 * Classe les signalements d'un message qui vient d'être supprimé : ils n'ont plus lieu d'être.
 */
function fh_classer_signalements_forum(PDO $conn, int $message_id): void {
    $conn->prepare("
        UPDATE messages_admin SET reponse_admin = 'Message supprimé', lu = 1
        WHERE type_message = 'signalement' AND sujet LIKE ?
          AND (reponse_admin IS NULL OR reponse_admin = '')
    ")->execute(['[forum_msg:' . $message_id . ']%']);
}

function render_forum_message(string $text): string {
    $safe = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $safe = preg_replace(
        '~(https?://[^\s<>"\'()]+)~i',
        '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>',
        $safe
    );
    return $safe;
}

//gérer les requêtes AJAX (t'es un JAXX) d'abord (avant tout contenu HTML)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && isset($_POST['reply'])) {
  header('Content-Type: application/json; charset=utf-8');

  $connected = isset($_SESSION['user_id']);
  $uid = $connected ? (int) $_SESSION['user_id'] : 0;

  if (!$connected) {
    echo json_encode(['success' => false, 'error' => 'Non connecté']);
    exit;
  }

  if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'Jeton CSRF invalide']);
    exit;
  }

  // -- Anti-flood : max 7 messages par minute --
  $rl = fh_check_rate_limit($conn, $uid, 'forum_message', 7, 60);
  if (!$rl['allowed']) {
    echo json_encode(['success' => false, 'error' => "⏳ Tu postes trop vite ! Réessaie dans " . fh_format_attente($rl['attendre']) . "."]);
    exit;
  }

  $topic_id = (int) ($_GET['topic_id'] ?? 0);
  $contenu = trim($_POST['contenu'] ?? '');

  if (mb_strlen($contenu) > 2000) {
    echo json_encode(['success' => false, 'error' => 'Message trop long (2000 caractères max).']);
    exit;
  }

  // -- Blocage de republication : ce message a-t-il deja ete supprime par un admin ? --
  if ($contenu !== '' && fh_est_contenu_bloque($conn, $uid, 'forum_message', $contenu)) {
    echo json_encode(['success' => false, 'error' => "⛔ Ce message a été précédemment supprimé par un administrateur pour non-respect des règles. Tu ne peux pas le republier pour le moment."]);
    exit;
  }

  // ── Traitement des images jointes (max 2, 5 Mo chacune) ──
  $uploadedImages = [];
  if (!empty($_FILES['images']) && !empty($_FILES['images']['name'][0])) {
    $nbImages = count($_FILES['images']['name']);

    if ($nbImages > 2) {
      echo json_encode(['success' => false, 'error' => 'Maximum 2 images par message.']);
      exit;
    }

    if (!is_dir(FH_FORUM_UPLOAD_DIR)) {
      @mkdir(FH_FORUM_UPLOAD_DIR, 0755, true);
    }

    for ($i = 0; $i < $nbImages; $i++) {
      if ($_FILES['images']['error'][$i] !== UPLOAD_ERR_OK) continue;

      $single = [
        'name'     => $_FILES['images']['name'][$i],
        'type'     => $_FILES['images']['type'][$i],
        'tmp_name' => $_FILES['images']['tmp_name'][$i],
        'error'    => $_FILES['images']['error'][$i],
        'size'     => $_FILES['images']['size'][$i],
      ];

      $res = fh_handle_forum_image_upload($single, FH_FORUM_UPLOAD_DIR);
      if (!$res['success']) {
        echo json_encode(['success' => false, 'error' => $res['error']]);
        exit;
      }
      $uploadedImages[] = FH_FORUM_UPLOAD_WEB . '/' . $res['filename'];
    }
  }

  if (empty($contenu) && empty($uploadedImages)) {
    echo json_encode(['success' => false, 'error' => 'Le message est vide']);
    exit;
  }

  // Vérifier que le sujet existe
  $stmt = $conn->prepare("SELECT verrouille FROM forum_topics WHERE topic_id = ?");
  $stmt->execute([$topic_id]);
  $topic = $stmt->fetch(PDO::FETCH_ASSOC);

  if (!$topic) {
    echo json_encode(['success' => false, 'error' => 'Sujet introuvable']);
    exit;
  }

  $is_admin = fh_is_admin($conn);
  if ($topic['verrouille'] && !$is_admin) {
    echo json_encode(['success' => false, 'error' => 'Ce sujet est verrouillé']);
    exit;
  }

  // Insérer le message
  $parent_id = isset($_POST['parent_id']) && (int)$_POST['parent_id'] > 0 ? (int)$_POST['parent_id'] : null;

  // Le message parent doit appartenir au même sujet, sinon on ignore la référence
  if ($parent_id !== null) {
    $stmt_chk = $conn->prepare("SELECT 1 FROM forum_messages WHERE message_id = ? AND topic_id = ?");
    $stmt_chk->execute([$parent_id, $topic_id]);
    if (!$stmt_chk->fetchColumn()) {
      $parent_id = null;
    }
  }

  $stmt = $conn->prepare("INSERT INTO forum_messages (topic_id, user_id, contenu, parent_id) VALUES (?, ?, ?, ?)");
  $stmt->execute([$topic_id, $uid, $contenu, $parent_id]);
  $message_id = $conn->lastInsertId();

  // Enregistrer les images jointes
  if (!empty($uploadedImages)) {
    $stmt_img = $conn->prepare("INSERT INTO forum_message_images (message_id, chemin_image, ordre) VALUES (?, ?, ?)");
    foreach ($uploadedImages as $ordre => $chemin) {
      $stmt_img->execute([$message_id, $chemin, $ordre]);
    }
  }

  //lettre à  jour le sujet
  $conn->prepare("UPDATE forum_topics SET nb_reponses = nb_reponses + 1, derniere_activite = NOW() WHERE topic_id = ?")->execute([$topic_id]);

  // ── Créer des notifications forum pour les autres membres du topic ──
// Récupérer tous les utilisateurs ayant déjà posté dans ce topic
// (sauf l'auteur du nouveau message) ET ayant notif_forum_actif = 1
  $stmt_membres = $conn->prepare("
    SELECT DISTINCT fm2.user_id
    FROM forum_messages fm2
    LEFT JOIN user_preferences up ON fm2.user_id = up.user_id
    WHERE fm2.topic_id = ?
      AND fm2.user_id != ?
      AND fm2.auteur_supprime = 0
      AND (up.notif_forum_actif IS NULL OR up.notif_forum_actif = 1)
");
  $stmt_membres->execute([$topic_id, $uid]);
  $membres = $stmt_membres->fetchAll(PDO::FETCH_COLUMN);

  // Récupérer le titre du topic et le nom de l'auteur du nouveau message
  $stmt_info = $conn->prepare("
    SELECT ft.titre, u.nom_user
    FROM forum_topics ft, users u
    WHERE ft.topic_id = ? AND u.user_id = ?
  ");
  $stmt_info->execute([$topic_id, $uid]);
  $info_notif = $stmt_info->fetch(PDO::FETCH_ASSOC);

  // Récupérer infos du parent (si réponse directe)
  $parent_author_id = null;
  if ($parent_id) {
      $stmt_parent = $conn->prepare("SELECT user_id FROM forum_messages WHERE message_id = ?");
      $stmt_parent->execute([$parent_id]);
      $parent_row = $stmt_parent->fetch(PDO::FETCH_ASSOC);
      if ($parent_row) $parent_author_id = (int)$parent_row['user_id'];
  }

  if ($info_notif && !empty($membres)) {
      $stmt_notif = $conn->prepare("
          INSERT INTO forum_notifs
              (user_id, topic_id, message_id, topic_titre, auteur_nom, is_read, is_reply)
          VALUES (?, ?, ?, ?, ?, 0, ?)
      ");

      foreach ($membres as $membre_id) {
          $is_reply_notif = ($parent_author_id !== null && $parent_author_id === (int)$membre_id) ? 1 : 0;
          $stmt_notif->execute([
              $membre_id,
              $topic_id,
              $message_id,
              $info_notif['titre'],
              $info_notif['nom_user'],
              $is_reply_notif
          ]);
      }
  }

  // récup le nom de l'utilisateur
  $stmt = $conn->prepare("SELECT nom_user FROM users WHERE user_id = ?");
  $stmt->execute([$uid]);
  $user = $stmt->fetch(PDO::FETCH_ASSOC);

  // Récupérer un aperçu du parent si reply
  $parent_preview = null;
  if ($parent_id) {
      $stmt_prev = $conn->prepare("SELECT contenu, u.nom_user FROM forum_messages fm LEFT JOIN users u ON fm.user_id = u.user_id WHERE fm.message_id = ?");
      $stmt_prev->execute([$parent_id]);
      $prev_row = $stmt_prev->fetch(PDO::FETCH_ASSOC);
      if ($prev_row) {
          $stmt_prev_img = $conn->prepare("SELECT COUNT(*) FROM forum_message_images WHERE message_id = ?");
          $stmt_prev_img->execute([$parent_id]);
          $nb_prev_images = (int)$stmt_prev_img->fetchColumn();
          $parent_preview = [
              'contenu' => htmlspecialchars(forum_preview_text($prev_row['contenu'], $nb_prev_images), ENT_QUOTES, 'UTF-8'),
              'nom_user' => $prev_row['nom_user']
          ];
      }
  }

  echo json_encode([
      'success' => true,
      'message' => [
        'message_id'     => (int) $message_id,
        'contenu'        => htmlspecialchars($contenu, ENT_QUOTES, 'UTF-8'),
        'nom_user'       => $user['nom_user'] ?? 'Utilisateur supprimé',
        'timestamp'      => time(),
        'date_formatted' => date('d/m/Y à H:i'),
        'is_own'         => true,
        'can_delete'     => true,
        'parent_id'      => $parent_id,
        'parent_preview' => $parent_preview,
        'images'         => $uploadedImages,
      ]
  ]);
  exit;
}

// Endpoint AJAX modification de son propre message (15 minutes après l'envoi)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && isset($_POST['edit_message_ajax'])) {
  header('Content-Type: application/json; charset=utf-8');
  $uid_edit = (int) $_SESSION['user_id'];
  if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'Jeton CSRF invalide']);
    exit;
  }
  $rl = fh_check_rate_limit($conn, $uid_edit, 'forum_edit', 10, 60);
  if (!$rl['allowed']) {
    echo json_encode(['success' => false, 'error' => "⏳ Trop de modifications ! Réessaie dans " . fh_format_attente($rl['attendre']) . "."]);
    exit;
  }

  $mid = (int) ($_POST['message_id'] ?? 0);
  $contenu = is_string($_POST['contenu'] ?? null) ? trim($_POST['contenu']) : '';

  // Le délai est calculé par la base, jamais par le navigateur
  $stmt = $conn->prepare("
      SELECT fm.user_id, fm.contenu, fm.auteur_supprime, ft.verrouille,
             (fm.date_message > NOW() - INTERVAL " . FH_FORUM_DELAI_MODIF . " SECOND) AS modifiable,
             (SELECT COUNT(*) FROM forum_message_images fmi WHERE fmi.message_id = fm.message_id) AS nb_images
      FROM forum_messages fm
      JOIN forum_topics ft ON ft.topic_id = fm.topic_id
      WHERE fm.message_id = ?
  ");
  $stmt->execute([$mid]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);

  $erreur = '';
  if (!$row || (int) $row['user_id'] !== $uid_edit || $row['auteur_supprime']) {
    $erreur = 'Non autorisé';
  } elseif (!$row['modifiable']) {
    $erreur = 'Trop tard : un message est modifiable pendant 15 minutes seulement.';
  } elseif ($row['verrouille'] && !fh_is_admin($conn)) {
    $erreur = 'Ce sujet est verrouillé';
  } elseif ($contenu === '' && (int) $row['nb_images'] === 0) {
    $erreur = 'Le message est vide';
  } elseif (mb_strlen($contenu) > 2000) {
    $erreur = 'Message trop long (2000 caractères max).';
  } elseif ($contenu !== '' && fh_est_contenu_bloque($conn, $uid_edit, 'forum_message', $contenu)) {
    $erreur = "⛔ Ce message a été précédemment supprimé par un administrateur pour non-respect des règles. Tu ne peux pas le republier pour le moment.";
  }
  if ($erreur !== '') {
    echo json_encode(['success' => false, 'error' => $erreur]);
    exit;
  }

  // Les retours à la ligne peuvent arriver en \r\n ou \n : ce n'est pas une modification
  $change = str_replace("\r\n", "\n", $contenu) !== str_replace("\r\n", "\n", $row['contenu']);
  if ($change) {
    $conn->prepare("UPDATE forum_messages SET contenu = ?, modifie = 1, date_modification = NOW() WHERE message_id = ? AND user_id = ?")
      ->execute([$contenu, $mid, $uid_edit]);
  }
  echo json_encode(['success' => true, 'change' => $change, 'contenu' => htmlspecialchars($contenu, ENT_QUOTES, 'UTF-8')]);
  exit;
}

// Endpoint AJAX suppression de message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && isset($_POST['delete_message_ajax'])) {
  header('Content-Type: application/json; charset=utf-8');
  $uid_del = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
  if (!$uid_del) {
    echo json_encode(['success' => false, 'error' => 'Non connecté']);
    exit;
  }
  if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'Jeton CSRF invalide']);
    exit;
  }
  $mid = (int) ($_POST['message_id'] ?? 0);
  $is_admin_del = fh_is_admin($conn);
  $stmt = $conn->prepare("SELECT user_id, topic_id, contenu FROM forum_messages WHERE message_id = ?");
  $stmt->execute([$mid]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);
  if ($row && ($row['user_id'] == $uid_del || $is_admin_del)) {
    if ($is_admin_del && (int)$row['user_id'] !== $uid_del) {
        fh_bloquer_contenu($conn, (int)$row['user_id'], 'forum_message', $row['contenu'], 'Message supprimé par un administrateur');
    }
    fh_delete_forum_message_images($conn, $mid);
    $conn->prepare("DELETE FROM forum_messages WHERE message_id = ?")->execute([$mid]);
    fh_classer_signalements_forum($conn, $mid);
    $conn->prepare("UPDATE forum_topics SET nb_reponses = GREATEST(0, nb_reponses - 1) WHERE topic_id = ?")->execute([$row['topic_id']]);
    echo json_encode(['success' => true]);
  } else {
    echo json_encode(['success' => false, 'error' => 'Non autorisé']);
  }
  exit;
}

// Endpoint AJAX GET polling — renvoie les nouveaux messages depuis last_message_id
if (isset($_GET['poll']) && $_GET['poll'] === '1' && isset($_GET['last_message_id'])) {
  header('Content-Type: application/json; charset=utf-8');
  $uid_poll = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
  if (!$uid_poll) {
    echo json_encode(['error' => 'not_logged']);
    exit;
  }
  $is_admin_poll = fh_is_admin($conn);
  $topic_id_poll = (int) ($_GET['topic_id'] ?? 0);
  $last_id = (int) ($_GET['last_message_id'] ?? 0);
  $maintenant = (int) $conn->query("SELECT UNIX_TIMESTAMP()")->fetchColumn();
  if (!$topic_id_poll) {
    echo json_encode(['error' => 'invalid_topic']);
    exit;
  }
  $stmt = $conn->prepare("
      SELECT fm.message_id, fm.contenu, fm.date_message, fm.modifie, fm.user_id,
            fm.parent_id,
            COALESCE(u.nom_user, 'Utilisateur supprimé') AS nom_user
      FROM forum_messages fm
      LEFT JOIN users u ON fm.user_id = u.user_id
      WHERE fm.topic_id = ? AND fm.message_id > ?
      ORDER BY fm.date_message ASC
  ");

  $stmt->execute([$topic_id_poll, $last_id]);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  $out = [];
  foreach ($rows as $msg) {
    $is_own = ((int) $msg['user_id'] === $uid_poll);
    // Récupérer parent_preview si parent_id défini
    $parent_preview = null;
    if (!empty($msg['parent_id'])) {
        $stmt_p = $conn->prepare("SELECT contenu, COALESCE(u.nom_user,'Utilisateur supprimé') AS nom_user FROM forum_messages fm LEFT JOIN users u ON fm.user_id = u.user_id WHERE fm.message_id = ?");
        $stmt_p->execute([$msg['parent_id']]);
        $p = $stmt_p->fetch(PDO::FETCH_ASSOC);
        if ($p) {
            $stmt_p_img = $conn->prepare("SELECT COUNT(*) FROM forum_message_images WHERE message_id = ?");
            $stmt_p_img->execute([$msg['parent_id']]);
            $nb_p_images = (int)$stmt_p_img->fetchColumn();
            $parent_preview = ['contenu' => htmlspecialchars(forum_preview_text($p['contenu'], $nb_p_images), ENT_QUOTES, 'UTF-8'), 'nom_user' => $p['nom_user']];
        }
    }

    // Images jointes à ce message
    $stmt_img = $conn->prepare("SELECT chemin_image FROM forum_message_images WHERE message_id = ? ORDER BY ordre ASC");
    $stmt_img->execute([$msg['message_id']]);
    $msg_images = $stmt_img->fetchAll(PDO::FETCH_COLUMN);

    $out[] = [
        'message_id'     => (int) $msg['message_id'],
        'contenu'        => htmlspecialchars($msg['contenu'], ENT_QUOTES, 'UTF-8'),
        'nom_user'       => $msg['nom_user'],
        'timestamp'      => strtotime($msg['date_message']),
        'date_formatted' => date('d/m/Y à H:i', strtotime($msg['date_message'])),
        'modifie'        => (bool) $msg['modifie'],
        'is_own'         => $is_own,
        'can_delete'     => $is_own || $is_admin_poll,
        'user_id'        => (int) $msg['user_id'],
        'parent_id'      => $msg['parent_id'] ? (int)$msg['parent_id'] : null,
        'parent_preview' => $parent_preview,
        'images'         => $msg_images,
    ];
  }
  
  // Récupérer TOUS les message_ids actuels du topic (pour détecter les suppressions côté client)
  $stmt_all_ids = $conn->prepare("SELECT message_id FROM forum_messages WHERE topic_id = ? ORDER BY message_id ASC");
  $stmt_all_ids->execute([$topic_id_poll]);
  $all_message_ids = $stmt_all_ids->fetchAll(PDO::FETCH_COLUMN);
  
  // Messages modifiés depuis la dernière vérification
  $stmt_modifs = $conn->prepare("SELECT message_id, contenu FROM forum_messages WHERE topic_id = ? AND modifie = 1 AND date_modification >= FROM_UNIXTIME(?)");
  $stmt_modifs->execute([$topic_id_poll, max(0, (int) ($_GET['modifs_depuis'] ?? $maintenant))]);
  $modifies = [];
  foreach ($stmt_modifs->fetchAll(PDO::FETCH_ASSOC) as $m) {
    $modifies[] = ['message_id' => (int) $m['message_id'], 'contenu' => htmlspecialchars($m['contenu'], ENT_QUOTES, 'UTF-8')];
  }

  echo json_encode(['success' => true, 'messages' => $out, 'all_message_ids' => $all_message_ids, 'modifies' => $modifies, 'maintenant' => $maintenant]);
  exit;
}

//init variables (bah ouais)
$connected = isset($_SESSION['user_id']);
$uid = $connected ? (int) $_SESSION['user_id'] : 0;
$is_admin = fh_is_admin($conn);

$topic_id = isset($_GET['topic_id']) ? (int) $_GET['topic_id'] : 0;

if (!$topic_id) {
  header('Location: forum.php');
  exit;
}

$message = '';
$error = '';

// Récupérer le sujet
$stmt = $conn->prepare("
    SELECT ft.*, COALESCE(u.nom_user, 'Utilisateur supprimé') AS nom_user
    FROM forum_topics ft
    LEFT JOIN users u ON ft.user_id = u.user_id
    WHERE ft.topic_id = ?
");
$stmt->execute([$topic_id]);
$topic = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$topic) {
  abort_404('forum');
}

//augm les vues
$conn->prepare("UPDATE forum_topics SET vues = vues + 1 WHERE topic_id = ?")->execute([$topic_id]);

// Actions admin
if ($is_admin && isset($_POST['admin_action'])) {
  if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    header("Location: forum_topic.php?topic_id=" . $topic_id);
    exit;
  }
  $action = $_POST['admin_action'];

  if ($action === 'epingler') {
    $conn->prepare("UPDATE forum_topics SET epingle = NOT epingle WHERE topic_id = ?")->execute([$topic_id]);
    $message = "✅ Sujet épinglé/désépinglé";
  } elseif ($action === 'verrouiller') {
    $conn->prepare("UPDATE forum_topics SET verrouille = NOT verrouille WHERE topic_id = ?")->execute([$topic_id]);
    $message = "✅ Sujet verrouillé/déverrouillé";
  } elseif ($action === 'supprimer') {
    $stmt_ids = $conn->prepare("SELECT message_id FROM forum_messages WHERE topic_id = ?");
    $stmt_ids->execute([$topic_id]);
    foreach ($stmt_ids->fetchAll(PDO::FETCH_COLUMN) as $mid_cleanup) {
      fh_delete_forum_message_images($conn, (int)$mid_cleanup);
      fh_classer_signalements_forum($conn, (int)$mid_cleanup);
    }
    $conn->prepare("DELETE FROM forum_topics WHERE topic_id = ?")->execute([$topic_id]);
    header('Location: forum.php');
    exit;
  }

  $stmt->execute([$topic_id]);
  $topic = $stmt->fetch(PDO::FETCH_ASSOC);
  //redirection après l'action pour éviter la resoumission
  header("Location: forum_topic.php?topic_id=" . $topic_id);
  exit;
}


// Supprimer un message
if (isset($_POST['delete_message']) && ($connected || $is_admin)) {
  if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    $error = 'Jeton CSRF invalide.';
  } else {
    $message_id = (int) $_POST['message_id'];

    $stmt = $conn->prepare("SELECT user_id, contenu FROM forum_messages WHERE message_id = ?");
    $stmt->execute([$message_id]);
    $msg = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($msg && ($msg['user_id'] == $uid || $is_admin)) {
      if ($is_admin && (int)$msg['user_id'] !== $uid) {
          fh_bloquer_contenu($conn, (int)$msg['user_id'], 'forum_message', $msg['contenu'], 'Message supprimé par un administrateur');
      }
      fh_delete_forum_message_images($conn, $message_id);
      $conn->prepare("DELETE FROM forum_messages WHERE message_id = ?")->execute([$message_id]);
      fh_classer_signalements_forum($conn, $message_id);
      $conn->prepare("UPDATE forum_topics SET nb_reponses = nb_reponses - 1 WHERE topic_id = ?")->execute([$topic_id]);
      $message = "✅ Message supprimé.";
    }
  }
}

// Heure de la base au chargement (point de départ pour suivre les modifications en direct)
$heure_page = (int) $conn->query("SELECT UNIX_TIMESTAMP()")->fetchColumn();

// Récupérer les messages
$stmt = $conn->prepare("
    SELECT fm.*, fm.auteur_supprime,
           TIMESTAMPDIFF(SECOND, NOW(), fm.date_message + INTERVAL " . FH_FORUM_DELAI_MODIF . " SECOND) AS reste_modif,
           COALESCE(u.nom_user, 'Utilisateur supprimé') AS nom_user,
           pm.contenu AS parent_contenu,
           COALESCE(pu.nom_user, 'Utilisateur supprimé') AS parent_nom_user
    FROM forum_messages fm
    LEFT JOIN users u ON fm.user_id = u.user_id
    LEFT JOIN forum_messages pm ON fm.parent_id = pm.message_id
    LEFT JOIN users pu ON pm.user_id = pu.user_id
    WHERE fm.topic_id = ?
    ORDER BY fm.date_message ASC
");
$stmt->execute([$topic_id]);
$messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Précharger les images de tous les messages du topic (groupées par message_id)
$imagesByMessage = [];
$stmt_imgs_all = $conn->prepare("
    SELECT fmi.message_id, fmi.chemin_image
    FROM forum_message_images fmi
    INNER JOIN forum_messages fm ON fmi.message_id = fm.message_id
    WHERE fm.topic_id = ?
    ORDER BY fmi.ordre ASC
");
$stmt_imgs_all->execute([$topic_id]);
foreach ($stmt_imgs_all->fetchAll(PDO::FETCH_ASSOC) as $row_img) {
    $imagesByMessage[(int)$row_img['message_id']][] = $row_img['chemin_image'];
}
?>
<!DOCTYPE html>
<html lang="fr">

<head>
  <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
  <meta charset="utf-8">
  <title><?= htmlspecialchars($topic['titre']) ?> - Forum FoodHub</title>
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="forum_topic.css">
  <?php include 'sidebar.php'; ?>
</head>

<body>
  <audio id="player" autoplay loop>
    <source
      src="https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Aéroport - Animal Crossing New Horizons OST.mp3"
      type="audio/mpeg">
  </audio>
  <?php include "slider_son.php"; ?>

  <main class="container forum-topic-container">
    <div class="breadcrumb">
      <a href="forum.php">← Forum</a> > <?= htmlspecialchars($topic['titre']) ?>
    </div>

    <div class="topic-header">
      <h1><?= htmlspecialchars($topic['titre']) ?></h1>

      <?php if ($topic['epingle']): ?>
        <span class="badge-pinned">📌 Épinglé</span>
      <?php endif; ?>

      <?php if ($topic['verrouille']): ?>
        <span class="badge-locked">🔒 Verrouillé</span>
      <?php endif; ?>
    </div>

    <?php if ($message): ?>
      <div class="success"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
      <div class="error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if ($is_admin): ?>
      <div class="admin-actions">
        <form method="post" style="display: inline;">
          <input type="hidden" name="admin_action" value="epingler">
          <?= fh_csrf_field() ?>
          <button type="submit" class="btn-admin">
            <?= $topic['epingle'] ? '📌 Désépingler' : '📌 Épingler' ?>
          </button>
        </form>

        <form method="post" style="display: inline;">
          <input type="hidden" name="admin_action" value="verrouiller">
          <?= fh_csrf_field() ?>
          <button type="submit" class="btn-admin">
            <?= $topic['verrouille'] ? '🔓 Déverrouiller' : '🔒 Verrouiller' ?>
          </button>
        </form>

        <form method="post" style="display: inline;" onsubmit="return confirm('Voulez vous VRAIMENT supprimer ce sujet (les messages seront perdus à jamais !) ?')">
          <input type="hidden" name="admin_action" value="supprimer">
          <?= fh_csrf_field() ?>
          <button type="submit" class="btn-admin btn-danger">🗑️ Supprimer</button>
        </form>
      </div>
    <?php endif; ?>

    <!-- Messages avec formulaire d'envoi intégré -->
    <div class="forum-messages-section">
      <div class="messages-container messages-loading" id="messages-container">
        <?php
        // Calculer le dernier message_id pour le polling
        $last_msg_id = 0;
        $previous_user_id = null;
        $previous_time = null;

        foreach ($messages as $index => $msg):
          if ((int) $msg['message_id'] > $last_msg_id)
            $last_msg_id = (int) $msg['message_id'];
          $current_user_id = (int) $msg['user_id'];
          $current_time = strtotime($msg['date_message']);
          $time_diff = $previous_time ? ($current_time - $previous_time) : PHP_INT_MAX;

          $start_new_group = ($current_user_id !== $previous_user_id) || ($time_diff > 300);
          $is_own = ($current_user_id === $uid) && !$msg['auteur_supprime'];

          if ($start_new_group):
            ?>
            <div class="message-group <?= $is_own ? 'own' : 'other' ?>">
              <div class="group-header">
                  <?php if ($msg['auteur_supprime']): ?>
                    <span class="author-name" style="opacity: 0.7;"><a href="/profil_public.php?user_id=99999999999999999999999999999999999999">[Supprimé]</a></span>
                  <?php elseif ($msg['user_id']): ?>
                    <?php $profil = "profil_public.php?user_id=" . urlencode($msg['user_id']); ?>
                    <a href="<?= $profil ?>">
                      <span id="profil" class="author-name"><?= htmlspecialchars($msg['nom_user']) ?></span>
                    </a>
                  <?php else: ?>
                    <span class="author-name" style="opacity: 0.7;"><?= htmlspecialchars($msg['nom_user']) ?></span>
                  <?php endif; ?>

                  <?php if (!$msg['auteur_supprime'] && $msg['user_id'] == $topic['user_id'] && $index === 0): ?>
                    <span class="badge-author">✨ Auteur</span>
                  <?php endif; ?>
                  <span class="group-time"><?= date('d/m/Y à H:i', $current_time) ?></span>
              </div>
              <!-- si les messages sont groupés -->
              <div class="group-messages">
              <?php endif; ?>
              <div class="bubble-wrapper <?= $is_own ? 'own' : 'other' ?>">
                <div class="bubble-with-actions">
                  <?php if (!$is_own && $connected && !$topic['verrouille']): ?>
                    <button type="button" class="btn-reply-tiny btn-action-hover"
                      onclick="setReplyTarget(<?= $msg['message_id'] ?>, <?= htmlspecialchars(json_encode($msg['auteur_supprime'] ? '[Supprimé]' : $msg['nom_user']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode(forum_preview_text(mb_substr($msg['contenu'], 0, 80), count($imagesByMessage[(int)$msg['message_id']] ?? []))), ENT_QUOTES) ?>)">↩</button>
                  <?php endif; ?>
                  <div class="message-bubble" data-message-id="<?= $msg['message_id'] ?>"
                    data-timestamp="<?= $current_time ?>">
                    <?php if (!empty($msg['parent_id'])): ?>
                      <div class="bubble-reply-preview-outer">
                        <div class="bubble-reply-preview-inner">
                          <span class="reply-preview-author"><?= htmlspecialchars($msg['parent_nom_user']) ?></span>
                          <span class="reply-preview-text"><?= htmlspecialchars(forum_preview_text($msg['parent_contenu'] ?? '', count($imagesByMessage[(int)$msg['parent_id']] ?? []))) ?></span>
                        </div>
                      </div>
                    <?php endif; ?>
                    <?php $msg_images = $imagesByMessage[(int)$msg['message_id']] ?? []; ?>
                    <?php if (!empty($msg_images)): ?>
                      <div class="bubble-images bubble-images-<?= count($msg_images) ?>">
                        <?php foreach ($msg_images as $img_path): ?>
                          <img src="<?= htmlspecialchars($img_path) ?>" alt="Image jointe" class="bubble-img"
                               onclick="openForumImageModal('<?= htmlspecialchars($img_path, ENT_QUOTES) ?>')">
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                    <?php if (trim($msg['contenu']) !== ''): ?>
                    <div class="bubble-content"><?= render_forum_message($msg['contenu']) ?></div>
                    <?php endif; ?>
                    <?php if ($msg['modifie']): ?>
                      <div class="bubble-footer"><span class="bubble-edited">✏️ modifié</span></div>
                    <?php endif; ?>
                  </div>
                  <?php if ($is_own && (int) $msg['reste_modif'] > 0 && (!$topic['verrouille'] || $is_admin)): ?>
                    <button type="button" class="btn-edit-tiny btn-action-hover" title="Modifier"
                      data-edit-id="<?= (int) $msg['message_id'] ?>" data-reste="<?= (int) $msg['reste_modif'] ?>">✏️</button>
                  <?php endif; ?>
                  <?php if (!(!$msg['auteur_supprime'] && $msg['user_id'] == $topic['user_id'] && $index === 0)): ?>
                    <?php if ($connected && ($msg['user_id'] == $uid || $is_admin)): ?>
                      <button type="button" class="btn-delete-tiny btn-action-hover"
                        onclick="deleteMessage(<?= $msg['message_id'] ?>)">🗑️</button>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>
              </div>
              <?php
              $next_msg = $messages[$index + 1] ?? null;
              $close_group = !$next_msg || ((int) $next_msg['user_id'] !== $current_user_id) ||
                ((strtotime($next_msg['date_message']) - $current_time) > 300);
              if ($close_group):
                ?>
              </div>
            </div>
          <?php
              endif;

              $previous_user_id = $current_user_id;
              $previous_time = $current_time;
        endforeach;
        ?>
      </div>
      <script>
        // Scroll immédiat vers le bas, exécuté dès que ce point du HTML est atteint
        // par le parseur — pas besoin d'attendre DOMContentLoaded (donc pas besoin
        // d'attendre les scripts Vanta/Three.js plus loin dans la page). Le conteneur
        // reste invisible (voir .messages-loading) tant que ce scroll n'a pas eu lieu,
        // pour ne jamais laisser voir le haut de la conversation avant le bon endroit.
        (function () {
          var mc = document.getElementById('messages-container');
          if (mc) {
            mc.scrollTop = mc.scrollHeight;
            mc.classList.remove('messages-loading');
          }
        })();
      </script>

      <?php if ($connected): ?>
        <?php if ($topic['verrouille'] && !$is_admin): ?>
          <div class="info-box">
            🔒 Ce sujet est verrouillé.
          </div>
        <?php else: ?>
          <div class="reply-form-box">
            <!-- Indicateur de réponse (caché par défaut) -->
            <div id="reply-indicator" style="display:none;">
              <span>↩ Répondre à <strong id="reply-indicator-name"></strong></span>
              <button type="button" class="clear-reply" onclick="clearReplyTarget()" style="cursor:pointer;color:#f35959;">⨉ Annuler</button>
            </div>
            <!-- Aperçu des images à joindre (max 2, caché si vide) -->
            <div id="forum-image-preview" class="forum-image-preview" style="display:none;"></div>
            <form method="post" class="reply-form" id="reply-form" enctype="multipart/form-data">
              <input type="hidden" name="reply" value="1">
              <?= fh_csrf_field() ?>
              <input type="hidden" name="parent_id" id="reply-parent-id" value="">
              <textarea maxlength="2000" name="contenu" id="reply-content" placeholder="Écris un message... (max 2000 caractères)"></textarea>
              <input type="file" id="forum-image-input" accept="image/*" multiple hidden>
              <button type="button" class="btn-add-image" id="btn-add-image" title="Ajouter une image (max 2, 5 Mo chacune)">
                <img style="width:fit-content;" src="assets/upload_img.svg">
              </button>
              <button type="submit" class="btn-send">Envoyer</button>
            </form>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <div class="info-box">
          ℹ️ <a href="login.php">Connecte-toi</a> pour envoyer un message
        </div>
      <?php endif; ?>
    </div>

    <p><a href="forum.php" class="back-link">← Retour au forum</a></p>
  </main>

  <!-- Modal pour agrandir les images jointes aux messages -->
  <div id="forumImageModal" class="modal" onclick="closeForumImageModal()">
    <span class="close">&times;</span>
    <img class="modal-content" id="forumModalImage">
  </div>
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
      color: 0xdba1b2,
      shininess: 25,
      waveHeight: 25,
      waveSpeed: 0.9,
      zoom: 0.9
    });
  </script>

  <script>
    // Auto-resize textarea
    function adjustHeight(el) {
      el.style.height = "auto";
      el.style.height = (el.scrollHeight) + "px";
    }
    (function () {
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
    })();

    document.addEventListener('DOMContentLoaded', () => {
      const textarea = document.getElementById('reply-content');
      const form = document.getElementById('reply-form');
      const messagesContainer = document.getElementById('messages-container');

      // ── Images jointes : bouton +, collage presse-papiers, retrait d'aperçu ──
      const forumImageInput = document.getElementById('forum-image-input');
      const btnAddImage = document.getElementById('btn-add-image');
      const forumImagePreviewBox = document.getElementById('forum-image-preview');

      if (btnAddImage && forumImageInput) {
        btnAddImage.addEventListener('click', () => forumImageInput.click());
        forumImageInput.addEventListener('change', (e) => {
          Array.from(e.target.files).forEach(addForumImageFile);
          forumImageInput.value = '';
        });
      }

      if (textarea) {
        textarea.addEventListener('paste', (e) => {
          const items = e.clipboardData?.items;
          if (!items) return;
          for (const item of items) {
            if (item.type && item.type.startsWith('image/')) {
              const file = item.getAsFile();
              if (file) addForumImageFile(file);
            }
          }
        });
      }

      if (forumImagePreviewBox) {
        forumImagePreviewBox.addEventListener('click', (e) => {
          const item = e.target.closest('.forum-image-preview-item');
          if (!item) return;
          const idx = parseInt(item.dataset.idx, 10);
          selectedForumImages.splice(idx, 1);
          renderForumImagePreview();
        });
      }

      // Envoi AJAX du message
      if (form) {
        form.addEventListener('submit', async (e) => {
          e.preventDefault();

          const contenu = textarea.value.trim();
          if (!contenu && selectedForumImages.length === 0) return;

          const formData = new FormData();
          formData.append('ajax', '1');
          formData.append('reply', '1');
          formData.append('contenu', contenu);
          const parentId = document.getElementById('reply-parent-id').value;
          if (parentId) formData.append('parent_id', parentId);
          const csrfEl = document.querySelector('input[name="csrf_token"]');
          if (csrfEl) formData.append('csrf_token', csrfEl.value);
          selectedForumImages.forEach(file => formData.append('images[]', file));

          // Bulle skeleton immédiate : plus d'attente silencieuse pendant la requête
          const sendBtn = form.querySelector('.btn-send');
          if (sendBtn) sendBtn.disabled = true;
          const skeletonBubble = addSkeletonBubble();

          try {
            const response = await fetch(window.location.href, {
              method: 'POST',
              body: formData
            });

            const text = await response.text();
            console.log('Response:', text);

            let data;
            try {
              data = JSON.parse(text);
            } catch (e) {
              console.error('Failed to parse JSON:', text.substring(0, 200));
              alert('Erreur serveur (réponse invalide)');
              return;
            }

            if (data.success) {
              // Ajouter le message au DOM
              addMessageToDOM(data.message);
              knownMessageIds.add(String(data.message.message_id));
              if (data.message.message_id > lastMessageId) lastMessageId = data.message.message_id;
              textarea.value = '';
              adjustHeight(textarea);
              selectedForumImages = [];
              renderForumImagePreview();

              // Auto-marquer les notifs de ce topic comme lues (important quand on est sur le même topic)
              const topic_id = <?php echo (int) $topic_id; ?>;
              const fd = new FormData();
              fd.append('topic_id', topic_id);
              const csrfEl2 = document.querySelector('input[name="csrf_token"]');
              if (csrfEl2) fd.append('csrf_token', csrfEl2.value);
              fetch('marquer_notifs_forum_lues.php', { method: 'POST', body: fd }).catch(() => {});

              // Scroll vers le bas
              messagesContainer.scrollTop = messagesContainer.scrollHeight;
            } else {
              alert(data.error || 'Erreur lors de l\'envoi');
            }
          } catch (err) {
            console.error('Fetch error:', err);
            alert('Erreur de connexion: ' + err.message);
          } finally {
            removeSkeletonBubble(skeletonBubble);
            if (sendBtn) sendBtn.disabled = false;
          }
        });
      }
    });
    
    function linkify(text) {
    return text.replace(
        /(https?:\/\/[^\s<>"'()]+)/gi,
        '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>'
      );
    }

    // ── Gestion des images jointes au message (max 2, 5 Mo chacune) ──
    let selectedForumImages = []; // File[]

    function addForumImageFile(file) {
      if (!file.type || !file.type.startsWith('image/')) return;
      if (selectedForumImages.length >= 2) {
        showForumUploadError('Maximum 2 images par message.');
        return;
      }
      if (file.size > 5 * 1024 * 1024) {
        showForumUploadError('Image trop volumineuse (max 5 Mo).');
        return;
      }
      selectedForumImages.push(file);
      renderForumImagePreview();
    }

    function renderForumImagePreview() {
      const box = document.getElementById('forum-image-preview');
      if (!box) return;
      box.innerHTML = '';
      if (selectedForumImages.length === 0) {
        box.style.display = 'none';
        return;
      }
      box.style.display = 'flex';
      selectedForumImages.forEach((file, idx) => {
        const url = URL.createObjectURL(file);
        const item = document.createElement('div');
        item.className = 'forum-image-preview-item';
        item.dataset.idx = idx;
        item.title = 'Supprimer';
        item.innerHTML = `<img src="${url}" alt="Aperçu"><div class="forum-image-preview-overlay">Supprimer</div>`;
        box.appendChild(item);
      });
    }

    function showForumUploadError(msg) {
      const box = document.getElementById('forum-image-preview');
      if (!box) return;
      box.style.display = 'flex';
      const err = document.createElement('div');
      err.className = 'forum-upload-error';
      err.textContent = msg;
      box.appendChild(err);
      setTimeout(() => {
      err.remove();
      // Si plus aucune image en attente ni erreur, on masque le conteneur
      if (selectedForumImages.length === 0 && box.children.length === 0) {
        box.style.display = 'none';
      }
      }, 3000);
    }

    // ── Modale d'agrandissement des images jointes aux messages ──
    function openForumImageModal(src) {
      const modal = document.getElementById('forumImageModal');
      document.getElementById('forumModalImage').src = src;
      modal.style.display = 'flex';
    }

    function closeForumImageModal() {
      document.getElementById('forumImageModal').style.display = 'none';
    }

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') closeForumImageModal();
    });

    
    function setReplyTarget(messageId, authorName, previewText) {
      document.getElementById('reply-parent-id').value = messageId;
      const indicator = document.getElementById('reply-indicator');
      document.getElementById('reply-indicator-name').textContent = authorName;
      indicator.style.display = 'flex';
      document.getElementById('reply-content').focus();
    }

    function clearReplyTarget() {
        document.getElementById('reply-parent-id').value = '';
        document.getElementById('reply-indicator').style.display = 'none';
    }

    // Bouton ↩ des messages ajoutés en direct (plus de JavaScript dans l'attribut HTML)
    document.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-reply-id]');
      if (!btn) return;
      setReplyTarget(btn.dataset.replyId, btn.dataset.replyAuthor, '');
    });

    function truncateWords(text, maxWords = 6) {
      const words = text.trim().split(/\s+/);
      if (words.length <= maxWords) return text;
      return words.slice(0, maxWords).join(' ') + '…';
    }

    function forumPreviewText(contenu, images) {
      const text = (contenu || '').trim();
      if (text) return text;
      const n = images ? images.length : 0;
      if (n > 0) return n > 1 ? `📷 ${n} images` : '📷 Image';
      return '';
    }

    // ── Bulle skeleton pendant l'envoi (remplace l'attente silencieuse) ──
    function addSkeletonBubble() {
      const container = document.getElementById('messages-container');
      const lastGroup = container.querySelector('.message-group:last-child');

      const wrapper = document.createElement('div');
      wrapper.className = 'bubble-wrapper own skeleton-bubble-wrapper';
      wrapper.innerHTML = `
          <div class="bubble-with-actions">
              <div class="message-bubble skeleton-bubble">
                  <div class="skeleton-msg-line skeleton-msg-line-1"></div>
                  <div class="skeleton-msg-line skeleton-msg-line-2"></div>
              </div>
          </div>`;

      if (lastGroup && lastGroup.classList.contains('own')) {
          lastGroup.querySelector('.group-messages').appendChild(wrapper);
      } else {
          const newGroup = document.createElement('div');
          newGroup.className = 'message-group own';
          newGroup.innerHTML = `
              <div class="group-header">
                  <span class="author-name">Toi</span>
                  <span class="group-time">…</span>
              </div>
              <div class="group-messages"></div>`;
          newGroup.querySelector('.group-messages').appendChild(wrapper);
          container.appendChild(newGroup);
      }

      container.scrollTop = container.scrollHeight;
      return wrapper;
    }

    function removeSkeletonBubble(bubble) {
      if (!bubble) return;
      const group = bubble.closest('.message-group');
      bubble.remove();
      if (group && !group.querySelector('.bubble-wrapper')) {
          group.remove();
      }
    }

    function addMessageToDOM(message) {
      const container = document.getElementById('messages-container');
      const lastGroup = container.querySelector('.message-group:last-child');
      const isOwn = message.is_own;

      // Preview du parent — intégré dans la bulle
      let parentHtml = '';
      if (message.parent_preview) {
          const prev = message.parent_preview;
          const previewText = truncateWords(prev.contenu); // déjà échappé côté serveur
          parentHtml = `
          <div class="bubble-reply-preview-outer">
              <div class="bubble-reply-preview-inner">
                  <span class="reply-preview-author">${escapeHtml(prev.nom_user)}</span>
                  <span class="reply-preview-text">${previewText}</span>
              </div>
          </div>`;
      }

      // Bouton reply (jamais sur nos propres messages)
      const replyBtn = (!isOwn && <?php echo json_encode($connected); ?> && !<?php echo json_encode((bool)$topic['verrouille']); ?>)
          ? `<button type="button" class="btn-reply-tiny btn-action-hover" data-reply-id="${parseInt(message.message_id, 10)}" data-reply-author="${escapeAttr(message.nom_user)}">↩</button>`
          : '';

      // Bouton delete
      const deleteBtn = message.can_delete
          ? `<button type="button" class="btn-delete-tiny btn-action-hover" onclick="deleteMessage(${message.message_id})">🗑️</button>`
          : '';

      // Bouton modifier (seulement sur nos propres messages)
      const editBtn = isOwn
          ? `<button type="button" class="btn-edit-tiny btn-action-hover" title="Modifier" data-edit-id="${parseInt(message.message_id, 10)}" data-reste="<?= FH_FORUM_DELAI_MODIF ?>">✏️</button>`
          : '';

      // Images jointes — affichées sous la référence de réponse, au-dessus du texte
      let imagesHtml = '';
      if (message.images && message.images.length > 0) {
          const imgsMarkup = message.images.map(img => {
              const safeSrc = escapeHtml(img).replace(/'/g, "\\'");
              return `<img src="${escapeHtml(img)}" alt="Image jointe" class="bubble-img" onclick="openForumImageModal('${safeSrc}')">`;
          }).join('');
          imagesHtml = `<div class="bubble-images bubble-images-${message.images.length}">${imgsMarkup}</div>`;
      }

      const contentHtml = message.contenu
          ? `<div class="bubble-content">${linkify(message.contenu)}</div>` // déjà échappé côté serveur
          : '';

      const wrapper = document.createElement('div');
      wrapper.className = `bubble-wrapper ${isOwn ? 'own' : 'other'}`;
      wrapper.innerHTML = `
          <div class="bubble-with-actions">
              ${replyBtn}
              <div class="message-bubble${message.parent_id ? ' is-reply' : ''}" data-message-id="${message.message_id}" data-timestamp="${message.timestamp}">
                  ${parentHtml}
                  ${imagesHtml}
                  ${contentHtml}
                  ${message.modifie ? MENTION_MODIFIE : ''}
              </div>
              ${editBtn}
              ${deleteBtn}
          </div>`;

      // Réponse = nouveau groupe forcé
      const forceNewGroup = !!message.parent_id;

      if (!forceNewGroup && lastGroup && lastGroup.classList.contains(isOwn ? 'own' : 'other')) {
          lastGroup.querySelector('.group-messages').appendChild(wrapper);
      } else {
          const newGroup = document.createElement('div');
          newGroup.className = `message-group ${isOwn ? 'own' : 'other'}${message.parent_id ? ' is-reply-group' : ''}`;
          newGroup.innerHTML = `
              <div class="group-header">
                  <span class="author-name">${escapeHtml(message.nom_user)}</span>
                  <span class="group-time">${message.date_formatted}</span>
              </div>
              <div class="group-messages"></div>`;
          newGroup.querySelector('.group-messages').appendChild(wrapper);
          container.appendChild(newGroup);
      }

      wrapper.style.animation = 'fadeIn 0.3s ease';
      programmerFinModif(wrapper.querySelector('[data-edit-id]'));
      clearReplyTarget();
    }

    function escapeHtml(text) {
      const div = document.createElement('div');
      div.textContent = text;
      return div.innerHTML;
    }

    // Échappement pour une valeur placée DANS un attribut HTML (guillemets inclus)
    function escapeAttr(text) {
      return String(text ?? '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    // ---- Modification de son message (15 minutes après l'envoi) ----
    const MENTION_MODIFIE = '<div class="bubble-footer"><span class="bubble-edited">✏️ modifié</span></div>';

    // Remplace le texte d'une bulle (contenu déjà échappé côté serveur) et ajoute la mention « modifié »
    function majMessage(messageId, contenu) {
      const bubble = document.querySelector(`.message-bubble[data-message-id="${messageId}"]`);
      if (!bubble || bubble.classList.contains('en-modification')) return;
      let zone = bubble.querySelector('.bubble-content');
      if (!contenu) {
        zone?.remove();
      } else {
        if (!zone) {
          zone = document.createElement('div');
          zone.className = 'bubble-content';
          bubble.insertBefore(zone, bubble.querySelector('.bubble-footer'));
        }
        zone.innerHTML = linkify(contenu);
      }
      if (!bubble.querySelector('.bubble-footer')) bubble.insertAdjacentHTML('beforeend', MENTION_MODIFIE);
    }

    // Retire le bouton ✏️ quand les 15 minutes sont passées
    function programmerFinModif(btn) {
      if (btn) setTimeout(() => btn.remove(), parseInt(btn.dataset.reste, 10) * 1000);
    }

    document.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-edit-id]');
      if (btn) modifierMessage(btn.dataset.editId);
    });

    function modifierMessage(messageId) {
      const bubble = document.querySelector(`.message-bubble[data-message-id="${messageId}"]`);
      if (!bubble || bubble.classList.contains('en-modification')) return;
      const zone = bubble.querySelector('.bubble-content');
      bubble.classList.add('en-modification');

      const boite = document.createElement('div');
      boite.className = 'edit-box';
      boite.innerHTML = `
          <textarea class="edit-textarea" maxlength="2000"></textarea>
          <div class="edit-actions">
              <button type="button" class="edit-annuler">Annuler</button>
              <button type="button" class="edit-enregistrer">Enregistrer</button>
          </div>`;
      const champ = boite.querySelector('textarea');
      const btnEnregistrer = boite.querySelector('.edit-enregistrer');
      champ.value = zone ? zone.textContent : '';
      bubble.appendChild(boite);
      adjustHeight(champ);
      champ.addEventListener('input', () => adjustHeight(champ));
      champ.focus();
      champ.setSelectionRange(champ.value.length, champ.value.length);

      const fermer = () => {
        boite.remove();
        bubble.classList.remove('en-modification');
      };

      const enregistrer = async () => {
        if (btnEnregistrer.disabled) return;
        btnEnregistrer.disabled = true;
        const formData = new FormData();
        formData.append('ajax', '1');
        formData.append('edit_message_ajax', '1');
        formData.append('message_id', messageId);
        formData.append('contenu', champ.value.trim());
        const csrfElEdit = document.querySelector('input[name="csrf_token"]');
        if (csrfElEdit) formData.append('csrf_token', csrfElEdit.value);

        try {
          const response = await fetch(window.location.href, { method: 'POST', body: formData });
          const data = await response.json();
          if (data.success) {
            fermer();
            if (data.change) majMessage(messageId, data.contenu);
          } else {
            alert(data.error || 'Erreur lors de la modification');
          }
        } catch (err) {
          console.error('Erreur modification:', err);
          alert('Erreur de connexion');
        } finally {
          btnEnregistrer.disabled = false;
        }
      };

      btnEnregistrer.addEventListener('click', enregistrer);
      boite.querySelector('.edit-annuler').addEventListener('click', fermer);
      champ.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && e.ctrlKey) enregistrer();
        if (e.key === 'Escape') fermer();
      });
    }

    // ---- Signalement d'un message : clic droit sur la bulle (appui long sur mobile) ----
    let menuSignalement = null;

    function fermerMenuSignalement() {
      const menu = menuSignalement;
      menuSignalement = null;
      if (!menu) return;
      // Le message d'information disparaît en fondu, le menu se ferme directement
      if (menu.classList.contains('menu-signalement-info')) {
        menu.classList.add('disparait');
        setTimeout(() => menu.remove(), 500);
      } else {
        menu.remove();
      }
    }

    // Place le menu au point cliqué sans le laisser sortir de l'écran
    function placerMenuSignalement(x, y) {
      const zoom = parseFloat(getComputedStyle(document.documentElement).zoom) || 1;
      const taille = menuSignalement.getBoundingClientRect();
      menuSignalement.style.left = Math.max(8, Math.min(x, window.innerWidth - taille.width - 8)) / zoom + 'px';
      menuSignalement.style.top = Math.max(8, Math.min(y, window.innerHeight - taille.height - 8)) / zoom + 'px';
    }

    function ouvrirMenuSignalement(messageId, x, y) {
      fermerMenuSignalement();
      menuSignalement = document.createElement('div');
      menuSignalement.className = 'menu-signalement';
      menuSignalement.innerHTML = '<button type="button" class="btn-signaler">🚩 Signaler</button>';
      document.body.appendChild(menuSignalement);
      placerMenuSignalement(x, y);
      menuSignalement.querySelector('.btn-signaler').addEventListener('click', () => demanderRaison(messageId, x, y));
    }

    function demanderRaison(messageId, x, y) {
      menuSignalement.innerHTML = `
          <textarea maxlength="500" rows="2" placeholder="Raison (facultatif)"></textarea>
          <div class="menu-signalement-actions">
              <button type="button" class="signal-annuler">Annuler</button>
              <button type="button" class="signal-envoyer">Envoyer</button>
          </div>`;
      placerMenuSignalement(x, y);
      const menu = menuSignalement;
      const champ = menu.querySelector('textarea');
      const btnEnvoyer = menu.querySelector('.signal-envoyer');
      champ.focus();
      menu.querySelector('.signal-annuler').addEventListener('click', fermerMenuSignalement);

      btnEnvoyer.addEventListener('click', async () => {
        btnEnvoyer.disabled = true;
        const formData = new FormData();
        formData.append('message_id', messageId);
        formData.append('raison', champ.value.trim());
        const csrfElSig = document.querySelector('input[name="csrf_token"]');
        if (csrfElSig) formData.append('csrf_token', csrfElSig.value);

        let texte;
        try {
          const response = await fetch('signaler_message_forum.php', { method: 'POST', body: formData });
          const data = await response.json();
          texte = data.success ? '✅ Merci, le message a été signalé.' : '⚠️ ' + (data.error || 'Erreur lors du signalement');
        } catch (err) {
          console.error('Erreur signalement:', err);
          texte = '⚠️ Erreur de connexion';
        }
        menu.textContent = texte;
        menu.classList.add('menu-signalement-info');
        setTimeout(() => { if (menuSignalement === menu) fermerMenuSignalement(); }, 2500);
      });
    }

    // Seulement sur les messages des autres. Le menu normal du navigateur reste sur les liens,
    // les images et le texte sélectionné (pour pouvoir copier).
    function bulleSignalable(cible) {
      if (cible.closest('a, img')) return null;
      return cible.closest('.bubble-wrapper.other .message-bubble');
    }

    document.addEventListener('contextmenu', (e) => {
      const bubble = bulleSignalable(e.target);
      if (!bubble || String(window.getSelection())) return;
      e.preventDefault();
      ouvrirMenuSignalement(bubble.dataset.messageId, e.clientX, e.clientY);
    });

    // iPhone : pas d'événement « clic droit », on détecte l'appui long
    let appuiLong = null;
    let ouvertParAppui = false;
    let finAppui = 0;
    document.addEventListener('touchstart', (e) => {
      const bubble = bulleSignalable(e.target);
      if (!bubble || e.touches.length !== 1) return;
      const { clientX, clientY } = e.touches[0];
      appuiLong = setTimeout(() => {
        if (menuSignalement) return;
        ouvrirMenuSignalement(bubble.dataset.messageId, clientX, clientY);
        ouvertParAppui = true;
      }, 600);
    }, { passive: true });
    ['touchmove', 'touchend', 'touchcancel'].forEach(ev =>
      document.addEventListener(ev, () => {
        clearTimeout(appuiLong);
        if (ouvertParAppui && ev !== 'touchmove') {
          ouvertParAppui = false;
          finAppui = Date.now();
        }
      }, { passive: true }));

    // Fermeture : clic ailleurs, Échap ou défilement (sauf pendant la saisie de la raison)
    document.addEventListener('mousedown', (e) => {
      if (Date.now() - finAppui < 500) return; // doigt relâché après l'appui long
      if (menuSignalement && !menuSignalement.contains(e.target)) fermerMenuSignalement();
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') fermerMenuSignalement();
    });
    document.getElementById('messages-container')?.addEventListener('scroll', () => {
      if (menuSignalement?.querySelector('.btn-signaler')) fermerMenuSignalement();
    });

    // ---- Suppression AJAX (temps réel, sans rechargement) ----
    async function deleteMessage(messageId) {
      if (!confirm('Supprimer ce message ?')) return;

      const formData = new FormData();
      formData.append('ajax', '1');
      formData.append('delete_message_ajax', '1');
      formData.append('message_id', messageId);
      const csrfElDel = document.querySelector('input[name="csrf_token"]');
      if (csrfElDel) formData.append('csrf_token', csrfElDel.value);

      try {
        const response = await fetch(window.location.href, { method: 'POST', body: formData });
        const data = await response.json();

        if (data.success) {
          const bubble = document.querySelector(`.message-bubble[data-message-id="${messageId}"]`);
          if (bubble) {
            const wrapper = bubble.closest('.bubble-wrapper') ?? bubble;
            const groupMessages = wrapper.closest('.group-messages');
            wrapper.remove();
            if (groupMessages && !groupMessages.querySelector('.bubble-wrapper')) {
              groupMessages.closest('.message-group')?.remove();
            }
          }
          // Mettre à jour le last_message_id si nécessaire
          updateLastMessageId();
        } else {
          alert(data.error || 'Erreur lors de la suppression');
        }
      } catch (err) {
        console.error('Erreur suppression:', err);
        alert('Erreur de connexion');
      }
    }

    function updateLastMessageId() {
      const bubbles = document.querySelectorAll('.message-bubble[data-message-id]');
      let max = 0;
      bubbles.forEach(b => {
        const id = parseInt(b.dataset.messageId || 0);
        if (id > max) max = id;
      });
      lastMessageId = max;
    }

    // Afficher l'heure au survol en haut à gauche d'une bulle de message, eh ouais, on plagie discord maintenant
    // récupération directe DEPUIS la BDD (M.Jallon le goat)
    let currentHoverBubble = null;

    document.addEventListener('mouseover', (e) => {
      const bubble = e.target.closest('.message-bubble');

      // Si on change de bulle, nettoyer l'ancienne
      if (currentHoverBubble && currentHoverBubble !== bubble) {
        const oldTime = currentHoverBubble.querySelector('.hover-time');
        if (oldTime) oldTime.remove();
      }

      if (bubble && bubble.dataset.time && !bubble.querySelector('.hover-time')) {
        currentHoverBubble = bubble;
        const timeStr = bubble.dataset.time;

        const timeSpan = document.createElement('span');
        timeSpan.className = 'hover-time';
        timeSpan.textContent = timeStr;
        bubble.appendChild(timeSpan);
      }
    });
    // Vérifier si on sort vraiment de la bulle (pas juste un élément enfant)
    document.addEventListener('mouseout', (e) => {
      const bubble = e.target.closest('.message-bubble');
      if (bubble && !bubble.contains(e.relatedTarget)) {
        const hoverTime = bubble.querySelector('.hover-time');
        if (hoverTime) {
          hoverTime.remove();
        }
        if (currentHoverBubble === bubble) {
          currentHoverBubble = null;
        }
      }
    });

    // ---- Polling temps réel : récupère les nouveaux messages toutes les 3 secondes ----
    let lastMessageId = <?php echo (int) $last_msg_id; ?>;
    let derniereVerif = <?= $heure_page ?>; // heure de la base, pour retrouver les messages modifiés
    let pollingActive = true;
    let pollingTimer = null;
    let knownMessageIds = new Set();

    async function pollNewMessages() {
      if (!pollingActive) return;
      try {
        const url = `forum_topic.php?topic_id=<?= (int) $topic_id ?>&poll=1&last_message_id=${lastMessageId}&modifs_depuis=${derniereVerif}`;
        const response = await fetch(url);
        const data = await response.json();

        if (data.success) {
          // Marquer les notifs de ce topic comme lues immédiatement
          const fd = new FormData();
          fd.append('topic_id', <?= (int) $topic_id ?>);
          const csrfElPoll = document.querySelector('input[name="csrf_token"]');
          if (csrfElPoll) fd.append('csrf_token', csrfElPoll.value);
          fetch('marquer_notifs_forum_lues.php', { method: 'POST', body: fd }).catch(() => {});

          // ── Détecter les messages supprimés ──
          if (Array.isArray(data.all_message_ids)) {
            const serverIds = new Set(data.all_message_ids.map(String));
            for (let id of knownMessageIds) {
              if (!serverIds.has(String(id))) {
                // Message supprimé - le retirer du DOM avec animation
                const bubble = document.querySelector(`.message-bubble[data-message-id="${id}"]`);
                if (bubble) {
                  const wrapper = bubble.closest('.bubble-wrapper') ?? bubble;
                  const group = wrapper.closest('.message-group');
                  wrapper.style.animation = 'fadeOut 0.3s ease';
                  setTimeout(() => {
                    wrapper.remove();
                    // Si le groupe n'a plus aucune bulle, le supprimer aussi (header inclus)
                    if (group && !group.querySelector('.bubble-wrapper')) {
                      group.remove();
                    }
                  }, 300);
                }
                knownMessageIds.delete(id);
              }
            }
          }

          // ── Mettre à jour les messages modifiés ──
          (data.modifies || []).forEach(m => majMessage(m.message_id, m.contenu));
          if (data.maintenant) derniereVerif = data.maintenant;

          // ── Ajouter les nouveaux messages ──
          if (data.messages && data.messages.length > 0) {
            const container = document.getElementById('messages-container');
            const wasAtBottom = (container.scrollHeight - container.scrollTop - container.clientHeight) < 60;

            data.messages.forEach(msg => {
              if (!document.querySelector(`.message-bubble[data-message-id="${msg.message_id}"]`)) {
                addMessageToDOM(msg);
                knownMessageIds.add(String(msg.message_id));
              }
              if (msg.message_id > lastMessageId) lastMessageId = msg.message_id;
            });

            if (wasAtBottom) {
              container.scrollTop = container.scrollHeight;
            }
          }
        }
      } catch (err) {
        // erreur réseau silencieuse
      }
      pollingTimer = setTimeout(pollNewMessages, 3000);
    }

    document.addEventListener('DOMContentLoaded', () => {
      // Retirer chaque bouton ✏️ à la fin de son délai
      document.querySelectorAll('[data-edit-id]').forEach(programmerFinModif);

      // Initialiser knownMessageIds avec les IDs des messages actuels affichés
      document.querySelectorAll('.message-bubble[data-message-id]').forEach(bubble => {
        knownMessageIds.add(bubble.dataset.messageId);
      });
      
      // Marquer automatiquement les notifs de ce topic comme lues
      const topic_id = <?php echo (int) $topic_id; ?>;
      const fd = new FormData();
      fd.append('topic_id', topic_id);
      const csrfElInit = document.querySelector('input[name="csrf_token"]');
      if (csrfElInit) fd.append('csrf_token', csrfElInit.value);
      fetch('marquer_notifs_forum_lues.php', { method: 'POST', body: fd }).catch(() => {});
      
      // Lien venant d'un signalement (#message-ID) : aller au message et le mettre en valeur
      const cibleHash = location.hash.match(/^#message-(\d+)$/);
      if (cibleHash) {
        setTimeout(() => {
          const bulleCible = document.querySelector(`.message-bubble[data-message-id="${cibleHash[1]}"]`);
          if (!bulleCible) return;
          bulleCible.scrollIntoView({ block: 'center' });
          bulleCible.classList.add('message-cible');
        }, 100);
      }

      // Scroll vers le dernier message au chargement
      const messagesContainer = document.getElementById('messages-container');
      if (messagesContainer && messagesContainer.scrollHeight > 0) {
        messagesContainer.scrollTop = messagesContainer.scrollHeight;
      }
      
      pollingTimer = setTimeout(pollNewMessages, 3000);
    });

    document.addEventListener('visibilitychange', () => {
      if (document.hidden) {
        pollingActive = false;
        if (pollingTimer) clearTimeout(pollingTimer);
      } else {
        pollingActive = true;
        pollNewMessages();
      }
    });

  </script>

  <style>
    /* dans forum_topic.css */
  </style>
</body>

</html>