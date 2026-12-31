<?php
// signaler_message_forum.php
session_start();
require_once 'db/config.php';
require_once __DIR__ . '/csrf_helper.php';
require_once __DIR__ . '/rate_limit_helper.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Non connecté']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Méthode non autorisée']);
    exit;
}

if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Jeton CSRF invalide.']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$message_id = (int)($_POST['message_id'] ?? 0);
$raison = is_string($_POST['raison'] ?? null) ? mb_substr(trim($_POST['raison']), 0, 500) : '';

// Infos du message + signaleur en une requête (le sujet vient de la base, jamais du navigateur)
$stmt = $conn->prepare("
    SELECT
        fm.contenu, fm.topic_id, fm.auteur_supprime,
        fm.user_id                AS auteur_id,
        u_auteur.nom_user         AS auteur_nom,
        u_signaleur.nom_user      AS signaleur_nom,
        u_signaleur.email         AS signaleur_email,
        ft.titre,
        (SELECT COUNT(*) FROM forum_message_images fmi WHERE fmi.message_id = fm.message_id) AS nb_images
    FROM forum_messages fm
    JOIN forum_topics ft   ON ft.topic_id         = fm.topic_id
    JOIN users u_signaleur ON u_signaleur.user_id = ?
    LEFT JOIN users u_auteur ON u_auteur.user_id  = fm.user_id
    WHERE fm.message_id = ?
");
$stmt->execute([$user_id, $message_id]);
$data = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$data) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Message introuvable']);
    exit;
}

// Pas d'auto-signalement
if ((int)$data['auteur_id'] === $user_id && !$data['auteur_supprime']) {
    echo json_encode(['success' => false, 'error' => 'Tu ne peux pas signaler ton propre message']);
    exit;
}

// Anti-doublon : même signaleur + même message
$stmt_dup = $conn->prepare("
    SELECT COUNT(*)
    FROM messages_admin
    WHERE type_message = 'signalement'
      AND sujet LIKE ?
      AND nom = ?
");
$stmt_dup->execute(["[forum_msg:{$message_id}]%", $data['signaleur_nom']]);
if ($stmt_dup->fetchColumn() > 0) {
    echo json_encode(['success' => false, 'error' => 'Tu as déjà signalé ce message']);
    exit;
}

// Anti-flood : max 10 signalements toutes les 10 minutes
$rl = fh_check_rate_limit($conn, $user_id, 'signaler_forum', 10, 600);
if (!$rl['allowed']) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Trop de signalements, réessaie dans ' . fh_format_attente($rl['attendre']) . '.']);
    exit;
}

// Sujet structuré : permet à notifications.php et admin_messages.php de retrouver le message
// (les crochets du titre sont remplacés pour ne pas imiter ces balises)
$titre = mb_substr(str_replace(['[', ']'], ['(', ')'], $data['titre']), 0, 100);
$sujet = "[forum_msg:{$message_id}][topic_id:{$data['topic_id']}] Signalement forum — {$titre}";

$auteur = $data['auteur_supprime'] ? '[Supprimé]' : ($data['auteur_nom'] ?? 'Utilisateur supprimé');
$nb_images = (int)$data['nb_images'];

$message  = "🚩 Signalement soumis par : {$data['signaleur_nom']}\n";
$message .= "💬 Sujet du forum : {$data['titre']}\n";
$message .= "👤 Auteur du message : {$auteur}\n\n";
$message .= "📝 Message signalé :\n« {$data['contenu']} »\n";
if ($nb_images > 0) {
    $message .= "📷 {$nb_images} image" . ($nb_images > 1 ? 's jointes' : ' jointe') . "\n";
}
$message .= "\n📋 Raison du signalement : " . ($raison !== '' ? $raison : 'Non précisée');

$conn->prepare("
    INSERT INTO messages_admin (nom, email, sujet, message, type_message)
    VALUES (?, ?, ?, ?, 'signalement')
")->execute([
    $data['signaleur_nom'],
    $data['signaleur_email'],
    $sujet,
    $message,
]);

echo json_encode(['success' => true]);
exit;
