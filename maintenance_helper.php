<?php
// maintenance_helper.php
// Maintenance globale du site (activée / désactivée depuis admin_maintenance.php).
// Inclus par db/config.php : le "gate" s'exécute donc avant le code de toute page qui se connecte à la BDD.
// Nécessite la table `parametres_site` (voir parametres_site.sql).
//
// Principes :
//  - l'état est lu en BDD à chaque requête (persistant, partagé par tous les visiteurs) ;
//  - aucune session n'est détruite ni modifiée : on ne fait que LIRE $_SESSION ;
//  - si la BDD ne répond pas / si la table n'existe pas encore : la maintenance est considérée inactive
//    (le site ne se bloque pas tout seul avant la migration SQL).

// Routes toujours accessibles (aucune donnée sensible, nécessaires à la maintenance elle-même)
const FH_MAINTENANCE_PUBLIC_ROUTES = ['maintenance.php', 'maintenance_status.php', 'logout.php'];

// Routes d'authentification (login uniquement : Google OAuth et register restent bloqués)
const FH_MAINTENANCE_AUTH_ROUTES = ['login.php'];

// Routes d'administration, accessibles UNIQUEMENT à un administrateur authentifié
const FH_MAINTENANCE_ADMIN_ROUTES = [
    'admin_maintenance.php',
    'admin_users.php',
    'admin_messages.php',
    'admin_coupons.php',
    'admin_annonces.php',
];

// URLs vers lesquelles on ne ramène JAMAIS un utilisateur après la maintenance
const FH_MAINTENANCE_NO_RETURN = ['maintenance.php', 'maintenance_status.php', 'logout.php', 'login.php'];

/**
 * Nom du script réellement exécuté (en minuscules).
 * On utilise SCRIPT_FILENAME et surtout PAS PHP_SELF : PHP_SELF contient le PATH_INFO,
 * donc "/panier.php/maintenance.php" aurait contourné la liste des routes autorisées.
 */
function fh_maintenance_script(): string
{
    return strtolower(basename($_SERVER['SCRIPT_FILENAME'] ?? ''));
}

/**
 * Dossier de base du site ("" à la racine, "/foodhub" en sous-dossier WAMP).
 * Validé par une regex stricte avant d'être injecté dans une URL.
 */
function fh_maintenance_base_path(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return preg_match('~^(/[A-Za-z0-9._~-]+)*$~', $dir) ? $dir : '';
}

function fh_maintenance_url(string $fichier): string
{
    return fh_maintenance_base_path() . '/' . ltrim($fichier, '/');
}

/**
 * La maintenance est-elle active ? (lecture BDD, mise en cache pour la requête en cours)
 */
function fh_maintenance_is_active(PDO $conn, bool $refresh = false): bool
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }
    try {
        $stmt = $conn->prepare("SELECT valeur FROM parametres_site WHERE cle = ?");
        $stmt->execute(['maintenance_actif']);
        $cache = ((string)$stmt->fetchColumn() === '1');
    } catch (PDOException $e) {
        // Table absente (migration pas encore passée) ou BDD indisponible : on ne bloque pas le site
        error_log('[FoodHub][maintenance] Lecture de l\'état impossible : ' . $e->getMessage());
        return false;
    }
    return $cache;
}

/**
 * Date/heure de début de la maintenance en cours (null si inactive).
 */
