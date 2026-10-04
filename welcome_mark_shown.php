<?php
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/csrf_helper.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false]);
    exit;
}

if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'csrf']);
    exit;
}

require_once 'db/config.php';
$uid = (int)$_SESSION['user_id'];

// Supprimer le flag nouveau_compte maintenant que le JS confirme que l'animation a été jouée
unset($_SESSION['nouveau_compte']);

$conn->prepare("
    UPDATE users
    SET derniere_connexion = COALESCE(derniere_connexion, NOW())
    WHERE user_id = ?
")->execute([$uid]);

echo json_encode(['ok' => true]);
