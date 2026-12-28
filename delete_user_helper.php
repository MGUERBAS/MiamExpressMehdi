<?php
// delete_user_helper.php
// Fonction partagée de suppression d'un compte utilisateur.
// Utilisée par delete_account.php (auto-suppression) et admin_users.php (suppression admin).

require_once __DIR__ . '/mail_helper.php';

/** Suppression refusée pour un compte protégé (user_id = 1 ou dernier administrateur). */
class FhProtectedAccountException extends Exception {

}

/**
 * Supprime complètement un utilisateur et toutes ses données liées.
 * Envoie un email de confirmation si l'email est réel et vérifié.
 *
 * @param PDO         $conn        Connexion PDO active
 * @param int         $uid         ID de l'utilisateur à supprimer
 * @param string|null $google_token Token Google à révoquer (null si non applicable)
 * @throws Exception En cas d'erreur lors de la suppression
 */
function fh_delete_user(PDO $conn, int $uid, ?string $google_token = null): void
{
    $conn->beginTransaction();

    try {
        // 1. Récupérer les informations avant suppression
        $stmt = $conn->prepare("SELECT * FROM users WHERE user_id = ?");
        $stmt->execute([$uid]);
        $user = $stmt->fetch();

        if (!$user) {
            throw new Exception("Utilisateur non trouvé");
        }
        
        // Garde-fous : compte système (propriétaire du contenu transféré) et dernier administrateur
        if ($uid === 1) {
            throw new FhProtectedAccountException("Ce compte est protégé et ne peut pas être supprimé.");
        }
        if (($user['role'] ?? '') === 'admin') {
            $stmt = $conn->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND compte_actif = 1 AND user_id != ?");
            $stmt->execute([$uid]);
            if ((int)$stmt->fetchColumn() === 0) {
                throw new FhProtectedAccountException("Impossible de supprimer le dernier compte administrateur.");
            }
        }

        // 2. Supprimer les images de profil
        if (!empty($user['photo_profil']) && file_exists(__DIR__ . '/' . $user['photo_profil'])) {
            @unlink(__DIR__ . '/' . $user['photo_profil']);
        }

        // 3. Supprimer les images d'avis de l'utilisateur
        $stmt = $conn->prepare("SELECT image_path FROM avis WHERE user_id = ?");
        $stmt->execute([$uid]);
        $avis_images = $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($avis_images as $img) {
            if (!empty($img) && file_exists(__DIR__ . '/' . $img)) {
                @unlink(__DIR__ . '/' . $img);
            }
        }

        // 4. Supprimer les restaurants et les plats du propriétaire
        $stmt = $conn->prepare("SELECT restaurant_id FROM restaurants WHERE proprietaire_id = ?");
        $stmt->execute([$uid]);
        $restaurants = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Les restaurants qui ont déjà des commandes sont conservés (historique, factures et suivi des clients) :
        // transférés au compte système (n° 1) et masqués. Seuls les autres sont supprimés.
        if (!empty($restaurants)) {
            $in = str_repeat('?,', count($restaurants) - 1) . '?';
            $stmt = $conn->prepare("SELECT DISTINCT p.restaurant_id FROM commande_plats cp JOIN plats p ON p.plat_id = cp.plat_id WHERE p.restaurant_id IN ($in)");
            $stmt->execute($restaurants);
            $restaurants_avec_commandes = $stmt->fetchAll(PDO::FETCH_COLUMN);

            if (!empty($restaurants_avec_commandes)) {
                $in_c = str_repeat('?,', count($restaurants_avec_commandes) - 1) . '?';
                $conn->prepare("UPDATE restaurants SET proprietaire_id = 1, verified = 0, masque_admin = 1, raison_masque = 'Compte du propriétaire supprimé', ouvert = 0 WHERE restaurant_id IN ($in_c)")->execute($restaurants_avec_commandes);
                $restaurants = array_values(array_diff($restaurants, $restaurants_avec_commandes));
            }
        }

        if (!empty($restaurants)) {
            $in = str_repeat('?,', count($restaurants) - 1) . '?';

            // Supprimer les images des plats
            $stmt = $conn->prepare("SELECT image_path FROM plats WHERE restaurant_id IN ($in)");
            $stmt->execute($restaurants);
            $plat_images = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($plat_images as $img) {
                if (!empty($img) && file_exists(__DIR__ . '/' . $img)) {
                    @unlink(__DIR__ . '/' . $img);
                }
            }

            $conn->prepare("DELETE FROM plats WHERE restaurant_id IN ($in)")->execute($restaurants);
            $conn->prepare("DELETE FROM avis_votes WHERE avis_id IN (SELECT avis_id FROM avis WHERE restaurant_id IN ($in))")->execute($restaurants);
            $conn->prepare("DELETE FROM avis WHERE restaurant_id IN ($in)")->execute($restaurants);
            $conn->prepare("UPDATE notifications SET restaurant_id = NULL, avis_id = NULL WHERE restaurant_id IN ($in)")->execute($restaurants);
            $conn->prepare("DELETE FROM restaurants WHERE restaurant_id IN ($in)")->execute($restaurants);
        }

        // 5. Transférer les messages de forum à l'admin en marquant auteur supprimé
        $conn->prepare("UPDATE forum_messages SET user_id = 1, auteur_supprime = 1 WHERE user_id = ?")->execute([$uid]);

        // 6. Supprimer les avis de l'utilisateur
        $conn->prepare("DELETE FROM avis_votes WHERE avis_id IN (SELECT avis_id FROM avis WHERE user_id = ?)")->execute([$uid]);
        $conn->prepare("UPDATE notifications SET avis_id = NULL WHERE avis_id IN (SELECT avis_id FROM avis WHERE user_id = ?)")->execute([$uid]);
        $conn->prepare("DELETE FROM avis WHERE user_id = ?")->execute([$uid]);

        // 7. Supprimer les votes (likes/dislikes)
        $conn->prepare("DELETE FROM avis_votes WHERE user_id = ?")->execute([$uid]);

        // 8. Mettre à jour les compteurs de likes/dislikes dans la table avis
        $conn->prepare("
            UPDATE avis
            SET likes = (
                SELECT COUNT(*) FROM avis_votes
                WHERE avis_id = avis.avis_id AND type = 'like'
            ),
            dislikes = (
                SELECT COUNT(*) FROM avis_votes
                WHERE avis_id = avis.avis_id AND type = 'dislike'
            )
        ")->execute();

        // 9. Supprimer le panier
        $conn->prepare("DELETE FROM panier WHERE user_id = ?")->execute([$uid]);

        // 10. Supprimer les favoris
        $conn->prepare("DELETE FROM favoris WHERE user_id = ?")->execute([$uid]);

        // 11. Supprimer les commandes et articles associés
        $stmt = $conn->prepare("SELECT commande_id FROM commandes WHERE user_id = ?");
        $stmt->execute([$uid]);
        $commandes = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($commandes)) {
            $in = str_repeat('?,', count($commandes) - 1) . '?';
            $conn->prepare("DELETE FROM commande_plats WHERE commande_id IN ($in)")->execute($commandes);
            $conn->prepare("DELETE FROM commandes WHERE commande_id IN ($in)")->execute($commandes);
        }

        // 12. Supprimer les notifications
        $conn->prepare("DELETE FROM notifications WHERE user_id = ?")->execute([$uid]);

        // 13. Supprimer les tokens email
        $conn->prepare("DELETE FROM email_tokens WHERE user_id = ?")->execute([$uid]);

        // 14. Supprimer les préférences utilisateur
        $conn->prepare("DELETE FROM user_preferences WHERE user_id = ?")->execute([$uid]);

        // 15. Supprimer les statistiques de profil
        $conn->prepare("DELETE FROM profil_stats WHERE user_id = ?")->execute([$uid]);

        // 16. Supprimer les notifications forum
        $conn->prepare("DELETE FROM forum_notifs WHERE user_id = ?")->execute([$uid]);

        // 17. Transférer les sujets de forum à l'admin en marquant auteur supprimé
        $conn->prepare("UPDATE forum_topics SET user_id = 1, auteur_supprime = 1 WHERE user_id = ?")->execute([$uid]);

        // 17b. Supprimer les traces techniques liées au compte (sessions, limites de débit, contenus bloqués)
        $conn->prepare("DELETE FROM sessions_actives WHERE user_id = ?")->execute([$uid]);
        $conn->prepare("DELETE FROM rate_limits WHERE user_id = ?")->execute([$uid]);
        $conn->prepare("DELETE FROM contenu_bloque WHERE user_id = ?")->execute([$uid]);

        // 20. Supprimer l'utilisateur (en dernier)
        $conn->prepare("DELETE FROM users WHERE user_id = ?")->execute([$uid]);

        $conn->commit();

    } catch (Exception $e) {
        $conn->rollBack();
        throw $e;
    }

    // Après le commit uniquement : si la suppression échoue, ni mail ni révocation ne sont envoyés
    // 18. Révoquer le token Google si présent
    if (!empty($google_token)) {
        @file_get_contents("https://oauth2.googleapis.com/revoke?token=" . urlencode($google_token));
    }

    // 19. Envoyer le mail de confirmation de suppression
    if (!empty($user['email']) && !empty($user['email_verifie'])) {
        fh_send_account_deletion_email($user['nom_user'], $user['email']);
    }
}