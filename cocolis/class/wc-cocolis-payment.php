<?php

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class WC_Cocolis_Payment_Method
{
    /**
     * Meta of the shipping rate, then of the shipping line of the order, holding
     * the id of the Cocolis quotation (can_match) the customer was shown.
     */
    const CAN_MATCH_ID_META = '_cocolis_can_match_id';

    /**
     * Same, for the price (in cents) Cocolis gave with that quotation. It is sent back
     * unchanged as the ride price.
     */
    const CAN_MATCH_PRICE_META = '_cocolis_can_match_price';

    public function __construct()
    {
        // Registered on init so that both the module setting and themes/plugins
        // using the cocolis_publish_order_status filter are taken into account
        // (this file is loaded before the theme's functions.php).
        add_action('init', array($this, 'cocolis_register_publish_hook'));

        add_action('woocommerce_order_refunded', array($this, 'cocolis_order_refunded'), 10, 2);

        add_action('add_meta_boxes', array($this, 'add_meta_boxesws'), 10, 2);

        add_filter('woocommerce_hidden_order_itemmeta', array($this, 'cocolis_hide_order_item_meta'));
    }

    /**
     * Keep the quotation id out of the shipping line details shown on the admin order screen.
     */
    public function cocolis_hide_order_item_meta($hidden_meta)
    {
        $hidden_meta = (array) $hidden_meta;
        $hidden_meta[] = self::CAN_MATCH_ID_META;
        $hidden_meta[] = self::CAN_MATCH_PRICE_META;

        return $hidden_meta;
    }

    /**
     * Quotation stored on the Cocolis shipping line when the order was placed:
     * array('id' => string, 'price' => int|null), the price in cents. Null for orders
     * placed before the API v2, or created or edited in the admin.
     *
     * @param WC_Order $order
     * @return array|null
     */
    private function get_order_quotation($order)
    {
        foreach ($order->get_shipping_methods() as $shipping_item) {
            if ('cocolis' !== $shipping_item->get_method_id()) {
                continue;
            }
            $can_match_id = $shipping_item->get_meta(self::CAN_MATCH_ID_META, true);
            if (is_string($can_match_id) && '' !== trim($can_match_id)) {
                $price = $shipping_item->get_meta(self::CAN_MATCH_PRICE_META, true);

                return array(
                    'id' => trim($can_match_id),
                    'price' => is_numeric($price) && (int) $price > 0 ? (int) $price : null,
                );
            }
        }

        return null;
    }

    /**
     * The API v2 needs a quotation id to create a ride: ask for a new quotation when the
     * order has none, or when Cocolis refuses the stored one. Only its id is used: the
     * ride keeps the shipping amount of the order, which the new quotation may not match.
     *
     * @return string
     */
    private function request_can_match_id($client, $from_postal_code, $to_postal_code, $volume, $external_price)
    {
        $volume = round((float) $volume, 2);

        return (string) $client->can_match($from_postal_code, $to_postal_code, $volume < 0.01 ? 0.01 : $volume, $external_price)->getId();
    }

    /**
     * Hook the ride publication on the configured order status.
     *
     * The status comes from the "Order status for publication" module setting
     * (default: processing) and can be overridden with the
     * cocolis_publish_order_status filter. Both the wc-prefixed slug stored by
     * WooCommerce (wc-processing) and the bare slug (processing) are accepted.
     */
    public function cocolis_register_publish_hook()
    {
        $settings = get_option('woocommerce_cocolis_settings', array());
        $status = !empty($settings['publish_order_status']) ? $settings['publish_order_status'] : 'processing';

        /**
         * Filters the order status that publishes the delivery ad on Cocolis.
         *
         * @param string $status Order status slug, with or without the wc- prefix.
         */
        $status = apply_filters('cocolis_publish_order_status', $status);
        $status = preg_replace('/^wc-/', '', (string) $status);

        add_action('woocommerce_order_status_' . $status, array($this, 'cocolis_payment_complete'), 100);
    }

    /**
     * Status change on order to Processing
     */
    function cocolis_payment_complete($order_id)
    {
        try {
            $order = wc_get_order($order_id);
            $order_data = $order->get_data();
            if ($order->has_shipping_method('cocolis') && empty($order->get_meta('_cocolis_ride_id'))) {

                // The main address pieces:
                $store_name        = apply_filters('cocolis_store_name', get_bloginfo('name'), null);
                $store_address     = apply_filters('cocolis_store_address', get_option('woocommerce_store_address'), null);
                $store_address_2   = apply_filters('cocolis_store_address_2', get_option('woocommerce_store_address_2'), null);
                $store_city        = apply_filters('cocolis_store_city', get_option('woocommerce_store_city'), null);
                $store_postcode    = apply_filters('cocolis_store_postcode', get_option('woocommerce_store_postcode'), null);

                // The country/state
                $store_raw_country = apply_filters('cocolis_store_country', get_option('woocommerce_default_country'), null);

                // Split the country/state
                $split_country = explode(":", $store_raw_country);

                // Country and state separated:
                $store_country = $split_country[0];

                $order_shipping_first_name = $order_data['shipping']['first_name'];
                $order_shipping_last_name = $order_data['shipping']['last_name'];
                $order_shipping_email = $order_data['billing']['email'];
                $order_shipping_company = $order_data['shipping']['company'];
                $order_shipping_address_1 = $order_data['shipping']['address_1'];
                $order_shipping_address_2 = $order_data['shipping']['address_2'];
                $order_shipping_city = $order_data['shipping']['city'];
                $order_shipping_state = $order_data['shipping']['state'];
                $order_shipping_postcode = $order_data['shipping']['postcode'];
                $order_shipping_country = $order_data['shipping']['country'];
                $order_shipping_phone = $order_data['billing']['phone'];

                $from_date = new DateTime('NOW');
                $from_date->setTimeZone(new DateTimeZone("Europe/Paris"));

                $products = (object) $order->get_items();
                $dimensions = 0;

                $arrayproducts = [];

                $arrayname = [];

                cocolis_shipping_method_init();
                $shipping_class = new WC_Cocolis_Shipping_Method();

                $client = $shipping_class->cocolis_authenticated_client();

                $phone = $shipping_class->get_option('phone');
                if (empty($phone)) {
                    // Do not wp_die() here: this hook runs during checkout and would break the payment flow.
                    error_log('Cocolis ERROR : no phone number provided in the Cocolis configuration');
                    $order->add_order_note(__("No phone number provided in the Cocolis configuration", 'cocolis'), false);
                    return false;
                }

                $dimensions = 0;

                foreach ($products as $product) {
                    $product = (object) $product;
                    $product_id = $product->get_product_id();

                    $store_name        = apply_filters('cocolis_store_name', get_bloginfo('name'), $product_id);
                    $store_address     = apply_filters('cocolis_store_address', get_option('woocommerce_store_address'), $product_id);
                    $store_address_2   = apply_filters('cocolis_store_address_2', get_option('woocommerce_store_address_2'), $product_id);
                    $store_city        = apply_filters('cocolis_store_city', get_option('woocommerce_store_city'), $product_id);
                    $store_postcode    = apply_filters('cocolis_store_postcode', get_option('woocommerce_store_postcode'), $product_id);
                    $phone             = apply_filters('cocolis_store_phone', $phone, $product_id);

                    // The country/state
                    $store_raw_country = apply_filters('cocolis_store_country', get_option('woocommerce_default_country'), $product_id);

                    $data = wc_get_product( $product_id );
                    $width = (int) $data->get_width();
                    $length = (int) $data->get_length();
                    $height = (int) $data->get_height();

                    if ($width == 0 || $length == 0 || $height == 0) {
                        // Use the default value of volume for delivery fees
                        $width = $shipping_class->width;
                        $length = $shipping_class->length;
                        $height = $shipping_class->height;
                        $dimensions += (($width * $length * $height) / pow(10, 6)) * (int) $product['qty'];
                    } else {
                        $dimensions += (($width * $length * $height) / pow(10, 6)) * (int) $product['qty'];
                    }


                    array_push($arrayname, $product->get_name());
                    $ride_object = [
                        "title" => $product->get_name(),
                        "qty" => (int) $product['qty'],
                        "height" => (int) $height,
                        "width" => (int) $width,
                        "length" => (int) $length,
                    ];
                    $photo_url = wp_get_attachment_url($data->get_image_id());
                    if (!empty($photo_url)) {
                        $ride_object["photo_urls"] = array($photo_url);
                    }
                    array_push($arrayproducts, new \Cocolis\ApiV2\Model\RideObjectPublicV2Create($ride_object));
                }

                $content_value = (int) round((float) ($order->get_total() - $order->get_total_tax() - $order->get_shipping_tax()) * 100); // In cents

                // The price of the quotation the customer was shown, unchanged. Without one,
                // the shipping amount of the order (in cents).
                $quotation = $this->get_order_quotation($order);
                $has_stored_quotation = null !== $quotation;
                $price = $has_stored_quotation && null !== $quotation['price']
                    ? $quotation['price']
                    : (int) round((float) $order->get_shipping_total() * 100);
                $can_match_id = $has_stored_quotation
                    ? $quotation['id']
                    : $this->request_can_match_id($client, $store_postcode, $order_shipping_postcode, $dimensions, $content_value);

                $from = [
                    "address" => $store_address,
                    "postal_code" => $store_postcode,
                    "city" => $store_city,
                    "contact_email" => $shipping_class->get_option('email'),
                    "contact_phone" => $phone,
                    "contact_name" => $store_name,
                    "extra_information" => 'Vendeur Marketplace',
                ];
                $to = [
                    "address" => $order_shipping_address_1,
                    "postal_code" => $order_shipping_postcode,
                    "city" => $order_shipping_city,
                    "contact_name" => $order_shipping_first_name . ' ' . $order_shipping_last_name,
                    "contact_email" => $order_shipping_email,
                    "contact_phone" => $order_shipping_phone,
                ];
                // Missing pieces (unset store options, guest orders...) are left out rather than sent empty.
                $from = array_filter(array_map('strval', $from), 'strlen');
                $to = array_filter(array_map('strval', $to), 'strlen');
                $from["pickup_date"] = $from_date;
                // The API only accepts ISO 3166-1 alpha-2 country codes.
                if (preg_match('/^[A-Z]{2}$/', strtoupper((string) $store_country))) {
                    $from["country"] = strtoupper((string) $store_country);
                }
                if (preg_match('/^[A-Z]{2}$/', strtoupper((string) $order_shipping_country))) {
                    $to["country"] = strtoupper((string) $order_shipping_country);
                }

                // The API refuses more than 3000 characters.
                $rider_extra_information = "Livraison de la commande : " . implode(", ", $arrayname);
                $rider_extra_information = function_exists('mb_substr') ? mb_substr($rider_extra_information, 0, 3000) : substr($rider_extra_information, 0, 3000);

                $params = [
                    "external_id" => (string) $order_id,
                    "idempotency_key" => 'cocolis_woocommerce_' . $order_id,
                    "can_match_id" => $can_match_id,
                    "is_packaged" => true,
                    "price" => $price,
                    "volume" => (float) $dimensions,
                    "environment" => "objects",
                    "external_price" => $content_value, // In cents
                    "rider_extra_information" => $rider_extra_information,
                    "from" => new \Cocolis\ApiV2\Model\RidePublicV2CreateFrom($from),
                    "to" => new \Cocolis\ApiV2\Model\RidePublicV2To($to),
                    "ride_objects" => $arrayproducts,
                ];

                try {
                    $ride = $client->create_ride(new \Cocolis\ApiV2\Model\RidePublicV2Create($params));
                } catch (WC_Cocolis_Api_Exception $th) {
                    // Should Cocolis refuse the quotation id kept on the order, retry once with a new one.
                    if (!$has_stored_quotation || !$th->is_unprocessable() || false === stripos($th->get_api_code() . ' ' . $th->getMessage(), 'can_match')) {
                        throw $th;
                    }
                    $params["can_match_id"] = $this->request_can_match_id($client, $store_postcode, $order_shipping_postcode, $dimensions, $content_value);
                    $ride = $client->create_ride(new \Cocolis\ApiV2\Model\RidePublicV2Create($params));
                }

                if (!$ride->getId()) {
                    throw new WC_Cocolis_Api_Exception('Unexpected response from the Cocolis API.', 200, 'unexpected_response');
                }

                $order->update_meta_data('_cocolis_ride_id', $ride->getId());
                $order->save();

                // Adding buyer and seller url notes

                $tracking_urls = $this->get_tracking_urls($ride, $client->is_live());

                if (!empty($tracking_urls['recipient'])) {
                    $note = __("Link to buyer tracking: ", 'cocolis') . $tracking_urls['recipient'];

                    // Add the note
                    $order->add_order_note($note, false);
                }

                if (!empty($tracking_urls['sender'])) {
                    $note = __("Link to vendor tracking: ", 'cocolis') . $tracking_urls['sender'];

                    // Add the note
                    $order->add_order_note($note, false);
                }
            }
        } catch (\Throwable $th) {
            cocolis_log_error($th);
            $order = wc_get_order($order_id);
            $note = __("Your request to Cocolis generated the following error: ", 'cocolis') . $th->getMessage();
            $order->add_order_note($note, false);
            return false;
        }
    }

    /**
     * Tracking pages of a ride, as array('sender' => url, 'recipient' => url).
     *
     * The API returns the URLs themselves once sender_tracking_url and
     * recipient_tracking_url are deployed; until then they are built from the
     * tracking tokens. An entry is empty when neither is available.
     *
     * @param \Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed $ride
     * @param bool $live
     * @return string[]
     */
    private function get_tracking_urls($ride, $live)
    {
        $base_url = WC_Cocolis_Api_Client::get_frontend_url($live) . '/tracking/';

        $sender = (string) $ride->getSenderTrackingUrl();
        if ('' === $sender && $ride->getSenderTracking()) {
            $sender = $base_url . 'sender/' . rawurlencode((string) $ride->getSenderTracking());
        }

        $recipient = (string) $ride->getRecipientTrackingUrl();
        if ('' === $recipient && $ride->getRecipientTracking()) {
            $recipient = $base_url . 'recipient/' . rawurlencode((string) $ride->getRecipientTracking());
        }

        return array('sender' => $sender, 'recipient' => $recipient);
    }

    /**
     * When an order is refunded with Cocolis shipping
     */
    function cocolis_order_refunded($order_get_id, $refund_get_id)
    {
        try {
            $order = wc_get_order($order_get_id);

            if ($order->has_shipping_method('cocolis')) {
                if (!empty($order->get_meta('_cocolis_ride_id'))) {
                    cocolis_shipping_method_init();
                    $shipping_class = new WC_Cocolis_Shipping_Method();
                    $client = $shipping_class->cocolis_authenticated_client();
                    $client->delete_ride($order->get_meta('_cocolis_ride_id'));
                    $note = __("The delivery ad has been removed following the refund.", 'cocolis');
                    $order->add_order_note($note, false);
                } else {
                    $order = wc_get_order($order_get_id);
                    $note = __("We did not find any related cocolis ads, so the ad was not cancelled.", 'cocolis');
                    $order->add_order_note($note, false);
                }
            }
        } catch (\Throwable $th) {
            cocolis_log_error($th);
            $order = wc_get_order($order_get_id);
            $note = __("Your request to Cocolis generated the following error: ", 'cocolis') . $th->getMessage();
            $order->add_order_note($note, false);
            return false;
        }
    }


    /**
     * Resolve the order from the object passed to meta box hooks (WP_Post on the
     * legacy order screen, WC_Order on the HPOS order screen), with a URL fallback.
     *
     * @param mixed $object
     * @return WC_Order|false
     */
    private function get_order_from_metabox_object($object)
    {
        if ($object instanceof WC_Order) {
            return $object;
        }

        if ($object instanceof WP_Post) {
            return wc_get_order($object->ID);
        }

        $order_id = isset($_GET['id']) ? absint($_GET['id']) : (isset($_GET['post']) ? absint($_GET['post']) : 0);

        return $order_id ? wc_get_order($order_id) : false;
    }

    function add_meta_boxesws($post_type = '', $object = null)
    {
        $order = $this->get_order_from_metabox_object($object);

        if ($order && $order->has_shipping_method('cocolis')) {
            // HPOS-aware screen id: 'woocommerce_page_wc-orders' or 'shop_order'.
            $screen = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';

            add_meta_box(
                'custom_order_meta_box',
                __('Manage my delivery with Cocolis', 'cocolis'),
                array($this, 'custom_metabox_content'),
                $screen,
                'normal',
                'default'
            );
        }
    }

    function custom_metabox_content($object = null)
    {
        $order = $this->get_order_from_metabox_object($object);

        if (!$order) return; // Exit

        $create_url = wp_nonce_url(
            add_query_arg('create_delivery', 'cocolis', $order->get_edit_order_url()),
            'cocolis_create_delivery_' . $order->get_id()
        );
?>
        <p><a href="<?php echo esc_url($create_url); ?>" class="button"><?php echo esc_html__("Create Cocolis Ride", 'cocolis'); ?></a></p>
<?php
        // The displayed value using GET method
        if (!empty($_GET['create_delivery'])
            && isset($_GET['_wpnonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'cocolis_create_delivery_' . $order->get_id())
            && current_user_can('edit_shop_orders')
        ) {
            if (empty($order->get_meta('_cocolis_ride_id'))) {
                echo '<b style="color:#0069d8">' . esc_html__("The delivery offer has just been published on cocolis.fr", 'cocolis') . '</b>';
                $this->cocolis_payment_complete($order->get_id());
            } else {
                echo '<b style="color:red">' . esc_html__("We have find a related cocolis ad to this order, so the ad was not published.", 'cocolis') . '</b>';
            }
        }
    }
}

new WC_Cocolis_Payment_Method();
