<?php
// maintenance.php
// Page de maintenance : vidéo plein écran, sans aucun texte par-dessus.
// Toujours accessible (voir FH_MAINTENANCE_PUBLIC_ROUTES dans maintenance_helper.php).
require_once 'db/config.php';

// Lecture seule de la session (aucune donnée modifiée hormis la suppression de l'URL de retour mémorisée)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$return_url = fh_maintenance_safe_url($_SESSION['maintenance_return_url'] ?? null);

// Maintenance terminée : on ramène l'utilisateur là où il était (jamais ailleurs que sur ce site)
if (!fh_maintenance_is_active($conn, true)) {
    unset($_SESSION['maintenance_return_url']);
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Location: ' . ($return_url ?? fh_maintenance_url('home.php')), true, 303);
    exit;
}

// 503 : indique aux moteurs de recherche que l'indisponibilité est temporaire
http_response_code(503);
header('Retry-After: 120');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

// Vidéos disponibles (WebM en premier : plus léger ; MP4 H.264 en repli universel)
$base_url   = fh_maintenance_base_path();
$video_dir  = __DIR__ . '/assets/videos/';
$sources    = [];
if (is_file($video_dir . 'maintenance.webm')) {
    $sources[] = ['src' => $base_url . '/assets/videos/maintenance.webm', 'type' => 'video/webm'];
}
if (is_file($video_dir . 'maintenance.mp4')) {
    $sources[] = ['src' => $base_url . '/assets/videos/maintenance.mp4', 'type' => 'video/mp4'];
}
$poster = is_file($video_dir . 'maintenance_poster.jpg')
    ? $base_url . '/assets/videos/maintenance_poster.jpg'
    : null;
?>
<!DOCTYPE html>
<html lang="fr" data-fh-maintenance="page"<?= empty($sources) ? ' class="no-video"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#000000">
    <!-- sans JS : on recharge la page, qui redirige d'elle-même quand la maintenance est terminée -->
    <noscript><meta http-equiv="refresh" content="30"></noscript>
    <title>Maintenance en cours... - FoodHub </title>
    <style>
        html, body {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
            overflow: hidden;
            background: #000;
        }
        /* Repli si la vidéo est absente, bloquée ou en erreur : fond animé, toujours sans texte */
        body {
            background: linear-gradient(135deg, #0b0b12, #1d1d2b, #0b0b12);
            background-size: 300% 300%;
            animation: fh-maint-bg 14s ease infinite;
        }
        @keyframes fh-maint-bg {
            0%   { background-position: 0% 50%; }
            50%  { background-position: 100% 50%; }
            100% { background-position: 0% 50%; }
        }
        #fh-maint-video {
            position: fixed;
            inset: 0;
            width: 100vw;
            height: 100vh;
            height: 100dvh;
            object-fit: cover;      /* plein écran sans déformation, tous formats d'écran */
            background: transparent;
            pointer-events: none;   /* aucune interaction / aucun contrôle */
        }
        html.no-video #fh-maint-video { display: none; }
        @media (prefers-reduced-motion: reduce) {
            body { animation: none; }
        }
    </style>
</head>
<body data-return="<?= htmlspecialchars($return_url ?? '', ENT_QUOTES, 'UTF-8') ?>" data-home="<?= htmlspecialchars(fh_maintenance_url('home.php'), ENT_QUOTES, 'UTF-8') ?>">
<?php if (!empty($sources)): ?>
    <video id="fh-maint-video" autoplay muted loop playsinline preload="auto"
           disablepictureinpicture disableremoteplayback aria-hidden="true" tabindex="-1"
           <?php if ($poster): ?>poster="<?= htmlspecialchars($poster, ENT_QUOTES, 'UTF-8') ?>"<?php endif; ?>>
        <?php foreach ($sources as $s): ?>
        <source src="<?= htmlspecialchars($s['src'], ENT_QUOTES, 'UTF-8') ?>" type="<?= htmlspecialchars($s['type'], ENT_QUOTES, 'UTF-8') ?>">
        <?php endforeach; ?>
    </video>
    <script>
    (function () {
        var v = document.getElementById('fh-maint-video');
        if (!v) { return; }
        var fallback = function () { document.documentElement.classList.add('no-video'); };
        // Erreur de chargement : sur la dernière <source> (ou sur la balise vidéo elle-même)
        var srcs = v.getElementsByTagName('source');
        if (srcs.length) { srcs[srcs.length - 1].addEventListener('error', fallback); }
        v.addEventListener('error', fallback);
        // Certains navigateurs bloquent l'autoplay : nouvelle tentative, puis à la première interaction
        var tryPlay = function () {
            var p = v.play();
            if (p && p.catch) { p.catch(function () {}); }
        };
        tryPlay();
        ['click', 'touchstart', 'keydown'].forEach(function (ev) {
            document.addEventListener(ev, function once() {
                document.removeEventListener(ev, once);
                tryPlay();
            }, { passive: true });
        });
    })();
    </script>
<?php endif; ?>
    <script src="<?= htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') ?>/assets/maintenance_watch.js?v=<?= (int)@filemtime(__DIR__ . '/assets/maintenance_watch.js') ?>" defer></script>
</body>
</html>
