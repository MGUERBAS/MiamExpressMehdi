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


/**
 * Envoie une notification FoodHub au propriétaire d'un restaurant
 * (acceptation, refus, suppression par un administrateur).
 * Sans effet si le propriétaire est inconnu. Ne bloque jamais l'action appelante.
 *
 * @param PDO      $conn
 * @param int|null $proprio_id     Propriétaire à prévenir
 * @param string   $message        Texte affiché (tronqué à 255 caractères, taille de la colonne)
 * @param int|null $restaurant_id  À renseigner seulement si le restaurant existe encore (lien « Voir »)
 */
function fh_notifier_proprietaire(PDO $conn, ?int $proprio_id, string $message, ?int $restaurant_id = null): void
{
    if (!$proprio_id || $proprio_id <= 0) return;
    try {
        $conn->prepare("
            INSERT INTO notifications (user_id, type, restaurant_id, avis_id, message)
            VALUES (?, 'comment', ?, NULL, ?)
        ")->execute([$proprio_id, $restaurant_id, mb_substr($message, 0, 255)]);
    } catch (PDOException $e) {
        error_log('[FoodHub] notification propriétaire : ' . $e->getMessage());
    }
}

/**
 * Prévient chaque propriétaire concerné qu'une commande vient d'arriver (une seule notification
 * par propriétaire, même s'il a plusieurs restaurants dans la commande).
 * À appeler APRÈS le commit : ne bloque jamais la commande du client en cas d'erreur.
 *
 * @param PDO $conn
 * @param int $commande_id  Commande à préparer (payée, ou payable à la livraison)
 */
function fh_notifier_nouvelle_commande(PDO $conn, int $commande_id): void
{
    try {
        $stmt = $conn->prepare("
            SELECT r.proprietaire_id, c.numero_utilisateur, u.nom_user,
                   SUM(cp.quantite) AS nb_plats,
                   SUM(cp.quantite * cp.prix_unitaire) AS sous_total,
                   IF(COUNT(DISTINCT r.restaurant_id) = 1, MIN(r.restaurant_id), NULL) AS restaurant_id
            FROM commandes c
            JOIN users u ON u.user_id = c.user_id
            JOIN commande_plats cp ON cp.commande_id = c.commande_id
            JOIN plats p ON p.plat_id = cp.plat_id
            JOIN restaurants r ON r.restaurant_id = p.restaurant_id
            WHERE c.commande_id = ? AND r.proprietaire_id IS NOT NULL
            GROUP BY r.proprietaire_id, c.numero_utilisateur, u.nom_user
        ");
        $stmt->execute([$commande_id]);

        $ins = $conn->prepare("
            INSERT INTO notifications (user_id, type, restaurant_id, commande_id, message)
            VALUES (?, 'commande', ?, ?, ?)
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $ligne) {
            $nb = (int)$ligne['nb_plats'];
            $message = 'Commande #' . (int)$ligne['numero_utilisateur'] . ' de ' . $ligne['nom_user'] . ' : '
                . $nb . ' plat' . ($nb > 1 ? 's' : '') . ' à préparer (' . number_format($ligne['sous_total'], 2) . ' €).';
            $ins->execute([(int)$ligne['proprietaire_id'], $ligne['restaurant_id'], $commande_id, mb_substr($message, 0, 255)]);
        }
    } catch (PDOException $e) {
        error_log('[FoodHub] notification nouvelle commande : ' . $e->getMessage());
    }
}

/**
 * Prévient le client que sa commande a changé de statut.
 * Ne bloque jamais le changement de statut en cas d'erreur.
 *
 * @param PDO    $conn
 * @param int    $commande_id
 * @param string $statut       Nouveau statut ('en_preparation', 'en_livraison' ou 'livree')
 */
function fh_notifier_client_statut(PDO $conn, int $commande_id, string $statut): void
{
    try {
        $stmt = $conn->prepare("SELECT user_id, numero_utilisateur, mode_paiement, montant_total, montant_solde_utilise FROM commandes WHERE commande_id = ?");
        $stmt->execute([$commande_id]);
        $cmd = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$cmd) return;

        $debut = 'Ta commande #' . (int)$cmd['numero_utilisateur'];
        $messages = [
            'en_preparation' => $debut . ' est en préparation.',
            'en_livraison'   => $debut . ' est en route !',
            'livree'         => $debut . ' est livrée. Bon appétit !'
        ];
        if (!isset($messages[$statut])) return;
        $message = $messages[$statut];

        // Paiement à la livraison : on rappelle le montant à préparer
        if ($statut === 'en_livraison' && $cmd['mode_paiement'] === 'livraison') {
            $message .= ' Prépare ' . number_format($cmd['montant_total'] - $cmd['montant_solde_utilise'], 2) . ' € pour le livreur.';
        }

        $conn->prepare("
            INSERT INTO notifications (user_id, type, commande_id, message)
            VALUES (?, 'suivi', ?, ?)
        ")->execute([(int)$cmd['user_id'], $commande_id, $message]);
    } catch (PDOException $e) {
        error_log('[FoodHub] notification suivi client : ' . $e->getMessage());
    }
}

/**
 * Supprime un restaurant et tout ce qui en dépend : plats (et leurs entrées dans les paniers),
 * avis, votes, favoris, images des plats et des avis. Les notifications des utilisateurs sont
 * gardées (historique) mais détachées du restaurant et des avis supprimés.
 * À n'appeler que pour un restaurant SANS commande (historique et factures des clients).
 * Gère sa propre transaction : ne pas l'appeler à l'intérieur d'une autre transaction.
 *
 * @return bool true si la suppression a réussi
 */
function fh_supprimer_restaurant(PDO $conn, int $rid): bool
{
    // Chemins des images, effacées du disque seulement après le commit
    $stmt = $conn->prepare("SELECT image_path FROM plats WHERE restaurant_id = ? AND image_path IS NOT NULL AND image_path <> ''");
    $stmt->execute([$rid]);
    $images_plats = $stmt->fetchAll(PDO::FETCH_COLUMN);

    $stmt = $conn->prepare("SELECT image_path FROM avis WHERE restaurant_id = ? AND image_path IS NOT NULL AND image_path <> ''");
    $stmt->execute([$rid]);
    $images_avis = $stmt->fetchAll(PDO::FETCH_COLUMN);

    try {
        $conn->beginTransaction();
        $conn->prepare("DELETE FROM panier WHERE plat_id IN (SELECT plat_id FROM plats WHERE restaurant_id = ?)")->execute([$rid]);
        $conn->prepare("DELETE FROM plats WHERE restaurant_id = ?")->execute([$rid]);
        $conn->prepare("DELETE FROM avis_votes WHERE avis_id IN (SELECT avis_id FROM avis WHERE restaurant_id = ?)")->execute([$rid]);
        $conn->prepare("DELETE FROM avis WHERE restaurant_id = ?")->execute([$rid]);
        $conn->prepare("DELETE FROM favoris WHERE restaurant_id = ?")->execute([$rid]);
        $conn->prepare("UPDATE notifications SET restaurant_id = NULL, avis_id = NULL WHERE restaurant_id = ?")->execute([$rid]);
        $conn->prepare("DELETE FROM restaurants WHERE restaurant_id = ?")->execute([$rid]);
        $conn->commit();
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        error_log('[FoodHub] suppression restaurant #' . $rid . ' : ' . $e->getMessage());
        return false;
    }

    // Images : uniquement dans leurs dossiers d'upload, jamais de remontée de répertoire
    foreach ($images_plats as $img) {
        $img = (string)$img;
        if (strpos($img, 'uploads/plats/') === 0 && strpos($img, '..') === false) {
            @unlink(__DIR__ . '/' . $img);
        }
    }
    foreach ($images_avis as $img) {
        $img = (string)$img;
        if (strpos($img, 'uploads/avis/') === 0 && strpos($img, '..') === false) {
            @unlink(__DIR__ . '/' . $img);
        }
    }
    return true;
}