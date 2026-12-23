<?php
// reorder_command.php - Repasser une commande
session_start();
require_once 'db/config.php';
require_once __DIR__ . '/csrf_helper.php';

if (!isset($_SESSION['user_id']) || $_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['commande_id'])) {
    header('Location: suivi_commande.php');
    exit;
}

if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    $_SESSION['error'] = 'Jeton CSRF invalide.';
    header('Location: suivi_commande.php');
    exit;
}

$uid = (int)$_SESSION['user_id'];
$commande_id = (int)$_POST['commande_id'];

// Vérifier que la commande appartient bien à l'utilisateur
$stmt = $conn->prepare("SELECT * FROM commandes WHERE commande_id = ? AND user_id = ?");
$stmt->execute([$commande_id, $uid]);
$commande = $stmt->fetch();

if (!$commande) {
    $_SESSION['error'] = "Commande introuvable.";
    header('Location: suivi_commande.php');
    exit;
}

// Récupérer les articles de cette commande
$stmt = $conn->prepare("
    SELECT cp.*, pl.nom_plat,
           (pl.disponible = 1 AND r.verified = 1 AND r.ouvert = 1) AS commandable
    FROM commande_plats cp
    JOIN plats pl ON cp.plat_id = pl.plat_id
    JOIN restaurants r ON r.restaurant_id = pl.restaurant_id
    WHERE cp.commande_id = ?
");
$stmt->execute([$commande_id]);
$items = $stmt->fetchAll();

if (empty($items)) {
    $_SESSION['error'] = "Cette commande ne contient aucun article.";
    header('Location: suivi_commande.php');
    exit;
}

// Seuls les plats encore commandables (disponibles, restaurant validé et ouvert) sont remis au panier
$items_ok = array_values(array_filter($items, fn($it) => (int)$it['commandable'] === 1));
$nb_ignores = count($items) - count($items_ok);

if (empty($items_ok)) {
    // Aucun plat commandable : on ne touche pas au panier actuel
    $_SESSION['error'] = "⚠️ Aucun plat de cette commande n'est disponible pour le moment.";
    header('Location: suivi_commande.php');
    exit;
}

// Remplacer le panier d'un seul bloc : si une insertion échoue, l'ancien panier est conservé
$added_count = 0;
try {
    $conn->beginTransaction();
    $conn->prepare("DELETE FROM panier WHERE user_id = ?")->execute([$uid]);
    $stmt = $conn->prepare("INSERT INTO panier (user_id, plat_id, quantite) VALUES (?, ?, ?)");
    foreach ($items_ok as $item) {
        $stmt->execute([$uid, (int)$item['plat_id'], (int)$item['quantite']]);
        $added_count++;
    }
    $conn->commit();
} catch (Exception $e) {
    if ($conn->inTransaction()) $conn->rollBack();
    error_log('[reorder] ' . $e->getMessage());
    $_SESSION['error'] = "❌ Impossible de repasser la commande, réessaie.";
    header('Location: suivi_commande.php');
    exit;
}

if ($added_count > 0) {
    $_SESSION['success'] = "✅ $added_count article(s) ajouté(s) à ton panier !"
        . ($nb_ignores > 0 ? " ($nb_ignores plat(s) indisponible(s) ignoré(s))" : "");
} else {
    $_SESSION['error'] = "⚠️ Aucun article disponible dans cette commande.";
}

header('Location: panier.php');
exit;
?>