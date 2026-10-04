<?php
// moderation_helper.php
// Empêche la republication IMMÉDIATE d'un contenu identique après qu'un administrateur
// l'a sanctionné (restaurant refusé, message de forum supprimé par un admin).
// Nécessite la table `contenu_bloque` (voir rate_limits_et_contenu_bloque.sql).
//
// Principe : au moment de la sanction, on enregistre une empreinte du contenu supprimé.
// Toute nouvelle soumission du MÊME contenu (même utilisateur) est bloquée tant que
// l'empreinte n'a pas expiré (durée par défaut : 72h).

define('FH_BLOCAGE_DUREE_HEURES', 72);

/**
 * Calcule une empreinte normalisée d'un texte (insensible à la casse et aux espaces superflus),
 * pour détecter une resoumission du même contenu même avec une casse/espacement différent.
 */
function fh_hash_contenu(string $texte): string
{
    $normalise = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $texte)));
    return hash('sha256', $normalise);
}

/**
 * Enregistre un blocage temporaire suite à une sanction de modération.
 *
 * @param PDO    $conn
 * @param int    $user_id       Auteur du contenu sanctionné
 * @param string $type          'restaurant' | 'forum_message'
 * @param string $texte         Contenu original (sera haché, jamais stocké en clair)
 * @param string $raison        Raison de la sanction (log interne)
 * @param int    $duree_heures  Durée du blocage
 */
function fh_bloquer_contenu(PDO $conn, int $user_id, string $type, string $texte, string $raison = '', int $duree_heures = FH_BLOCAGE_DUREE_HEURES): void
{
    if (trim($texte) === '') return;
    $hash = fh_hash_contenu($texte);
    $conn->prepare("
        INSERT INTO contenu_bloque (user_id, type_contenu, hash_contenu, raison, expire_at)
        VALUES (?, ?, ?, ?, NOW() + INTERVAL ? HOUR)
    ")->execute([$user_id, $type, $hash, $raison, $duree_heures]);
}

/**
 * Vérifie si un contenu (même texte) a été récemment sanctionné pour cet utilisateur.
 */
function fh_est_contenu_bloque(PDO $conn, int $user_id, string $type, string $texte): bool
{
    if (trim($texte) === '') return false;
    $hash = fh_hash_contenu($texte);
    $stmt = $conn->prepare("
        SELECT COUNT(*) FROM contenu_bloque
        WHERE user_id = ? AND type_contenu = ? AND hash_contenu = ? AND expire_at > NOW()
    ");
    $stmt->execute([$user_id, $type, $hash]);
    return $stmt->fetchColumn() > 0;
}
