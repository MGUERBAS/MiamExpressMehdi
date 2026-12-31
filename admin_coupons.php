<?php
session_start();
require_once 'db/config.php';
require_once __DIR__ . '/auth_helper.php';
fh_require_admin($conn);
require_once __DIR__ . '/csrf_helper.php';

/* Suppression d'un coupon (POST + CSRF) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_coupon'])) {
    if (!isset($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
        $_SESSION['admin_error'] = 'Jeton CSRF invalide.';
        header("Location: admin_coupons.php");
        exit;
    }
    $id = (int) $_POST['delete_coupon'];
    $stmt = $conn->prepare("DELETE FROM coupons WHERE coupon_id = ?");
    $stmt->execute([$id]);
    $stmtLog = $conn->prepare("INSERT INTO admin_actions (admin_id, target_user_id, target_type, target_id, action_type, raison) VALUES (?, ?, ?, ?, ?, ?)");
    $stmtLog->execute([fh_current_user_id(), 0, 'coupon', $id, 'supprimer', 'Suppression d\'un coupon par l\'admin']);
    // Utiliser une session pour stocker le message
    $_SESSION['deleted_message'] = true;
    header("Location: admin_coupons.php");
    exit;
}

/* Activation / désactivation d'un coupon (POST + CSRF), sans le supprimer */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_coupon'])) {
    if (!isset($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
        $_SESSION['admin_error'] = 'Jeton CSRF invalide.';
        header("Location: admin_coupons.php");
        exit;
    }
    $id = (int) $_POST['toggle_coupon'];
    $stmtActif = $conn->prepare("SELECT actif FROM coupons WHERE coupon_id = ?");
    $stmtActif->execute([$id]);
    $actif_actuel = $stmtActif->fetchColumn();
    if ($actif_actuel !== false) {
        $nouvel_etat = $actif_actuel ? 0 : 1;
        $conn->prepare("UPDATE coupons SET actif = ? WHERE coupon_id = ?")->execute([$nouvel_etat, $id]);
        $_SESSION['toggle_message'] = $nouvel_etat;
        $stmtLog = $conn->prepare("INSERT INTO admin_actions (admin_id, target_user_id, target_type, target_id, action_type, raison) VALUES (?, ?, ?, ?, ?, ?)");
        $stmtLog->execute([fh_current_user_id(), 0, 'coupon', $id, $nouvel_etat ? 'activer' : 'desactiver', $nouvel_etat ? 'Réactivation d\'un coupon par l\'admin' : 'Désactivation d\'un coupon par l\'admin']);
    }
    header("Location: admin_coupons.php");
    exit;
}

