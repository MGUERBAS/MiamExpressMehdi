# Fonctionnalités de FoodHub

> **Mise à jour : 31/12/2026** (version 3.5.0), d'après le code et la structure de la base de données.

Projet PHP procédural (BTS SIO) simulant une plateforme de commande de repas en ligne
multi-restaurants, avec comptes client/propriétaire, administration, panier, paiement simulé,
avis et forum.

---

## 1. Vue d'ensemble

| Aspect | Détail |
|---|---|
| Objectif | Plateforme de commande de repas (type Uber Eats), projet pédagogique |
| Paiements | **Entièrement simulés**, aucune transaction réelle |
| Types de comptes | `client` ou `proprietaire` (`users.type_compte`) |
| Administrateur | Compte dont `users.role` vaut `admin`, en plus de son type de compte |
| Connexion | Email/mot de passe ou Google OAuth 2.0 (signalé indisponible dans la FAQ du site) |
| Hébergement | AlwaysData : PHP 8.4, MariaDB 11.4 |
| Base de données | 33 tables |
| Application | PWA (manifeste + service worker) et APK Android |

---

## 2. Authentification et gestion des comptes

### 2.1 Inscription (`register.php`)
- Nom, email, téléphone, mot de passe, adresse et type de compte.
- Mot de passe de **8 à 72 caractères**, nom de 45 caractères maximum et sans lien.
- **Email réel** (lien de vérification) ou **email fictif** (activation immédiate, fonctions limitées).
- Un compte **propriétaire** doit avoir un email réel (vérifié côté serveur).
- Anti-robots : champ piège invisible et 5 inscriptions par heure et par IP.
- Connexion automatique, puis redirection vers `tos.php`.

### 2.2 Connexion (`login.php`)
- reCAPTCHA v2 obligatoire.
- 5 échecs maximum par IP sur 5 minutes (`tentatives_conn`).
- Comptes désactivés bloqués, avec un lien vers le contact.
- Identifiant de session renouvelé après la connexion.
- Animation de bienvenue pour un nouveau compte ou la première connexion du jour.
- **Mot de passe oublié** en AJAX : lien valable 1 h pour un compte actif avec email réel vérifié,
  3 envois par heure. La réponse est toujours la même, pour ne pas révéler les adresses inscrites.
  Un compte à email fictif doit passer par l'administrateur.

### 2.3 Connexion Google (`foodhub_google_login.php`, `google_callback.php`)
- Paramètre `state` contre le CSRF, accès limité à `openid email profile`, email certifié par Google exigé.
- Compte Google déjà connu : connexion directe.
- Email déjà inscrit : liaison automatique, seulement si l'adresse FoodHub est réelle et vérifiée.
- Aucun compte : création d'un compte client, puis `completer_profil.php` (étape que l'on peut passer).

### 2.4 Sessions
- `users.session_version` augmente à chaque changement ou réinitialisation du mot de passe :
  **les autres appareils sont déconnectés**.
- Une session dont le compte a été supprimé est fermée.
- Le mot de passe actuel est redemandé pour changer de mot de passe ou d'email et pour supprimer le compte
  (5 essais par 15 minutes), sauf connexion Google.

### 2.5 Vérification d'email (`verify_email.php`)
- Lien à usage unique valable 24 h, utilisé aussi pour un **changement d'adresse**.

### 2.6 Suppression de compte (`delete_account.php`, `delete_user_helper.php`)
- Même fonction pour la suppression par l'utilisateur et par un administrateur.
- Supprime photos, avis, votes, panier, favoris, commandes, notifications, préférences et traces techniques.
- Restaurants **sans commande** : supprimés. Restaurants **avec des commandes** : transférés au compte n° 1 et masqués
  (visibles dans `admin_restaurants.php`), pour garder l'historique des clients.
- Forum : messages conservés mais anonymisés.
- Le compte n° 1 et le dernier administrateur sont protégés.
- Email de confirmation si l'adresse est vérifiée.

