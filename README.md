# FoodHub - Plateforme de commande de repas en ligne
FoodHub - La plateforme qui simplifie la commande de repas en ligne.

🌐 **Site en ligne :** [https://foodhub-sio.alwaysdata.net](https://foodhub-sio.alwaysdata.net)
📦 **Version :** 3.5.0

## Table des matières - Sommaire
- [Description](#description)
- [Fonctionnalités principales](#fonctionnalités-principales)
- [Prérequis](#prérequis)
- [Installation en local](#installation-en-local)
- [Configuration](#configuration)
- [Mise en ligne sur AlwaysData](#mise-en-ligne-sur-alwaysdata)
- [Structure du projet](#structure-du-projet)
- [Guide d'utilisation](#guide-dutilisation)
- [Dépannage](#dépannage)
- [Crédits](#crédits)

---

## Description

**FoodHub** est une plateforme web de commande et livraison de repas en ligne développée dans le cadre d'un projet BTS SIO. Elle permet aux utilisateurs de commander des plats auprès de plusieurs restaurants, de gérer leur panier, de suivre leurs commandes, de laisser des avis et de discuter sur un forum. Les propriétaires gèrent leurs restaurants et consultent leurs statistiques.

⚠️ **Tous les paiements sont simulés.** Aucune transaction réelle n'est effectuée.

**Technologies utilisées :**
- PHP (8.4 en ligne) avec PDO
- MariaDB (11.4 en ligne) / MySQL
- HTML5 / CSS3
- JavaScript (Vanilla)
- Composer : PHPMailer (emails), Monolog, phpdotenv
- Three.js + Vanta.js (fonds 3D animés)
- Leaflet.js + OpenStreetMap (cartes)
- Chart.js (statistiques)
- Google reCAPTCHA v2 et Google OAuth 2.0

---

## Fonctionnalités principales

La liste complète est dans [`02_audit_fonctionnalites.md`](02_audit_fonctionnalites.md), avec les limites connues.

### Pour les clients :
- 🔐 Inscription et connexion sécurisées (reCAPTCHA à la connexion, vérification d'email, mot de passe oublié)
- 🍽️ Recherche de restaurants et de plats, filtres et carte interactive
- ❤️ Restaurants favoris
- 🛒 Panier multi-restaurants et codes promo
- 💰 Solde FoodHub (recharge simulée) et cadeaux entre utilisateurs
- 📦 Suivi, annulation, reprise du paiement et renouvellement des commandes
- 📄 Factures imprimables en PDF
- ⭐ Avis avec note et photo, votes et signalements
- 💬 Forum de discussion avec images et notifications
- 🎲 Fonction "Surprise" pour découvrir des plats aléatoires selon son budget
- 👤 Profil public personnalisable, ou privé
- ⚙️ Zoom, style du menu et réduction des animations
- 📥 Export de ses données (RGPD)

### Pour les propriétaires :
- 🏪 Ajout et modification de restaurants
- 🍕 Gestion du menu par catégories, avec photos
- 🔁 Restaurant ouvert/fermé et plat disponible/indisponible
- 🎨 Musique et couleur de la page du restaurant
- 🧾 Suivi des commandes reçues, avec deux styles au choix
- 📊 Statistiques de ventes
- 💬 Réponse aux avis clients
- 🔔 Notifications (nouvelle commande, nouvel avis, restaurant accepté ou refusé)

### Pour l'administrateur :
- ✅ Validation des nouveaux restaurants
- 🏪 Gestion des restaurants : masquer, remettre en ligne ou supprimer
- 👥 Gestion des comptes
- 📩 Réponse aux messages, suivi des signalements et suppression des avis signalés
- 🎟️ Gestion des coupons de réduction
- 📢 Annonces pour les utilisateurs
- 💬 Modération du forum
- 🛠️ Mode maintenance

---

## Prérequis

1. **WAMP Server** (Windows Apache MySQL PHP) avec une version récente de PHP et de MySQL
   - Téléchargement : [https://wampserver.aviatechno.net](https://wampserver.aviatechno.net)
     **IMPORTANT** : choisissez "Installers Wampserver full install version"
   - Nécessite les Visual C++ Redistributable packages

2. **PHP 8.1 ou supérieur** (8.4 conseillé, comme sur le site en ligne)

3. **MySQL 8** ou une version récente de MariaDB 11.4
   - La structure SQL utilise la collation `utf8mb4_0900_ai_ci`, absente de MySQL 5.7

4. **Composer** : [https://getcomposer.org](https://getcomposer.org)

5. **Un navigateur récent** : Chrome, Firefox, Edge ou Safari

---

## Installation en local

### Étape 1 : Installer WAMP

1. Installez WAMP Server (par défaut dans `C:\wamp64`)
2. Lancez-le et attendez que son icône devienne **verte**

**Note :** si l'icône reste orange ou rouge, vérifiez que les ports 80 et 3306 ne sont pas déjà utilisés.

### Étape 2 : Récupérer le projet

Copiez le dossier `foodhub` dans le répertoire `www` de WAMP :
```
C:\wamp64\www\foodhub\
```

### Étape 3 : Installer les dépendances

Dans un terminal, depuis le dossier du projet :
```
composer install
```
Sans cette étape, le dossier `vendor/` n'existe pas et **aucune page ne fonctionne**.

### Étape 4 : Créer la base de données

1. Ouvrez phpMyAdmin : [http://localhost/phpmyadmin](http://localhost/phpmyadmin)
2. Onglet **Importer**
3. Choisissez `install_alwaysdata_foodhub-sio_db-TABLES_STRUCTURE.sql`, puis exécutez

Le script crée la base `foodhub-sio_db` et ses 33 tables. **Il ne contient aucune donnée** : ni compte, ni restaurant de démonstration.

### Étape 5 : Adapter la connexion

`db/config.php` est réglé pour AlwaysData. En local, remplacez l'hôte et l'utilisateur :

```php
$servername = "localhost";
$username = "root";
$password = getenv('DB_PASS');
$dbname = "foodhub-sio_db";
```

⚠️ **Ne commitez pas cette modification** : elle couperait la base du site en ligne.

### Étape 6 : Créer un VirtualHost

Certains liens commencent par `/` (`/home.php`, `/login.php`...). Le site doit donc être à la racine d'une adresse, pas dans `localhost/foodhub`.

1. Page d'accueil de WAMP → **Ajouter un VirtualHost**
2. Nom : `foodhub`, dossier : `C:/wamp64/www/foodhub`
3. Redémarrez le DNS de WAMP (clic droit sur l'icône → Outils)
4. Ouvrez [http://foodhub](http://foodhub)

### Étape 7 : Créer les dossiers d'écriture

Vérifiez que ces dossiers existent et que PHP peut y écrire :
```
logs/
uploads/avis/
uploads/profils/
uploads/plats/
uploads/forum/
```

---

## Configuration

### Variables d'environnement

Les secrets ne sont **jamais** écrits dans le code. Ils sont lus avec `getenv()` :

| Variable | Utilité |
|---|---|
| `DB_PASS` | Mot de passe de la base de données |
| `RECAPTCHA_SITE_KEY` / `RECAPTCHA_SECRET_KEY` | reCAPTCHA v2, **obligatoire pour se connecter** |
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` | Connexion Google |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USER`, `MAIL_PASS` | Serveur d'envoi des emails |
| `MAIL_FROM`, `MAIL_FROM_NOM` | Expéditeur des emails (facultatif) |
| `CRON_SECRET` | Clé de la vérification automatique des restaurants |
| `SITE_URL` | Adresse utilisée dans les emails (facultatif) |

- **En ligne** : dans la configuration du site AlwaysData.
- **En local** : dans le VirtualHost Apache, puis redémarrez Apache :
  ```apache
  SetEnv RECAPTCHA_SITE_KEY "votre_cle_site"
  SetEnv RECAPTCHA_SECRET_KEY "votre_cle_secrete"
  ```

⚠️ Un simple fichier `.env` ne suffit pas : `db/config.php` ne le charge pas.

### Google reCAPTCHA

1. Allez sur [https://www.google.com/recaptcha/admin](https://www.google.com/recaptcha/admin)
2. Créez une clé **reCAPTCHA v2** pour votre domaine
3. Renseignez les deux variables

### Google OAuth

1. Créez un **ID client OAuth 2.0** dans [Google Cloud Console](https://console.cloud.google.com/)
2. Ajoutez l'URL de redirection de votre site : `https://votre-domaine/google_callback.php`
3. Renseignez les deux variables
4. Adaptez `GOOGLE_REDIRECT_URI` dans `config_google.php` si vous n'utilisez pas le site officiel

ℹ️ La FAQ du site indique que la connexion Google est actuellement indisponible.

### Compte administrateur

1. Inscrivez-vous. Le premier compte porte le numéro `user_id = 1`. Gardez-le : il est protégé et sert au fonctionnement du site.
2. Donnez-lui le rôle administrateur dans phpMyAdmin :
   ```sql
   UPDATE users SET role = 'admin' WHERE user_id = 1;
   ```
3. Déconnectez-vous puis reconnectez-vous

*Conseil* : choisissez "Propriétaire" comme type de compte pour pouvoir aussi créer des restaurants.

---

## Mise en ligne sur AlwaysData

1. Envoyez les fichiers dans `~/www`
2. Lancez `composer install --no-dev`
3. Renseignez les variables d'environnement
4. Importez la structure SQL dans la base
5. Créez une tâche planifiée **toutes les 10 minutes** pour vérifier les nouveaux restaurants :
   ```
   php ~/www/auto_verify_restaurant.php
   ```

Pour une mise à jour importante, activez d'abord le **mode maintenance** (Menu → Maintenance).

---

## Structure du projet

```
foodhub/
├── assets/        # CSS, JS, images, icônes, police
├── db/            # config.php : connexion et contrôles communs
├── downloads/     # APK Android
├── logs/          # Journal des erreurs PHP
├── uploads/       # Images envoyées : avis, profils, plats, forum
├── vendor/        # Dépendances Composer
├── *.php          # Pages et scripts (un fichier = une route)
└── *_helper.php   # Fonctions communes
```

Le détail fichier par fichier est dans [`01_arborescence.md`](01_arborescence.md).

---

## Guide d'utilisation

### Pour les clients

1. **S'inscrire** : choisissez "Client" et utilisez un email réel pour pouvoir récupérer votre mot de passe
2. **Chercher un restaurant** : liste, carte, recherche ou filtres
3. **Commander** : ajoutez des plats au panier, entrez un code promo si vous en avez un, indiquez l'adresse de livraison, puis choisissez la carte (simulée) ou le paiement à la livraison
4. **Suivre une commande** : Menu → "Suivi des commandes". L'annulation est possible tant qu'elle est en attente ou en préparation. Une commande par carte non payée se règle avec le bouton "Payer"
5. **Utiliser son solde** : Menu → "Mon solde" pour le recharger, puis choisissez le montant à l'étape du paiement par carte
6. **Laisser un avis** : en bas de la page du restaurant

### Pour les propriétaires

1. **S'inscrire** en choisissant "Propriétaire" (email réel obligatoire)
2. **Ajouter un restaurant** depuis l'accueil ou le profil, avec ses plats
3. **Attendre la validation** : elle est automatique ou faite par l'administrateur, et une notification annonce le résultat
4. **Gérer le restaurant** : Profil → "Mes restaurants" → "Modifier"
5. **Traiter les commandes** : Profil → "Commandes reçues", puis le bouton de chaque commande pour passer à l'étape suivante. Le style de la page se choisit dans les paramètres
6. **Voir les ventes** : Profil → "Voir les statistiques"
7. **Répondre aux avis** depuis la page du restaurant

### Pour l'administrateur

- **Notifications** : valider les restaurants et traiter les signalements ("Voir", puis ❌ pour supprimer l'avis)
- **Utilisateurs** : désactiver, réactiver ou supprimer un compte
- **Gestion restaurants** : masquer un restaurant en donnant une raison, le remettre en ligne, ou le supprimer s'il n'a aucune commande
- **Messages** : répondre par notification ou par email
- **Coupons** : créer, désactiver ou supprimer un code
- **Annonces** : publier un message sur la page d'accueil
- **Maintenance** : fermer temporairement le site

---

## Dépannage

### Page blanche ou erreur 500
- Vérifiez que `composer install` a été lancé
- Consultez `logs/php_errors.log`

### "FoodHub est momentanément indisponible"
- La connexion à la base a échoué : vérifiez `db/config.php` et `DB_PASS`

### Impossible de se connecter
- Vérifiez les deux clés reCAPTCHA et le domaine autorisé
- Après 5 échecs, attendez 5 minutes

### Les liens mènent à une page introuvable en local
- Utilisez un VirtualHost (étape 6), pas `localhost/foodhub`

### Erreur "Unknown collation" à l'import SQL
- Votre version de MySQL ou de MariaDB est trop ancienne

### Le menu administrateur n'apparaît pas
- Vérifiez que `role` vaut `admin` pour votre compte, puis reconnectez-vous

### Les images ne s'envoient pas
- Vérifiez les droits d'écriture de `uploads/` et la limite de taille de PHP (5 Mo par image)

### Une modification CSS ou JS n'apparaît pas
- Videz le cache de la page avec `Ctrl + F5`

---

## Crédits

**Développeur :** Mehdi  
**Projet :** BTS SIO - Application web de commande de repas (et +)

**Remerciements :**
- M. Jallon (Le GOAT)
- M. Bourdon (sudo rm -rf /*)
- N.Kannan (idées et suggestions)
- YanisCDN (Testeur originel)
- O.D Eymen (soutien)

**Testeur(s) :**
- M. Jallon (Le GOAT)
- M. Bourdon (sudo rm -rf /*)
- A.Chevalier (tests bonus)
- YanisCDN (Testeur originel)

**Technologies tierces :**
- [Three.js](https://threejs.org/) et [Vanta.js](https://www.vantajs.com/) - Fonds 3D animés
- [Leaflet.js](https://leafletjs.com/) et [OpenStreetMap](https://www.openstreetmap.org/) - Cartographie et adresses
- [Chart.js](https://www.chartjs.org/) - Graphiques statistiques
- [PHPMailer](https://github.com/PHPMailer/PHPMailer) - Envoi d'emails
- [Google reCAPTCHA (v2)](https://www.google.com/recaptcha/) - Protection anti-robots

**Musiques et sons :**
- Nintendo eShop OST/Nintendo 3DS/WiiU System Music (téléchargé depuis Youtube) / Animal Crossing OST (usage éducatif uniquement)

---

## Licence

Ce projet est réalisé dans un cadre éducatif (BTS SIO). Tous droits réservés.

**Utilisation à des fins éducatives uniquement.** Voir `Licence propriétaire.md`.

---

## Contact

Pour toute question ou suggestion :  
Email : mehdiguerbas5@gmail.com

---

**Merci d'utiliser FoodHub ! Bon appétit ! 🍣**
