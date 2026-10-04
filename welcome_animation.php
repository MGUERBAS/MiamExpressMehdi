<?php
/**
 * welcome_animation.php
 * Inclure avec require_once AVANT le <!DOCTYPE html> dans home.php.
 * Nécessite : session_start(), $conn (PDO), $_SESSION['user_id'].
 */

$show_welcome   = false;
$welcome_reason = '';
$_wl_uid        = (int)($_SESSION['user_id'] ?? 0);

if (!empty($_SESSION['nouveau_compte'])) {
    $show_welcome   = true;
    $welcome_reason = 'new_account';
    // On ne fait PAS unset ici : le flag est supprimé par welcome_mark_shown.php
    // après que le JS confirme que l'animation a bien été jouée.
    // Cela évite que le flag disparaisse si home.php est chargé sans que le JS s'exécute.
} elseif (!empty($_SESSION['welcome_daily'])) {
    $show_welcome   = true;
    $welcome_reason = 'daily';
    unset($_SESSION['welcome_daily']); // daily : on peut unset directement, le localStorage prend le relais
} elseif ($_wl_uid > 0 && isset($conn)) {
    /* Fallback : compte Google ou session perdue — jamais connecté en BDD */
    $_wl_stmt = $conn->prepare("SELECT date_creation, derniere_connexion FROM users WHERE user_id = ?");
    $_wl_stmt->execute([$_wl_uid]);
    $_wl_row = $_wl_stmt->fetch(PDO::FETCH_ASSOC);
    if ($_wl_row) {
        $last_raw = $_wl_row['derniere_connexion'] ?? null;
        $never_connected = ($last_raw === null || $last_raw === '' || $last_raw === '0000-00-00 00:00:00');
        $created_at = strtotime($_wl_row['date_creation'] ?? '') ?: 0;
        if ($never_connected && $created_at && (time() - $created_at) < 172800) {
            $show_welcome   = true;
            $welcome_reason = 'new_account';
        }
    }
}

function wl_render_head_styles(): void {
    global $show_welcome;
    if (!$show_welcome) {
        return;
    }
    ?>
<style id="wl-critical">
body.wl-pending { overflow: hidden !important; }
body.wl-pending > *:not(#welcome-overlay),
body.wl-pending #sidebar,
body.wl-pending #toggleSidebar,
body.wl-pending #volume-widget {
  opacity: 0 !important;
  pointer-events: none !important;
}
/* Le display/opacity/pointer-events de #welcome-overlay lui-même ne dépend
   PLUS de body.wl-pending (voir wl_render_overlay) : sinon retirer
   wl-pending au début du fade faisait retomber l'overlay sur son
   display:none par défaut instantanément, tuant toute transition
   d'opacité (un élément display:none ne peut pas s'animer). */
</style>
    <?php
}

function wl_render_overlay(): void {
    global $show_welcome;
    if (!$show_welcome) {
        return;
    }
    ?>
<div id="welcome-overlay" aria-hidden="true">
  <video id="wl-video" src="assets/videos/FoodHub_anim.mp4" playsinline></video>
  <div id="wl-loading" class="wl-loading">
    <div class="wl-spinner"></div>
  </div>
</div>

<style>
#welcome-overlay {
  /* display:flex par défaut : ce bloc n'est de toute façon rendu par PHP
     que lorsque $show_welcome est vrai (voir wl_render_overlay), donc pas
     besoin de conditionner l'affichage à body.wl-pending. Seule l'opacité
     doit rester animable indépendamment de cette classe. */
  display: flex;
  position: fixed;
  inset: 0;
  z-index: 999999;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  pointer-events: all;
  background: transparent;
  opacity: 1;
  transition: opacity 2s ease;
}
#welcome-overlay.wl-fading {
  opacity: 0;
  pointer-events: none;
}
#wl-video {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

/* État caché du container, indépendant de body.wl-pending : il doit rester
   hors-écran pendant tout le fade de la vidéo, et ne remonter qu'à la toute
   fin (revealInterface), pas dès que wl-pending est retiré. */
.wl-container-hidden {
  opacity: 0;
  transform: translateY(100vh);
}

/* ── Remontée + fondu du container après la vidéo ── */
@keyframes wlContainerSlideUp {
  from {
    opacity: 0;
    transform: translateY(100vh);
  }
  to {
    opacity: 1;
    transform: translateY(0);
  }
}
.wl-container-reveal {
  animation: wlContainerSlideUp 3s cubic-bezier(0.22, 1, 0.36, 1) forwards;
}

/* ── Indicateur de chargement — visible tant que la vidéo n'a pas assez
   de données pour jouer (chargement initial ou re-buffering en cours
   de lecture sur connexion lente). ── */
#wl-loading {
  position: absolute;
  inset: 0;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: center;
  pointer-events: none;
  opacity: 0;
  transition: opacity 0.35s ease;
}
#wl-loading.wl-loading-visible {
  opacity: 1;
}
.wl-spinner {
  width: 46px;
  height: 46px;
  border-radius: 50%;
  border: 4px solid rgba(255, 255, 255, 0.25);
  border-top-color: #ff6b6b;
  animation: wlSpin 0.8s linear infinite;
}
@keyframes wlSpin {
  to { transform: rotate(360deg); }
}
</style>