### 2.7 Export des données (`export_mes_donnees.php`)
- RGPD art. 20 : JSON à télécharger ou page imprimable en PDF.

---

## 3. Profils utilisateurs

### 3.1 Profil privé (`profile.php`, `profile_proprio.php`)
- Nom, téléphone, adresse (autocomplétion), description, couleur du profil public, photo, mot de passe.
- Enregistrement en AJAX avec la barre « modifications non enregistrées ».
- Email : état (vérifié, non vérifié, fictif), renvoi du lien, changement d'adresse.
- Propriétaire : liste de ses restaurants, accès aux commandes reçues et aux statistiques.

### 3.2 Profil public (`profil_public.php`)
- Photo, badge, description, statistiques, statut en ligne, derniers avis, restaurants.
- Option **profil privé** : contenu masqué aux autres utilisateurs, sauf aux administrateurs.
- Compteur de visites.

---

## 4. Accueil (`home.php`)

- Compteurs : restaurants, commandes, panier, utilisateurs inscrits.
- **Utilisateurs en ligne**, actualisé toutes les 5 secondes.
- « Surprenez-moi ! », 3 dernières commandes, sujets actifs du forum (actualisés toutes les 10 secondes).
- Restaurants recommandés : note moyenne d'au moins **3,5** ou restaurant encore sans avis.
- Mur des avis de 4 étoiles et plus.
- **Annonces** : panneau latéral, et fenêtre pour les annonces pas encore vues (`annonces_vues`),
  fermée uniquement par son bouton.
- Musique d'ambiance en lecture aléatoire, avec piste précédente/suivante.

---

## 5. Restaurants et menus

### 5.1 Liste (`restaurants.php`)
- Filtres par propriétaire et par prix moyen, recherche AJAX, pagination de 12 restaurants.
- Carte **Leaflet/OpenStreetMap** synchronisée avec les filtres.
- Favoris en AJAX. Restaurants fermés grisés.

### 5.2 Fiche restaurant (`menu.php`)
- Plats groupés par catégorie (entrée, plat, accompagnement, boisson, dessert, sauce) avec filtres.
- **Plats indisponibles** affichés sans bouton d'ajout au panier.
- Ajout au panier en AJAX, puis suggestions « Les clients ont aussi commandé ».
- Description longue dans une fenêtre de détail.
- Musique et couleur de fond choisies par le propriétaire.
- Carte imprimable (`menu_print.php`) et aperçu de lien pour les réseaux sociaux.

### 5.3 Gestion par le propriétaire (`vendor_add_restaurant.php`, `vendor_edit_restaurant.php`)
- Création du restaurant avec ses plats et leurs photos.
- Interrupteur **ouvert/fermé** du restaurant et interrupteur **disponible/indisponible** de chaque plat,
  enregistrés en AJAX.
- **Modération automatique** à la création et à chaque modification (`detection_NSFW.php`) :
  - score inférieur à 10 : accepté ;
  - score de 10 à 19 : remis en attente de vérification ;
  - score de 20 ou plus : refusé.
- Un contenu refusé par un administrateur ne peut pas être renvoyé à l'identique pendant 72 h.
- Suppression **interdite si le restaurant a déjà des commandes**. Sinon, suppression complète :
  plats, avis, votes, favoris, paniers et images.
- Un restaurant **masqué par un administrateur** reste modifiable : la raison est affichée au propriétaire,
  et l'administrateur est notifié quand le formulaire du restaurant est enregistré.

### 5.4 Vérification automatique (`auto_verify_restaurant.php`)
- Tâche planifiée toutes les 10 minutes, pour les restaurants non validés créés il y a plus de 10 minutes.
- Score inférieur à 10 : restaurant validé.
- Score de 10 à 19 : le restaurant reste en attente de la décision d'un administrateur.
- Score de 20 ou plus : restaurant supprimé.
- Un restaurant qui a déjà des commandes est laissé à l'administrateur.
- Un restaurant masqué par un administrateur est ignoré.
- Accès web protégé par `CRON_SECRET`.
- Le propriétaire est **notifié** de l'acceptation ou du refus, comme pour une décision d'administrateur.

