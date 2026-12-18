# Cocolis.fr plugin for Woocommerce

This Cocolis module adapted for WooCommerce allows you to easily install our shipping solution on your site and offer it to all your customers at no extra cost.

**Description**

Cocolis is the 1st site of parcel sharing. It connects people to allow the transport of objects at a lower cost.

By using Cocolis, you win on both sides: the driver earns money and the sender saves money.

⌚ It's convenient: the location and time of delivery are defined between you.

🌳 Green: one car to transport the packages of several people!

💰 And cheap: you only pay a contribution to the carrier's road expenses.

Cocolis makes cotransportation (newness of the law "LOM"). It is the ideal solution for a home delivery, a transport, large, heavy or fragile parcels. Or simply to find a carrier. Already more than 300 000 members on Cocolis ! A smart and cheap logistic solution for everyone!

Our module allows you to offer our free delivery solution to your customers.

**Documentation**

A question about the use of our module?

Go [here](https://doc.cocolis.fr "Documentation de Cocolis") to get help.


**Cocolis API**

The plugin talks to the Cocolis public API v2 (`https://api.cocolis.fr/api/v2`, or `https://sandbox-api.cocolis.fr/api/v2` in sandbox mode), authenticated with an API key (`X-API-KEY` header). The key is the only credential of the settings form; it is found in the Cocolis account, under "Integration > Api keys", and is specific to each environment.

- HTTP calls go through the WordPress HTTP API (`wp_remote_request`), in `cocolis/class/wc-cocolis-api-client.php`. No HTTP library is bundled, to avoid clashing with other plugins.
- `cocolis/lib/cocolis-api-v2/Model` holds the models of the generated API v2 PHP client (OpenAPI Generator), copied unchanged. When the client is regenerated, replace that directory only: `ObjectSerializer.php` next to it is a reduced version kept by this plugin.
- Shops that were configured with the former app-id / password get their API key created automatically, once, through the API v1 (`cocolis/class/wc-cocolis-api-key-migration.php`).

**Realease**

To create a release, just run :

`composer run wp-package`
