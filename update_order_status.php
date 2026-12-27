<?php
// update_order_status.php
session_start();
require_once 'db/config.php';
header('Content-Type: application/json');
require_once __DIR__ . '/csrf_helper.php';
require_once __DIR__ . '/auth_helper.php';
require_once __DIR__ . '/moderation_helper.php';

// Doit être connecté
if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Non autorisé.']);
    exit;
}

if (!isset($_POST['commande_id'])) {
    echo json_encode(['success' => false, 'message' => 'Commande non spécifiée.']);
    exit;
}

// Vérification CSRF obligatoire : le token doit être présent et valide.
if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Jeton CSRF invalide ou manquant.']);
    exit;
}

$commande_id = (int)$_POST['commande_id'];
$uid = (int)$_SESSION['user_id'];

// Récupérer la commande avec son propriétaire de restaurant
$stmt = $conn->prepare("
    SELECT c.statut, c.user_id AS client_id, c.mode_paiement
    FROM commandes c
    JOIN commande_plats cp ON cp.commande_id = c.commande_id
    JOIN plats p ON p.plat_id = cp.plat_id
    JOIN restaurants r ON r.restaurant_id = p.restaurant_id
    WHERE c.commande_id = ?
    LIMIT 1
");
$stmt->execute([$commande_id]);
$cmd = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$cmd) {
    echo json_encode(['success' => false, 'message' => 'Commande introuvable.']);
    exit;
}

// Seul le propriétaire du restaurant OU l'admin peuvent faire avancer une commande
// Le client lui-même ne peut PAS avancer sa propre commande (il peut juste l'annuler via suivi_commande.php)
$is_admin = fh_is_admin($conn);
// Propriétaire d'au moins un restaurant présent dans la commande
$stmt = $conn->prepare("
    SELECT COUNT(*)
    FROM commande_plats cp
    JOIN plats p ON p.plat_id = cp.plat_id
    JOIN restaurants r ON r.restaurant_id = p.restaurant_id
    WHERE cp.commande_id = ? AND r.proprietaire_id = ?
");
$stmt->execute([$commande_id, $uid]);
$is_proprio = ((int)$stmt->fetchColumn() > 0);
if (!$is_admin && !$is_proprio) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Non autorisé.']);
    exit;
}

// Définir le prochain statut
$nextStatus = [
    'en_attente'     => 'en_preparation',
    'en_preparation' => 'en_livraison',
    'en_livraison'   => 'livree'
];

$current = $cmd['statut'];

// Une commande "en_attente" par carte/PayPal n'est pas encore payée :
// seul paiement_simule.php peut la faire avancer (le paiement à la livraison, lui, est autorisé)
if ($current === 'en_attente' && $cmd['mode_paiement'] !== 'livraison') {
    echo json_encode(['success' => false, 'message' => 'Cette commande n\'a pas encore été payée.']);
    exit;
}

if (isset($nextStatus[$current])) {
    $newStatus = $nextStatus[$current];
    // AND statut = ? : n'écrase pas un changement simultané (annulation du client, double clic)
    $stmt = $conn->prepare("UPDATE commandes SET statut = ? WHERE commande_id = ? AND statut = ?");
    $stmt->execute([$newStatus, $commande_id, $current]);
    if ($stmt->rowCount() === 0) {
        echo json_encode(['success' => false, 'message' => 'Le statut de la commande a changé entre-temps.']);
        exit;
    }
    // Le statut a bien changé : on prévient le client
    fh_notifier_client_statut($conn, $commande_id, $newStatus);

    echo json_encode(['success' => true, 'newStatus' => $newStatus]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Pas de statut suivant.']);