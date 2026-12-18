=== Cocolis Officiel : Méthodes de livraison pour WooCommerce ===
Contributors: cocolis
Tags: woocommerce, delivery, cocolis, livraison
Stable tag: 1.4.0
Requires at least: 5.0
Tested up to: 7.1
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

L’extension Cocolis pour WooCommerce offre une livraison économique et écologique, intégrée à votre site pour une meilleure expérience client.
== Description ==

L'extension Cocolis regroupe toutes les fonctionnalités essentielles pour une gestion simplifiée de vos livraisons.

EN FRONT OFFICE :

L’affichage du prix et de la disponibilité de Cocolis en temps réel

Le suivi de commande depuis le site marchand

EN BACK OFFICE :

Envoi de colis volumineux partout en France, même les plus difficiles à emballer

Suivi des livraisons en cours directement depuis votre tableau de bord

Simplification des expéditions, sans bordereau nécessaire

BÉNÉFICES POUR LE E-COMMERÇANT :

Notre plugin vous aide à gagner du temps dans le traitement des commandes et à suivre facilement vos expéditions. Développez vos ventes en proposant un service de livraison écologique et économique pour tous types d'objets. Notre support technique est à votre disposition en cas de besoin.

BÉNÉFICES POUR L’E-ACHETEUR :

Cocolis permet à l’acheteur de passer commande sans se faire de souci pour sa livraison, quel que soit le type de bien ou la destination. Chaque envoi peut être couvert par une assurance optionnelle allant jusqu’à 5000 €. Le client peut suivre son colis à tout moment et contacter facilement son transporteur.

== Documentation ==

= Une question sur l'utilisation de notre module =

Rendez-vous [ici](https://doc.cocolis.fr "Documentation de Cocolis") pour obtenir de l'aide.

== Screenshots ==

1. Panier
2. Suivi évènements cocolis
3. Réglage du module

== Changelog ==
= 1.4.0 =
* Switch to the Cocolis API v2. The Cocolis PHP SDK is no longer bundled: requests are sent with the WordPress HTTP API, with timeouts so that a slow API cannot hang the cart or the checkout
* The API key is now the only credential: the App id and Password settings are removed. Shops that were configured with an app-id / password get an API key created automatically, once; if that fails, an admin notice asks for an API key (Cocolis account, "Integration > Api keys")
* The quotation shown in the cart is linked to the delivery created for the order (can_match_id), and its price is sent unchanged as the delivery price. Orders without a quotation (placed before 1.4.0 or created in the admin) keep the shipping amount of the order
* Keep the shipping rates and the delivery creation working when the Cocolis account is not allowed to manage webhooks, and warn the merchant with an admin notice
* Re-activate the webhooks that Cocolis deactivated when the settings are saved
* New cocolis_api_timeout filter for developers

= 1.3.0 =
* New setting "Order status for publication": choose which order status publishes the delivery ad on Cocolis (default: processing), with a cocolis_publish_order_status filter for developers
* When saving the settings, run a test quotation (can_match) to detect accounts without an active Cocolis subscription and display a clear error message
* Update the French translations (webhook security, API key and subscription messages) and remove obsolete insurance strings

= 1.2.0 =
* Security: webhooks are now authenticated with the Cocolis HMAC signature (X-Cocolis-Signature header)
* Add API key authentication (takes precedence over the app-id / password authentication)
* Remove the optional "with insurance" shipping rate: insurance is now always included by the Cocolis API
* Declare compatibility with WooCommerce High-Performance Order Storage (HPOS)
* Add an upgrade routine that clears cached shipping rates and fetches the webhook signing secret
* Expose the module version as window.cocolisVersion for easier debugging
* Fix the missing ride_expired webhook route
* Fix price rounding sent to the Cocolis API (cents were truncated)
* Harden the admin order metabox (nonce, capability check, escaped output)
* PHP 8.2 to 8.5 compatibility fixes

= 1.1.5 =
* Fix an issue on installation when creating webhooks
* Attach photos to ride objects instead of ride itself

= 1.1.4 =
* Fix a php warning

= 1.1.3 =
* Fix a php issue when session is not enabled

= 1.1.2 =
* Change description

= 1.1.1 =
* Fix webhooks params parsing

= 1.1.0 =
* Always send content_value to API on ride creation to allow customers with insurance enabled by default to be able to create rides

= 1.0.14 =
* Update message about insurance

= 1.0.13 =
* Add product_id parameter on filters to help marketplace connection/overwrite ride params
* Upgrade Cocolis PHP sdk

= 1.0.12 =
* Fixing error with PayPal and others payments methods, this update is highly recommended for all users.

= 1.0.11 =
* Urgent bug fixes

= 1.0.10 =
* Important bug fixes
* Added the possibility to cancel a Cocolis ride with the admin panel (see the doc)

= 1.0.9 =
* Rewritten insurance

= 1.0.8 =
* Adding error message if misconfiguration of woocommerce

= 1.0.7 =
* This update fixes a very important problem in submitting your orders to Cocolis. The problem is fixed in this version. The update is highly recommended.

= 1.0.6 =
* Ajout de la possibilité de changer les valeurs de notre module par des filtres WordPress + ajout dans la doc

= 1.0.5 =
* Correctif en cas d'erreur dans le panier + ajout dans la doc

= 1.0.4 =
* Correctif sur les logos devant les modes de livraison

= 1.0.3 =
* Correctif sur la gestion des taxes
* Changement sur les règles d'assurance

= 1.0.2 =
* Modifications majeure, ne pas proposer cocolis quand la livraison n'est pas éligible.

= 1.0.1 =
* Modifications mineures, code révisé

= 1.0 =
* Version de lancement de notre module
