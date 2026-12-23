<?php
// auth_helper.php
// Fonctions d'autorisation centralisées pour FoodHub

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Détermine si l'utilisateur courant est administrateur.
 * Logique :
 * - si la session contient explicitement `type_compte === 'admin'` -> admin
 * - si la colonne `role` existe en base et vaut 'admin', on l'utilise (optionnel)
 *
 * @param PDO|null $conn
 * @return bool
 */
function fh_is_admin(?PDO $conn = null): bool {
    if (empty($_SESSION['user_id'])) return false;

    if (isset($_SESSION['is_admin'])) {
        return (bool)$_SESSION['is_admin'];
    }

    if (isset($_SESSION['type_compte']) && $_SESSION['type_compte'] === 'admin') {
        $_SESSION['is_admin'] = true;
        return true;
    }

    // Vérifier colonne `role` si présente en base (préférer un rôle explicite)
    if ($conn) {
        try {
            $stmt = $conn->prepare('SELECT role FROM users WHERE user_id = ? LIMIT 1');
            $stmt->execute([(int)$_SESSION['user_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && isset($row['role']) && $row['role'] === 'admin') {
                $_SESSION['is_admin'] = true;
                return true;
            }
        } catch (Exception $e) {
            // Ignorer les erreurs ici : absence de colonne, droits, etc.
        }
    }

    // NOTE: Le fallback historique `user_id === 1` a été retiré pour empêcher
    // l'élévation de privilèges accidentelle. Assurez-vous que les comptes
    // administrateurs ont `type_compte = 'admin'` ou `role = 'admin'` en base.
    $_SESSION['is_admin'] = false;
    return false;
}

/**
 * Enforce admin access. Envoie 403 JSON pour requêtes AJAX, ou redirige vers index.
 *
 * @param PDO|null $conn
 * @return void
 */
function fh_require_admin(?PDO $conn = null): void {
    if (!fh_is_admin($conn)) {
        // Détecter requête AJAX/JSON
        $isAjax = (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest')
               || (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
               || (isset($_POST['ajax']) || isset($_POST['ajax_forgot']) || isset($_POST['ajax_reset_fictif']));

        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Non autorisé.']);
            exit;
        }

        header('Location: index.php');
        exit;
    }
}

/**
 * Retourne l'ID de l'utilisateur courant si connecté
 */
function fh_current_user_id(): ?int {
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

/**
 * URL de retour sûre : le Referer n'est accepté que s'il vient de notre propre site.
 */
function fh_back_url(string $defaut): string {
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $host = parse_url($ref, PHP_URL_HOST);
    return ($host && strcasecmp($host, $_SERVER['HTTP_HOST'] ?? '') === 0) ? $ref : $defaut;
}

/**
 * Re-vérifie le mot de passe actuel avant une action sensible (changer le mot de passe ou l'email,
 * supprimer le compte). Limité à 5 essais / 15 min. Un compte connecté via Google dans cette session
 * est exempté : il n'a pas forcément de mot de passe utilisable.
 */
function fh_verifie_mot_de_passe_actuel(PDO $conn, array $user, string $saisi): bool {
    if (!empty($_SESSION['google_connected']) && !empty($user['google_id'])) {
        return true;
    }
    require_once __DIR__ . '/rate_limit_helper.php';
    if (!fh_check_rate_limit($conn, (int)$user['user_id'], 'reauth', 5, 900)['allowed']) {
        return false;
    }
    return $saisi !== '' && password_verify($saisi, (string)$user['motdepasse']);
}