<?php
// rate_limit_helper.php
// Limitation de fréquence générique pour les actions utilisateur (anti-flood applicatif).
// Nécessite la table `rate_limits` (voir rate_limits_et_contenu_bloque.sql).

/**
 * Vérifie si l'utilisateur peut effectuer une action, en respectant une limite
 * de $max_actions occurrences sur une fenêtre glissante de $fenetre_secondes.
 * Si autorisé, enregistre l'action et retourne ['allowed' => true].
 * Sinon, retourne ['allowed' => false, 'attendre' => secondes_restantes].
 *
 * @param PDO    $conn
 * @param int    $user_id
 * @param string $action           Identifiant de l'action (ex: 'commenter', 'forum_message', 'envoyer_cadeau', 'contact_admin')
 * @param int    $max_actions      Nombre maximum d'actions autorisées sur la fenêtre
 * @param int    $fenetre_secondes Durée de la fenêtre glissante, en secondes
 * @return array{allowed: bool, attendre: int}
 */
function fh_check_rate_limit(PDO $conn, int $user_id, string $action, int $max_actions, int $fenetre_secondes): array
{
    $fenetre_secondes = (int)$fenetre_secondes;

    // Nettoyage occasionnel des vieilles entrées (1 fois sur 20) pour éviter que la table ne grossisse indéfiniment
    if (random_int(1, 20) === 1) {
        $conn->prepare("DELETE FROM rate_limits WHERE created_at < (NOW() - INTERVAL 1 DAY)")->execute();
    }

    $stmt = $conn->prepare("
        SELECT COUNT(*) AS nb, MIN(created_at) AS plus_ancien
        FROM rate_limits
        WHERE user_id = ? AND action = ? AND created_at > (NOW() - INTERVAL {$fenetre_secondes} SECOND)
    ");
    $stmt->execute([$user_id, $action]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $nb = (int)($row['nb'] ?? 0);

    if ($nb >= $max_actions) {
        // Calcule le temps restant avant que la plus ancienne entrée sorte de la fenêtre
        $plus_ancien_ts = strtotime($row['plus_ancien']);
        $attendre = max(1, $fenetre_secondes - (time() - $plus_ancien_ts));
        return ['allowed' => false, 'attendre' => $attendre];
    }

    $conn->prepare("INSERT INTO rate_limits (user_id, action, created_at) VALUES (?, ?, NOW())")
         ->execute([$user_id, $action]);

    return ['allowed' => true, 'attendre' => 0];
}

/**
 * Formate un nombre de secondes en texte lisible ("2 min 30s", "45s"...).
 */
function fh_format_attente(int $secondes): string
{
    if ($secondes < 60) return $secondes . 's';
    $min = intdiv($secondes, 60);
    $sec = $secondes % 60;
    return $sec > 0 ? "{$min} min {$sec}s" : "{$min} min";
}
