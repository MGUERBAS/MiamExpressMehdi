<?php
session_start();
require_once 'db/config.php';
require_once __DIR__ . '/csrf_helper.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(403);
    exit;
}

// Vérification CSRF obligatoire pour cette mutation.
if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    http_response_code(403);
    echo 'CSRF invalid';
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$panier_id = (int)($_POST['panier_id'] ?? 0);
$quantite = max(1, min(99, (int)($_POST['quantite'] ?? 1)));

$stmt = $conn->prepare("UPDATE panier SET quantite=? WHERE panier_id=? AND user_id=?");
$stmt->execute([$quantite, $panier_id, $user_id]);

http_response_code(200);
