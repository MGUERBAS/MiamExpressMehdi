<?php
// profile_proprio.php
session_start();
require_once 'db/config.php';
require_once 'upload_helper.php';
require_once 'csrf_helper.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/rate_limit_helper.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$uid = (int)$_SESSION['user_id'];
$msg = $_SESSION['msg'] ?? '';
if (isset($_SESSION['msg'])) unset($_SESSION['msg']);
$errors = [];
$delete_error = $_SESSION['delete_error'] ?? null;
if ($delete_error !== null) {
  $errors[] = $delete_error;
  unset($_SESSION['delete_error']);
}

$stmt = $conn->prepare("SELECT * FROM users WHERE user_id = ?");
$stmt->execute([$uid]);
$user = $stmt->fetch();
if (!$user) { abort_404('profil'); }

if (!$user['compte_actif']){
  header("Location: desactive.php"); 
  exit;
} 

$couleur_vanta_public = $user['couleur_vanta'] ?? '#7cc6e6';

$besoin_mdp_actuel = empty($_SESSION['google_connected']) || empty($user['google_id']);

$proprio_email_fictif_warning = ($user['email_fictif'] == 1);

if ($user['type_compte'] !== 'proprietaire') {
    header('Location: profile.php');
    exit;
}

// récupérer restaurants du proprio
$stmt_r = $conn->prepare("SELECT * FROM restaurants WHERE proprietaire_id = ? ORDER BY nom_restaurant");
$stmt_r->execute([$uid]);
$restaurants = $stmt_r->fetchAll(PDO::FETCH_ASSOC);

// AJAX : Renvoyer l'email de vérification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_resend_verify'])) {
    header('Content-Type: application/json; charset=utf-8');
  require_once 'mail_helper.php';
  if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'Jeton CSRF invalide']);
    exit;
  }
  $rl = fh_check_rate_limit($conn, $uid, 'envoi_mail_verif', 3, 3600);
    if (!$rl['allowed']) {
        echo json_encode(['success' => false, 'error' => 'Trop de demandes. Réessaie dans ' . fh_format_attente($rl['attendre']) . '.']);
        exit;
    }

    $sent = fh_send_verify_email($conn, $uid, $user['nom_user'], $user['email']);
    echo json_encode(['success' => $sent]);
    exit;
}

// AJAX : Demande de changement d'email 
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_change_email'])) {
    header('Content-Type: application/json; charset=utf-8');
    require_once 'mail_helper.php';
  if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'error' => 'Jeton CSRF invalide']);
    exit;
  }
  if (!fh_verifie_mot_de_passe_actuel($conn, $user, (string)($_POST['current_password'] ?? ''))) {
        echo json_encode(['success' => false, 'error' => 'Mot de passe actuel incorrect (ou trop de tentatives, réessaie dans quelques minutes).']);
        exit;
    }

    $new_email = trim($_POST['new_email'] ?? '');
    $is_fictif = fh_is_admin($conn) ? (int)($_POST['is_fictif'] ?? 0) : 0;

    if (mb_strlen($new_email) > 100 || !filter_var($new_email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'error' => 'Email invalide.']);
        exit;
    }
    $chk = $conn->prepare("SELECT user_id FROM users WHERE email = ? AND user_id != ?");
    $chk->execute([$new_email, $uid]);
    if ($chk->fetch()) {
        echo json_encode(['success' => false, 'error' => 'Cet email est déjà utilisé par un autre compte.']);
        exit;
    }

    if ($is_fictif && fh_is_admin($conn)) {
    $conn->prepare("UPDATE email_tokens SET used = 1 WHERE user_id = ? AND type = 'verify' AND used = 0")
         ->execute([$uid]);
    $conn->prepare("UPDATE users SET email = ?, email_fictif = 1, email_verifie = 1, email_verifie_at = NOW() WHERE user_id = ?")
         ->execute([$new_email, $uid]);
    echo json_encode(['success' => true, 'fictif' => true]);
    } else {
    $rl = fh_check_rate_limit($conn, $uid, 'envoi_mail_verif', 3, 3600);
    if (!$rl['allowed']) {
        echo json_encode(['success' => false, 'error' => 'Trop de demandes. Réessaie dans ' . fh_format_attente($rl['attendre']) . '.']);
        exit;
    }
    $sent = fh_send_verify_email($conn, $uid, $user['nom_user'], $new_email, 'change', $new_email);
    if ($sent) {
        $conn->prepare("UPDATE users SET email_fictif = 0, email_verifie = 0 WHERE user_id = ?")->execute([$uid]);
    }
    echo json_encode(['success' => $sent, 'fictif' => false]);
    }
    exit;
}

