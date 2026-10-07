# Diagramme de Use Case (Cas d'utilisation) - FoodHub

```plantuml
left to right direction
actor Visiteur as visiteur
actor Client as client
actor Propriétaire as proprio
actor Admin as admin

package "FoodHub" {
visiteur--(Consulter les restaurants)
visiteur--(Consulter un menu)
visiteur--(S'inscrire)
visiteur--(Se connecter)

client--(Gérer son panier)
client--(Passer une commande)
client--(Suivre une commande)
client--(Laisser un avis)
client--(Gérer ses favoris)
client--(Participer au forum)

proprio--(Ajouter un restaurant)
proprio--(Gérer les plats du menu)
proprio--(Répondre à un avis)

admin--(Valider un restaurant)
admin--(Gérer les utilisateurs)
admin--(Gérer les coupons)
admin--(Publier une annonce)

(Consulter un menu)<.(Gérer son panier) : <<extend>>
(Passer une commande)..>(Gérer son panier) : <<include>>
(Passer une commande)..>(Se connecter) : <<include>>
(Passer une commande)<.(Appliquer un coupon) : <<extend>>
(Passer une commande)<.(Utiliser son solde) : <<extend>>
(Passer une commande)..>(Simuler le paiement) : <<include>>
(Laisser un avis)<.(Joindre une photo) : <<extend>>
(Laisser un avis)..>(Se connecter) : <<include>>
(Ajouter un restaurant)..>(Se connecter) : <<include>>
(Valider un restaurant)<.(Refuser un restaurant) : <<extend>>
(Gérer les utilisateurs)<.(Désactiver un compte) : <<extend>>
(Répondre à un avis)..>(Laisser un avis) : <<include>>
(S'inscrire)<.(Se connecter avec Google) : <<extend>>
(Système envoie : )<-->(email de vérification)
}

client--|>visiteur
proprio--|>client
admin--|>proprio

```