/* Création d'un coupon */
$message = "";
$error = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Vérification CSRF pour création (si ce n'est pas une suppression déjà gérée)
    if (!isset($_POST['delete_coupon'])) {
        if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
            $_SESSION['admin_error'] = 'Jeton CSRF invalide.';
            header("Location: admin_coupons.php");
            exit;
        }
    }

    $code = trim($_POST['code'] ?? '');
    $type = $_POST['type'] ?? '';
    $valeur = $_POST['valeur'] ?? '';

    $date_debut = $_POST['date_debut'] ?? '';
    $date_fin = $_POST['date_fin'] ?? '';

    // Correction format datetime-local = MySQL
    $date_debut = str_replace('T', ' ', $date_debut) . ':00';
    $date_fin = str_replace('T', ' ', $date_fin) . ':00';

    $utilisation_max = !empty($_POST['utilisation_max']) ? $_POST['utilisation_max'] : NULL;
    $restaurant_id = !empty($_POST['restaurant_id']) ? $_POST['restaurant_id'] : NULL;
    $coupon_id_modif = (int)($_POST['coupon_id'] ?? 0); // 0 = création

    // Validation des champs (jamais confiance au client, même côté admin)
    $dt_debut = DateTime::createFromFormat('Y-m-d H:i:s', $date_debut);
    $dt_fin = DateTime::createFromFormat('Y-m-d H:i:s', $date_fin);

    if ($code === '' || mb_strlen($code) > 50 || !preg_match('/^[A-Za-z0-9_-]+$/', $code)) {
        $error = "❌ Code invalide (lettres, chiffres, - et _ uniquement, 50 caractères max).";
    } elseif (!in_array($type, ['pourcentage', 'montant'], true)) {
        $error = "❌ Type de réduction invalide.";
    } elseif (!is_numeric($valeur) || (float)$valeur <= 0 || (float)$valeur > 99999999) {
        $error = "❌ La valeur doit être un nombre supérieur à 0.";
    } elseif ($type === 'pourcentage' && (float)$valeur > 100) {
        $error = "❌ Un pourcentage ne peut pas dépasser 100.";
    } elseif (!$dt_debut || !$dt_fin) {
        $error = "❌ Dates invalides.";
    } elseif ($dt_fin <= $dt_debut) {
        $error = "❌ La date de fin doit être après la date de début.";
    } elseif ($utilisation_max !== NULL && (!ctype_digit((string)$utilisation_max) || (int)$utilisation_max < 1 || (int)$utilisation_max > 1000000)) {
        $error = "❌ Le nombre max d'utilisations doit être un entier positif.";
    } elseif ($restaurant_id !== NULL) {
        if (!ctype_digit((string)$restaurant_id)) {
            $error = "❌ Restaurant invalide.";
        } else {
            $stmt_check = $conn->prepare("SELECT 1 FROM restaurants WHERE restaurant_id = ?");
            $stmt_check->execute([(int)$restaurant_id]);
            if (!$stmt_check->fetchColumn()) {
                $error = "❌ Restaurant introuvable.";
            }
        }
    }

    // Modification d'un coupon existant (le nombre d'utilisations n'est pas touché)
    if ($error === "" && $coupon_id_modif > 0) {
        try {
            $stmt = $conn->prepare("SELECT 1 FROM coupons WHERE coupon_id = ?");
            $stmt->execute([$coupon_id_modif]);
            if (!$stmt->fetchColumn()) {
                $error = "❌ Coupon introuvable.";
            } else {
                $stmt = $conn->prepare("UPDATE coupons SET code_reduction = ?, type = ?, valeur = ?, date_debut = ?, date_fin = ?, utilisation_max = ?, restaurant_id = ? WHERE coupon_id = ?");
                $stmt->execute([$code, $type, $valeur, $date_debut, $date_fin, $utilisation_max, $restaurant_id, $coupon_id_modif]);
                $_SESSION['updated_message'] = true;
                header("Location: admin_coupons.php");
                exit;
            }
        } catch (PDOException $e) {
            // Erreur code déjà existant (duplicate entry)
            if ($e->getCode() == 23000) {
                $error = "❌ Ce code existe déjà.";
            } else {
                error_log('[admin_coupons] Erreur modification coupon: ' . $e->getMessage());
                $error = "❌ Erreur serveur. Consulte les logs.";
            }
        }
    }

    if ($error === "") {
        $stmt = $conn->prepare("
            INSERT INTO coupons (code_reduction, type, valeur, date_debut, date_fin, utilisation_max, restaurant_id)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        try {
            $stmt->execute([
                $code, $type, $valeur, $date_debut, $date_fin,
                $utilisation_max, $restaurant_id
            ]);
            // Utiliser une session pour stocker le message
            $_SESSION['created_message'] = true;
            header("Location: admin_coupons.php");
            exit;
        } catch (PDOException $e) {
            // Erreur code déjà existant (duplicate entry)
            if ($e->getCode() == 23000) {
                $error = "❌ Ce code existe déjà.";
            } else {
                error_log('[admin_coupons] Erreur création coupon: ' . $e->getMessage());
                $error = "❌ Erreur serveur. Consulte les logs.";
            }
        }
    }
}

