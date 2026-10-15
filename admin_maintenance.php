<?php
// admin_maintenance.php
session_start();
require_once 'db/config.php';
require_once __DIR__ . '/auth_helper.php';
fh_require_admin($conn);
require_once __DIR__ . '/csrf_helper.php';

/* Activation / désactivation (POST + CSRF, administrateur uniquement) */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
        $_SESSION['admin_error'] = 'Jeton CSRF invalide.';
        header("Location: admin_maintenance.php");
        exit;
    }

    $action = $_POST['maintenance_action'] ?? '';
    if (!in_array($action, ['activer', 'desactiver'], true)) {
        $_SESSION['admin_error'] = 'Action invalide.';
        header("Location: admin_maintenance.php");
        exit;
    }

    try {
        $activer = ($action === 'activer');
        fh_maintenance_set($conn, $activer);
        error_log('[FoodHub][maintenance] ' . ($activer ? 'ACTIVÉE' : 'DÉSACTIVÉE') . ' par user_id=' . (int)$_SESSION['user_id']);
        $_SESSION['maintenance_flash'] = $activer ? 'on' : 'off';
    } catch (PDOException $e) {
        error_log('[admin_maintenance] Erreur : ' . $e->getMessage());
        $_SESSION['admin_error'] = 'Erreur serveur : la table parametres_site existe-t-elle ? (voir parametres_site.sql)';
    }
    header("Location: admin_maintenance.php");
    exit;
}

/* Messages flash */
$flash = $_SESSION['maintenance_flash'] ?? null;
unset($_SESSION['maintenance_flash']);
$error = $_SESSION['admin_error'] ?? '';
unset($_SESSION['admin_error']);

/* État courant */
$maintenance_active = fh_maintenance_is_active($conn, true);
$maintenance_depuis = $maintenance_active ? fh_maintenance_since($conn) : null;
$video_ok = is_file(__DIR__ . '/assets/videos/maintenance.mp4') || is_file(__DIR__ . '/assets/videos/maintenance.webm');
?>
<!DOCTYPE html>
<html lang="fr">

<head>
    <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin - Maintenance</title>
    <link rel="stylesheet" href="assets/style.css">
</head>

<body>

<?php include 'sidebar.php'; ?>

<main class="container">

    <h2 class="admin-title">🛠️ Maintenance du site</h2>

    <?php if ($flash === 'on'): ?>
        <div class="success">✅ Maintenance activée : tous les visiteurs sont redirigés vers la page de maintenance.</div>
    <?php elseif ($flash === 'off'): ?>
        <div class="success">✅ Maintenance désactivée : le site est de nouveau accessible.</div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error">❌ <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="admin-form">
        <h3>État actuel</h3>
        <p>
            <?php if ($maintenance_active): ?>
                <span class="status-badge expired">🔴 Maintenance ACTIVE</span>
                <?php if ($maintenance_depuis): ?>
                    depuis le <?= htmlspecialchars(date('d/m/Y à H:i', strtotime($maintenance_depuis))) ?>
                <?php endif; ?>
            <?php else: ?>
                <span class="status-badge active">🟢 Site en ligne</span>
            <?php endif; ?>
        </p>

        <?php if (!$video_ok): ?>
            <div class="error">⚠️ Aucune vidéo trouvée dans <code>assets/videos/</code> (maintenance.mp4 / maintenance.webm) : un fond animé sans vidéo sera affiché.</div>
        <?php endif; ?>

        <form method="POST" onsubmit="return confirm('<?= $maintenance_active ? 'Désactiver la maintenance et rouvrir le site ?' : 'Activer la maintenance ? Tous les visiteurs (connectés ou non) seront redirigés.' ?>');">
            <?= fh_csrf_field() ?>
            <input type="hidden" name="maintenance_action" value="<?= $maintenance_active ? 'desactiver' : 'activer' ?>">
            <button class="btn" type="submit">
                <?= $maintenance_active ? '🟢 Désactiver la maintenance' : '🔴 Activer la maintenance' ?>
            </button>
        </form>

        <p style="margin-top:1.5rem;font-size:0.9rem;">
            Pendant la maintenance, seules la connexion et l'administration restent accessibles aux administrateurs.
            Les sessions des utilisateurs ne sont pas fermées.
        </p>
    </div>

    <p><a href="home.php" class="back-link">⬅ Retour à l'accueil</a></p>

</main>

<style>
.container {
    backdrop-filter: blur(15px);
    background: linear-gradient(135deg, rgba(255, 235, 205, 0.3), rgba(255, 200, 200, 0.3));
    padding: 2rem;
    border-radius: 1.5rem;
    max-width: 800px;
    margin: 100px auto;
    box-shadow: 0 8px 30px rgba(255, 107, 107, 0.2);
}
.admin-title { color: #ff6b6b; margin-bottom: 2rem; text-align: center; font-size: 2rem; }
.success { background: rgba(76,175,80,0.25); padding: 12px 20px; border-radius: 12px; margin-bottom: 20px; border-left: 5px solid #00ff7f; color: #006837; font-weight: 600; }
.error { background: rgba(244,67,54,0.25); padding: 12px 20px; border-radius: 12px; margin-bottom: 20px; border-left: 5px solid #ff4d4d; color: #8b0000; font-weight: 600; }
.admin-form { background: rgba(255,255,255,0.25); backdrop-filter: blur(14px); border-radius: 1.5rem; padding: 2rem; margin-bottom: 2rem; border: 2px solid rgba(255,107,107,0.2); }
.admin-form h3 { margin-top: 0; color: #ff6b6b; }
.btn { display: inline-flex; justify-content: center; align-items: center; padding: 1rem 1.8rem; font-size: 1rem; font-weight: 600; color: #fff; background: linear-gradient(135deg, #ff6b6b, #ff8c42); border: none; border-radius: 14px; cursor: pointer; box-shadow: 0 6px 18px rgba(255,107,107,0.3); transition: all 0.35s ease; margin-top: 20px; }
.btn:hover { transform: translateY(-4px) scale(1.03); }
.status-badge { padding: 0.3rem 0.8rem; border-radius: 12px; font-size: 0.85rem; font-weight: 600; display: inline-block; white-space: nowrap; }
.status-badge.active { background: rgba(76,175,80,0.2); color: #2e7d32; }
.status-badge.expired { background: rgba(244,67,54,0.2); color: #c62828; }
.back-link { display: inline-block; color: #ff6b6b; text-decoration: none; font-weight: 600; padding: 0.5rem 1rem; border-radius: 0.8rem; background: rgba(255,107,107,0.1); }
</style>

</body>
</html>
