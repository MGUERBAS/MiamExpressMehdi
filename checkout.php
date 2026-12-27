<?php
// checkout.php
session_start();
require_once 'db/config.php';
require_once __DIR__ . '/csrf_helper.php';
require_once __DIR__ . '/moderation_helper.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$uid = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: panier.php'); exit; }

// Vérifier token CSRF
if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
    header('Location: panier.php');
    exit;
}

$adresse = $_POST['adresse_livraison'] ?? $_SESSION['adresse_livraison'] ?? '';
$adresse = is_string($adresse) ? trim($adresse) : '';
if ($adresse === '' || mb_strlen($adresse) > 255) {
    $_SESSION['checkout_error'] = $adresse === ''
        ? "⚠️ Indique une adresse de livraison pour commander."
        : "⚠️ L'adresse de livraison est trop longue (255 caractères maximum).";
    header('Location: panier.php');
    exit;
}

$mode = in_array($_POST['mode_paiement'] ?? 'carte', ['carte','paypal','livraison']) ? $_POST['mode_paiement'] : 'carte';

// Récupérer panier avec restaurant_id
$stmt = $conn->prepare("
    SELECT p.plat_id, p.quantite, pl.prix, pl.nom_plat, pl.disponible, pl.restaurant_id, r.nom_restaurant, r.verified, r.ouvert
    FROM panier p 
    JOIN plats pl ON p.plat_id = pl.plat_id 
    JOIN restaurants r ON pl.restaurant_id = r.restaurant_id
    WHERE p.user_id = ?
");
$stmt->execute([$uid]);
$items = $stmt->fetchAll();
if (empty($items)) { header('Location: panier.php'); exit; }


// Refuser la commande si un restaurant du panier est fermé ou non vérifié
foreach ($items as $it) {
    if (!(int)$it['verified'] || !(int)$it['ouvert']) {
        $_SESSION['checkout_error'] = "⚠️ « " . $it['nom_restaurant'] . " » n'est pas disponible pour le moment (fermé ou en cours de vérification). Retire ses plats de ton panier pour commander.";
        header('Location: panier.php');
        exit;
    }
    if (!(int)$it['disponible']) {
        $_SESSION['checkout_error'] = "⚠️ « " . $it['nom_plat'] . " » n'est plus disponible pour le moment. Retire-le de ton panier pour commander.";
        header('Location: panier.php');
        exit;
    }
}

// Calcul total et eligible_total
$total = 0;
$eligible_total = 0;
foreach ($items as $it) {
    $item_total = $it['prix'] * $it['quantite'];
    $total += $item_total;
}

// Vérifier et appliquer le coupon
$coupon_applied = null;
$discount_amount = 0;
$coupon_id = null;

if (isset($_SESSION['coupon'])) {
    $coupon = $_SESSION['coupon'];
    
    // Revérifier la validité du coupon
    $stmt = $conn->prepare("SELECT * FROM coupons WHERE coupon_id = ? AND actif = 1");
    $stmt->execute([$coupon['coupon_id']]);
    $coupon_check = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($coupon_check && 
        $coupon_check['date_debut'] <= date('Y-m-d H:i:s') && 
        $coupon_check['date_fin'] >= date('Y-m-d H:i:s') &&
        (!$coupon_check['utilisation_max'] || $coupon_check['utilisations'] < $coupon_check['utilisation_max'])) {
        
        $coupon_applied = $coupon_check;
        $coupon_id = $coupon_check['coupon_id'];
        
        // Vérifier si le coupon est limité à un restaurant
        if ($coupon_applied['restaurant_id']) {
            // Calculer eligible_total pour ce restaurant uniquement
            foreach ($items as $it) {
                if ($it['restaurant_id'] == $coupon_applied['restaurant_id']) {
                    $eligible_total += $it['prix'] * $it['quantite'];
                }
            }
            
            if ($eligible_total > 0) {
                // Appliquer la réduction sur les articles éligibles
                if ($coupon_applied['type'] === 'pourcentage') {
                    $discount_amount = ($eligible_total * $coupon_applied['valeur']) / 100;
                } else {
                    $discount_amount = min($coupon_applied['valeur'], $eligible_total);
                }
            }
        } else {
            // Coupon valable sur tout le panier
            if ($coupon_applied['type'] === 'pourcentage') {
                $discount_amount = ($total * $coupon_applied['valeur']) / 100;
            } else {
                $discount_amount = min($coupon_applied['valeur'], $total);
            }
        }
    }
}

// Un coupon sans effet sur ce panier (ex. restaurant absent) ne doit pas être consommé
if ($discount_amount <= 0) {
    $coupon_id = null;
}

$final_total = max(0, $total - $discount_amount);



// Transaction pour garantir la cohérence
$conn->beginTransaction();

try {
    // Numéro utilisateur pour cette commande : on verrouille la ligne de l'utilisateur
    // pour que deux commandes simultanées ne reçoivent jamais le même numéro
    $conn->prepare("SELECT user_id FROM users WHERE user_id = ? FOR UPDATE")->execute([$uid]);
    $stmt = $conn->prepare("SELECT MAX(numero_utilisateur) AS max_num FROM commandes WHERE user_id = ?");
    $stmt->execute([$uid]);
    $maxNum = $stmt->fetch()['max_num'] ?? 0;
    $numero_utilisateur = $maxNum + 1;

    // INSERT unique dans commandes — le montant de solde utilisé sera choisi à l'étape paiement_simule.php
    $stmt = $conn->prepare("INSERT INTO commandes (user_id, numero_utilisateur, montant_total, montant_reduction, montant_solde_utilise, coupon_id, mode_paiement, adresse_livraison, date_commande, statut) VALUES (?, ?, ?, ?, 0, ?, ?, ?, NOW(), 'en_attente')");
    $stmt->execute([$uid, $numero_utilisateur, $final_total, $discount_amount, $coupon_id, $mode, $adresse]);
    $commande_id = $conn->lastInsertId();

    // Insérer lignes
    $ins_item = $conn->prepare("INSERT INTO commande_plats (commande_id, plat_id, quantite, prix_unitaire) VALUES (?, ?, ?, ?)");
    foreach ($items as $it) {
        $ins_item->execute([$commande_id, $it['plat_id'], $it['quantite'], $it['prix']]);
    }

    // Si un coupon a été utilisé, incrémenter son compteur
    // (la condition dans le WHERE empêche de dépasser utilisation_max si deux commandes arrivent en même temps)
    if ($coupon_id) {
        $stmt = $conn->prepare("
            UPDATE coupons SET utilisations = utilisations + 1
            WHERE coupon_id = ? AND actif = 1
              AND (utilisation_max IS NULL OR utilisation_max = 0 OR utilisations < utilisation_max)
        ");
        $stmt->execute([$coupon_id]);
        if ($stmt->rowCount() === 0) {
            throw new Exception('coupon_indisponible');
        }
    }

    // Vider panier
    $del = $conn->prepare("DELETE FROM panier WHERE user_id = ?");
    $del->execute([$uid]);
    
    // Retirer le coupon de la session
    unset($_SESSION['coupon']);
    
    $conn->commit();

    // Paiement à la livraison : pas de simulation de carte, la commande reste "en_attente"
    // et suivra son cours normal (en_preparation -> en_livraison -> livree), le règlement
    // se faisant en espèces/carte directement auprès du livreur.
    if ($mode === 'livraison') {
        // Commande ferme : on prévient les propriétaires (par carte, c'est fait après le paiement)
        fh_notifier_nouvelle_commande($conn, (int)$commande_id);
        header("Location: suivi_commande.php?commande_id=".$commande_id);
        exit;
    }

    // Carte / PayPal (simulés) : passage obligatoire par la page de paiement
    header("Location: paiement_simule.php?commande_id=".$commande_id);
    exit;
    
} catch (Exception $e) {
    $conn->rollBack();
    if ($e->getMessage() === 'coupon_indisponible') {
        unset($_SESSION['coupon']);
        $_SESSION['checkout_error'] = "🚫 Ce code de réduction n'est plus disponible. Il a été retiré de ton panier.";
        header('Location: panier.php');
        exit;
    }
    error_log('[checkout] Erreur création commande: ' . $e->getMessage());
    $_SESSION['checkout_error'] = 'Erreur serveur lors de la création de la commande. Réessaie plus tard.';
    header('Location: panier.php');
    exit;
}
?>