/* Charger restaurants */
$stmt = $conn->query("SELECT restaurant_id, nom_restaurant FROM restaurants");
$restaurants = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Charger coupons */
$stmt = $conn->query("SELECT * FROM coupons ORDER BY date_debut DESC");
$coupons = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Valeurs du formulaire : coupon à modifier (?modifier=ID), ou saisie à corriger après une erreur */
$form = ['coupon_id' => 0, 'code' => '', 'type' => 'pourcentage', 'valeur' => '', 'date_debut' => '', 'date_fin' => '', 'utilisation_max' => '', 'restaurant_id' => ''];
if ($error !== "") {
    foreach ($form as $cle => $defaut) {
        $form[$cle] = is_string($_POST[$cle] ?? null) ? $_POST[$cle] : $defaut;
    }
} elseif (isset($_GET['modifier'])) {
    foreach ($coupons as $c) {
        if ((int)$c['coupon_id'] === (int)$_GET['modifier']) {
            $form = [
                'coupon_id' => $c['coupon_id'],
                'code' => $c['code_reduction'],
                'type' => $c['type'],
                'valeur' => $c['valeur'],
                'date_debut' => date('Y-m-d\TH:i', strtotime($c['date_debut'])),
                'date_fin' => date('Y-m-d\TH:i', strtotime($c['date_fin'])),
                'utilisation_max' => $c['utilisation_max'] ?: '',
                'restaurant_id' => $c['restaurant_id'] ?: '',
            ];
        }
    }
}
$en_modification = (int)$form['coupon_id'] > 0;

// Afficher l'erreur seulement si elle existe ET qu'on vient de faire un POST
if ($error && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $error = "";
}
?>
<!DOCTYPE html>
<html lang="fr">

<head>
    <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
    <meta charset="UTF-8">
    <title>Admin - Gestion des coupons</title>
    <link rel="stylesheet" href="assets/style.css">
</head>

<body>

<?php include 'sidebar.php'; ?>
<audio id="player" autoplay loop> <source src="https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/Able Sisters Shop - Animal Crossing New Horizons Soundtrack.mp3" type="audio/mp3"> </audio>
<?php include 'slider_son.php'; ?>