<script>
var WL_CSRF_TOKEN = <?php require_once __DIR__ . '/csrf_helper.php'; echo json_encode(fh_csrf_token()); ?>;
(function () {
  var overlay  = document.getElementById('welcome-overlay');
  var video    = document.getElementById('wl-video');
  var loading  = document.getElementById('wl-loading');
  if (!overlay || !video) return;

  // Durée réelle de la vidéo (16s + 54 frames à 60fps).
  // Fixée en dur : les exports AE/Media Encoder n'ont souvent pas le flag
  // "faststart", ce qui fait que video.duration renvoie Infinity dans le
  // navigateur — on ne peut donc pas se fier uniquement à cette valeur.
  var KNOWN_DURATION   = 16 + 54 / 60; // 16.9s
  var FADE_BEFORE_END  = 2;            // secondes avant la fin où le fade démarre

  var fadeStarted   = false;
  var revealed      = false;
  var watchdogTimer = null;
  var rafId         = null;

  // Progression minimale (en secondes de currentTime) attendue pour
  // considérer que la vidéo avance encore normalement. Si currentTime
  // n'a pas bougé d'au moins ce seuil pendant WATCHDOG_STALL_MS, on
  // considère la vidéo comme bloquée (freeze réseau) et on force la
  // révélation plutôt que de laisser l'écran noir indéfiniment.
  var WATCHDOG_STALL_MS = 12000;
  var lastProgressTime  = 0;
  var lastProgressAt    = 0;

  // Petit délai avant d'afficher le spinner : évite un flash inutile si
  // le buffering ne dure que quelques dizaines de ms.
  var LOADING_SHOW_DELAY_MS = 250;
  var loadingShowTimer = null;

  function showLoading() {
    if (!loading || revealed) return;
    clearTimeout(loadingShowTimer);
    loadingShowTimer = setTimeout(function () {
      if (!revealed) loading.classList.add('wl-loading-visible');
    }, LOADING_SHOW_DELAY_MS);
  }

  function hideLoading() {
    if (!loading) return;
    clearTimeout(loadingShowTimer);
    loading.classList.remove('wl-loading-visible');
  }

  function startFade() {
    if (fadeStarted) return;
    fadeStarted = true;
    // Retire wl-pending maintenant : sinon le CSS critique (!important)
    // garde l'overlay à opacity:1 de force pendant toute la transition,
    // ce qui donnait l'impression d'une coupure nette à la fin.
    document.body.classList.remove('wl-pending');
    overlay.classList.add('wl-fading');
  }

  function revealInterface() {
    if (revealed) return;
    revealed = true;

    if (rafId) cancelAnimationFrame(rafId);
    clearTimeout(watchdogTimer);
    hideLoading();

    // Au cas où revealInterface() serait appelée sans être passée par
    // startFade() juste avant (ex: event 'ended' qui devance la boucle)
    document.body.classList.remove('wl-pending');

    overlay.style.display = 'none';

    var container = document.getElementById('home-main-container');
    if (container) {
      container.classList.remove('wl-container-hidden');
      container.classList.add('wl-container-reveal');
    }

    var wlFd = new FormData();
    wlFd.append('csrf_token', WL_CSRF_TOKEN);
    fetch('welcome_mark_shown.php', { method: 'POST', body: wlFd }).catch(function () {});
    document.dispatchEvent(new Event('wl:revealed'));
  }

  // Boucle basée sur la progression RÉELLE de la vidéo (video.currentTime),
  // qui n'avance que quand la lecture progresse vraiment. Contrairement à
  // des setTimeout en temps réel, ça ne coupe jamais la vidéo en avance
  // en cas de buffering/freeze dû à un mauvais débit.
  function watchProgress() {
    if (revealed) return;

    var ct = video.currentTime || 0;

    if (!fadeStarted && ct >= (KNOWN_DURATION - FADE_BEFORE_END)) {
      startFade();
    }
    if (ct >= KNOWN_DURATION) {
      revealInterface();
      return;
    }

    // Watchdog anti-freeze : si currentTime ne progresse plus du tout
    // pendant WATCHDOG_STALL_MS (vidéo réellement bloquée), on ne coupe
    // pas brutalement — on continue simplement d'attendre, MAIS on
    // rafraîchit un filet de sécurité ultime pour ne jamais rester
    // bloqué indéfiniment si le navigateur abandonne le flux.
    var now = performance.now();
    if (ct > lastProgressTime + 0.05) {
      lastProgressTime = ct;
      lastProgressAt   = now;
      clearTimeout(watchdogTimer);
      // Filet de sécurité : si plus AUCUNE progression n'est détectée
      // pendant longtemps après ce point (flux définitivement mort),
      // on révèle quand même l'interface pour ne pas bloquer le site.
      watchdogTimer = setTimeout(function () {
        if (!revealed) revealInterface();
      }, WATCHDOG_STALL_MS + (KNOWN_DURATION - ct) * 1000 + 8000);
    }

    rafId = requestAnimationFrame(watchProgress);
  }

  video.addEventListener('ended', revealInterface);
  video.addEventListener('error', revealInterface);

  // Affiché tant que la vidéo n'a pas assez de données pour continuer
  // (chargement initial ET re-buffering en cours de lecture).
  video.addEventListener('waiting', showLoading);
  video.addEventListener('stalled', showLoading);
  video.addEventListener('playing', hideLoading);
  video.addEventListener('canplaythrough', hideLoading);

  function beginPlayback() {
    var started = false;

    // Spinner visible dès le départ tant que la lecture n'a pas
    // effectivement commencé (chargement initial sur connexion lente).
    showLoading();

    function onPlaybackStarted() {
      if (started) return;
      started = true;
      video.removeEventListener('playing', onPlaybackStarted);
      hideLoading();
      lastProgressTime = video.currentTime || 0;
      lastProgressAt   = performance.now();
      watchProgress();
    }

    video.addEventListener('playing', onPlaybackStarted);

    video.play().catch(function () {
      video.muted = true;
      video.play().catch(function () {
        // Lecture totalement impossible : ne pas bloquer le site indéfiniment
        hideLoading();
        revealInterface();
      });
    });
  }

  beginPlayback();
})();
</script>
    <?php
}
