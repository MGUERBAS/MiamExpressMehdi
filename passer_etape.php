<?php
// passer_etape.php
session_start();
require_once __DIR__ . '/csrf_helper.php';

// Vérification CSRF (token transmis en paramètre car appelé via fetch)
$token = $_GET['csrf_token'] ?? $_POST['csrf_token'] ?? '';
if (!fh_verify_csrf($token)) {
    http_response_code(403);
    exit;
}

unset($_SESSION['nouveau_compte_google']);
$_SESSION['nouveau_compte'] = true;