<main class="container">

    <h2 class="admin-title">🎟️ Gestion des coupons</h2>

    <?php if (isset($_SESSION['admin_error'])): ?>
        <div class="error"><?= htmlspecialchars($_SESSION['admin_error']) ?></div>
        <?php unset($_SESSION['admin_error']); ?>
    <?php endif; ?>
    
    <?php if (isset($_SESSION['created_message'])): ?>
        <div class="success">✅ Coupon créé avec succès !</div>
        <?php unset($_SESSION['created_message']); ?>
    <?php endif; ?>
    
    <?php if (isset($_SESSION['toggle_message'])): ?>
        <div class="success"><?= $_SESSION['toggle_message'] ? '▶️ Coupon réactivé avec succès !' : '⏸️ Coupon désactivé : les clients ne peuvent plus l\'utiliser.' ?></div>
        <?php unset($_SESSION['toggle_message']); ?>
    <?php endif; ?>

    <?php if (isset($_SESSION['updated_message'])): ?>
        <div class="success">✅ Coupon modifié avec succès !</div>
        <?php unset($_SESSION['updated_message']); ?>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    
    <?php if (isset($_SESSION['deleted_message'])): ?>
        <div class="success">🗑️ Coupon supprimé avec succès !</div>
        <?php unset($_SESSION['deleted_message']); ?>
    <?php endif; ?>

    <div class="admin-form">
        <h3><?= $en_modification ? 'Modifier le coupon' : 'Créer un nouveau coupon' ?></h3>

        <form method="POST">
            <input type="hidden" name="coupon_id" value="<?= (int)$form['coupon_id'] ?>">
            <?= fh_csrf_field() ?>

            <label>Code du coupon :</label>
            <input type="text" name="code" required placeholder="ex: PROMO10" value="<?= htmlspecialchars($form['code']) ?>">

            <label>Type de réduction :</label>
            <select name="type">
                <option value="pourcentage">Pourcentage (%)</option>
                <option value="montant" <?= $form['type'] === 'montant' ? 'selected' : '' ?>>Montant (€)</option>
            </select>

            <label>Valeur :</label>
            <input type="number" step="0.01" name="valeur" required placeholder="ex: 10" value="<?= htmlspecialchars($form['valeur']) ?>">

            <label>Date de début :</label>
            <input type="datetime-local" name="date_debut" required value="<?= htmlspecialchars($form['date_debut']) ?>">

            <label>Date de fin :</label>
            <input type="datetime-local" name="date_fin" required value="<?= htmlspecialchars($form['date_fin']) ?>">

            <label>Nombre max d'utilisations (optionnel) :</label>
            <input type="number" name="utilisation_max" placeholder="Laisser vide pour illimité" value="<?= htmlspecialchars($form['utilisation_max']) ?>">

            <label>Limiter à un restaurant :</label>
            <select name="restaurant_id">
                <option value="">Tous les restaurants</option>
                <?php foreach ($restaurants as $r): ?>
                    <option value="<?= $r['restaurant_id'] ?>" <?= (int)$form['restaurant_id'] === (int)$r['restaurant_id'] ? 'selected' : '' ?>><?= htmlspecialchars($r['nom_restaurant']) ?></option>
                <?php endforeach; ?>
            </select>

            <button class="btn" type="submit"><?= $en_modification ? 'Enregistrer les modifications' : 'Créer le coupon' ?></button>
            <?php if ($en_modification): ?>
                <a href="admin_coupons.php" style="margin-left: 1rem;">Annuler</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="admin-table">
        <h3>Coupons existants</h3>

        <?php if (empty($coupons)): ?>
            <p>Aucun coupon pour le moment.</p>
        <?php else: ?>

        <table>
            <tr>
                <th>Code</th>
                <th>Type</th>
                <th>Valeur</th>
                <th>Début</th>
                <th>Fin</th>
                <th>Utilisations</th>
                <th>Restaurant</th>
                <th>Statut</th>
                <th>Action</th>
            </tr>

            <?php foreach ($coupons as $c): ?>
            <?php 
                $now = date('Y-m-d H:i:s');
                $is_expired = $c['date_fin'] < $now;
                $is_max_used = $c['utilisation_max'] && $c['utilisations'] >= $c['utilisation_max'];
                $is_active = $c['actif'] && !$is_expired && !$is_max_used && $c['date_debut'] <= $now;
            ?>
            <tr class="<?= $is_active ? '' : 'inactive-coupon' ?>">
                <td><strong><?= htmlspecialchars($c['code_reduction']) ?></strong></td>
                <td><?= $c['type'] === 'pourcentage' ? '📊 Pourcentage' : '💰 Montant' ?></td>
                <td><?= $c['valeur'] ?><?= $c['type'] === 'pourcentage' ? '%' : '€' ?></td>
                <td><?= date('d/m/Y H:i', strtotime($c['date_debut'])) ?></td>
                <td><?= date('d/m/Y H:i', strtotime($c['date_fin'])) ?></td>
                <td>
                    <span class="usage-counter"><?= $c['utilisations'] ?></span> / 
                    <?= $c['utilisation_max'] ? $c['utilisation_max'] : "∞" ?>
                </td>
                <td><?= $c['restaurant_id'] ? $c['restaurant_id'] : "🌍 Tous" ?></td>
                <td>
                    <?php if (!$c['actif']): ?>
                        <span class="status-badge inactive">Désactivé</span>
                    <?php elseif ($is_expired): ?>
                        <span class="status-badge expired">Expiré</span>
                    <?php elseif ($is_max_used): ?>
                        <span class="status-badge maxed">Limite atteinte</span>
                    <?php elseif ($c['date_debut'] > $now): ?>
                        <span class="status-badge pending">À venir</span>
                    <?php else: ?>
                        <span class="status-badge active">✅ Actif</span>
                    <?php endif; ?>
                </td>
                <td>
                    <a class="btn-icone modifier" href="admin_coupons.php?modifier=<?= (int)$c['coupon_id'] ?>" title="Modifier" aria-label="Modifier">✏️</a>
                    <form method="POST" style="display:inline;">
                        <input type="hidden" name="toggle_coupon" value="<?= (int)$c['coupon_id'] ?>">
                        <?= fh_csrf_field() ?>
                        <button class="btn-icone <?= $c['actif'] ? 'desactiver' : 'activer' ?>" type="submit" title="<?= $c['actif'] ? 'Désactiver' : 'Réactiver' ?>" aria-label="<?= $c['actif'] ? 'Désactiver' : 'Réactiver' ?>"><?= $c['actif'] ? '⏸️' : '▶️' ?></button>
                    </form>
                    <form method="POST" style="display:inline;" onsubmit="return confirm('Supprimer ce coupon ?');">
                        <input type="hidden" name="delete_coupon" value="<?= $c['coupon_id'] ?>">
                        <?= fh_csrf_field() ?>
                        <button class="btn-icone supprimer" type="submit" title="Supprimer" aria-label="Supprimer">🗑️</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>

        <?php endif; ?>
    </div>
    
    <p><a href="home.php" class="back-link">⬅ Retour à l'accueil</a></p>