// Traitement formulaire principal 
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // Sauvegarde AJAX du formulaire principal (voir assets/unsaved_changes.js) :
  // pas de rechargement de page tant qu'aucune image n'est envoyée.
  $is_ajax_save = isset($_POST['ajax_unsaved_save']);

  // Vérification CSRF pour les actions POST (les AJAX sont traités séparément)
  if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    if ($is_ajax_save) {
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(['success' => false, 'message' => 'Jeton CSRF invalide.']);
      exit;
    }
    $_SESSION['msg'] = 'Jeton CSRF invalide.';
    header('Location: profile_proprio.php');
    exit;
  }
    if (isset($_POST['delete_photo'])) {
      if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
        $_SESSION['msg'] = 'Jeton CSRF invalide.';
        header('Location: profile_proprio.php');
        exit;
      }
        if ($user['photo_profil'] && file_exists($user['photo_profil'])) unlink($user['photo_profil']);
        $conn->prepare("UPDATE users SET photo_profil = NULL WHERE user_id = ?")->execute([$uid]);
        $_SESSION['msg'] = "Photo de profil supprimée.";
        header('Location: profile_proprio.php');
        exit;
    } else {
        $nom = trim($_POST['nom_user'] ?? '');
        $tel = trim($_POST['telephone'] ?? '');
        $adresse = trim($_POST['adresse_livraison'] ?? '');
        $description = trim($_POST['description_profil'] ?? '');
        $couleur_vanta_form = trim($_POST['couleur_vanta'] ?? '#7cc6e6');
        $new_pass = $_POST['motdepasse'] ?? '';
        $confirm_pass = $_POST['confirm_motdepasse'] ?? '';

        $mdp_actuel = $_POST['mdp_actuel'] ?? '';
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $couleur_vanta_form)) {
            $couleur_vanta_form = '#7cc6e6';
        }

        if ($nom === '') $errors[] = "Nom requis.";
        if (mb_strlen($nom) > 45) $errors[] = "Le nom ne doit pas dépasser 45 caractères.";
        if (preg_match('~https?://|www\.|[a-z0-9-]+\.(cc|com|net|ru|top|xyz|io)\b~i', $nom)) $errors[] = "Le nom ne peut pas contenir de lien.";
        if (preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $nom)) $errors[] = "Le nom ne peut pas contenir de caractères de contrôle Unicode.";
        
        if (mb_strlen($tel) > 20 || mb_strlen($adresse) > 255) $errors[] = "Téléphone ou adresse trop long.";
        if (mb_strlen($description) > 1000) $errors[] = "La description ne doit pas dépasser 1000 caractères.";
        if ($new_pass !== '') {
            if ($new_pass !== $confirm_pass) $errors[] = "Les mots de passe ne correspondent pas.";
            elseif (strlen($new_pass) < 8 || strlen($new_pass) > 72) $errors[] = "Le mot de passe doit contenir entre 8 et 72 caractères.";
            elseif (!fh_verifie_mot_de_passe_actuel($conn, $user, $mdp_actuel)) $errors[] = "Mot de passe actuel incorrect (ou trop de tentatives, réessaie dans quelques minutes).";
        }

        // Upload photo (sécurisé)
        $photo_path = $user['photo_profil'];
        $old_photo_path = null;

        if (empty($errors) && isset($_FILES['photo_profil']) && $_FILES['photo_profil']['error'] === UPLOAD_ERR_OK) {
          $upload_dir = 'uploads/profils/';
          if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);
          $res = fh_handle_image_upload($_FILES['photo_profil'], $upload_dir, 5242880);
          if ($res['success']) {
            $old_photo_path = $photo_path;
            $photo_path = $upload_dir . $res['filename'];
          } else {
            $errors[] = $res['error'] ?? "Erreur lors de l'upload.";
          }
        }

        if (empty($errors)) {
            if ($new_pass !== '') {
                $hash = password_hash($new_pass, PASSWORD_DEFAULT);
                $conn->prepare("UPDATE users SET nom_user=?, telephone=?, adresse_livraison=?, description_profil=?, photo_profil=?, couleur_vanta=?, motdepasse=?, session_version = session_version + 1 WHERE user_id=?")
                     ->execute([$nom, $tel, $adresse, $description, $photo_path, $couleur_vanta_form, $hash, $uid]);
            } else {
                $conn->prepare("UPDATE users SET nom_user=?, telephone=?, adresse_livraison=?, description_profil=?, photo_profil=?, couleur_vanta=? WHERE user_id=?")
                     ->execute([$nom, $tel, $adresse, $description, $photo_path, $couleur_vanta_form, $uid]);
            }

            if ($old_photo_path && $old_photo_path !== $photo_path && file_exists($old_photo_path)) {
                unlink($old_photo_path);
            }

            $couleur_vanta_public = $couleur_vanta_form;
            $_SESSION['nom_user'] = $nom;
            $_SESSION['adresse_livraison'] = $adresse;
            // Rafraîchir
            $stmt->execute([$uid]);
            $user = $stmt->fetch();
            // Cet appareil suit la nouvelle version ; les autres sessions seront déconnectées
            $_SESSION['session_version'] = (int)($user['session_version'] ?? 0);

            if ($is_ajax_save) {
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => true, 'message' => '✅ Profil mis à jour.']);
                exit;
            }

            $_SESSION['msg'] = "Profil mis à jour.";
            header('Location: profile_proprio.php');
            exit;
        } elseif ($is_ajax_save) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => implode(' ', $errors)]);
            exit;
        }
    }
}

