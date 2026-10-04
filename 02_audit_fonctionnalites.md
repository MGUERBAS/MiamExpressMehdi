# Audit fonctionnel — FoodHub

Projet PHP procédural (BTS SIO) simulant une plateforme de commande de repas en ligne
multi-restaurants, avec comptes client/propriétaire/admin, panier, paiement simulé,
avis, forum communautaire et back-office d'administration.

---

## 1. Vue d'ensemble

| Aspect | Détail |
|---|---|
| Objectif | Plateforme de commande de repas (type Uber Eats) — projet pédagogique |
| Paiements | **Entièrement simulés**, aucune transaction réelle (`checkout.php`, `paiement_simule.php`) |
| Types de comptes | `client`, `proprietaire`, `admin` (implicite via `type_compte`/`role`) |
| Premier compte | `user_id = 1` devient automatiquement admin à la première installation (`login.php`) |
| Connexion | Email/mot de passe **ou** Google OAuth 2.0 |
| Hébergement | AlwaysData (MySQL/MariaDB + PHP-FPM) |

---

## 2. Authentification et gestion des comptes

### 2.1 Inscription (`register.php`)
- Formulaire classique (nom, email, téléphone, mot de passe, adresse, type de compte).
- Choix **email réel** (vérification obligatoire par lien) ou **email fictif** (activation immédiate,
  mais fonctionnalités limitées — pas de mot de passe oublié par mail).
- Les comptes **propriétaire** ne peuvent pas avoir d'email fictif (vérification forcée côté serveur
  même si le JS désactive la case à cocher).
- Détection "première installation" (`nb_users == 0`) : le premier compte créé devient admin.
- Connexion automatique après inscription + redirection vers `tos.php` (acceptation CGU).