</main>

<script src="assets/three.min.js"></script>
<script src="assets/vanta.waves.min.js"></script>

<script>
window.vantaEffect = VANTA.WAVES({
  el: "body",
  mouseControls: true,
  touchControls: true,
  gyroControls: false,
  minHeight: 1205.00,
  minWidth: 200.00,
  scale: 1.00,
  scaleMobile: 1.00,
  color: 0xf6b26b,
  shininess: 60,
  waveHeight: 22,
  waveSpeed: 0.7,
  zoom: 1.1
})
</script>

<style>
.container {
    backdrop-filter: blur(15px);
    background: rgba(255, 255, 255, 0.25);
    padding: 2rem;
    border-radius: 1.5rem;
    max-width: 1200px;
    margin: 100px auto;
    box-shadow: 0 8px 30px rgba(255, 107, 107, 0.2);
}

.admin-title {
    color: #ff6b6b;
    margin-bottom: 2rem;
    text-align: center;
    font-size: 2rem;
    text-shadow: 2px 2px 4px rgba(255, 107, 107, 0.3);
}

.success {
    background: linear-gradient(135deg, rgba(0, 255, 127, 0.25), rgba(76, 175, 80, 0.3));
    padding: 12px 20px;
    border-radius: 12px;
    margin-top: 15px;
    margin-bottom: 20px;
    border-left: 5px solid #00ff7f;
    color: #006837;
    font-weight: 600;
    box-shadow: 0 4px 10px rgba(0, 255, 127, 0.2);
}

.error {
    background: linear-gradient(135deg, rgba(255, 77, 77, 0.25), rgba(244, 67, 54, 0.3));
    padding: 12px 20px;
    border-radius: 12px;
    margin-bottom: 20px;
    border-left: 5px solid #ff4d4d;
    color: #8b0000;
    font-weight: 600;
    box-shadow: 0 4px 10px rgba(255, 77, 77, 0.2);
}

.admin-form,
.admin-table {
    background: rgba(255, 255, 255, 0.20);
    backdrop-filter: blur(14px);
    border-radius: 1.3rem;
    padding: 2rem;
    margin-bottom: 2rem;
    box-shadow: 0 8px 20px rgba(255, 140, 66, 0.15);
    border: 2px solid rgba(255, 107, 107, 0.2);
}

.admin-form h3,
.admin-table h3 {
    margin-top: 0;
    color: #333;
    margin-bottom: 1.5rem;
    font-size: 1.6rem;
}

.admin-form label {
    margin-top: 1rem;
    display: block;
    font-weight: bold;
    color: #333;
    margin-bottom: 0.5rem;
}

.admin-form input,
.admin-form select {
    width: 100%;
    padding: 0.8rem;
    margin-top: 0.4rem;
    border-radius: 0.8rem;
    border: 2px solid rgba(255, 107, 107, 0.2);
    background: rgba(255, 255, 255, 0.6);
    font-family: 'HSR', sans-serif;
    transition: all 0.3s ease;
    box-sizing: border-box;
    resize: none;
}

.admin-form input:focus,
.admin-form select:focus {
    outline: none;
    border-color: #ff6b6b;
    background: rgba(255, 255, 255, 0.8);
    transform: scale(1.01);
    box-shadow: 0 0 10px rgba(255, 107, 107, 0.3);
}