### 5.5 Favoris et « Surprenez-moi ! »
- `mes_favoris.php` : liste des restaurants favoris.
- `surprise_me.php` : 3 à 5 plats disponibles choisis au hasard dans un budget, puis ajout groupé au panier.

---

## 6. Panier et commandes

### 6.1 Panier (`panier.php`)
- Plats de **plusieurs restaurants** dans une même commande, 99 exemplaires maximum par plat.
- Totaux recalculés côté serveur.
- Plats indisponibles et restaurants fermés signalés directement dans le panier.
- **Codes de réduction** : pourcentage ou montant, pour tout le panier ou un seul restaurant
  (10 essais par 5 minutes).
- Compteur du menu actualisé toutes les 5 secondes quand l'onglet est visible.

### 6.2 Validation (`checkout.php`)
- Prix, coupon, ouverture des restaurants et disponibilité des plats revérifiés côté serveur.
- **Adresse de livraison obligatoire**, enregistrée avec la commande (255 caractères maximum).
- Création de la commande dans une transaction, avec un numéro propre à chaque client.
- Modes proposés : carte (simulée) ou paiement à la livraison.

### 6.3 Paiement simulé (`paiement_simule.php`)
- Utilisation de tout ou partie du solde FoodHub.
- Débit du solde et changement de statut protégés contre la double validation.
- Refusé pour une commande à régler à la livraison.
- Bloqué si un restaurant de la commande est fermé, masqué ou en attente, ou si un plat n'est plus disponible.
  Le client peut réessayer plus tard ou annuler sa commande.

### 6.4 Suivi (`suivi_commande.php`, `update_order_status.php`)
- Statuts : `en_attente → en_preparation → en_livraison → livree`, ou `annulee`.
- **Suivi en direct** : la page vérifie les statuts toutes les 10 secondes et se met à jour sans être rechargée.
  Elle s'arrête quand l'onglet est caché ou quand il n'y a plus de commande en cours.
- Seul un propriétaire concerné ou un administrateur peut faire avancer une commande.
- Une commande par carte non payée ne peut pas avancer. Le client peut **reprendre le paiement** depuis le suivi.
- Le client peut annuler tant que la commande est en attente ou en préparation :
  le solde utilisé est remboursé et l'utilisation du coupon est rendue.
- « Commander à nouveau » ne reprend que les plats encore commandables.
- Facture : page à imprimer ou à enregistrer en PDF (`export_invoice.php`).

### 6.5 Commandes reçues (`commandes_recues.php`)
- Réservée aux propriétaires, accessible depuis leur profil.
- Onglets « En cours » (la plus ancienne en premier) et « Terminées », chargés en AJAX, 100 commandes maximum par onglet.
- Pour chaque commande : client, plats du propriétaire, montant et étape. L'adresse et le téléphone ne sont
  affichés que tant que la commande est en cours.
- Un bouton fait passer la commande à l'étape suivante.
- Montant à encaisser affiché pour un paiement à la livraison.
- Les commandes par carte non payées ne sont pas affichées.
- Deux styles au choix dans les paramètres : **FoodHub** (par défaut) ou **eShop**.

### 6.6 Solde et cadeaux
- Recharge simulée de 5 € à 500 €. Seuls les 4 derniers chiffres de la carte sont conservés.
- Historique des recharges et des cadeaux.
- Cadeau de 1 € à 500 € à un autre utilisateur, avec message, notification et limite de 3 envois par 5 minutes.

---

## 7. Avis et signalements

- Note de 1 à 5, commentaire de 1000 caractères, photo facultative, 3 avis par 3 minutes.
- Modification du texte par l'auteur.
- Suppression par l'auteur, par le propriétaire du restaurant ou par un administrateur.
  Si c'est l'administrateur, l'auteur est notifié.
