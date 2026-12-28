<?php
// admin_restaurants.php
session_start();
require_once 'db/config.php';
/* Vérification admin (centralisée) */
require_once __DIR__ . '/auth_helper.php';
fh_require_admin($conn);
require_once __DIR__ . '/csrf_helper.php';
require_once __DIR__ . '/moderation_helper.php';

$message = "";
$error = "";

// Récupérer les messages de la session (après redirection)
if (isset($_SESSION['admin_message'])) {
    $message = $_SESSION['admin_message'];
    unset($_SESSION['admin_message']);
}
if (isset($_SESSION['admin_error'])) {
    $error = $_SESSION['admin_error'];
    unset($_SESSION['admin_error']);
}

// Traitement des actions admin
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf_token']) || !fh_verify_csrf($_POST['csrf_token'])) {
        $_SESSION['admin_error'] = 'Jeton CSRF invalide.';
        header('Location: admin_restaurants.php');
        exit;
    }

    $rid = (int)($_POST['restaurant_id'] ?? 0);
    $action = in_array($_POST['action'] ?? '', ['masquer', 'afficher', 'supprimer'], true) ? $_POST['action'] : '';
    $raison = is_string($_POST['raison'] ?? null) ? trim($_POST['raison']) : '';

    $stmt = $conn->prepare("SELECT restaurant_id, proprietaire_id, nom_restaurant, description_resto FROM restaurants WHERE restaurant_id = ?");
    $stmt->execute([$rid]);
    $resto = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$resto || $action === '') {
        $_SESSION['admin_error'] = "❌ Restaurant introuvable ou action invalide.";
        header('Location: admin_restaurants.php');
        exit;
    }
    // Le propriétaire doit savoir pourquoi : raison obligatoire, sauf pour remettre en ligne
    if ($action !== 'afficher' && ($raison === '' || mb_strlen($raison) > 120)) {
        $_SESSION['admin_error'] = "❌ Indique une raison (120 caractères maximum), elle sera envoyée au propriétaire.";
        header('Location: admin_restaurants.php');
        exit;
    }

    $nom = $resto['nom_restaurant'];
    $proprio_id = (int)$resto['proprietaire_id'];
    $contenu_resto = $nom . ' ' . $resto['description_resto'];
    $fait = false;

    try {
        if ($action === 'masquer') {
            $stmt = $conn->prepare("UPDATE restaurants SET verified = 0, masque_admin = 1, raison_masque = ? WHERE restaurant_id = ? AND verified = 1 AND masque_admin = 0");
            $stmt->execute([$raison, $rid]);
            $fait = $stmt->rowCount() > 0;
            if ($fait) {
                // Empêche de recréer le même restaurant à l'identique pendant 72 h
                fh_bloquer_contenu($conn, $proprio_id, 'restaurant', $contenu_resto, 'Restaurant masqué par un administrateur');
                fh_notifier_proprietaire($conn, $proprio_id, "Ton restaurant « " . $nom . " » a été masqué par un administrateur. Raison : " . $raison);
                $_SESSION['admin_message'] = "🙈 « " . $nom . " » est masqué, les clients ne le voient plus.";
            }
            $type_action = 'desactiver';
            $raison_log = "« " . $nom . " » masqué : " . $raison;

        } elseif ($action === 'afficher') {
            $stmt = $conn->prepare("UPDATE restaurants SET verified = 1, masque_admin = 0, raison_masque = NULL WHERE restaurant_id = ? AND masque_admin = 1");
            $stmt->execute([$rid]);
            $fait = $stmt->rowCount() > 0;
            if ($fait) {
                fh_notifier_proprietaire($conn, $proprio_id, "Bonne nouvelle : ton restaurant « " . $nom . " » est de nouveau en ligne.", $rid);
                $_SESSION['admin_message'] = "✅ « " . $nom . " » est de nouveau en ligne.";
            }
            $type_action = 'activer';
            $raison_log = "« " . $nom . " » remis en ligne";

        } else {
            // Un restaurant qui a déjà des commandes n'est jamais supprimé (historique et factures des clients)
            $stmt = $conn->prepare("SELECT COUNT(*) FROM commande_plats cp JOIN plats p ON p.plat_id = cp.plat_id WHERE p.restaurant_id = ?");
            $stmt->execute([$rid]);
            if ((int)$stmt->fetchColumn() > 0) {
                $_SESSION['admin_error'] = "❌ « " . $nom . " » a déjà des commandes : tu peux le masquer, mais pas le supprimer.";
                header('Location: admin_restaurants.php');
                exit;
            }
            $fait = fh_supprimer_restaurant($conn, $rid);
            if ($fait) {
                fh_bloquer_contenu($conn, $proprio_id, 'restaurant', $contenu_resto, 'Restaurant supprimé par un administrateur');
                fh_notifier_proprietaire($conn, $proprio_id, "Ton restaurant « " . $nom . " » a été supprimé par un administrateur. Raison : " . $raison);
                $_SESSION['admin_message'] = "🗑️ « " . $nom . " » a été supprimé.";
            }
            $type_action = 'supprimer';
            $raison_log = "« " . $nom . " » supprimé : " . $raison;
        }

        if ($fait) {
            // Enregistrer l'action dans l'historique
            $stmt = $conn->prepare("INSERT INTO admin_actions (admin_id, target_user_id, target_type, target_id, action_type, raison) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([(int)fh_current_user_id(), 0, 'restaurant', $rid, $type_action, $raison_log]);
        } else {
            $_SESSION['admin_error'] = "❌ Action impossible : l'état du restaurant a peut-être changé entre-temps.";
        }
    } catch (PDOException $e) {
        error_log('[admin_restaurants] Erreur : ' . $e->getMessage());
        $_SESSION['admin_error'] = "❌ Erreur serveur, l'action n'a pas été terminée.";
    }

    header('Location: admin_restaurants.php');
    exit;
}