### 2.2 Connexion (`login.php`)
- reCAPTCHA v2 obligatoire (`config_recaptcha.php`).
- Anti brute-force : max 5 tentatives / 5 min par IP (table `tentatives_conn`), nettoyage quotidien.
- Blocage des comptes désactivés avec message explicite + lien de contact admin.
- `session_regenerate_id(true)` après authentification (anti session-fixation).
- Détection "nouveau compte" / "connexion quotidienne" pour déclencher l'animation de bienvenue.
- **Mot de passe oublié** en AJAX (sans rechargement) :
  - Email réel + vérifié → envoi d'un lien de reset à durée limitée (1h, table `email_tokens`).
  - Email fictif → formulaire de changement de mot de passe **inline**, avec un jeton de session
    temporaire (`forgot_fictif_user`/`forgot_fictif_token`, expirant à 10 min) pour éviter d'exposer
    l'`user_id` côté client.
  - Réponse volontairement floue en cas de compte introuvable (anti-énumération d'emails).

### 2.3 Connexion Google OAuth (`foodhub_google_login.php`, `google_callback.php`)
- Flow OAuth 2.0 standard avec paramètre `state` anti-CSRF stocké en session.
- Scopes minimalistes : `openid email profile`.
- 3 cas gérés au callback :
  1. `google_id` déjà connu → connexion directe (met à jour uniquement la photo Google).
  2. Email existant sans compte Google lié → liaison automatique du compte.
  3. Aucun compte → création d'un compte `client` avec mot de passe aléatoire inutilisable, puis
     redirection vers `completer_profil.php` (choix type de compte, téléphone, adresse, mot de passe
     optionnel pour pouvoir se connecter aussi sans Google).
- `passer_etape.php` permet de sauter cette étape (protégé par jeton CSRF transmis en query string).

### 2.4 Vérification d'email (`verify_email.php`)
- Jetons à usage unique, expiration 24h, gère aussi bien la vérification initiale que le
  **changement d'adresse email** (`new_email` en attente tant que non cliqué).

### 2.5 Suppression de compte (`delete_account.php` → `delete_user_helper.php`)
- Fonction centralisée `fh_delete_user()` utilisée aussi bien pour l'auto-suppression que pour la
  suppression par un admin (`admin_users.php`).
- Purge en cascade : photos, avis (+ images), restaurants/plats du propriétaire, panier, favoris,
  commandes, notifications, tokens email, préférences, stats de profil.
- **Anonymisation** plutôt que suppression pour le forum (`auteur_supprime = 1`, contenu conservé
  pour préserver les discussions publiques) — cohérent avec la mention RGPD des CGU.
- Révocation du token Google si applicable.
- Email de confirmation de suppression envoyé (si email réel vérifié).

### 2.6 Export de données personnelles (`export_mes_donnees.php`)
- Conformité RGPD Art. 20 : export **JSON** téléchargeable ou **PDF** (page HTML imprimable stylée).
- Contenu : infos compte, préférences, commandes + détail plats, avis, favoris, topics/messages
  forum, restaurants (si propriétaire), stats de profil.

---

## 3. Profils utilisateurs

### 3.1 Profil privé (`profile.php` / `profile_proprio.php`)
- Édition : nom, téléphone, adresse (autocomplétion Nominatim), description, couleur de fond
  (Vanta), photo (upload sécurisé), mot de passe.
- Sauvegarde **AJAX sans rechargement** sauf si une image est jointe (barre "modifications non
  sauvegardées" générique, `assets/unsaved_changes.js`).
- Gestion fine de l'email : badge (vérifié/non vérifié/fictif), renvoi de l'email de vérification,
  changement d'adresse avec re-vérification obligatoire pour un email réel.
- Les propriétaires sont redirigés vers `profile_proprio.php` et **ne peuvent pas** utiliser un email
  fictif (alerte bloquante si c'est le cas, ex. après migration Google).
- Liste des restaurants du propriétaire + lien vers les statistiques de vente.

### 3.2 Profil public (`profil_public.php`)
- Vue publique : photo, badge (admin/propriétaire/client), description, statistiques (avis postés,
  nb visites, ancienneté), statut **en ligne** (basé sur `sessions_actives`, fenêtre de 5 min),
  derniers avis, restaurants (si propriétaire).
- **Option "profil privé"** (`user_preferences.profil_prive`) : masque le contenu aux autres
  utilisateurs (le propriétaire et les admins gardent l'accès complet).
- Compteur de visites incrémenté sauf pour le propriétaire lui-même.

---

## 4. Restaurants et menus

### 4.1 Listing (`restaurants.php`)
- Filtres combinables : propriétaire, tranche de prix moyen (calculée par sous-requête `AVG(prix)`),
  recherche texte AJAX (`search_restaurants.php`).
- Pagination côté serveur + rendu AJAX (skeleton loaders pendant le chargement).
- Carte interactive **Leaflet/OpenStreetMap** avec marqueurs synchronisés aux filtres actifs.
- Regroupement des restaurants par propriétaire.
- Bouton favoris (❤️) en AJAX pour les utilisateurs connectés.
- Restaurants **fermés** (`ouvert = 0`) affichés grisés avec overlay, action "Modifier" visible
  seulement pour le propriétaire.

### 4.2 Fiche restaurant / menu (`menu.php`)
- Plats groupés par catégorie (`entree`, `plat`, `accompagnement`, `boisson`, `dessert`, `sauce`)
  avec filtres par onglets.
- Ajout au panier en AJAX + moteur de **recommandations** ("les clients ont aussi commandé",
  `get_recommendations.php`, basé sur la co-occurrence dans `commande_plats`).
- Section avis : publication (AJAX), modification, suppression, like/dislike, réponse du
  propriétaire, **signalement** (`signaler_avis.php`) avec anti-doublon et anti-auto-signalement.
- Upload de photo sur un avis (5 Mo max, type MIME vérifié).
- Musique d'ambiance et couleur de fond personnalisables par le propriétaire
  (`musiques_menu_helper.php` — whitelist stricte côté serveur, jamais d'URL arbitraire).
- `menu_print.php` : version imprimable/PDF (CSS `@media print` dédié).
- Balises Open Graph dynamiques (prévisualisation de lien).

### 4.3 Gestion propriétaire (`vendor_add_restaurant.php`, `vendor_edit_restaurant.php`)
- Création avec plats en masse (formulaire dynamique JS), upload d'image par plat.
- **Modération automatique du contenu** à la création ET à chaque modification (`detection_NSFW.php`) :
  - Score < 10 → accepté.
  - Score 10-19 → accepté mais **repasse en attente de vérification admin** (`verified = 0`) +
    notification à l'admin (`user_id = 1`).
  - Score ≥ 20 → **refus immédiat** (sauf si l'auteur est admin).
- Édition inline (clic pour modifier) de la description d'un plat, avec re-vérification du contenu.
- Blocage anti-resoumission : un contenu identique à un restaurant **refusé par un admin** ne peut
  pas être resoumis avant 72h (`moderation_helper.php`, hash SHA-256 du contenu normalisé).
- Toggle "restaurant ouvert/fermé" (masque les commandes sans supprimer la fiche).
- Suppression en cascade (plats + images physiques).

### 4.4 Vérification automatique (`auto_verify_restaurant.php`)
- Script **CRON** (toutes les 10 min sur AlwaysData) qui traite les restaurants non vérifiés depuis
  plus de 10 minutes : ré-applique `fh_verify_restaurant()` et accepte/refuse automatiquement.
- Accès web protégé par clé secrète (`CRON_SECRET` en variable d'environnement, comparaison
  `hash_equals`), sinon HTTP 403.
- Journalisation dans `php_errors.log` de chaque décision (score, raison).

### 4.5 Favoris (`mes_favoris.php`, `toggle_favori.php`)
- Ajout/retrait AJAX avec vérification CSRF, contrainte d'unicité en base
  (`UNIQUE (user_id, restaurant_id)`).

### 4.6 "Surprenez-moi !" (`surprise_me.php`)
- Sélection aléatoire de 3 à 5 plats dont le total respecte un budget min/max saisi par l'utilisateur,
  puis ajout groupé au panier.

---

## 5. Panier et commandes

### 5.1 Panier (`panier.php`, `update_panier.php`, `recalcul_panier.php`, `get_panier_count.php`)
- Un panier peut mélanger des plats de **plusieurs restaurants**.
- Mise à jour de quantité en AJAX avec recalcul serveur du sous-total/réduction/total
  (jamais de calcul de prix fait côté client uniquement).
- **Codes de réduction** (coupons) : pourcentage ou montant fixe, éventuellement limités à un
  restaurant précis ou à une période ; le panier recalcule dynamiquement l'éligibilité.
- Badge panier dans la sidebar, rafraîchi par polling toutes les 1 s.

### 5.2 Checkout (`checkout.php`)
- Recalcule le total et la réduction **côté serveur** (jamais de confiance dans le panier client).
- Transaction SQL : création de la commande, lignes `commande_plats`, incrément d'utilisation du
  coupon, vidage du panier.
- Deux chemins selon le mode de paiement :
  - `livraison` (paiement à la livraison) → commande directement `en_attente`, pas de simulation
    de carte.
  - `carte`/`paypal` → redirection vers `paiement_simule.php`.

### 5.3 Paiement simulé (`paiement_simule.php`)
- Permet d'utiliser tout ou partie du **solde FoodHub** (slider + raccourcis %) pour régler la
  commande, le reste étant "payé" fictivement.
- Débit atomique du solde (`UPDATE ... WHERE solde >= ?`) pour éviter une race condition en cas de
  double-soumission.
- Passage à `en_preparation` protégé par `WHERE statut = 'en_attente'` (idempotence).

### 5.4 Portefeuille FoodHub (`approvisionnement.php`, `process_approvisionnement.php`)
- Simulation de recharge par carte bancaire : **numéro de carte jamais stocké**, seuls les 4 derniers
  chiffres sont conservés (`carte_masquee`).
- Validations : longueur/format du numéro, date d'expiration future, CVV, montant entre 5 € et 500 €.
- Historique unifié (approvisionnements + cadeaux envoyés/reçus) avec filtres et animation de
  mise à jour du solde ("molette").

### 5.5 Cadeaux entre utilisateurs (`envoyer_cadeau.php`)
- Transfert de solde d'un utilisateur à un autre (1 € à 500 €), avec message optionnel.
- Anti-flood (3 cadeaux / 5 min), interdiction de s'auto-envoyer un cadeau, vérification de solde
  suffisant + déduction atomique, notification au destinataire.

### 5.6 Suivi de commande (`suivi_commande.php`, `update_order_status.php`, `reorder_command.php`)
- Statuts : `en_attente → en_preparation → en_livraison → livree`, ou `annulee`.
- **Progression automatique simulée** côté client (JS `setTimeout` par statut) qui appelle
  `update_order_status.php` — seul le **propriétaire du restaurant** ou un admin peut faire avancer
  une commande (le client ne peut que l'annuler).
- Annulation possible tant que non `livree`/`annulee`, avec **remboursement automatique** du solde
  éventuellement utilisé.
- "Commander à nouveau" : réinjecte les articles d'une commande passée dans le panier (en filtrant
  les plats qui n'existent plus).
- Export de facture PDF/CSV (`export_invoice.php`), lecture strictement scopée à l'utilisateur
  propriétaire de la commande.

---

## 6. Avis, notes et signalements

- **Publication** (`commenter.php`) : note 1-5, commentaire, photo optionnelle, anti-flood
  (3 avis / 3 min), notification au propriétaire du restaurant, retour AJAX du HTML du nouvel avis.
- **Modification** (`edit_comment.php`) : seul l'auteur peut modifier son propre avis.
- **Vote** (`vote_comment.php`) : like/dislike avec verrouillage de ligne (`FOR UPDATE`) pour éviter
  les incohérences de compteur en cas de double-clic concurrent ; toggle si on reclique le même vote.
- **Réponse du propriétaire** : uniquement si le propriétaire n'est pas l'auteur de l'avis.
- **Signalement** (`signaler_avis.php`) : crée un message admin structuré (`[avis_id:X][resto_id:Y]`)
  exploitable par `admin_messages.php`/`notifications.php` ; anti-auto-signalement et anti-doublon
  (même signaleur + même avis).

---

## 7. Forum

### 7.1 Liste des sujets (`forum.php`)
- Catégories : restaurants, recettes, conseils, général. Filtrage côté client (sans rechargement).
- Pagination serveur (15 sujets/page), tri par épinglé puis dernière activité.
- Statistiques globales (sujets, messages, membres actifs).

### 7.2 Fil de discussion (`forum_topic.php`)
- Interface façon "chat" avec **polling AJAX** toutes les 3 secondes (nouveaux messages, suppressions
  détectées par diff d'IDs), pas de WebSocket.
- Réponses imbriquées (`parent_id`) avec aperçu du message cité.
- Upload d'images (max 2 par message, 5 Mo chacune), recompression automatique
  (redimensionnement à 1600 px max, GIF jamais recompressé pour préserver l'animation).
- Notifications aux participants du sujet (hors auteur du nouveau message) qui n'ont pas désactivé
  `notif_forum_actif`, avec distinction "réponse directe" vs "nouveau message dans le sujet suivi".
- Suppression : auteur du message ou admin (les suppressions admin déclenchent un blocage
  anti-resoumission de 72h sur ce contenu, `moderation_helper.php`).
- **Anonymisation** des sujets/messages d'un compte supprimé (`auteur_supprime = 1`) plutôt que
  suppression physique.
- Prévisualisation OG minimaliste servie aux **bots de réseaux sociaux** (Discord, WhatsApp...) sans
  exposer le contenu authentifié aux utilisateurs non connectés.
- Actions admin : épingler, verrouiller, supprimer un sujet entier (avec purge des images associées).

### 7.3 Widget de notifications forum (`widget_notifs_forum.php`, `get_forum_notifs.php`)
- Widget flottant global, polling 5 s, badge de compteur, son de notification, minimisable,
  masqué entièrement si l'utilisateur a désactivé les notifs forum dans ses paramètres.

---

## 8. Notifications (`notifications.php`)

- Types : commentaire sur son restaurant, réponse à son avis, cadeau reçu.
- Marquage automatique "lu" à l'ouverture de la page.
- **Section admin intégrée** (visible seulement si `fh_is_admin`) :
  - Restaurants en attente de vérification (accepter/refuser manuellement, avec blocage
    anti-resoumission en cas de refus).
  - Signalements d'avis non traités (voir/gérer/ignorer).

---

## 9. Recherche

- `search_restaurants.php` : recherche AJAX restaurants (nom/catégorie) + plats, avec échappement
  des caractères spéciaux `LIKE` (anti-injection de motif).
- `search_users.php` : autocomplétion utilisateur pour l'envoi de cadeaux (min. 2 caractères).

---

## 10. Administration

| Page | Fonction |
|---|---|
| `admin_users.php` | Liste des utilisateurs, désactivation/réactivation/suppression, historique des actions admin, protection du dernier compte admin actif et du compte `user_id = 1` |
| `admin_messages.php` | Gestion des messages de contact (répondre par notification FoodHub ou par email réel via PHPMailer), filtres par type/statut |
| `admin_coupons.php` | CRUD des codes de réduction (pourcentage/montant, période, usage max, limité à un restaurant) |
| `admin_annonces.php` | CRUD des annonces affichées sur `home.php`, édition inline AJAX du message |

- Toutes les actions admin sont **journalisées** dans `admin_actions` (qui, quoi, quand, raison).
- `fh_require_admin()` centralise la vérification (redirection ou JSON 403 selon le contexte AJAX).

---

## 11. Paramètres utilisateur (`parametres.php`)

- Notifications forum temps réel (on/off).
- Profil public restreint (privé) on/off.
- Réduction des animations (gèle l'arrière-plan Vanta partout via `vanta_freeze.php`).
- **Zoom d'affichage global** (80-150 %), appliqué via `zoom: var(--fh-zoom)` CSS sur `<html>`.
- Style du menu latéral : sidebar classique ou grille d'icônes façon console.

---

## 12. Fonctionnalités annexes

- **Lecteur média** (`media_player.php`) : lecteur YouTube custom (API IFrame), playlist mélangée
  aléatoirement, mémorisation de la dernière vidéo via cookie.
- **Stream en direct** (`stream_smash.php`) : embed YouTube/Twitch configurable par l'admin, avec
  **mode automatique** détectant les lives (y compris non répertoriés) via l'API YouTube OAuth
  (`youtube_auth.php`/`youtube_auth_callback.php`, refresh token stocké en base), polling 30 s,
  verrou MySQL (`GET_LOCK`) pour éviter les appels API concurrents.
- **Statistiques vendeur** (`statistiques_vendeur.php`) : CA total (corrigé des réductions
  proportionnelles et des commandes annulées), panier moyen, plat le plus vendu, top 5 plats
  (Chart.js), commandes des 7 derniers jours, filtre par restaurant avec vérification anti-IDOR
  explicite (l'ID de restaurant fourni en GET est comparé à la liste des restaurants du propriétaire
  connecté avant d'être utilisé dans une requête).
- **Widget volume** (`slider_son.php`) : persistant via `localStorage`, présent sur (presque)
  toutes les pages.

---

## 13. Pages statiques / légales

- `index.php` : landing page non connecté, vidéo de fond, liens inscription/connexion.
- `apropos.php` : mission du projet, crédits, FAQ détaillée par thématique.
- `tos.php` : CGU complètes (objet du site, comptes, contenu, paiements simulés, propriété
  intellectuelle, RGPD, section dédiée à l'usage de Google OAuth, responsabilité, sanctions).
- `404.php` : page d'erreur personnalisée et contextuelle selon le mot-clé détecté dans l'URL
  demandée (restaurant, commande, avis, panier, admin, forum, coupon...).
- `desactive.php` : page dédiée aux comptes désactivés (HTTP 403), avec lien de contact admin.

---

## 14. Synthèse des rôles et permissions

| Action | Client | Propriétaire | Admin |
|---|:---:|:---:|:---:|
| Commander, laisser un avis, forum | ✅ | ✅ | ✅ |
| Créer/gérer un restaurant | ❌ | ✅ (ses restos) | ✅ (tous) |
| Répondre à un avis sur son resto | ❌ | ✅ | ✅ |
| Voir stats de vente | ❌ | ✅ (ses restos) | — |
| Valider/refuser un restaurant | ❌ | ❌ | ✅ |
| Gérer utilisateurs/coupons/annonces | ❌ | ❌ | ✅ |
| Faire avancer le statut d'une commande | ❌ | ✅ (ses commandes) | ✅ |
| Épingler/verrouiller/supprimer un sujet forum | ❌ | ❌ | ✅ |