.btn {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  padding: 1rem 1.8rem;
  font-size: 1rem;
  font-weight: 600;
  color: #fff;
  background: linear-gradient(135deg, #ff6b6b, #ffc342ff);
  border: none;
  border-radius: 14px;
  cursor: pointer;
  text-decoration: none;
  box-shadow: 0 6px 18px rgba(0,0,0,0.18);
  transition: all 0.35s ease;
  overflow: hidden;
  text-align: center;
  margin-top: 20px;
  margin-left: ;
}

.btn::after {
  content: "";
  position: absolute;
  top: 0; left: -100%;
  width: 100%;
  height: 100%;
  background: rgba(255,255,255,0.25);
  transition: all 0.4s ease;
  border-radius: 14px;
}

.btn:hover::after { left: 0; }
.btn:hover { 
  transform: translateY(-4px) scale(1.03); 
  box-shadow: 0 12px 25px rgba(0,0,0,0.25); 
  background: linear-gradient(135deg, #ff8c42, #ff6b6b);
}
.admin-form h3 {
    color: #ff6b6b;
}
/* Correction de la table qui dépasse */
.admin-table {
    overflow-x: hidden;
}

table {
    width: 100%;
    border-collapse: collapse;
    margin-top: 1rem;
    font-size: 0.9rem;
    table-layout: fixed;
    max-width: 1070px;   
}

@media (max-width: 1200px) {
    .admin-table {
        overflow-x: scroll;
    }
}
th, td {
    padding: 1rem;
    border-bottom: 1px solid rgba(0, 0, 0, 0.1);
    text-align: left;
    word-wrap: break-word;
    font-size: 0.85rem;
}

th {
    background: rgba(255, 230, 230, 0.6);
    font-weight: 700;
    color: #333;
}

tr.inactive-coupon td:not(:last-child) {
    opacity: 0.5;
}

.usage-counter {
    font-weight: 700;
    color: #ff6b6b;
}

.status-badge {
    padding: 0.3rem 0.8rem;
    border-radius: 12px;
    font-size: 0.8rem;
    font-weight: 600;
    display: inline-block;
}

.status-badge.active {
    background: rgba(76, 175, 80, 0.2);
    color: #2e7d32;
}

.status-badge.inactive {
    background: rgba(158, 158, 158, 0.2);
    color: #616161;
}

.status-badge.expired {
    background: rgba(244, 67, 54, 0.2);
    color: #c62828;
}

.status-badge.maxed {
    background: rgba(255, 152, 0, 0.2);
    color: #e65100;
}

.status-badge.pending {
    background: rgba(33, 150, 243, 0.2);
    color: #1565c0;
}

a.delete {
    color: #ff3b3b;
    font-weight: bold;
    text-decoration: none;
    transition: all 0.3s ease;
}

a.delete:hover {
    color: #cc0000;
    text-decoration: underline;
}

/* Largeurs des colonnes : la dernière a la place pour les 3 boutons */
th:nth-child(1) { width: 12%; }    /* Code */
th:nth-child(2) { width: 12%; }    /* Type */
th:nth-child(3) { width: 8%; }     /* Valeur */
th:nth-child(4) { width: 11%; }    /* Début */
th:nth-child(5) { width: 11%; }    /* Fin */
th:nth-child(6) { width: 11.5%; }  /* Utilisations */
th:nth-child(7) { width: 10.5%; }  /* Restaurant */
th:nth-child(8) { width: 11%; }    /* Statut */
th:nth-child(9) { width: 13%; }    /* Action */

td:last-child {
    padding: 0.5rem;
    white-space: nowrap;
    text-align: center;
}

/* Petits boutons d'action (mêmes couleurs que admin_users.php) */
.btn-icone {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    padding: 0;
    border: none;
    border-radius: 0.6rem;
    font-size: 0.95rem;
    line-height: 1;
    vertical-align: middle;
    transition: all 0.3s ease;
}

.btn-icone.modifier { background: rgba(33, 150, 243, 0.22); }
.btn-icone.modifier:hover { background: rgba(33, 150, 243, 0.42); }
.btn-icone.desactiver { background: rgba(255, 152, 0, 0.28); }
.btn-icone.desactiver:hover { background: rgba(255, 152, 0, 0.5); }
.btn-icone.activer { background: rgba(76, 175, 80, 0.28); }
.btn-icone.activer:hover { background: rgba(76, 175, 80, 0.5); }
.btn-icone.supprimer { background: rgba(244, 67, 54, 0.25); }
.btn-icone.supprimer:hover { background: rgba(244, 67, 54, 0.45); }

.back-link {
    display: inline-block;
    margin-top: 2rem;
    color: #ff6b6b;
    text-decoration: none;
    font-weight: 600;
    transition: all 0.3s ease;
    margin-top: -40px;
}

.back-link:hover {
    color: #ff8c42;
    transform: translateX(-5px);
}
</style>

</body>
</html>