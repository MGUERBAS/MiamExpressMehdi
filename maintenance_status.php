<?php
// maintenance_status.php
// Endpoint AJAX léger : indique si la maintenance est active.
// Volontairement SANS session_start() : ce polling ne doit ni créer de session, ni mettre à jour
// sessions_actives (sinon le compteur "utilisateurs connectés" de home.php serait faussé).
require_once 'db/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    echo json_encode(['error' => 'Méthode non autorisée']);
    exit;
}

echo json_encode(['maintenance' => fh_maintenance_is_active($conn, true)]);