- Like/dislike, un vote par personne.
- Réponse du propriétaire, avec notification à l'auteur.
- Signalement à l'administrateur, une seule fois par avis et par personne. Les signalements d'un avis supprimé
  sont classés automatiquement.

---

## 8. Forum

- Catégories : restaurants, recettes, conseils, général. 15 sujets par page.
- Discussion façon messagerie, actualisée toutes les **3 secondes** (nouveaux messages et suppressions).
- Réponses à un message avec aperçu, liens cliquables.
- **Modification de son message** pendant 15 minutes, avec la mention « modifié », visible en direct par les autres.
- 2 images par message, 5 Mo chacune, avec recompression.
- Limites : 7 messages par minute, 3 sujets par 10 minutes, 2000 caractères par réponse.
- Suppression par l'auteur ou un administrateur. Un message supprimé par un administrateur ne peut pas être
  republié pendant 72 h.
- **Signalement** du message d'un autre par clic droit (appui long sur mobile), avec une raison facultative.
  Les signalements d'un message supprimé sont classés automatiquement.
- Administrateur : épingler, verrouiller ou supprimer un sujet.
- Widget de notifications sur les pages du site, désactivable dans les paramètres.
- Aperçu de lien pour Discord, WhatsApp, etc.

---

## 9. Notifications (`notifications.php`)

- Nouvel avis sur son restaurant, réponse à son avis, avis supprimé par un administrateur, cadeau reçu,
  réponse de l'administrateur, restaurant accepté ou refusé.
- **Nouvelle commande** pour le propriétaire : dès la validation si le paiement se fait à la livraison,
  après le paiement si c'est par carte.
- **Suivi de commande** pour le client : en préparation, en route (avec le montant à préparer si le paiement
  se fait à la livraison) et livrée. Le bouton ouvre directement la commande.
- Les notifications restent dans l'historique même si l'avis ou le restaurant est supprimé.
- Partie administrateur : restaurants à valider et signalements à traiter.

---

## 10. Contact (`contact_admin.php`)

- Accessible connecté ou non.
- Visiteur : envoi par email, champ piège et 3 messages par heure et par IP.
- L'administrateur répond par notification FoodHub ou par email.

---

## 11. Administration

| Page | Fonction |
|---|---|
| `admin_users.php` | Désactiver, réactiver ou supprimer un compte, historique des 20 dernières actions |
| `admin_restaurants.php` | Rechercher, masquer, remettre en ligne ou supprimer un restaurant, historique des 20 dernières actions |
| `admin_messages.php` | Lire, filtrer, supprimer et répondre aux messages |
| `admin_coupons.php` | Créer, modifier, activer/désactiver et supprimer des codes de réduction |
| `admin_annonces.php` | Créer et supprimer des annonces, modifier leur titre, leur message et leurs dates en cliquant dessus |
| `admin_maintenance.php` | Activer ou désactiver la maintenance |
| `notifications.php` | Valider ou refuser un restaurant, voir ou ignorer un signalement |

