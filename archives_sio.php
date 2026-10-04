<?php
// archives_sio.php
session_start();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
require_once 'db/config.php';
require_once 'csrf_helper.php';
require_once 'auth_helper.php';

$is_admin = fh_is_admin($conn);

define('LORE_SIO_MAX_TENTATIVES', 5); // essais de mot de passe par IP sur 5 minutes

// S'assurer que la ligne de config existe toujours (idempotent)
$conn->exec("INSERT IGNORE INTO lore_sio_config (id, mot_de_passe_hash) VALUES (1, NULL)");

// Jeton CSRF unique pour toute la page, lu en JS via l'ID #lore-csrf-token
$lore_csrf = fh_csrf_token();

/**
 * Le mot de passe est redemandé à CHAQUE rechargement complet de la page pour
 * tout visiteur non-admin (le flag est effacé juste avant le rendu HTML).
 * Une fois saisi, il reste valide tant que la page n'est pas rechargée.
 */
function lore_sio_session_valide(): bool {
    return !empty($_SESSION['archives_sio_authed']);
}
function lore_sio_touch_session(): void {
    $_SESSION['archives_sio_authed'] = true;
}

function lore_sio_json(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function lore_sio_csrf_ok(): bool {
    return isset($_POST['csrf_token'])
        && is_string($_POST['csrf_token'])
        && fh_verify_csrf($_POST['csrf_token']);
}

/** Garde commune des actions réservées à l'admin : admin + POST + CSRF. */
function lore_sio_exiger_admin_post(bool $is_admin): void {
    if (!$is_admin) {
        lore_sio_json(['success' => false, 'error' => 'Non autorisé.'], 403);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        lore_sio_json(['success' => false, 'error' => 'Méthode non autorisée.'], 405);
    }
    if (!lore_sio_csrf_ok()) {
        lore_sio_json(['success' => false, 'error' => 'Jeton CSRF invalide. Recharge la page et réessaie.']);
    }
}

// ══════════════════════════════════════════════════════════════
//  ENDPOINTS AJAX
//  (tout le contenu — même la liste des fiches — passe par AJAX, afin que rien
//   ne soit rendu côté serveur avant que le visiteur non-admin ait validé le
//   mot de passe DANS CETTE session de page)
// ══════════════════════════════════════════════════════════════
if (isset($_GET['ajax']) || isset($_POST['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_GET['ajax'] ?? $_POST['ajax'];
    if (!is_string($action)) {
        lore_sio_json(['success' => false, 'error' => 'Action inconnue.'], 400);
    }

    // ── Vérification du mot de passe (seule action accessible sans session valide) ──
    if ($action === 'verify_password') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            lore_sio_json(['success' => false, 'error' => 'Méthode non autorisée.'], 405);
        }
        if (!lore_sio_csrf_ok()) {
            lore_sio_json(['success' => false, 'error' => 'Jeton CSRF invalide. Recharge la page et réessaie.']);
        }

        // Anti force brute : mêmes règles que login.php (table tentatives_conn)
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';
        $stmt = $conn->prepare("
            SELECT COUNT(*) FROM tentatives_conn
            WHERE ip = ? AND email = 'archives_sio' AND attempt_time > (NOW() - INTERVAL 5 MINUTE)
        ");
        $stmt->execute([$ip]);
        if ((int)$stmt->fetchColumn() >= LORE_SIO_MAX_TENTATIVES) {
            lore_sio_json(['success' => false, 'error' => 'Trop de tentatives. Réessaie dans 5 minutes.'], 429);
        }

        $stmt = $conn->prepare("SELECT mot_de_passe_hash FROM lore_sio_config WHERE id = 1");
        $stmt->execute();
        $hash = $stmt->fetchColumn();
        if (!$hash) {
            lore_sio_json(['success' => false, 'error' => "Aucun mot de passe n'a encore été défini par l'administrateur."]);
        }

        $pass = (isset($_POST['password']) && is_string($_POST['password'])) ? $_POST['password'] : '';
        if ($pass !== '' && password_verify($pass, $hash)) {
            lore_sio_touch_session();
            lore_sio_json(['success' => true]);
        }

        $conn->prepare("INSERT INTO tentatives_conn (ip, email, attempt_time) VALUES (?, 'archives_sio', NOW())")->execute([$ip]);
        lore_sio_json(['success' => false, 'error' => 'Mot de passe incorrect.']);
    }

    // ── Toutes les actions suivantes nécessitent un accès valide ──
    if (!$is_admin && !lore_sio_session_valide()) {
        lore_sio_json(['success' => false, 'error' => 'session_expiree'], 401);
    }

    if ($action === 'list') {
        $stmt = $conn->query("
            SELECT f.fiche_id, f.titre, f.ligne_carrousel,
                   (SELECT i.chemin_fichier FROM lore_sio_image i
                    WHERE i.fiche_id = f.fiche_id ORDER BY RAND() LIMIT 1) AS image
            FROM lore_sio_fiche f
            ORDER BY f.fiche_id ASC
        ");
        $lignes = [1 => [], 2 => [], 3 => []];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $l = in_array((int)$f['ligne_carrousel'], [1, 2, 3], true) ? (int)$f['ligne_carrousel'] : 1;
            $lignes[$l][] = [
                'fiche_id' => (int)$f['fiche_id'],
                'titre'    => $f['titre'],
                'image'    => $f['image'],
            ];
        }
        lore_sio_json(['success' => true, 'lignes' => $lignes]);
    }

    if ($action === 'search') {
        $q = (isset($_GET['q']) && is_string($_GET['q'])) ? trim($_GET['q']) : '';
        if (mb_strlen($q) < 2) {
            lore_sio_json(['success' => true, 'results' => []]);
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $stmt = $conn->prepare("
            SELECT DISTINCT f.fiche_id, f.titre
            FROM lore_sio_fiche f
            LEFT JOIN lore_sio_bloc_contenu b ON b.fiche_id = f.fiche_id
            WHERE f.titre LIKE ? ESCAPE '\\\\' OR b.contenu LIKE ? ESCAPE '\\\\'
            ORDER BY f.titre
            LIMIT 15
        ");
        $stmt->execute([$like, $like]);
        lore_sio_json(['success' => true, 'results' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    // ── ÉTAPE 3 : lecture détaillée d'une fiche (titre, blocs, images, navigation) ──
    if ($action === 'fiche_detail') {
        $fid = (int)($_GET['fiche_id'] ?? 0);
        $stmt = $conn->prepare("SELECT * FROM lore_sio_fiche WHERE fiche_id = ?");
        $stmt->execute([$fid]);
        $fiche = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$fiche) {
            lore_sio_json(['success' => false, 'error' => 'Fiche introuvable.'], 404);
        }

        $stmtB = $conn->prepare("SELECT * FROM lore_sio_bloc_contenu WHERE fiche_id = ? ORDER BY ordre_affichage ASC, bloc_id ASC");
        $stmtB->execute([$fid]);
        $blocs = $stmtB->fetchAll(PDO::FETCH_ASSOC);

        $stmtI = $conn->prepare("SELECT * FROM lore_sio_image WHERE fiche_id = ? ORDER BY ordre_affichage ASC, image_id ASC");
        $stmtI->execute([$fid]);
        $images = $stmtI->fetchAll(PDO::FETCH_ASSOC);

        $stmtNav = $conn->query("SELECT fiche_id FROM lore_sio_fiche ORDER BY fiche_id ASC");
        $ids = $stmtNav->fetchAll(PDO::FETCH_COLUMN);
        $idx  = array_search($fid, $ids, true);
        $prev = ($idx !== false && $idx > 0) ? (int)$ids[$idx - 1] : null;
        $next = ($idx !== false && $idx < count($ids) - 1) ? (int)$ids[$idx + 1] : null;

        lore_sio_json([
            'success' => true,
            'fiche'   => $fiche,
            'blocs'   => $blocs,
            'images'  => $images,
            'prev_id' => $prev,
            'next_id' => $next,
        ]);
    }

    if ($action === 'create_fiche') {
        lore_sio_exiger_admin_post($is_admin);
        // Répartition aléatoire entre les 3 lignes dès la création
        $ligne = random_int(1, 3);
        $conn->prepare("INSERT INTO lore_sio_fiche (titre, ligne_carrousel) VALUES ('Nouvelle fiche', ?)")->execute([$ligne]);
        lore_sio_json(['success' => true, 'fiche_id' => (int)$conn->lastInsertId()]);
    }

    if ($action === 'update_password') {
        lore_sio_exiger_admin_post($is_admin);
        $new = (isset($_POST['new_password']) && is_string($_POST['new_password'])) ? $_POST['new_password'] : '';
        if (strlen($new) < 6) {
            lore_sio_json(['success' => false, 'error' => 'Mot de passe trop court (min. 6 caractères).']);
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $conn->prepare("UPDATE lore_sio_config SET mot_de_passe_hash = ?, date_modification = NOW() WHERE id = 1")->execute([$hash]);
        lore_sio_json(['success' => true]);
    }

    lore_sio_json(['success' => false, 'error' => 'Action inconnue.'], 400);
}

$fiche_id_ouverte = isset($_GET['fiche_id']) ? (int)$_GET['fiche_id'] : 0;
$lore_retour_site = isset($_SESSION['user_id']) ? 'home.php' : 'index.php';

// Chargement complet de page (pas une requête AJAX) : on redemande TOUJOURS le
// mot de passe aux non-admins.
if (!$is_admin) {
    unset($_SESSION['archives_sio_authed']);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Archives SIO - FoodHub</title>
  <link rel="stylesheet" href="assets/style.css">
  <script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
</head>
<body>

<?php include 'sidebar.php'; ?>

<!-- Jeton CSRF de la page : lu directement par ID en JS -->
<input type="hidden" id="lore-csrf-token" name="csrf_token" value="<?= htmlspecialchars($lore_csrf, ENT_QUOTES, 'UTF-8') ?>">

<!-- ══════════════════ MODAL MOT DE PASSE (transparent) ══════════════════
     Portail d'entrée pour les visiteurs (affiché dès le chargement, à CHAQUE
     rechargement, sauf admin) et panneau de changement de mot de passe pour
     l'admin (ouvert via le bouton 🔑). -->
<div id="lore-pass-modal" class="lore-modal<?= $is_admin ? '' : ' lore-modal-open' ?>">
  <div class="lore-modal-box">

    <!-- Sous-section "portail" (visiteur) -->
    <div id="lore-pass-gate-section" style="<?= $is_admin ? 'display:none;' : '' ?>">
      <h2>🗄️ Archives SIO</h2>
      <p>Cette page est réservée aux membres de la classe. Saisis le mot de passe pour continuer.</p>
      <form id="lore-gate-form" class="lore-modal-form" autocomplete="off">
        <input type="password" id="lore-gate-password" placeholder="Mot de passe" autocomplete="off" maxlength="200" required>
        <button class="btn" type="submit" id="lore-gate-submit">Entrer</button>
      </form>
      <div id="lore-gate-msg" class="lore-erreur" style="display:none;"></div>
      <p class="lore-modal-footlink"><a href="<?= htmlspecialchars($lore_retour_site) ?>">← Retour à FoodHub</a></p>
    </div>

    <?php if ($is_admin): ?>
    <!-- Sous-section "changement de mot de passe" (admin uniquement) -->
    <div id="lore-pass-admin-section" style="display:none;">
      <h2>🔑 Mot de passe des Archives</h2>
      <p>Ce mot de passe est demandé à tous les visiteurs non-admin, à chaque rechargement de la page.</p>
      <div class="lore-modal-form">
        <input type="password" id="lore-pass-new" placeholder="Nouveau mot de passe (min. 6 caractères)" autocomplete="new-password" maxlength="200">
        <div class="lore-modal-actions">
          <button type="button" class="btn" id="lore-pass-save">Enregistrer</button>
          <button type="button" class="btn-alt" id="lore-pass-cancel">Fermer</button>
        </div>
      </div>
      <div id="lore-pass-admin-msg" class="lore-pass-msg"></div>
    </div>
    <?php endif; ?>

  </div>
</div>

<!-- ══════════════════ CONTENU PRINCIPAL ══════════════════ -->
<main id="lore-main" class="lore-main<?= $is_admin ? '' : ' lore-hidden' ?>">

  <?php if ($is_admin): ?>
    <div class="lore-admin-bar">
      <button id="lore-pass-toggle" class="btn-alt" type="button" title="Changer le mot de passe des Archives">🔑</button>
    </div>
  <?php endif; ?>

  <!-- ── Titre + recherche + création (masqués pendant la lecture d'une fiche) ── -->
  <section id="lore-hero" class="lore-hero">
    <h1 class="lore-titre-page">Archives SIO</h1>

    <div class="lore-search-wrapper">
      <input type="text" id="lore-search-input" class="lore-search-input" placeholder="🔎 Chercher dans les archives..." autocomplete="off">
      <div id="lore-search-results" class="lore-search-results"></div>
    </div>

    <?php if ($is_admin): ?>
      <button id="lore-add-fiche" class="btn" type="button">+ Nouvelle fiche</button>
    <?php endif; ?>
  </section>

  <!-- ── Les 3 lignes de fiches, en défilement animé continu ── -->
  <section id="lore-carrousels">
    <?php foreach ([1, 2, 3] as $ligne): ?>
      <div class="lore-carrousel-wrapper" data-ligne="<?= $ligne ?>">
        <div class="lore-carrousel-track" id="lore-track-<?= $ligne ?>"></div>
      </div>
    <?php endforeach; ?>
  </section>

  <!-- ══════════════════ VUE DÉTAILLÉE D'UNE FICHE (dans la page, jamais de modal) ══════════════════ -->
  <section id="lore-detail" class="lore-detail">
    <h2 id="lore-detail-titre" class="lore-detail-titre"></h2>

    <div class="lore-images-carousel" id="lore-images-carrousel"></div>

    <div id="lore-blocs-container" class="lore-blocs-container"></div>
  </section>

</main>

<!-- ── Retour + navigation entre fiches : visibles UNIQUEMENT quand une fiche est ouverte ── -->
<button id="lore-detail-back" class="btn lore-detail-back" type="button">← Retour aux Archives</button>
<button id="lore-detail-prev" class="lore-detail-nav lore-detail-prev" type="button" aria-label="Fiche précédente">‹</button>
<button id="lore-detail-next" class="lore-detail-nav lore-detail-next" type="button" aria-label="Fiche suivante">›</button>

<script src="assets/three.min.js"></script>
<script src="assets\vanta.waves.min.js"></script>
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

<style>
:root {
  --lore-accent: #ff6b6b;
  --lore-accent2: #ff8c42;
  --lore-gap: 1.6rem;
}
.lore-hidden { display: none !important; }

body {
  background: none !important;
  overflow-x: clip;
}

/* ══════════════════════════════════════════════
   Boutons — cohérents avec home.php / menu.php
   ══════════════════════════════════════════════ */
.btn {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  padding: 1rem 1.8rem;
  margin: 0.35rem;
  font-size: 1rem;
  font-weight: 600;
  color: #fff;
  background: linear-gradient(135deg, var(--lore-accent), var(--lore-accent2));
  border: none;
  border-radius: 14px;
  cursor: pointer;
  text-decoration: none;
  box-shadow: 0 6px 18px rgba(0,0,0,0.18);
  transition: all 0.35s ease;
  position: relative;
  overflow: hidden;
  text-align: center;
  font-family: 'HSR', sans-serif;
}
.btn::after {
  content: "";
  position: absolute;
  top: 0; left: -100%;
  width: 100%; height: 100%;
  background: rgba(255,255,255,0.25);
  transition: all 0.4s ease;
  border-radius: 14px;
}
.btn:hover::after { left: 0; }
.btn:hover {
  transform: translateY(-4px) scale(1.03);
  box-shadow: 0 12px 25px rgba(0,0,0,0.25);
  background: linear-gradient(135deg, var(--lore-accent2), var(--lore-accent));
}
.btn:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }

.btn-alt {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  gap: 0.4rem;
  padding: 0.85rem 1.5rem;
  margin: 0.35rem;
  font-size: 0.95rem;
  font-weight: 600;
  color: #b33f3f;
  background: rgba(255, 217, 217, 0.28);
  border: 2px solid rgba(255, 107, 107, 0.3);
  border-radius: 14px;
  cursor: pointer;
  text-decoration: none;
  transition: all 0.3s ease;
  font-family: 'HSR', sans-serif;
}
.btn-alt:hover {
  background: rgba(255, 185, 185, 0.5);
  border-color: var(--lore-accent);
  transform: translateY(-2px);
  color: #922e2e;
}

/* ══════════════════════════════════════════════
   Modal mot de passe (transparent)
   ══════════════════════════════════════════════ */
.lore-modal {
  display: none;
  position: fixed;
  inset: 0;
  z-index: 20000;
  align-items: center;
  justify-content: center;
  padding: 2rem;
  background: rgba(20, 20, 20, 0.32);
  backdrop-filter: blur(6px);
}
.lore-modal.lore-modal-open { display: flex; animation: lore-fadein 0.25s ease; }

.lore-modal-box {
  max-width: 440px;
  width: 100%;
  text-align: center;
  margin: 0;
  background: rgba(255, 255, 255, 0.22);
  backdrop-filter: blur(22px);
  border: 1px solid rgba(255, 255, 255, 0.35);
  border-radius: 1.5rem;
  padding: 2.4rem 2.2rem;
  box-shadow: 0 20px 60px rgba(0, 0, 0, 0.35);
  animation: lore-scalein 0.3s cubic-bezier(.2,1,.3,1);
  color: #333;
}
.lore-modal-box h2 { color: var(--lore-accent); margin-bottom: 0.6rem; text-shadow: 1px 1px 3px rgba(255,107,107,0.25); }
.lore-modal-box p { color: #444; font-size: 0.95rem; line-height: 1.5; }

.lore-modal-form { margin-top: 1.2rem; display: flex; flex-direction: column; gap: 0.8rem; }
.lore-modal-form input[type="password"] {
  width: 100%;
  box-sizing: border-box;
  padding: 0.9rem 1.1rem;
  border-radius: 1rem;
  border: 2px solid rgba(255, 107, 107, 0.3);
  background: rgba(255, 255, 255, 0.35);
  font-family: 'HSR', sans-serif;
  font-size: 1rem;
  color: #333;
  outline: none;
  transition: all 0.3s ease;
}
.lore-modal-form input[type="password"]:focus {
  border-color: var(--lore-accent);
  background: rgba(255, 255, 255, 0.55);
  box-shadow: 0 0 10px rgba(255,107,107,0.3);
}
.lore-modal-actions { display: flex; gap: 0.6rem; justify-content: center; margin-top: 0.4rem; }
.lore-modal-footlink { margin-top: 1.2rem; }
.lore-modal-footlink a { color: var(--lore-accent); font-weight: 600; text-decoration: none; }
.lore-modal-footlink a:hover { color: var(--lore-accent2); }
.lore-pass-msg { margin-top: 0.9rem; font-weight: 700; min-height: 1.2em; font-size: 0.92rem; }

.lore-erreur {
  background: rgba(255, 77, 77, 0.18);
  border-left: 4px solid #ff4d4d;
  color: #8b0000;
  padding: 0.7rem 1rem;
  border-radius: 0.8rem;
  margin-top: 0.8rem;
  font-weight: 600;
  font-size: 0.9rem;
  text-align: left;
}

@keyframes lore-fadein { from { opacity: 0; } to { opacity: 1; } }
@keyframes lore-scalein { from { opacity: 0; transform: scale(0.92); } to { opacity: 1; transform: scale(1); } }

/* ── Barre admin — petite, collée au coin supérieur droit ── */
.lore-admin-bar { position: fixed; top: 14px; right: 14px; z-index: 5000; display: flex; gap: 0.5rem; }
.lore-admin-bar .btn-alt {
  padding: 0.45rem 0.8rem;
  font-size: 0.9rem;
  margin: 0;
  border-radius: 10px;
}

/* ══════════════════════════════════════════════
   Page d'accueil des archives
   ══════════════════════════════════════════════ */
#lore-hero, #lore-carrousels, #lore-detail {
  transition: opacity 0.32s ease, transform 0.32s ease;
  opacity: 1;
  transform: translateY(0);
}
.lore-fade-out { opacity: 0 !important; transform: translateY(-16px) !important; pointer-events: none; }

.lore-hero {
  text-align: center;
  max-width: 950px;
  margin: 120px auto 30px;
  padding: 0 1.5rem;
}
.lore-titre-page {
  font-size: clamp(3rem, 8vw, 5.2rem);
  font-weight: 800;
  margin: 0 0 2.2rem;
  background: linear-gradient(135deg, var(--lore-accent), var(--lore-accent2));
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  background-clip: text;
  text-shadow: none;
}

/* ── Recherche : large, épaisse, transparente ── */
.lore-search-wrapper { position: relative; max-width: 860px; margin: 0 auto 1.6rem; z-index: 30; }
.lore-search-input {
  width: 100%;
  box-sizing: border-box;
  padding: 1.5rem 2.2rem;
  border-radius: 3.2rem;
  border: 3px solid rgba(255, 107, 107, 0.3);
  background: rgba(255, 255, 255, 0.12);
  backdrop-filter: blur(14px);
  font-size: 1.3rem;
  font-family: 'HSR', sans-serif;
  color: #333;
  box-shadow: 0 8px 24px rgba(0,0,0,0.12);
  outline: none;
  transition: all 0.3s ease;
}
.lore-search-input::placeholder { color: rgba(51,51,51,0.55); }
.lore-search-input:focus {
  border-color: var(--lore-accent);
  background: rgba(255, 255, 255, 0.24);
  box-shadow: 0 0 16px rgba(255,107,107,0.35);
}
.lore-search-results {
  position: absolute; top: 104%; left: 0; right: 0;
  background: rgba(255,255,255,0.92); backdrop-filter: blur(14px);
  border-radius: 1.2rem; box-shadow: 0 10px 30px rgba(0,0,0,0.2);
  overflow: hidden; display: none; z-index: 40; text-align: left;
}
.lore-search-results.open { display: block; }
.lore-search-results a { display: block; padding: 0.9rem 1.3rem; color: #333; text-decoration: none; border-bottom: 1px solid rgba(0,0,0,0.06); font-weight: 600; }
.lore-search-results a:last-child { border-bottom: none; }
.lore-search-results a:hover { background: rgba(255,107,107,0.12); color: var(--lore-accent); }
.lore-search-empty { padding: 0.9rem 1.3rem; color: #999; font-size: 0.9rem; }

/* ══════════════════════════════════════════════
   Lignes de fiches : traitées comme UN SEUL long élément
   qui déborde (le track), à l'intérieur d'un conteneur
   overflow-x:auto (le wrapper). Défilement piloté en JS
   (rAF + scrollLeft), vitesse constante en px/s, identique
   sur les 3 lignes, pause franche au survol, molette = scroll
   horizontal manuel.
   ══════════════════════════════════════════════ */
#lore-carrousels { max-width: 1650px; margin: 0 auto; padding: 0 1.5rem 3rem; }

.lore-carrousel-wrapper {
  /* Le conteneur qui défile : occupe toute la largeur disponible,
     et c'est LUI qui porte le scroll horizontal (jamais le track). */
  display: block;
  width: 100%;
  overflow-x: auto !important;
  overflow-y: hidden;
  margin: 1.9rem 0;
  /* scroll-behavior:auto (et non "smooth") est indispensable : un "smooth"
     hérité ferait que chaque scrollLeft += appliqué à chaque frame par le JS
     déclenche sa propre mini-animation de rattrapage du navigateur, ce qui
     provoque exactement le rendu saccadé/non fluide observé. */
  scroll-behavior: auto !important;
  overscroll-behavior-x: contain;
  -webkit-overflow-scrolling: touch;
  scrollbar-width: none;      /* Firefox */
  -ms-overflow-style: none;   /* IE / Edge */
  mask-image: linear-gradient(to right, transparent 0%, black 4%, black 96%, transparent 100%);
  -webkit-mask-image: linear-gradient(to right, transparent 0%, black 4%, black 96%, transparent 100%);
}
.lore-carrousel-wrapper::-webkit-scrollbar { display: none; } /* Chrome / Safari / Edge Chromium */

.lore-carrousel-track {
  /* Le long élément qui déborde : une seule ligne, jamais de retour à la
     ligne, largeur = somme réelle du contenu (pas contrainte par le parent). */
  display: flex;
  flex-wrap: nowrap;
  width: max-content;
  gap: var(--lore-gap);
  padding: 0.5rem 0.2rem;
  will-change: scroll-position;
}

.lore-mini-card {
  flex-shrink: 0;
  width: 420px; height: 260px;
  border-radius: 1.6rem;
  cursor: pointer;
  background-size: cover; background-position: center;
  position: relative; overflow: hidden;
  box-shadow: 0 10px 26px rgba(0,0,0,0.22);
  transition: transform 0.3s ease, box-shadow 0.3s ease;
  background-color: #d8d8d8;
}
.lore-mini-card:hover { transform: scale(1.045) translateY(-3px); box-shadow: 0 16px 36px rgba(0,0,0,0.32); }
.lore-mini-card::after {
  content: "";
  position: absolute; inset: 0;
  background: linear-gradient(to top, rgba(0,0,0,0.78), transparent 65%);
  opacity: 0; transition: opacity 0.3s ease;
}
.lore-mini-card:hover::after { opacity: 1; }
.lore-mini-titre {
  position: absolute; bottom: 1rem; left: 1.2rem; right: 1.2rem;
  color: white; font-weight: 700; font-size: 1.2rem; z-index: 2;
  text-shadow: 0 2px 8px rgba(0,0,0,0.6);
  overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
  opacity: 0; transform: translateY(10px);
  transition: opacity 0.3s ease, transform 0.3s ease;
}
.lore-mini-card:hover .lore-mini-titre { opacity: 1; transform: translateY(0); }
.lore-mini-empty { color: rgba(255,255,255,0.85); padding: 2rem; font-style: italic; text-shadow: 0 1px 4px rgba(0,0,0,0.3); }

/* ── Fantôme de titre (animation à l'ouverture d'une fiche) ── */
.lore-titre-fantome {
  position: fixed;
  z-index: 21000;
  pointer-events: none;
  color: var(--lore-accent2);
  font-weight: 800;
  font-family: 'HSR', sans-serif;
  text-shadow: 0 2px 8px rgba(0,0,0,0.35);
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  display: flex;
  align-items: center;
}

/* ══════════════════════════════════════════════
   Vue détaillée d'une fiche (dans la page, jamais de modal)
   ══════════════════════════════════════════════ */
.lore-detail {
  display: none;
  max-width: 1100px;
  margin: 110px auto 4rem;
  padding: 0 1.5rem;
}
body.fiche-ouverte .lore-detail { display: block; }

.lore-detail-titre {
  font-size: clamp(2.2rem, 5.5vw, 3.4rem);
  color: var(--lore-accent);
  font-weight: 800;
  text-align: center;
  margin: 0 0 1.8rem;
  text-shadow: 1px 1px 4px rgba(255,107,107,0.2);
}

/* Carrousel d'images de la fiche (défilement manuel) */
.lore-images-carousel {
  display: flex; gap: 1rem; overflow-x: auto; padding-bottom: 0.9rem; margin-bottom: 1.4rem;
  scrollbar-width: thin; justify-content: flex-start;
}
/* Si le contenu ne déborde pas de main, on le centre plutôt que de le
   coller à gauche (ajouté dynamiquement en JS, voir ajusterCentrageCarrousel). */
.lore-images-carousel.lore-images-centrees { justify-content: center; }
.lore-images-carousel img {
  height: 220px; border-radius: 1rem; cursor: zoom-in; flex-shrink: 0;
  box-shadow: 0 6px 20px rgba(0,0,0,0.25); transition: transform 0.25s ease;
}
.lore-images-carousel img:hover { transform: scale(1.03); }
.lore-img-animated { animation: loreImgSlideIn 0.5s ease both; animation-delay: calc(var(--i, 0) * 0.07s); }
@keyframes loreImgSlideIn {
  from { opacity: 0; transform: translateY(22px) scale(0.95); }
  to   { opacity: 1; transform: translateY(0) scale(1); }
}
.lore-images-vide { color: rgba(255,255,255,0.6); font-style: italic; text-align: center; width: 100%; padding: 1rem 0; }

/* ── Blocs de contenu (lecture seule à cette étape) ── */
.lore-blocs-container { text-align: left; margin-top: 1rem; }
.lore-bloc { margin-bottom: 1.1rem; }
.lore-bloc h2.lore-bloc-titre { color: #333; font-size: 1.6rem; margin: 0.8rem 0; }
.lore-bloc h3.lore-bloc-soustitre { color: #4a4a4a; font-size: 1.25rem; margin: 0.6rem 0; }
.lore-bloc .lore-bloc-paragraphe { color: #3a3a3a; line-height: 1.65; }
.lore-bloc .lore-bloc-paragraphe p:first-child { margin-top: 0; }
.lore-blocs-vide { color: rgba(255,255,255,0.75); font-style: italic; text-align: center; }

/* ── Retour + navigation fixes (visibles uniquement fiche ouverte) ── */
.lore-detail-back, .lore-detail-nav { display: none; }
body.fiche-ouverte .lore-detail-back { display: inline-flex; }
body.fiche-ouverte .lore-detail-nav { display: flex; }

.lore-detail-back { position: fixed; top: 82px; left: 20px; z-index: 6000; padding: 0.75rem 1.3rem; }
.lore-detail-nav {
  position: fixed; top: 50%; transform: translateY(-50%); z-index: 6000;
  width: 54px; height: 54px; border: none; border-radius: 50%;
  cursor: pointer; font-size: 1.7rem; font-weight: 700;
  align-items: center; justify-content: center;
  background: rgba(255,255,255,0.35); backdrop-filter: blur(12px);
  color: var(--lore-accent);
  box-shadow: 0 8px 22px rgba(0,0,0,0.25);
  transition: all 0.25s ease;
}
.lore-detail-nav:hover { background: var(--lore-accent); color: #fff; transform: translateY(-50%) scale(1.08); }
.lore-detail-nav:disabled { opacity: 0.3; cursor: default; transform: translateY(-50%); }
.lore-detail-prev { left: 20px; }
.lore-detail-next { right: 20px; }

/* ── Messages flash (même style que menu.php) ── */
.flash-message {
  position: fixed;
  top: 20px;
  left: 50%;
  transform: translateX(-50%);
  background: rgba(255, 255, 255, 0.55);
  backdrop-filter: blur(10px);
  color: #333;
  padding: 12px 20px;
  border-radius: 12px;
  font-family: 'HSR', sans-serif;
  font-weight: 600;
  box-shadow: 0 4px 20px rgba(0,0,0,0.3);
  animation: loreFlashIn 0.3s ease forwards;
  z-index: 30000;
}
.flash-message.success { border: 1px solid #7fff7f; }
.flash-message.error   { border: 1px solid #ff6b6b; }
.flash-message.hide { opacity: 0; transform: translate(-50%, -10px); transition: all 0.4s; }
@keyframes loreFlashIn {
  from { opacity: 0; transform: translate(-50%, -8px); }
  to   { opacity: 1; transform: translate(-50%, 0); }
}

@media (max-width: 760px) {
  .lore-mini-card { width: 300px; height: 195px; }
  .lore-detail-nav { width: 44px; height: 44px; font-size: 1.4rem; }
  .lore-detail-prev, .lore-detail-back { left: 10px; }
  .lore-detail-next { right: 10px; }
}
</style>

<script>
(function () {
  const IS_ADMIN  = <?= json_encode($is_admin) ?>;
  const OUVRIR_ID = <?= json_encode($fiche_id_ouverte) ?>;

  // ── Utilitaires réseau ────────────────────────────────────
  function csrf() {
    const el = document.getElementById('lore-csrf-token');
    return el ? el.value : '';
  }

  // Lit la réponse en texte puis la parse : si le serveur renvoie autre chose
  // que du JSON (page d'erreur, redirection), on lève une erreur explicite.
  async function requete(url, options) {
    const resp = await fetch(url, options);
    if (resp.status === 401) { location.reload(); throw new Error('session expirée'); }
    const texte = await resp.text();
    try {
      return JSON.parse(texte);
    } catch (e) {
      throw new Error('Réponse serveur invalide.');
    }
  }
  function post(action, data) {
    const body = new URLSearchParams(Object.assign({ csrf_token: csrf() }, data || {}));
    return requete('archives_sio.php?ajax=' + encodeURIComponent(action), { method: 'POST', body });
  }
  function get(action, params) {
    const qs = new URLSearchParams(Object.assign({ ajax: action }, params || {}));
    return requete('archives_sio.php?' + qs.toString());
  }
  function wait(ms) { return new Promise(resolve => setTimeout(resolve, ms)); }

  function showMessage(text, type) {
    const old = document.querySelector('.flash-message');
    if (old) old.remove();
    const msg = document.createElement('div');
    msg.className = 'flash-message ' + (type || 'success');
    msg.textContent = text;
    document.body.appendChild(msg);
    setTimeout(() => {
      msg.classList.add('hide');
      setTimeout(() => msg.remove(), 400);
    }, 3000);
  }

  function markdown(txt) {
    try { return window.marked ? marked.parse(txt || '') : (txt || ''); } catch (e) { return txt || ''; }
  }

  // ── Éléments ──────────────────────────────────────────────
  const passModal    = document.getElementById('lore-pass-modal');
  const mainEl        = document.getElementById('lore-main');
  const heroEl         = document.getElementById('lore-hero');
  const carrouselsEl   = document.getElementById('lore-carrousels');
  const detailEl       = document.getElementById('lore-detail');

  // ── Révélation du contenu (après mot de passe, ou direct pour l'admin) ──
  function revelerContenu() {
    passModal.classList.remove('lore-modal-open');
    mainEl.classList.remove('lore-hidden');
    chargerListe();
    if (OUVRIR_ID) ouvrirFiche(OUVRIR_ID, false);
  }

  // ── Portail mot de passe ──
  const gateForm = document.getElementById('lore-gate-form');
  if (gateForm) {
    const gateInput  = document.getElementById('lore-gate-password');
    const gateSubmit = document.getElementById('lore-gate-submit');
    const gateMsg    = document.getElementById('lore-gate-msg');

    if (!IS_ADMIN) setTimeout(() => gateInput.focus(), 150);

    gateForm.addEventListener('submit', async function (e) {
      e.preventDefault();
      gateSubmit.disabled = true;
      gateMsg.style.display = 'none';
      try {
        const data = await post('verify_password', { password: gateInput.value });
        if (data.success) {
          gateInput.value = '';
          revelerContenu();
        } else {
          gateMsg.textContent = data.error || 'Erreur.';
          gateMsg.style.display = 'block';
          gateInput.select();
        }
      } catch (err) {
        gateMsg.textContent = err.message || 'Erreur réseau.';
        gateMsg.style.display = 'block';
      } finally {
        gateSubmit.disabled = false;
      }
    });
  }

  if (IS_ADMIN) revelerContenu();

  // ── Verrouillage : retour arrière navigateur + inactivité (non-admin) ──
  if (!IS_ADMIN) {
    window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });

    let derniereActivite = Date.now();
    ['mousemove', 'keydown', 'click', 'scroll', 'touchstart'].forEach(ev => {
      document.addEventListener(ev, () => { derniereActivite = Date.now(); }, { passive: true });
    });
    setInterval(() => {
      if (passModal.classList.contains('lore-modal-open') || Date.now() - derniereActivite <= 300000) return;
      location.reload(); // 5 min d'inactivité -> le mot de passe est redemandé
    }, 10000);
  }

  // ══════════════════════════════════════════════════════════
  //  LISTE DES FICHES + CARROUSELS (défilement JS, vitesse fixe)
  // ══════════════════════════════════════════════════════════
  function creerCarte(f) {
    const div = document.createElement('div');
    div.className = 'lore-mini-card';
    div.dataset.ficheId = f.fiche_id;
    const img = f.image || 'assets/foodhub-placeholder.png';
    div.style.backgroundImage = 'url(' + JSON.stringify(img) + ')';
    const titre = document.createElement('span');
    titre.className = 'lore-mini-titre';
    titre.textContent = f.titre;
    div.appendChild(titre);
    div.addEventListener('click', () => ouvrirFiche(f.fiche_id, true, div));
    return div;
  }

  async function chargerListe() {
    try {
      const data = await get('list');
      if (!data.success) { showMessage(data.error || 'Erreur de chargement.', 'error'); return; }

      [1, 2, 3].forEach(ligne => {
        const track = document.getElementById('lore-track-' + ligne);
        track.innerHTML = '';

        const fiches = data.lignes[ligne] || [];
        if (!fiches.length) {
          const vide = document.createElement('div');
          vide.className = 'lore-mini-empty';
          vide.textContent = 'Aucune fiche pour le moment.';
          track.appendChild(vide);
          return;
        }

        remplirTrack(track, fiches);
      });

      // Double rAF : on attend que le navigateur ait terminé layout + peinture
      // avant de mesurer les largeurs et de démarrer le défilement, pour ne
      // jamais lire un scrollWidth pris "trop tôt" (0 ou incomplet).
      requestAnimationFrame(() => requestAnimationFrame(initCarrouselsUneFois));
    } catch (err) {
      showMessage(err.message || 'Erreur réseau.', 'error');
    }
  }

  // Vitesse strictement identique sur les 3 lignes (px par seconde).
  const VITESSE_CARROUSEL = 55;
  let carrouselsInitialises = false;
  const carrouselsActifs = []; // { recalculer() } pour le resize

  function initCarrousel(ligne, sens) {
    const wrapper = document.querySelector('.lore-carrousel-wrapper[data-ligne="' + ligne + '"]');
    const track = document.getElementById('lore-track-' + ligne);
    if (!wrapper || !track) return;

    // La demi-largeur ne change que si le CONTENU change (nombre de fiches)
    // ou si la fenêtre est redimensionnée : on la met en cache au lieu de la
    // recalculer à CHAQUE frame (chaque lecture de scrollWidth force un
    // recalcul de mise en page — en faire un par frame, 60 fois par seconde,
    // est la cause la plus probable du rendu saccadé observé).
    let demi = track.scrollWidth / 2;

    function recalculer() {
      demi = track.scrollWidth / 2;
    }
    carrouselsActifs.push({ recalculer });

    if (sens < 0 && demi > 0) wrapper.scrollLeft = demi;

    let auto = true;
    let dernierTs = null;

    wrapper.addEventListener('mouseenter', () => { auto = false; });
    wrapper.addEventListener('mouseleave', () => { auto = true; dernierTs = null; });
    wrapper.addEventListener('wheel', e => {
      if (Math.abs(e.deltaY) > Math.abs(e.deltaX)) { e.preventDefault(); wrapper.scrollLeft += e.deltaY; }
    }, { passive: false });

    function step(ts) {
      if (dernierTs === null) dernierTs = ts;
      const dt = (ts - dernierTs) / 1000;
      dernierTs = ts;
      if (auto && demi > 0) {
        wrapper.scrollLeft += sens * VITESSE_CARROUSEL * dt;
        if (sens > 0 && wrapper.scrollLeft >= demi) wrapper.scrollLeft -= demi;
        if (sens < 0 && wrapper.scrollLeft <= 0) wrapper.scrollLeft += demi;
      }
      requestAnimationFrame(step);
    }
    requestAnimationFrame(step);
  }

  function initCarrouselsUneFois() {
    if (carrouselsInitialises) return;
    carrouselsInitialises = true;
    initCarrousel(1, 1);
    initCarrousel(2, -1);
    initCarrousel(3, 1);

    // Recalcule les demi-largeurs si la fenêtre change de taille (fonte
    // chargée en retard, rotation d'écran, etc.), sans jamais le faire à
    // chaque frame.
    let resizeTimer = null;
    window.addEventListener('resize', () => {
      clearTimeout(resizeTimer);
      resizeTimer = setTimeout(() => carrouselsActifs.forEach(c => c.recalculer()), 200);
    });
  }

  // ── Recherche ──
  const searchInput   = document.getElementById('lore-search-input');
  const searchResults = document.getElementById('lore-search-results');
  let searchTimer = null;

  function fermerResultats() {
    searchResults.classList.remove('open');
    searchResults.innerHTML = '';
  }

  if (searchInput) {
    searchInput.addEventListener('input', function () {
      clearTimeout(searchTimer);
      const q = this.value.trim();
      if (q.length < 2) { fermerResultats(); return; }
      searchTimer = setTimeout(async () => {
        try {
          const data = await get('search', { q });
          searchResults.innerHTML = '';
          if (!data.results || !data.results.length) {
            const empty = document.createElement('div');
            empty.className = 'lore-search-empty';
            empty.textContent = 'Aucun résultat';
            searchResults.appendChild(empty);
          } else {
            data.results.forEach(r => {
              const a = document.createElement('a');
              a.href = '#';
              a.textContent = r.titre;
              a.addEventListener('click', e => {
                e.preventDefault();
                fermerResultats();
                ouvrirFiche(r.fiche_id, true);
              });
              searchResults.appendChild(a);
            });
          }
          searchResults.classList.add('open');
        } catch (err) {
          fermerResultats();
        }
      }, 300);
    });

    document.addEventListener('click', e => {
      if (!searchResults.contains(e.target) && e.target !== searchInput) fermerResultats();
    });
    document.addEventListener('keydown', e => {
      if (e.key === 'Escape') fermerResultats();
    });
  }

  // ── Nouvelle fiche (admin) : créée puis ouverte directement ──
  const addFicheBtn = document.getElementById('lore-add-fiche');
  if (addFicheBtn) {
    addFicheBtn.addEventListener('click', async () => {
      addFicheBtn.disabled = true;
      try {
        const data = await post('create_fiche');
        if (data.success) {
          await ouvrirFiche(data.fiche_id, true);
        } else {
          showMessage(data.error || 'Erreur lors de la création.', 'error');
        }
      } catch (err) {
        showMessage(err.message || 'Erreur réseau.', 'error');
      } finally {
        addFicheBtn.disabled = false;
      }
    });
  }

  // ══════════════════════════════════════════════════════════
  //  ÉTAPE 3 : OUVERTURE D'UNE FICHE DANS LA PAGE (jamais de modal)
  // ══════════════════════════════════════════════════════════
  let currentFiche = null;

  async function masquerAccueil() {
    heroEl.classList.add('lore-fade-out');
    carrouselsEl.classList.add('lore-fade-out');
    await wait(280);
    heroEl.style.display = 'none';
    carrouselsEl.style.display = 'none';
  }
  function afficherAccueil() {
    heroEl.style.display = '';
    carrouselsEl.style.display = '';
    void heroEl.offsetWidth;
    heroEl.classList.remove('lore-fade-out');
    carrouselsEl.classList.remove('lore-fade-out');
  }

  async function afficherVueDetail() {
    await masquerAccueil();
    document.body.classList.add('fiche-ouverte');
    detailEl.style.display = 'block';
    void detailEl.offsetWidth;
    detailEl.classList.remove('lore-fade-out');
  }
  async function masquerVueDetail() {
    detailEl.classList.add('lore-fade-out');
    await wait(280);
    detailEl.style.display = 'none';
    document.body.classList.remove('fiche-ouverte');
    afficherAccueil();
  }

  // ── Fantôme de titre : le titre de la carte cliquée glisse et se
  //    transforme visuellement en grand titre de la fiche. ──
  function creerFantomeDepuisElement(sourceEl, texte) {
    const rect = sourceEl.getBoundingClientRect();
    const styles = getComputedStyle(sourceEl);
    const fantome = document.createElement('div');
    fantome.className = 'lore-titre-fantome';
    fantome.textContent = texte;
    fantome.style.left = rect.left + 'px';
    fantome.style.top = rect.top + 'px';
    fantome.style.width = rect.width + 'px';
    fantome.style.height = rect.height + 'px';
    fantome.style.fontSize = styles.fontSize;
    fantome.style.justifyContent = 'flex-start';
    document.body.appendChild(fantome);
    return fantome;
  }
  function animerFantomeVersCible(fantome, cibleEl) {
    requestAnimationFrame(() => {
      const cibleRect = cibleEl.getBoundingClientRect();
      const cibleStyles = getComputedStyle(cibleEl);
      fantome.style.transition = 'all 0.5s cubic-bezier(.2,1,.3,1)';
      fantome.style.left = cibleRect.left + 'px';
      fantome.style.top = cibleRect.top + 'px';
      fantome.style.width = cibleRect.width + 'px';
      fantome.style.height = cibleRect.height + 'px';
      fantome.style.fontSize = cibleStyles.fontSize;
      fantome.style.justifyContent = 'center';
      fantome.style.opacity = '0.85';
    });
  }

  function ajusterCentrageCarrousel(carrousel) {
    requestAnimationFrame(() => {
      const debordant = carrousel.scrollWidth > carrousel.clientWidth + 2;
      carrousel.classList.toggle('lore-images-centrees', !debordant);
    });
  }

  function renderDetail(data) {
    currentFiche = data;

    document.getElementById('lore-detail-titre').textContent = data.fiche.titre;

    const carrousel = document.getElementById('lore-images-carrousel');
    carrousel.innerHTML = '';
    const images = data.images || [];
    if (!images.length) {
      const vide = document.createElement('div');
      vide.className = 'lore-images-vide';
      vide.textContent = 'Aucune image pour cette fiche.';
      carrousel.appendChild(vide);
    } else {
      images.forEach((img, idx) => {
        const im = document.createElement('img');
        im.src = img.chemin_fichier;
        im.alt = '';
        im.className = 'lore-img-animated';
        im.style.setProperty('--i', idx);
        carrousel.appendChild(im);
      });
    }
    ajusterCentrageCarrousel(carrousel);

    const container = document.getElementById('lore-blocs-container');
    container.innerHTML = '';
    const blocs = data.blocs || [];
    if (!blocs.length) {
      const vide = document.createElement('p');
      vide.className = 'lore-blocs-vide';
      vide.textContent = "Cette fiche n'a pas encore de contenu.";
      container.appendChild(vide);
    } else {
      blocs.forEach(b => container.appendChild(renderBloc(b)));
    }

    document.getElementById('lore-detail-prev').disabled = !data.prev_id;
    document.getElementById('lore-detail-next').disabled = !data.next_id;
  }

  function renderBloc(b) {
    const wrap = document.createElement('div');
    wrap.className = 'lore-bloc';
    if (b.type === 'titre') {
      const h = document.createElement('h2'); h.className = 'lore-bloc-titre'; h.innerHTML = markdown(b.contenu); wrap.appendChild(h);
    } else if (b.type === 'sous_titre') {
      const h = document.createElement('h3'); h.className = 'lore-bloc-soustitre'; h.innerHTML = markdown(b.contenu); wrap.appendChild(h);
    } else {
      const d = document.createElement('div'); d.className = 'lore-bloc-paragraphe'; d.innerHTML = markdown(b.contenu); wrap.appendChild(d);
    }
    return wrap;
  }

  async function ouvrirFiche(fid, pushState, sourceEl) {
    const data = await get('fiche_detail', { fiche_id: fid });
    if (!data.success) { showMessage(data.error || 'Fiche introuvable.', 'error'); return; }

    const dejaOuvert = document.body.classList.contains('fiche-ouverte');
    let fantome = null;
    if (!dejaOuvert && sourceEl) {
      const texteEl = sourceEl.querySelector('.lore-mini-titre') || sourceEl;
      fantome = creerFantomeDepuisElement(texteEl, data.fiche.titre);
    }

    if (dejaOuvert) {
      detailEl.classList.add('lore-fade-out');
      await wait(200);
      renderDetail(data);
      void detailEl.offsetWidth;
      detailEl.classList.remove('lore-fade-out');
    } else {
      renderDetail(data);
      await afficherVueDetail();
    }

    if (fantome) {
      const titreCible = document.getElementById('lore-detail-titre');
      animerFantomeVersCible(fantome, titreCible);
      setTimeout(() => fantome.remove(), 520);
    }

    if (pushState !== false) history.pushState({ loreFiche: fid }, '', '?fiche_id=' + fid);
  }

  async function fermerFiche(pushState) {
    await masquerVueDetail();
    currentFiche = null;
    if (pushState !== false) history.pushState({}, '', 'archives_sio.php');
  }

  document.getElementById('lore-detail-back').addEventListener('click', () => fermerFiche());
  document.getElementById('lore-detail-prev').addEventListener('click', () => { if (currentFiche && currentFiche.prev_id) ouvrirFiche(currentFiche.prev_id); });
  document.getElementById('lore-detail-next').addEventListener('click', () => { if (currentFiche && currentFiche.next_id) ouvrirFiche(currentFiche.next_id); });
  window.addEventListener('popstate', () => {
    const params = new URLSearchParams(location.search);
    const fid = params.get('fiche_id');
    if (fid) ouvrirFiche(fid, false); else fermerFiche(false);
  });

  // ── Changement du mot de passe (admin, même modal) ──
  const passToggle = document.getElementById('lore-pass-toggle');
  if (passToggle) {
    const adminSection = document.getElementById('lore-pass-admin-section');
    const gateSection  = document.getElementById('lore-pass-gate-section');
    const passNew      = document.getElementById('lore-pass-new');
    const passSave     = document.getElementById('lore-pass-save');
    const passMsg      = document.getElementById('lore-pass-admin-msg');

    function ouvrirModalAdmin() {
      if (gateSection) gateSection.style.display = 'none';
      adminSection.style.display = 'block';
      passMsg.textContent = '';
      passModal.classList.add('lore-modal-open');
      setTimeout(() => passNew.focus(), 150);
    }
    function fermerModalAdmin() { passModal.classList.remove('lore-modal-open'); }

    passToggle.addEventListener('click', ouvrirModalAdmin);
    document.getElementById('lore-pass-cancel').addEventListener('click', fermerModalAdmin);
    passModal.addEventListener('click', e => { if (e.target === passModal) fermerModalAdmin(); });
    document.addEventListener('keydown', e => {
      if (e.key === 'Escape' && passModal.classList.contains('lore-modal-open')) fermerModalAdmin();
    });
    passNew.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); passSave.click(); } });

    passSave.addEventListener('click', async () => {
      passSave.disabled = true;
      try {
        const data = await post('update_password', { new_password: passNew.value });
        passMsg.style.color = data.success ? '#2e7d32' : '#c62828';
        passMsg.textContent = data.success ? '✅ Mot de passe mis à jour.' : (data.error || 'Erreur.');
        if (data.success) passNew.value = '';
      } catch (err) {
        passMsg.style.color = '#c62828';
        passMsg.textContent = err.message || 'Erreur réseau.';
      } finally {
        passSave.disabled = false;
      }
    });
  }
})();
</script>

</body>
</html>