function fh_maintenance_since(PDO $conn): ?string
{
    try {
        $stmt = $conn->prepare("SELECT valeur FROM parametres_site WHERE cle = ?");
        $stmt->execute(['maintenance_depuis']);
        $v = $stmt->fetchColumn();
        return ($v !== false && $v !== null && $v !== '') ? (string)$v : null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Active / désactive la maintenance. À appeler uniquement après fh_require_admin() + vérification CSRF.
 * @throws PDOException
 */
function fh_maintenance_set(PDO $conn, bool $actif): void
{
    $conn->beginTransaction();
    try {
        $conn->prepare("
            INSERT INTO parametres_site (cle, valeur) VALUES ('maintenance_actif', ?)
            ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)
        ")->execute([$actif ? '1' : '0']);

        if ($actif) {
            $conn->exec("
                INSERT INTO parametres_site (cle, valeur) VALUES ('maintenance_depuis', NOW())
                ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)
            ");
        } else {
            $conn->exec("
                INSERT INTO parametres_site (cle, valeur) VALUES ('maintenance_depuis', NULL)
                ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)
            ");
        }
        $conn->commit();
    } catch (PDOException $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }
    fh_maintenance_is_active($conn, true); // rafraîchit le cache
}

/**
 * Valide une URL de retour : chemin relatif au site uniquement.
 * Refuse les domaines externes ("//evil.com", "http://..."), les antislashs, les caractères de contrôle
 * (injection d'en-tête) et les pages de maintenance / login / logout (évite boucles et déconnexion involontaire).
 */
function fh_maintenance_safe_url($url): ?string
{
    if (!is_string($url) || $url === '' || strlen($url) > 2048) {
        return null;
    }
    if (preg_match('/[\x00-\x1f\x7f\\\\]/', $url)) {
        return null;
    }
    if ($url[0] !== '/' || (isset($url[1]) && $url[1] === '/')) {
        return null;
    }
    $path = parse_url($url, PHP_URL_PATH);
    if (!is_string($path) || in_array(strtolower(basename($path)), FH_MAINTENANCE_NO_RETURN, true)) {
        return null;
    }
    return $url;
}

/**
 * La requête attend-elle du JSON (fetch / AJAX) plutôt qu'une page HTML ?
 * Priorité à Sec-Fetch-Dest (envoyé par les navigateurs modernes : "document" = navigation,
 * "empty" = fetch/XHR), avec des heuristiques de repli pour les vieux navigateurs.
 */
function fh_maintenance_wants_json(): bool
{
    $dest = strtolower($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '');
    if ($dest !== '') {
        return !in_array($dest, ['document', 'iframe', 'frame', 'embed', 'object'], true);
    }
    if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
        return true;
    }
    $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
    if ($accept !== '' && strpos($accept, 'application/json') !== false && strpos($accept, 'text/html') === false) {
        return true;
    }
    foreach (array_merge(array_keys($_GET), array_keys($_POST)) as $k) {
        if (is_string($k) && (strpos($k, 'ajax') === 0 || $k === 'poll')) {
            return true;
        }
    }
    return (bool)preg_match(
        '~^(get_|update_|toggle_|search_|vote_|signaler_|marquer_|recalcul_|process_|edit_comment|commenter|envoyer_cadeau|surprise_me|passer_etape|welcome_mark)~',
        fh_maintenance_script()
    );
}

/**
 * L'utilisateur de la session est-il un administrateur ? (réutilise fh_is_admin de auth_helper.php)
 */
function fh_maintenance_is_admin(PDO $conn): bool
{
    if (empty($_SESSION['user_id'])) {
        return false;
    }
    require_once __DIR__ . '/auth_helper.php';
    return function_exists('fh_is_admin') && fh_is_admin($conn);
}

/**
 * Réponse JSON 503 pour les endpoints AJAX (jamais de HTML inattendu).
 */
function fh_maintenance_respond_json(): void
{
    http_response_code(503);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Retry-After: 60');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }
    echo json_encode([
        'success'     => false,
        'maintenance' => true,
        'error'       => 'Le site est en maintenance. Réessaie dans quelques instants.',
        'redirect'    => fh_maintenance_url('maintenance.php'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Redirection vers la page de maintenance (303 : fonctionne aussi pour un POST de formulaire).
 */
function fh_maintenance_redirect(): void
{
    $cible = fh_maintenance_url('maintenance.php');
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Location: ' . $cible, true, 303);
        exit;
    }
    // Repli si du contenu a déjà été envoyé (page sans buffering)
    echo '<!DOCTYPE html><meta charset="utf-8"><meta http-equiv="refresh" content="0;url='
        . htmlspecialchars($cible, ENT_QUOTES, 'UTF-8') . '"><script>location.replace('
        . json_encode($cible, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) . ');</script>';
    exit;
}

/**
 * Mémorise (en session) l'URL demandée pour y ramener l'utilisateur à la fin de la maintenance.
 * Uniquement pour une navigation GET : jamais pour un POST ni un appel AJAX.
 */
function fh_maintenance_remember_url(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $url = fh_maintenance_safe_url($_SERVER['REQUEST_URI'] ?? '');
    if ($url !== null && ($_SESSION['maintenance_return_url'] ?? null) !== $url) {
        $_SESSION['maintenance_return_url'] = $url;
    }
}

/**
 * Gate principal, appelé par db/config.php juste après la connexion PDO.
 * Ne fait rien si la maintenance est inactive.
 */
function fh_maintenance_gate(PDO $conn): void
{
    if (PHP_SAPI === 'cli' || !fh_maintenance_is_active($conn)) {
        return;
    }

    $script = fh_maintenance_script();

    // 1. Routes publiques de la maintenance
    if (in_array($script, FH_MAINTENANCE_PUBLIC_ROUTES, true)) {
        return;
    }

    // 2. Connexion : accessible (pour permettre à l'admin de se reconnecter),
    //    mais pas la réinitialisation de mot de passe (envoi de mails, tokens)
    if (in_array($script, FH_MAINTENANCE_AUTH_ROUTES, true)) {
        if (!isset($_POST['ajax_forgot']) && !isset($_POST['ajax_reset_fictif'])) {
            return;
        }
        fh_maintenance_respond_json();
    }

    // 3. Lecture (seule) de la session pour identifier un éventuel administrateur
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        session_start();
    }
    if (in_array($script, FH_MAINTENANCE_ADMIN_ROUTES, true) && fh_maintenance_is_admin($conn)) {
        return;
    }

    // 4. Tout le reste est bloqué côté serveur (GET, POST, AJAX)
    if (fh_maintenance_wants_json()) {
        fh_maintenance_respond_json();
    }
    fh_maintenance_remember_url();
    fh_maintenance_redirect();
}

/**
 * Injecte <script src="assets/maintenance_watch.js"> avant </body> sur les pages HTML,
 * pour que toutes les pages ouvertes détectent le début de la maintenance sans modifier chaque fichier.
 * Non injecté sur la maintenance, le login et l'administration (l'admin ne doit pas être éjecté).
 */
function fh_maintenance_inject_watcher(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $exclus = array_merge(FH_MAINTENANCE_PUBLIC_ROUTES, FH_MAINTENANCE_AUTH_ROUTES, FH_MAINTENANCE_ADMIN_ROUTES);
    if (in_array(fh_maintenance_script(), $exclus, true) || fh_maintenance_wants_json()) {
        return;
    }

    $fichier = __DIR__ . '/assets/maintenance_watch.js';
    $version = is_file($fichier) ? (int)filemtime($fichier) : 1;
    $tag = '<script src="' . fh_maintenance_base_path() . '/assets/maintenance_watch.js?v=' . $version . '" defer></script>';

    ob_start(function ($buffer) use ($tag) {
        if (strpos($buffer, 'maintenance_watch.js') !== false) {
            return $buffer;
        }
        // Ne jamais toucher à une réponse qui n'est pas du HTML (JSON, CSV...)
        foreach (headers_list() as $h) {
            if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) {
                return $buffer;
            }
        }
        $pos = strripos($buffer, '</body>');
        if ($pos === false) {
            return $buffer;
        }
        return substr($buffer, 0, $pos) . $tag . substr($buffer, $pos);
    });
}
