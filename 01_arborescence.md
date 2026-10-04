# Arborescence du projet FoodHub

> ⚠️ **Méthodologie** : aucun listing brut du système de fichiers du serveur n'était disponible.
> Cette arborescence a été **reconstituée** à partir :
> - des chemins utilisés dans les `require`/`require_once`/`include` (ex. `require_once 'db/config.php'`),
> - des chemins référencés dans le HTML (`<link href="assets/style.css">`, `<script src="...">`),
> - des chemins de stockage utilisés par les uploads (`uploads/avis/`, `uploads/profils/`, etc.),
> - du fichier `db/config.php` (`__DIR__ . '/../logs/php_errors.log'`, `__DIR__ . '/../vendor/autoload.php'`).
>
> Elle est donc fiable à ~95 % mais pas garantie pixel-perfect si des fichiers ont été déplacés
> sans que les chemins de code n'aient été mis à jour.

```
foodhub-sio/ (racine du site, hébergée sur AlwaysData)
│
├── .htaccess                         # Sécurité HTTP, 404 custom, blocage config/.sql/.env/.log
├── .user.ini                         # Config PHP-FPM (cookies httponly/samesite, car .htaccess
│                                      #   php_value ne s'applique pas sous PHP-FPM)
├── composer.json / composer.lock     # Dépendances : monolog, phpmailer, vlucas/phpdotenv
├── FoodHubLogo.ico
├── Logo foodhub transparent.png
│
├── db/
│   └── config.php                    # Connexion PDO, headers sécurité HTTP, gestion erreurs
│                                      #   globales, tracking sessions actives, vérif compte désactivé
│
├── logs/
│   └── php_errors.log                # Logs applicatifs (error_log custom + erreurs PHP fatales)
│
├── vendor/                           # Dépendances Composer (PHPMailer, Monolog, phpdotenv...)
│
├── uploads/                          # Fichiers utilisateurs (jamais exécutables, accès direct)
│   ├── avis/                         # Photos jointes aux avis (commenter.php)
│   ├── profils/                      # Photos de profil (profile.php / profile_proprio.php)
│   ├── plats/                        # Photos des plats (vendor_add/edit_restaurant.php)
│   └── forum/                        # Images jointes aux messages du forum (forum_topic.php)
│
├── assets/                           # CSS / JS / médias statiques
│   ├── style.css                     # Feuille de style globale (thème "glassmorphism")
│   ├── apropos.css, contact_admin.css, profile.css, profile_proprio.css,
│   │   statistiques_vendeur.css, recommandation.css, barre_annonces.css,
│   │   surprise.css, verify.css, unsaved_changes.css, forum.css,
│   │   forum_topic.css, restaurants.css, admin_users.css, admin_messages.css,
│   │   profil_image.css, profil_public.css, slider_son.css
│   ├── address-autocomplete.js       # Autocomplétion adresse (API Nominatim/OSM)
│   ├── user-autocomplete.js          # Autocomplétion utilisateur (destinataire cadeau)
│   ├── surprise_plats.js             # Logique JS de "Surprenez-moi !"
│   ├── unsaved_changes.js            # Détection de modifs non sauvegardées (profil, resto)
│   ├── update_vote.js                # Like/dislike AJAX sur les avis
│   ├── 3d-flip.js                    # Transition "flip 3D" entre pages (login/register/index)
│   ├── videos/FoodHub_anim.mp4       # Vidéo d'accueil (nouveaux comptes / connexion quotidienne)
│   └── (images : menu_bg.png, foodhub-placeholder.png, upload_img.svg, OST.png, ForumFHThumb.png,
│         MenuFHThumb.png...)
│
├── install_alwaysdata_foodhub-sio_db-TABLES_STRUCTURE.sql   # Dump structure BDD (phpMyAdmin)
│
│─────────────────────────────────────────────────────────────────────────────
│  PAGES & SCRIPTS RACINE (procédural, un fichier = une route)
│─────────────────────────────────────────────────────────────────────────────
│
├── index.php                         # Landing page publique (non connecté)
├── login.php / register.php / logout.php
├── foodhub_google_login.php / google_callback.php / config_google.php
├── completer_profil.php              # Complétion profil après 1ère connexion Google
├── passer_etape.php                  # Skip AJAX de la complétion de profil
├── verify_email.php / reset_password.php
├── config_recaptcha.php              # reCAPTCHA v2 (login)
├── 404.php / not_found_helper.php    # Page 404 humoristique + helper abort_404()
├── desactive.php                     # Page affichée aux comptes désactivés par un admin
├── tos.php / apropos.php             # CGU + À propos/FAQ
├── contact_admin.php                 # Formulaire de contact (email réel ou notif interne)
│
├── profile.php / profile_proprio.php / profil_public.php
├── delete_account.php / delete_user_helper.php
├── export_mes_donnees.php            # Export RGPD (JSON + PDF imprimable)
├── parametres.php                    # Préférences utilisateur (notifs, zoom, sidebar, animations)
├── welcome_animation.php / welcome_mark_shown.php / vanta_freeze.php
│
├── restaurants.php / restaurants.css # Listing + carte Leaflet + filtres AJAX + pagination
├── menu.php / menu_print.php         # Fiche restaurant / menu imprimable
├── vendor_add_restaurant.php / vendor_edit_restaurant.php
├── auto_verify_restaurant.php        # Script CRON (vérification auto contenu resto, 10 min)
├── detection_NSFW.php                # Filtre anti-contenu inapproprié (mots interdits, scoring)
├── musiques_menu_helper.php          # Whitelist musiques d'ambiance par page menu
├── search_restaurants.php            # Recherche AJAX (restos/plats/catégories)
├── mes_favoris.php / toggle_favori.php
├── surprise_me.php                   # Sélection aléatoire de plats selon budget
├── get_recommendations.php           # Recommandations "commandés ensemble"
│
├── panier.php / update_panier.php / recalcul_panier.php / get_panier_count.php
├── checkout.php / paiement_simule.php
├── approvisionnement.php / approvisionnement_success.php / process_approvisionnement.php
├── envoyer_cadeau.php                # Transfert de solde entre utilisateurs
├── suivi_commande.php / update_order_status.php / reorder_command.php
├── export_invoice.php                # Facture PDF (HTML imprimable) / CSV
│
├── commenter.php / edit_comment.php / vote_comment.php / signaler_avis.php
│
├── forum.php / forum.css
├── forum_topic.php / forum_topic.css
├── get_forum_notifs.php / marquer_notifs_forum_lues.php / widget_notifs_forum.php
├── moderation_helper.php             # Blocage de republication de contenu sanctionné
│
├── notifications.php                 # Notifications utilisateur + panneau admin intégré
│
├── admin_users.php / admin_users.css
├── admin_messages.php / admin_messages.css
├── admin_coupons.php
├── admin_annonces.php
├── search_users.php                  # Autocomplétion admin/cadeaux
│
├── media_player.php                  # Lecteur YouTube custom (playlist NTE OST)
├── stream_smash.php                  # Embed stream YouTube/Twitch + détection auto (OAuth)
├── youtube_auth.php / youtube_auth_callback.php
├── slider_son.php / slider_son.css   # Widget volume global (persistant via localStorage)
│
├── statistiques_vendeur.php / statistiques_vendeur.css   # Stats CA/plats pour propriétaires
│
├── sidebar.php                       # Menu latéral global (inclus sur presque toutes les pages)
│
├── auth_helper.php                   # fh_is_admin() / fh_require_admin() / fh_current_user_id()
├── csrf_helper.php                   # Génération/vérification jeton CSRF
├── rate_limit_helper.php             # Anti-flood générique (fenêtre glissante)
├── upload_helper.php                 # Upload sécurisé d'images (MIME réel, taille, renommage)
├── mail_helper.php                   # Envoi d'emails (PHPMailer) : vérif, reset, contact, réponses
│
└── remove_php_extensions.php         # Script CLI de maintenance (retire les .php des liens internes)
```

## Notes sur l'organisation

- **Aucun framework** : chaque fichier `.php` à la racine correspond à une route/page. Pas de routeur
  central, pas de MVC — logique métier, requêtes SQL et HTML sont mêlés dans le même fichier
  (style "PHP classique" pré-2015).
- **Fichiers "helper"** : mutualisent une responsabilité transverse (CSRF, upload, auth, rate limit,
  mail, modération, 404) et sont inclus via `require_once` dans les pages qui en ont besoin.
- **`db/config.php`** est le point d'entrée quasi-systématique de chaque page (connexion PDO,
  headers de sécurité, tracking de session, vérif "compte désactivé").
- Les assets CSS/JS sont référencés à la fois depuis `assets/...` et parfois directement à la racine
  selon les pages — la cohérence des chemins mériterait une vérification ciblée (voir fichier
  `03_audit_technique_securite.md`, section recommandations).
