# Arborescence du projet FoodHub

> **Mise à jour : 31/12/2026**, d'après la liste réelle des fichiers du projet.
>
> Les éléments marqués `(*)` ne figurent pas dans cette liste, mais ils sont utilisés par le code
> ou présents sur le serveur (dossiers générés, fichiers cachés, vidéos).

```
foodhub/  (racine du site, ~/www sur AlwaysData)
│
├── .htaccess (*)                     # Sécurité HTTP, 404 custom, blocage des fichiers sensibles
├── .user.ini (*)                     # Configuration PHP-FPM (cookies de session)
├── composer.json / composer.lock     # Dépendances : monolog, phpmailer, phpdotenv
├── install_alwaysdata_foodhub-sio_db-TABLES_STRUCTURE.sql   # Structure de la BDD (33 tables, sans données)
├── sw.js                             # Service worker (PWA)
│
├── db/
│   └── config.php                    # Connexion PDO, en-têtes de sécurité, erreurs globales, maintenance,
│                                     #   compte désactivé, session_version, sessions actives
│
├── logs/ (*)
│   └── php_errors.log                # Journal des erreurs PHP et des messages error_log()
│
├── vendor/ (*)                       # Dépendances Composer (générées par « composer install »)
│
├── uploads/ (*)                      # Fichiers envoyés par les utilisateurs
│   ├── avis/                         # Photos jointes aux avis
│   ├── profils/                      # Photos de profil
│   ├── plats/                        # Photos des plats
│   └── forum/                        # Images jointes aux messages du forum
│
├── downloads/
│   └── FoodHub-3.5.0.apk             # Application Android (lien dans apropos.php)
│
├── assets/
│   ├── style.css                     # Feuille de style globale
│   ├── apropos.css
│   ├── barre_annonces.css
│   ├── commandes_recues_eshop.css    # Commandes reçues, style eShop
│   ├── commandes_recues_foodhub.css  # Commandes reçues, style FoodHub (par défaut)
│   ├── contact_admin.css
│   ├── forum.css
│   ├── profile.css
│   ├── profile_proprio.css
│   ├── recommandation.css
│   ├── statistiques_vendeur.css
│   ├── surprise.css
│   ├── unsaved_changes.css
│   ├── verify.css
│   │
│   ├── 3d-flip.js                    # Transition 3D entre index / login / register
│   ├── global.js                     # Enregistrement du service worker
│   ├── maintenance_watch.js          # Détecte le début d'une maintenance sur les pages ouvertes
│   ├── surprise_plats.js             # « Surprenez-moi ! »
│   ├── unsaved_changes.js            # Barre « modifications non enregistrées »
│   ├── update_vote.js                # Like / dislike des avis en AJAX
│   ├── three.min.js                  # Three.js (copie locale)
│   ├── vanta.waves.min.js            # Vanta Waves (copie locale)
│   │
│   ├── manifest.json                 # Manifeste PWA
│   ├── icons/
│   │   ├── icon-128.png
│   │   ├── icon-192.png
│   │   ├── icon-512.png
│   │   └── icon-maskable-512.png
│   ├── font/
│   │   └── HSR.ttf                   # Police du site
│   │
│   ├── ForumFHThumb.png              # Aperçu de lien (forum)
│   ├── MenuFHThumb.png               # Aperçu de lien (menu d'un restaurant)
│   ├── OST.png                       # Fond du lecteur média
│   ├── menu_bg.png
│   ├── foodhub-placeholder.png       # Image par défaut d'un plat
│   ├── upload_img.svg (*)            # Icône d'ajout d'image du forum
│   └── videos/ (*)
│       ├── FoodHub_anim.mp4          # Animation de bienvenue
│       └── maintenance.mp4 / .webm   # Fond de la page de maintenance (facultatif)
│
│  ─────────────── PAGES ET SCRIPTS À LA RACINE (un fichier = une route) ───────────────
│
│  ── Accueil, connexion, compte ──
├── index.php                         # Page d'accueil publique (non connecté)
├── home.php                          # Accueil connecté
├── login.php / register.php / logout.php
├── foodhub_google_login.php          # Départ vers Google OAuth
├── google_callback.php               # Retour de Google OAuth
├── config_google.php                 # Clés et adresses Google (variables d'environnement)
├── config_recaptcha.php              # reCAPTCHA v2 (variables d'environnement)
├── completer_profil.php              # Compléter le profil après une première connexion Google
├── passer_etape.php                  # Passer cette étape
├── verify_email.php                  # Vérification / changement d'adresse email
├── reset_password.php                # Réinitialisation du mot de passe
├── desactive.php                     # Page affichée aux comptes désactivés
├── welcome_animation.php             # Animation de bienvenue (vidéo)
├── welcome_mark_shown.php            # Marque l'animation comme vue
│
│  ── Profil et préférences ──
├── profile.php                       # Profil client
├── profile_proprio.php               # Profil propriétaire + liste de ses restaurants
├── profil_public.php / profil_public.css
├── profil_image.css
├── parametres.php                    # Préférences (notifs, profil privé, zoom, menu, animations,
│                                     #   style des commandes reçues)
├── export_mes_donnees.php            # Export RGPD (JSON ou PDF imprimable)
├── delete_account.php                # Suppression de son propre compte
│
│  ── Restaurants et menus ──
├── restaurants.php / restaurants.css # Liste, carte Leaflet, filtres, pagination
├── search_restaurants.php            # Recherche AJAX (restaurants, plats, catégories)
├── menu.php                          # Fiche d'un restaurant : plats et avis
├── menu_print.php                    # Carte imprimable
├── get_recommendations.php           # « Les clients ont aussi commandé »
├── mes_favoris.php / toggle_favori.php
├── surprise_me.php                   # Plats aléatoires selon un budget
├── vendor_add_restaurant.php         # Création d'un restaurant
├── vendor_edit_restaurant.php        # Modification : infos, plats, ouverture, disponibilité
├── statistiques_vendeur.php          # Statistiques de vente du propriétaire
├── auto_verify_restaurant.php        # Tâche planifiée : vérification automatique des restaurants
│
│  ── Avis ──
├── commenter.php                     # Publier un avis
├── edit_comment.php                  # Modifier le texte de son avis
├── vote_comment.php                  # Like / dislike
├── signaler_avis.php                 # Signaler un avis
│
│  ── Panier, commandes, solde ──
├── panier.php
├── update_panier.php                 # Changer une quantité (AJAX)
├── recalcul_panier.php               # Recalcul des totaux (AJAX)
├── get_panier_count.php              # Compteur du panier dans le menu
├── checkout.php                      # Création de la commande
├── paiement_simule.php               # Paiement fictif + utilisation du solde
├── suivi_commande.php                # Liste, détail, annulation et reprise du paiement de ses commandes
├── commandes_recues.php              # Commandes reçues par le propriétaire (onglets en AJAX)
├── update_order_status.php           # Passage au statut suivant (propriétaire / admin)
├── reorder_command.php               # « Commander à nouveau »
├── export_invoice.php                # Facture imprimable
├── approvisionnement.php             # Mon solde : recharge et historique
├── process_approvisionnement.php     # Traitement de la recharge simulée
├── approvisionnement_success.php
├── envoyer_cadeau.php                # Envoyer une partie de son solde
├── search_users.php                  # Autocomplétion du destinataire
│
│  ── Forum et notifications ──
├── forum.php                         # Liste des sujets
├── forum_topic.php / forum_topic.css # Discussion
├── signaler_message_forum.php        # Signaler un message du forum
├── widget_notifs_forum.php           # Widget de notifications du forum
├── get_forum_notifs.php              # Données du widget
├── marquer_notifs_forum_lues.php
├── notifications.php                 # Notifications + validation des restaurants et signalements (admin)
│
│  ── Administration ──
├── admin_users.php / admin_users.css
├── admin_restaurants.php             # Masquer, remettre en ligne ou supprimer un restaurant
├── admin_messages.php / admin_messages.css
├── admin_coupons.php
├── admin_annonces.php
├── admin_maintenance.php             # Activer / désactiver la maintenance
│
│  ── Maintenance ──
├── maintenance.php                   # Page affichée aux visiteurs
├── maintenance_status.php            # État de la maintenance (JSON)
├── maintenance_helper.php            # Blocage du site, appelé par db/config.php
│
│  ── Informations et divers ──
├── apropos.php                       # À propos, FAQ, téléchargement de l'APK
├── tos.php                           # Conditions de service
├── contact_admin.php                 # Contact (connecté ou visiteur)
├── 404.php                           # Page d'erreur personnalisée
├── media_player.php                  # Lecteur YouTube personnalisé
│
│  ── Éléments inclus dans les pages ──
├── sidebar.php                       # Menu (classique ou grille), zoom, jeton CSRF global
├── slider_son.php / slider_son.css   # Volume de la musique + inclusion du widget forum
├── vanta_freeze.php                  # Option « Réduire les animations »
├── address-autocomplete.js           # Autocomplétion d'adresse (Nominatim)
├── user-autocomplete.js              # Autocomplétion d'utilisateur
│
│  ── Helpers ──
├── auth_helper.php                   # Droits admin, retour sûr, mot de passe actuel
├── csrf_helper.php                   # Jeton CSRF
├── rate_limit_helper.php             # Limitation du nombre d'actions
├── upload_helper.php                 # Envoi sécurisé d'images
├── mail_helper.php                   # Emails (PHPMailer)
├── moderation_helper.php             # Blocage de republication, notifs au propriétaire,
│                                     #   suppression complète d'un restaurant
├── detection_NSFW.php                # Détection de contenu inapproprié (score)
├── musiques_menu_helper.php          # Liste blanche des musiques de menu
├── delete_user_helper.php            # Suppression complète d'un compte
├── not_found_helper.php              # abort_404()
│
│  ── Images et documentation ──
├── FoodHubLogo.ico
├── FoodHub - Logo.png
├── Logo foodhub transparent.png
├── foodhub-placeholder.png
├── README.md
├── README - INSTALL OAUTH.md
├── 01_arborescence.md                # Ce fichier
├── 02_audit_fonctionnalites.md       # Toutes les fonctionnalités
├── Diagramme de Cas d'utilisation.md
├── Conditions d'Utilisations - FoodHub 2.0.md
├── Contrat de Licence Utilisateur Final (CLUF) - FoodHub 2.0.md
└── Licence propriétaire.md
```

## Notes sur l'organisation

- **Aucun framework** : chaque fichier `.php` de la racine est une route. Il n'y a ni routeur central ni MVC.
- **`db/config.php`** est inclus par presque toutes les pages : connexion PDO, en-têtes de sécurité,
  maintenance et contrôle de la session.
- **Fichiers « helper »** : ils regroupent une fonction commune (CSRF, envoi d'images, droits, emails...)
  et sont inclus avec `require_once`.
- **CSS et JS** : la plupart sont dans `assets/`, mais quelques-uns sont à la racine
  (`forum_topic.css`, `restaurants.css`, `slider_son.css`, `address-autocomplete.js`...).
- **Musiques et sons** : ils ne sont pas dans ce projet, les pages les chargent depuis le dépôt GitHub
  `foodhub-assets`.
- **À ne pas envoyer sur Git** : `vendor/`, `logs/`, `uploads/` et tout fichier contenant des secrets (`.env`).

## Fichiers retirés depuis l'ancienne version de ce document

`stream_smash.php`, `youtube_auth.php`, `youtube_auth_callback.php` et `remove_php_extensions.php`
ne font plus partie du projet.