// Token de changement d'email en attente
$pending_email = null;
$stmt_pending  = $conn->prepare("
    SELECT new_email FROM email_tokens
    WHERE user_id = ? AND type = 'verify' AND used = 0 AND expires_at > NOW() AND new_email IS NOT NULL
    ORDER BY created_at DESC LIMIT 1
");
$stmt_pending->execute([$uid]);
$row_pending = $stmt_pending->fetch();
if ($row_pending && !$user['email_fictif']) $pending_email = $row_pending['new_email'];
?>
<!doctype html>
<html lang="fr">
<head>
  <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
  <meta charset="utf-8">
  <title>Profil - Propriétaire</title>
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="profil_image.css">
  <link rel="stylesheet" href="assets/unsaved_changes.css">
  <link rel="stylesheet" href="assets/profile_proprio.css">
</head>
<?php include 'sidebar.php'; ?>
<body>
  <audio id="player" autoplay loop> <source src="https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Account Settings Wii U System Music.mp3" type="audio/mpeg"> </audio>
  <?php include "slider_son.php"; ?>
  <style>
    #volume-slider { background: linear-gradient(135deg, #33b0d2ff, #58edf5ff); }
    #volume-button { background: linear-gradient(135deg, #33b0d2ff, #58edf5ff); }
  </style>
<main class="container">
  <h2>Mon profil - Propriétaire</h2>

  <?php if ($msg): ?><div class="success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <?php if (!empty($errors)): ?><div class="error"><?php foreach($errors as $e) echo "<div>".htmlspecialchars($e)."</div>"; ?></div><?php endif; ?>

  <div class="profile-preview">
    <div class="current-photo">
      <?php if ($user['photo_profil'] && file_exists($user['photo_profil'])): ?>
        <img src="<?= htmlspecialchars($user['photo_profil']) ?>" alt="Photo actuelle">
      <?php else: ?>
        <div class="default-photo"><?= strtoupper(substr($user['nom_user'], 0, 2)) ?></div>
      <?php endif; ?>
    </div>
    <a href="profil_public.php?user_id=<?= $uid ?>" class="btn-public-profile">👁️ Voir mon profil public</a>
  </div>

  <!-- section email + vérif-->
  <div class="email-section">
    <h4>📧 Adresse email</h4>
    <?php if ($proprio_email_fictif_warning): ?>
  <div class="proprio-fictif-alert">
    ⚠️ <strong>Action requise :</strong> Ton compte propriétaire utilise actuellement une adresse email fictive. 
    Tu dois renseigner une vraie adresse email pour continuer à utiliser toutes les fonctionnalités 
    (vérification de restaurant, etc.).<br>
    Utilise la section <em>"Modifier mon adresse email"</em> ci-dessous pour la mettre à jour.
  </div>
  <?php endif; ?>

    <div class="email-current-row">
      <span class="email-address"><?= htmlspecialchars($user['email']) ?></span>
      <?php if ($user['email_fictif']): ?>
        <span class="badge-email fictif">📝 Fictive</span>
      <?php elseif ($user['email_verifie']): ?>
        <span class="badge-email verifie">✅ Vérifiée</span>
      <?php else: ?>
        <span class="badge-email non-verifie">⚠️ Non vérifiée</span>
      <?php endif; ?>
    </div>

    <?php if ($pending_email): ?>
      <div class="pending-email-box">
        ⏳ Un email de confirmation a été envoyé à <strong><?= htmlspecialchars($pending_email) ?></strong>.<br>
        Clique sur le lien reçu pour valider le changement.
      </div>
    <?php endif; ?>

    <?php if (!$user['email_fictif'] && !$user['email_verifie']): ?>
      <div class="verify-alert">
        <p>Ton adresse email n'a pas encore été vérifiée. Certaines fonctionnalités peuvent être limitées.</p>
        <button type="button" class="btn-resend" id="btn-resend-verify">
          📨 Renvoyer l'email de vérification
        </button>
        <div id="resend-msg" class="inline-msg" style="display:none;"></div>
      </div>
    <?php endif; ?>

    <details class="change-email-details" <?= $proprio_email_fictif_warning ? 'open' : '' ?>>
      <summary>✏️ Modifier mon adresse email</summary>
      <div class="change-email-form">
        <p class="change-email-info">
          Saisis ta nouvelle adresse email ci-dessous.<br>
          Tu es propriétaire de restaurants, elle ne peut pas être <strong>fictive</strong>.
        </p>
        <input type="email" id="new-email-input" placeholder="Nouvelle adresse email" autocomplete="email">
        
        <?php if ($besoin_mdp_actuel): ?>
        <input type="password" id="current-password-email" placeholder="Mot de passe actuel" autocomplete="current-password">
        <?php endif; ?>
        <button type="button" class="btn-change-email" id="btn-change-email">
          Enregistrer la nouvelle adresse
        </button>
        <div id="change-email-msg" class="inline-msg" style="display:none;"></div>
      </div>
    </details>
  </div>

  <form method="post" action="profile_proprio.php" class="form" id="profile-form" enctype="multipart/form-data">
    <?= fh_csrf_field() ?>
    <input type="text"  maxlength="45" name="nom_user"  required value="<?= htmlspecialchars($_POST['nom_user'] ?? $user['nom_user']) ?>"><br>
    <input type="text"  name="telephone" placeholder="Téléphone" value="<?= htmlspecialchars($_POST['telephone'] ?? $user['telephone'] ?? '') ?>">
    <input type="text"  name="adresse_livraison" placeholder="Adresse de livraison" value="<?= htmlspecialchars($_POST['adresse_livraison'] ?? $user['adresse_livraison'] ?? '') ?>" data-address-autocomplete>
    <p style="color:rgba(0,0,0,0.75);font-size:1rem;margin-bottom:15px;">
      Compte créé le : <b><?= htmlspecialchars(date("d/m/Y H:i", strtotime($user['date_creation']))) ?></b>
    </p>

    <hr>
    <div class="section-photo">
      <h4 style="color:#000000cb;margin-top:1rem;">Photo de profil</h4>
      <input type="file" name="photo_profil" id="photo_profil" accept="image/*"><br>
      <div id="photo-preview" style="display:none;margin-top:10px;margin-bottom:15px;text-align:center;">
        <img id="preview-img" src="" alt="Aperçu" style="max-width:120px;height:120px;object-fit:cover;border-radius:50%;border:3px solid #ff6b6b;">
      </div>
      <?php if ($user['photo_profil'] && file_exists($user['photo_profil'])): ?>
        <button type="submit" name="delete_photo" value="1" class="btn-delete-photo" style="margin-top:10px;">🗑️ Supprimer la photo actuelle</button>
      <?php endif; ?>
        <?= fh_csrf_field() ?>
    </div>

    <hr>
    <div class="section-description">
      <h4 style="color:#000000cb;margin-top:1rem;">Description de votre profil</h4>
      <textarea name="description_profil" rows="4" placeholder="Parle de toi..."><?= htmlspecialchars($_POST['description_profil'] ?? $user['description_profil'] ?? '') ?></textarea><br>
    </div>

    <hr>
    <div class="section-couleur">
      <h4 style="color:#000000cb;margin-top:1rem;">Couleur du fond de votre profil public</h4>
      <input type="color" name="couleur_vanta" value="<?= htmlspecialchars($couleur_vanta_public) ?>" id="couleur_vanta" style="width:80px;height:40px;border:none;border-radius:8px;cursor:pointer;">
      <span id="color-preview-text" style="font-family:monospace;font-weight:700;color:rgba(0,0,0,0.75);"><?= htmlspecialchars($couleur_vanta_public) ?></span><br>
    </div>

    <hr>
    <?php if (!empty($user['google_id'])): ?>
      <p><small>ℹ️ Ton compte est lié à Google.</small><br>
        <?= empty($user['telephone']) && empty($user['adresse_livraison'])
            ? 'Tu peux définir un mot de passe pour te connecter aussi sans Google.'
            : 'Changer le mot de passe (laisser vide pour garder l\'actuel).' ?>
      </p>
    <?php else: ?>
      <p>Changer le mot de passe (laisser vide pour garder l'actuel)</p>
    <?php endif; ?>
    <?php if ($besoin_mdp_actuel): ?>
    <input type="password" name="mdp_actuel" placeholder="Mot de passe actuel (requis pour changer le mot de passe)" autocomplete="current-password"><br>
    <?php endif; ?>
    <input type="password" name="motdepasse" placeholder="<?= !empty($user['google_id']) ? 'Définir ou changer le mot de passe' : 'Nouveau mot de passe' ?>"><br>
    <input type="password" name="confirm_motdepasse" placeholder="Confirmer le mot de passe"><br>
  </form>

  <hr>
  <h3>Mes restaurants</h3>
  <div style="display:flex;gap:15px;justify-content:center;flex-wrap:wrap;margin-top:20px;">
    <a href="commandes_recues.php" class="btn-stat" style="margin:0;">🧾 Voir/Gérer les commandes</a>
    <a href="statistiques_vendeur.php" class="btn-stat" style="margin:0;">📊 Voir les statistiques</a>
  </div>
  <?php if (count($restaurants) > 0): ?>
    <div class="restaurant-cards">
      <?php foreach($restaurants as $r): ?>
        <div class="restaurant-card">
          <h4><?= htmlspecialchars($r['nom_restaurant']) ?></h4>
          <div class="card-buttons">
            <a href="vendor_edit_restaurant.php?restaurant_id=<?= $r['restaurant_id'] ?>">✏️ Modifier</a>
            <a href="menu.php?restaurant_id=<?= $r['restaurant_id'] ?>">👀 Voir</a>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <br><p>Tu n'as encore créé aucun restaurant.</p>
  <?php endif; ?>

  <a href="vendor_add_restaurant.php" class="btn" style="margin-top:25px;font-family:'HSR',sans-serif;background:var(--accent);color:white;border:none;border-radius:12px;padding:10px 18px;cursor:pointer;transition:all 0.3s ease;">+ Ajouter un restaurant</a>

    <hr>
    <h4>📦 Mes données personnelles</h4>
        <p style="font-size:0.9rem;color:#000000cb;">Télécharge l'ensemble de tes données conformément au RGPD (Art. 20).</p>
      <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;margin-bottom:10px;">
      <a href="export_mes_donnees.php?format=pdf" class="btn-export">
        🖨️ Exporter en PDF
      </a>
      <a href="export_mes_donnees.php?format=json" class="btn-export btn-export-json">
        ⬇️ Exporter en JSON
      </a>
      </div>
    
  <hr>
  <h4>Supprimer le compte</h4>
  <?php if ($user['user_id'] != 1): ?>
  <form method="post" action="delete_account.php" onsubmit="return confirm('Tu es sûr ? Cette action est IRRÉVERSIBLE.')">
    <?= fh_csrf_field() ?>
    <?php if ($besoin_mdp_actuel): ?>
    <input type="password" name="mdp_actuel" placeholder="Mot de passe actuel" autocomplete="current-password" required>
    <?php endif; ?>
    <button class="btn-del" type="submit">Supprimer mon compte</button>
  </form>
  <?php else: ?>
  <p>Vous ne pouvez pas supprimer votre compte.</p>
  <ul><li>ℹ️ Vous avez l'ID utilisateur n°1, par conséquent vous êtes administrateur et votre rôle est indispensable au fonctionnement du site.</li></ul>
  <?php endif; ?>

  <p style="margin-top:20px;margin-bottom:-10px;"><a href="home.php">← Retour</a></p>

<script src="assets/three.min.js"></script>
<script src="assets/vanta.waves.min.js"></script>
<script>
window.vantaEffect = VANTA.WAVES({
  el: "body", mouseControls: true, touchControls: true, gyroControls: false,
  minHeight: 885.00, minWidth: 200.00, scale: 1.00, scaleMobile: 1.00,
  color: 0x7cc6e6, shininess: 25, waveHeight: 25, waveSpeed: 0.9, zoom: 0.9
});

document.getElementById('photo_profil')?.addEventListener('change', function(e) {
  const file = e.target.files[0];
  if (file) {
    const reader = new FileReader();
    reader.onload = e => {
      document.getElementById('preview-img').src = e.target.result;
      document.getElementById('photo-preview').style.display = 'block';
    };
    reader.readAsDataURL(file);
  }
});

document.getElementById('couleur_vanta')?.addEventListener('input', function(e) {
  document.getElementById('color-preview-text').textContent = e.target.value;
});

// ── Renvoyer email de vérification ───────────────────────────
document.getElementById('btn-resend-verify')?.addEventListener('click', async function() {
  const btn   = this;
  const msgEl = document.getElementById('resend-msg');
  btn.disabled = true;
  btn.textContent = 'Envoi…';
  msgEl.style.display = 'none';
  try {
    const fd = new FormData();
    fd.append('ajax_resend_verify', '1');
    const csrfEl = document.querySelector('input[name="csrf_token"]');
    if (csrfEl) fd.append('csrf_token', csrfEl.value);
    const resp = await fetch('profile_proprio.php', { method: 'POST', body: fd });
    const data = await resp.json();
    msgEl.style.display = 'block';
    if (data.success) {
      msgEl.className   = 'inline-msg success';
      msgEl.textContent = '✅ Email de vérification renvoyé ! Vérifie ta boîte de réception.';
      btn.textContent   = 'Envoyé ✓';
    } else {
      msgEl.className   = 'inline-msg error';
      msgEl.textContent = '❌ Échec de l\'envoi. Réessaie dans un instant.';
      btn.disabled      = false;
      btn.textContent   = '📨 Renvoyer l\'email de vérification';
    }
  } catch(e) {
    msgEl.style.display = 'block';
    msgEl.className     = 'inline-msg error';
    msgEl.textContent   = '❌ Erreur réseau.';
    btn.disabled        = false;
    btn.textContent     = '📨 Renvoyer l\'email de vérification';
  }
});

// ── Changer l'email ───────────────────────────────────────────
document.getElementById('btn-change-email')?.addEventListener('click', async function() {
  const btn      = this;
  const newEmail = document.getElementById('new-email-input').value.trim();
  const isFictif = 0; // Les propriétaires ne peuvent pas utiliser un email fictif
  const msgEl    = document.getElementById('change-email-msg');

  if (!newEmail) {
    msgEl.style.display = 'block';
    msgEl.className     = 'inline-msg error';
    msgEl.textContent   = '❌ Saisis une adresse email.';
    return;
  }
  btn.disabled        = true;
  btn.textContent     = 'Enregistrement…';
  msgEl.style.display = 'none';
  try {
    const fd = new FormData();
    fd.append('ajax_change_email', '1');
    fd.append('new_email', newEmail);
    fd.append('is_fictif', isFictif);
    fd.append('current_password', document.getElementById('current-password-email')?.value || '');
    const csrfEl2 = document.querySelector('input[name="csrf_token"]');
    if (csrfEl2) fd.append('csrf_token', csrfEl2.value);
    const resp = await fetch('profile_proprio.php', { method: 'POST', body: fd });
    const data = await resp.json();
    msgEl.style.display = 'block';
    if (data.success) {
      if (data.fictif) {
        msgEl.className   = 'inline-msg success';
        msgEl.textContent = '✅ Adresse mise à jour immédiatement (email fictif).';
        setTimeout(() => location.reload(), 1500);
      } else {
        msgEl.className   = 'inline-msg success';
        msgEl.textContent = '📧 Un email de confirmation a été envoyé à ' + newEmail + '. Clique sur le lien pour valider.';
        btn.textContent   = 'Email envoyé ✓';
      }
    } else {
      msgEl.className   = 'inline-msg error';
      msgEl.textContent = '❌ ' + (data.error || 'Erreur inconnue.');
      btn.disabled      = false;
      btn.textContent   = 'Enregistrer la nouvelle adresse';
    }
  } catch(e) {
    msgEl.style.display = 'block';
    msgEl.className     = 'inline-msg error';
    msgEl.textContent   = '❌ Erreur réseau.';
    btn.disabled        = false;
    btn.textContent     = 'Enregistrer la nouvelle adresse';
  }
});
</script>

</main>
<script src="address-autocomplete.js"></script>
<script src="assets/unsaved_changes.js"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
  initUnsavedChangesTracker({
    form: '#profile-form',
    onReset: () => {
      const preview = document.getElementById('photo-preview');
      if (preview) preview.style.display = 'none';
      const colorInput = document.getElementById('couleur_vanta');
      const colorText = document.getElementById('color-preview-text');
      if (colorInput && colorText) colorText.textContent = colorInput.value;
    }
  });
});
</script>
</body>
</html>