- Les actions sur les comptes, les restaurants et les coupons (sauf la création et la modification d'un coupon) sont enregistrées
  dans `admin_actions`.

### Gestion des restaurants (`admin_restaurants.php`)
- Recherche par nom ou propriétaire, filtres « En ligne », « En attente » et « Masqués ».
- **Masquer** (`restaurants.masque_admin`) : le restaurant n'est plus visible ni commandable, ses commandes
  en cours continuent. Seul un administrateur peut le remettre en ligne.
- **Supprimer** : possible seulement si le restaurant n'a aucune commande.
- Une raison est obligatoire pour masquer ou supprimer. Le propriétaire est notifié à chaque action.

### Mode maintenance
- État enregistré dans `parametres_site`.
- Tout le site est bloqué (pages, formulaires, AJAX), sauf la connexion et l'administration.
- Les pages déjà ouvertes détectent le début de la maintenance.
- Les utilisateurs ne sont pas déconnectés.

---

## 12. Paramètres utilisateur (`parametres.php`)

- Notifications du forum, profil privé, réduction des animations.
- **Zoom d'affichage** de 80 à 150 %.
- Menu classique ou **grille d'icônes**.
- Propriétaires : style de la page des commandes reçues.

---

## 13. Fonctionnalités annexes

- **Statistiques vendeur** : chiffre d'affaires après réductions, moyenne par commande, plat le plus vendu,
  top 5, commandes des 7 derniers jours, filtre par restaurant. Les commandes annulées et les commandes
  par carte non payées ne sont pas comptées.
- **Lecteur média** (`media_player.php`) : playlist YouTube, lecture aléatoire, boucle, plein écran,
  raccourcis clavier, reprise de la dernière vidéo.
- **Volume** (`slider_son.php`) : réglage conservé d'une page à l'autre.
- **Application** : manifeste PWA, icônes et APK Android à télécharger depuis `apropos.php`.
- **Pages d'information** : `index.php`, `apropos.php` (FAQ), `tos.php`, `404.php`, `desactive.php`.

---

## 14. Sécurité

- Requêtes préparées, échappement HTML, jeton CSRF sur les actions.
- En-têtes de sécurité et politique CSP dans `db/config.php`.
- Images : type réel et taille vérifiés, fichier renommé.
- Limites d'actions sur les envois sensibles (`rate_limits`).
- Secrets lus dans les variables d'environnement, jamais écrits dans le code.
- Erreurs enregistrées dans les logs, jamais affichées.

---

## 15. Rôles et permissions

| Action | Client | Propriétaire | Admin |
|---|:---:|:---:|:---:|
| Commander, laisser un avis, participer au forum | ✅ | ✅ | ✅ |
| Gérer un restaurant | ❌ | ✅ (les siens) | Les siens uniquement |
| Répondre à un avis | ❌ | ✅ (ses restaurants) | Ses restaurants uniquement |
| Supprimer l'avis d'un autre | ❌ | ✅ (ses restaurants) | ✅ |
| Faire avancer une commande | ❌ | ✅ (ses restaurants) | ✅ |
| Valider ou refuser un restaurant en attente | ❌ | ❌ | ✅ |
| Masquer ou remettre en ligne n'importe quel restaurant | ❌ | ❌ | ✅ |
| Gérer comptes, coupons, annonces, messages, maintenance | ❌ | ❌ | ✅ |
| Modérer le forum | ❌ | ❌ | ✅ |

---

## 16. Limites connues

### Commandes
- Une commande passée dans plusieurs restaurants a un seul statut : un propriétaire qui la fait avancer
  la fait avancer pour tous.
- Le client n'est pas notifié du passage en préparation après un paiement par carte (il vient de payer).
- Les commandes passées avant le 27/12/2026 n'ont pas d'adresse enregistrée : l'adresse actuelle du profil est utilisée.
- Le solde FoodHub ne peut pas être utilisé avec le paiement à la livraison.
- PayPal est prévu dans le code et la base, mais pas proposé dans le panier.

### Administration
- La réponse d'un administrateur par notification est limitée par la colonne `notifications.message` (255 caractères).
- Restaurant masqué : l'administrateur n'est pas prévenu si le propriétaire change seulement la description
  (sauf contenu suspect) ou la photo d'un plat.
- Le rôle `admin` ne se donne que dans la base de données, y compris pour le premier compte d'une nouvelle
  installation.
- Annonces : pas de bouton pour les désactiver.

### Avis, forum et statistiques
- La note et la photo d'un avis ne sont pas modifiables. Il n'est pas nécessaire d'avoir commandé pour donner un avis.
- Statistiques : le graphique des commandes est limité aux 7 derniers jours.

### Technique
- Le service worker ne gère pas le mode hors ligne.
- « Réduire les animations » n'agit que sur le fond animé.
- Tables sans utilisation trouvée dans le code : `bridge_messages`, `notify_list`, `notify_log`, `captcha_logs`.