// Récupérer tous les restaurants : d'abord les masqués, puis ceux en attente
$stmt = $conn->query("
    SELECT r.restaurant_id, r.nom_restaurant, r.adresse, r.categorie, r.verified, r.ouvert,
           r.masque_admin, r.raison_masque, r.created_at, r.proprietaire_id, u.nom_user,
           (SELECT COUNT(*) FROM plats p WHERE p.restaurant_id = r.restaurant_id) AS nb_plats,
           (SELECT COUNT(DISTINCT cp.commande_id) FROM commande_plats cp JOIN plats p ON p.plat_id = cp.plat_id WHERE p.restaurant_id = r.restaurant_id) AS nb_commandes,
           (SELECT AVG(a.note) FROM avis a WHERE a.restaurant_id = r.restaurant_id) AS note_moyenne
    FROM restaurants r
    LEFT JOIN users u ON u.user_id = r.proprietaire_id
    ORDER BY r.masque_admin DESC, r.verified ASC, r.nom_restaurant ASC
");
$restaurants = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Récupérer l'historique des actions sur les restaurants
$stmt = $conn->query("
    SELECT aa.date_action, aa.action_type, aa.raison, a.nom_user AS admin_nom
    FROM admin_actions aa
    LEFT JOIN users a ON aa.admin_id = a.user_id
    WHERE aa.target_type = 'restaurant'
    ORDER BY aa.date_action DESC
    LIMIT 20
");
$historique = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <link rel="icon" type="image/x-icon" href="FoodHubLogo.ico">
    <meta charset="UTF-8">
    <title>Admin - Gestion des restaurants</title>
    <link rel="stylesheet" href="assets/style.css">
    <link rel="stylesheet" href="admin_users.css">
</head>
<body>

<?php include 'sidebar.php'; ?>
<audio id="player" autoplay loop>
    <source src="https://raw.githubusercontent.com/HDSachaNewLive/foodhub-assets/main/16. System Music - Download Management.mp3" type="audio/mp3">
</audio>
<?php include 'slider_son.php'; ?>

<main class="container">
    <h1 class="admin-title">🏪 Gestion des restaurants</h1>

    <?php if ($message): ?>
        <div class="success"><?= htmlspecialchars($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="resto-filtres">
        <input type="text" id="recherche-resto" placeholder="🔎 Nom du restaurant ou du propriétaire" autocomplete="off">
        <button type="button" class="filtre-etat active" data-etat="tous">Tous</button>
        <button type="button" class="filtre-etat" data-etat="en_ligne">En ligne</button>
        <button type="button" class="filtre-etat" data-etat="attente">En attente</button>
        <button type="button" class="filtre-etat" data-etat="masque">Masqués</button>
    </div>

    <div class="users-grid" id="restos-grid">
        <?php foreach ($restaurants as $r): ?>
            <?php
            $etat = $r['masque_admin'] ? 'masque' : ($r['verified'] ? 'en_ligne' : 'attente');
            $nom_js = htmlspecialchars(json_encode($r['nom_restaurant']), ENT_QUOTES);
            ?>
            <div class="user-card" data-etat="<?= $etat ?>"
                 data-recherche="<?= htmlspecialchars(mb_strtolower($r['nom_restaurant'] . ' ' . ($r['nom_user'] ?? ''))) ?>">
                <div class="user-info">
                    <h4>
                        <?php if ($etat === 'en_ligne'): ?>
                            <a href="menu.php?restaurant_id=<?= (int)$r['restaurant_id'] ?>" class="user-name"><?= htmlspecialchars($r['nom_restaurant']) ?></a>
                        <?php else: ?>
                            <span class="user-name"><?= htmlspecialchars($r['nom_restaurant']) ?></span>
                        <?php endif; ?>
                    </h4>

                    <div class="user-badges">
                        <?php if ($etat === 'masque'): ?>
                            <span class="badge masque">🙈 Masqué</span>
                        <?php elseif ($etat === 'attente'): ?>
                            <span class="badge admin">⏳ En attente</span>
                        <?php else: ?>
                            <span class="badge proprietaire">✅ En ligne</span>
                            <?php if (!$r['ouvert']): ?><span class="badge disabled">Fermé</span><?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <p class="user-email">👤 <?= htmlspecialchars($r['nom_user'] ?? 'Sans propriétaire') ?></p>
                    <p class="user-email">📍 <?= htmlspecialchars($r['adresse'] ?: 'Adresse non renseignée') ?></p>

                    <div class="user-stats-mini">
                        <span>🍽️ <?= (int)$r['nb_plats'] ?> plat<?= $r['nb_plats'] > 1 ? 's' : '' ?></span>
                        <span>📦 <?= (int)$r['nb_commandes'] ?> commande<?= $r['nb_commandes'] > 1 ? 's' : '' ?></span>
                        <span>⭐ <?= $r['note_moyenne'] !== null ? number_format($r['note_moyenne'], 1) : '-' ?></span>
                    </div>

                    <?php if ($etat === 'masque' && !empty($r['raison_masque'])): ?>
                        <p class="raison-masque"><?= htmlspecialchars($r['raison_masque']) ?></p>
                    <?php endif; ?>

                    <p class="user-date">Créé le <?= date('d/m/Y', strtotime($r['created_at'])) ?></p>
                </div>

                <div class="user-actions">
                    <?php if ($etat === 'en_ligne'): ?>
                        <button type="button" class="btn-action desactiver" onclick="showActionModal(<?= (int)$r['restaurant_id'] ?>, 'masquer', <?= $nom_js ?>)">🙈 Masquer</button>
                    <?php elseif ($etat === 'masque'): ?>
                        <button type="button" class="btn-action activer" onclick="showActionModal(<?= (int)$r['restaurant_id'] ?>, 'afficher', <?= $nom_js ?>)">✅ Remettre en ligne</button>
                    <?php else: ?>
                        <a href="notifications.php" class="btn-action activer">🔔 À valider</a>
                    <?php endif; ?>

                    <?php if ((int)$r['nb_commandes'] === 0): ?>
                        <button type="button" class="btn-action supprimer" onclick="showActionModal(<?= (int)$r['restaurant_id'] ?>, 'supprimer', <?= $nom_js ?>)">🗑️ Supprimer</button>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <p id="aucun-resto" style="display:none; text-align:center;">Aucun restaurant ne correspond.</p>

    <br>

    <div class="admin-table historique-restos">
        <h2 style="color: black; margin-bottom: 9px; margin-top: 5px;">📜 Historique des actions</h2>

        <?php if (empty($historique)): ?>
            <p>Aucune action enregistrée.</p>
        <?php else: ?>
            <table>
                <tr>
                    <th>Date</th>
                    <th>Administrateur</th>
                    <th>Action</th>
                    <th>Détail</th>
                </tr>
                <?php foreach ($historique as $h): ?>
                    <tr>
                        <td><?= date('d/m/Y H:i', strtotime($h['date_action'])) ?></td>
                        <td><?= htmlspecialchars($h['admin_nom'] ?? 'Compte supprimé') ?></td>
                        <td>
                            <span class="action-badge <?= $h['action_type'] ?>">
                                <?= ['desactiver' => 'Masqué', 'activer' => 'En ligne', 'supprimer' => 'Supprimé'][$h['action_type']] ?? '-' ?>
                            </span>
                        </td>
                        <td><?= htmlspecialchars($h['raison'] ?: '-') ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </div>

    <p><a href="home.php" class="back-link">⬅️ Retour à l'accueil</a></p>
</main>

<!-- Modal de confirmation -->
<div id="actionModal" class="modal">
    <div class="modal-content">
        <h3 id="modalTitle"></h3>
        <p id="modalText"></p>

        <form method="POST" id="actionForm">
            <input type="hidden" name="restaurant_id" id="restaurantId">
            <input type="hidden" name="action" id="actionType">
            <?= fh_csrf_field() ?>

            <div id="bloc-raison">
                <label for="raison">Raison (envoyée au propriétaire) :</label>
                <textarea name="raison" id="raison" rows="3" maxlength="120"
                          placeholder="Ex : la description ne respecte pas les règles de FoodHub"></textarea>
            </div>

            <div class="modal-actions">
                <button type="submit" class="btn-confirm" id="confirmBtn">Confirmer</button>
                <button type="button" class="btn-cancel" onclick="closeModal()">Annuler</button>
            </div>
        </form>
    </div>
</div>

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
});

function showActionModal(restaurantId, action, nom) {
    const messages = {
        'masquer': {
            title: '🙈 Masquer le restaurant',
            text: `« ${nom} » ne sera plus visible ni commandable. Ses commandes en cours continuent, et son propriétaire peut toujours le corriger.`,
            btnText: 'Masquer',
            btnClass: 'desactiver'
        },
        'afficher': {
            title: '✅ Remettre en ligne',
            text: `« ${nom} » sera de nouveau visible par tous les clients.`,
            btnText: 'Remettre en ligne',
            btnClass: 'activer'
        },
        'supprimer': {
            title: '🗑️ Supprimer le restaurant',
            text: `⚠️ « ${nom} », ses plats et ses avis seront supprimés DÉFINITIVEMENT.`,
            btnText: 'Supprimer définitivement',
            btnClass: 'supprimer'
        }
    };

    const msg = messages[action];
    const confirmBtn = document.getElementById('confirmBtn');
    document.getElementById('restaurantId').value = restaurantId;
    document.getElementById('actionType').value = action;
    document.getElementById('modalTitle').textContent = msg.title;
    document.getElementById('modalText').textContent = msg.text;
    confirmBtn.textContent = msg.btnText;
    confirmBtn.className = 'btn-confirm ' + msg.btnClass;

    // Pas de raison à donner pour remettre en ligne
    document.getElementById('bloc-raison').style.display = action === 'afficher' ? 'none' : '';
    document.getElementById('raison').required = action !== 'afficher';

    document.getElementById('actionModal').style.display = 'flex';
}

function closeModal() {
    document.getElementById('actionModal').style.display = 'none';
    document.getElementById('raison').value = '';
}

// Fermer modal en cliquant en dehors
window.onclick = function(event) {
    if (event.target === document.getElementById('actionModal')) closeModal();
};

// Recherche et filtre par état
(function () {
    const recherche = document.getElementById('recherche-resto');
    const boutons = document.querySelectorAll('.filtre-etat');
    let etat = 'tous';

    function filtrer() {
        const texte = recherche.value.trim().toLowerCase();
        let visibles = 0;
        document.querySelectorAll('#restos-grid .user-card').forEach(carte => {
            const ok = (etat === 'tous' || carte.dataset.etat === etat) && carte.dataset.recherche.includes(texte);
            carte.style.display = ok ? '' : 'none';
            if (ok) visibles++;
        });
        document.getElementById('aucun-resto').style.display = visibles ? 'none' : '';
    }

    recherche.addEventListener('input', filtrer);
    boutons.forEach(b => b.addEventListener('click', () => {
        etat = b.dataset.etat;
        boutons.forEach(x => x.classList.toggle('active', x === b));
        filtrer();
    }));
    filtrer();
})();
</script>

<style>
.resto-filtres {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: center;
    gap: 0.7rem;
}

.resto-filtres input {
    flex: 1 1 280px;
    max-width: 420px;
}

.filtre-etat {
    background: rgba(255, 255, 255, 0.45);
    color: #333;
}

.filtre-etat.active {
    background: linear-gradient(135deg, #ff6b6b, #ff8c42);
    color: #fff;
}

.user-card {
    display: flex;
    flex-direction: column;
}

.user-card h4 { margin: 0 0 0.5rem; font-size: 1.15rem; }
.user-actions { margin-top: auto; }
.user-actions a { text-decoration: none; }

.historique-restos { overflow-x: auto; }

.badge.masque {
    background: rgba(244, 67, 54, 0.2);
    color: #c62828;
}

.raison-masque {
    margin: 0.5rem 0;
    padding: 0.6rem 0.8rem;
    border-left: 4px solid #ff6b6b;
    border-radius: 0.6rem;
    background: rgba(255, 255, 255, 0.45);
    color: #333;
    font-size: 0.85rem;
    text-align: left;
    overflow-wrap: anywhere;
}
</style>

</body>
</html>
