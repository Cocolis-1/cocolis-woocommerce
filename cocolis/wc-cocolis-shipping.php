<?php

/**
 * Plugin Name: Cocolis
 * Plugin URI: https://github.com/Cocolis-1/cocolis-woocommerce
 * Description: A plugin to add Cocolis.fr as a carrier on Woocommerce
 * Author:  Cocolis.fr
 * Author URI: https://www.cocolis.fr
 * Version: 1.4.0
 * Developer: Alexandre BETTAN, Sebastien FIELOUX
 * Developer URI: https://github.com/btnalexandre, https://github.com/sebfie
 * Text Domain: cocolis
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * WC requires at least: 4.0
 * WC tested up to: 11.2
 * License: GNU General Public License v3.0
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 */


if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

define('WC_COCOLIS_VERSION', '1.4.0');

/**
 * Autoload the models of the generated Cocolis API v2 client (lib/cocolis-api-v2).
 */
spl_autoload_register(function ($class) {
    $prefix = 'Cocolis\\ApiV2\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $file = dirname(__FILE__) . '/lib/cocolis-api-v2/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

include_once "class/wc-cocolis-api-client.php";
include_once "class/wc-cocolis-api-key-migration.php";
include_once "class/wc-cocolis-payment.php";
include_once "class/wc-cocolis-webhooks.php";

/**
 * Log an error without its stack trace, which may contain call arguments such
 * as the API key or the former app-id / password.
 *
 * @param Throwable $error
 */
function cocolis_log_error($error)
{
    error_log(sprintf('Cocolis ERROR : %s: %s in %s:%d', get_class($error), $error->getMessage(), $error->getFile(), $error->getLine()));
}

/**
 * Expose the module version on window, to ease debugging partner shops
 * (type "window.cocolisVersion" in the browser console).
 */
function cocolis_expose_version_in_js()
{
    $script = 'window.cocolisVersion = ' . wp_json_encode(WC_COCOLIS_VERSION) . ';';
    if (function_exists('wp_print_inline_script_tag')) {
        wp_print_inline_script_tag($script);
    } else {
        echo '<script>' . $script . '</script>';
    }
}
add_action('wp_head', 'cocolis_expose_version_in_js');
add_action('admin_head', 'cocolis_expose_version_in_js');

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS)
 */
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

/**
 * Check if WooCommerce is active (single site or network activated)
 */
$cocolis_active_plugins = apply_filters('active_plugins', get_option('active_plugins', array()));
if (is_multisite()) {
    $cocolis_active_plugins = array_merge($cocolis_active_plugins, array_keys(get_site_option('active_sitewide_plugins', array())));
}

if (in_array('woocommerce/woocommerce.php', $cocolis_active_plugins, true)) {
    function cocolis_shipping_method_init()
    {
        if (!class_exists('WC_Cocolis_Shipping_Method')) {
            class WC_Cocolis_Shipping_Method extends WC_Shipping_Method
            {
                // Declared explicitly: dynamic properties are deprecated since PHP 8.2.
                public $production_mode;
                public $api_key;
                public $app_id;
                public $password;
                public $width;
                public $length;
                public $height;

                /**
                 * Constructor for your shipping class
                 *
                 * @access public
                 * @return void
                 */
                public function __construct($instance_id = 0)
                {
                    global $woocommerce;
                    $this->instance_id = absint( $instance_id );
                    $this->id                 = 'cocolis';
                    $this->method_title       = __('Cocolis Shipping Method', 'cocolis');
                    $this->method_description = __('Cocolis Woocommerce Plugin to add Cocolis.fr as a delivery method', 'cocolis');
                    // Define user set variables.
                    $this->production_mode = apply_filters('cocolis_store_production_mode', $this->get_option('production_mode'));
                    $this->api_key = apply_filters('cocolis_store_api_key', $this->get_option('api_key'));
                    // Legacy credentials, only used to create the API key of shops that never had one.
                    list($this->app_id, $this->password) = WC_Cocolis_Api_Key_Migration::legacy_credentials();
                    $this->width = apply_filters('cocolis_store_width', $this->get_option('width'));
                    $this->length = apply_filters('cocolis_store_length', $this->get_option('length'));
                    $this->height = apply_filters('cocolis_store_height', $this->get_option('height'));

                    // Availability & Countries
                    $this->availability = 'including';
                    $this->countries = array(
                        'BE', 'BG', 'CZ', 'DK', 'DE', 'EE', 'IE', 'EL', 'ES',
                        'FR', 'HR', 'IT', 'CY', 'LV', 'LT', 'LU', 'HU', 'MT',
                        'NL', 'AT', 'PL', 'PT', 'RO', 'SI', 'SK', 'FI', 'SE'
                    );

                    // $this->supports  = array(
                    //     'shipping-zones'
                    //  );

                    $this->enabled = isset($this->settings['enabled']) ? $this->settings['enabled'] : 'yes';
                    $this->title = isset($this->settings['title']) ? $this->settings['title'] : __('Cocolis Shipping', 'cocolis');
                    $this->init();
                }

                /**
                 * Init your settings
                 *
                 * @access public
                 * @return void
                 */
                public function init()
                {
                    // Load the settings API
                    $this->init_form_fields(); // This is part of the settings API. Override the method to add your own settings

                    // Save settings in admin if you have any defined
                    add_action('woocommerce_update_options_shipping_' . $this->id, array($this, 'process_admin_options'));
                    add_filter('woocommerce_settings_api_sanitized_fields_' . $this->id, array($this, 'cocolis_validate_settings_fields'));
                    add_action('admin_notices', array($this, 'general_admin_notice'));
                }

                function general_admin_notice()
                {
                    // The main address pieces:
                    $product_id = null;

                    $store_name        = apply_filters('cocolis_store_name', get_bloginfo('name'), $product_id);
                    $store_address     = apply_filters('cocolis_store_address', get_option('woocommerce_store_address'), $product_id);
                    $store_address_2   = apply_filters('cocolis_store_address_2', get_option('woocommerce_store_address_2'), $product_id);
                    $store_city        = apply_filters('cocolis_store_city', get_option('woocommerce_store_city'), $product_id);
                    $store_postcode    = apply_filters('cocolis_store_postcode', get_option('woocommerce_store_postcode'), $product_id);

                    // The country/state
                    $store_raw_country = apply_filters('cocolis_store_country', get_option('woocommerce_default_country'), $product_id);

                    $api_key = $this->get_option('api_key');
                    $width = $this->get_option('width');
                    $height = $this->get_option('height');
                    $length = $this->get_option('length');
                    $email = $this->get_option('email');
                    $phone = $this->get_option('phone');

                    // Shops still holding legacy app-id / password credentials get their API key
                    // created automatically, and a dedicated notice when that fails.
                    $missing_credentials = empty($api_key) && !WC_Cocolis_Api_Key_Migration::has_legacy_credentials();

                    if ($missing_credentials || empty($width) || empty($height) || empty($length) || empty($email) || empty($phone)) {
                        echo '<div class="notice notice-error is-dismissible">
                             <h3>
                                <b style="color: red">' . __('The configuration of the Cocolis module is not correctly configured to fully use it.', 'cocolis') . '</b>
                            </h3>
                         </div>';
                    } else if (empty($store_name) || empty($store_address) || empty($store_city) || empty($store_postcode) || empty($store_raw_country)) {
                        echo '<div class="notice notice-error is-dismissible">
                            <h3>
                                <b style="color: red">' . __('The address entered in the Woocommerce settings is not properly configured to fully use the Cocolis module.', 'cocolis') . '</b>
                            </h3>
                        </div>';
                    }
                }


                public function init_form_fields()
                {
                    $this->form_fields = array(
                        'enabled' => array(
                            'title' => __('Enable', 'cocolis'),
                            'type' => 'checkbox',
                            'description' => __('Enable this shipping.', 'cocolis'),
                            'default' => 'no'
                        ),
                        'production_mode' => array(
                            'title'             => __('Mode', 'cocolis'),
                            'type'              => 'select',
                            'description'       => __('Use this module in developement mode (sandbox) or in production ?', 'cocolis'),
                            'desc_tip'          => true,
                            'default'           => 'sandbox',
                            'options' => array(
                                'sandbox' => __('Sandbox', 'cocolis'),
                                'production' => __('Production', 'cocolis')
                            ),
                            'css'      => 'width:196px;',
                        ),
                        'api_key' => array(
                            'title'             => __('API Key', 'cocolis'),
                            'type'              => 'password',
                            'description'       => __('Enter your Cocolis API key. You will find it in your Cocolis account, under "Integration > Api keys".', 'cocolis'),
                            'desc_tip'          => true,
                            'default'           => '',
                            'css'      => 'width:196px;',
                        ),
                        'width' => array(
                            'title'             => __('Default width in cm', 'cocolis'),
                            'type'              => 'number',
                            'description'       => __('Allows you to calculate the costs in the absence of the width indicated in the product sheet.', 'cocolis'),
                            'desc_tip'          => true,
                            'default'           => 1,
                            'css'      => 'width:196px;',
                        ),
                        'height' => array(
                            'title'             => __('Default height in cm', 'cocolis'),
                            'type'              => 'number',
                            'description'       => __('Allows you to calculate the costs in the absence of the height indicated in the product sheet.', 'cocolis'),
                            'desc_tip'          => true,
                            'default'           => 1,
                            'css'      => 'width:196px;',
                        ),
                        'length' => array(
                            'title'             => __('Default length in cm', 'cocolis'),
                            'type'              => 'number',
                            'description'       => __('Allows you to calculate the costs in the absence of the length indicated in the product sheet.', 'cocolis'),
                            'desc_tip'          => true,
                            'default'           => 1,
                            'css'      => 'width:196px;',
                        ),
                        'email' => array(
                            'title'             => __('Email', 'cocolis'),
                            'type'              => 'email',
                            'description'       => __("Required for the ride creation at Cocolis (vendor email)", 'cocolis'),
                            'desc_tip'          => true,
                            'default'           => 'admin@vendor.com',
                            'css'      => 'width:196px;',
                        ),
                        'phone' => array(
                            'title'             => __('Phone', 'cocolis'),
                            'type'              => 'tel',
                            'description'       => __("Required for the ride creation at Cocolis (landline or cell phone)", 'cocolis'),
                            'desc_tip'          => true,
                            'default'           => '0600000000',
                            'css'      => 'width:196px;',
                        ),
                        'publish_order_status' => array(
                            'title'             => __('Order status for publication', 'cocolis'),
                            'type'              => 'select',
                            'description'       => __('The delivery ad is published on Cocolis when an order reaches this status. Developers can override it with the cocolis_publish_order_status filter.', 'cocolis'),
                            'desc_tip'          => true,
                            'default'           => 'wc-processing',
                            'options'           => wc_get_order_statuses(),
                            'css'      => 'width:196px;',
                        ),
                    );
                }

                /**
                 * Validate ids
                 * @see cocolis_validate_settings_fields()
                 */
                public function cocolis_validate_settings_fields($form_field = array())
                {
                    // get the posted value
                    $this->production_mode = isset($form_field['production_mode']) && $form_field['production_mode'] == "sandbox" ? false : true;
                    $this->api_key = isset($form_field['api_key']) ? $form_field['api_key'] : '';
                    list($app_id, $password) = WC_Cocolis_Api_Key_Migration::legacy_credentials($this->settings);

                    try {
                        // Not stored by the key creation itself: WooCommerce saves the returned fields,
                        // and nothing must be saved when one of the checks below fails.
                        $api_key = $this->cocolis_api_key(true, false);
                        $client = new WC_Cocolis_Api_Client($api_key, $this->production_mode);
                        $this->cocolis_verify_account_can_match($client);
                        $this->cocolis_register_webhooks($client);
                    } catch (WC_Cocolis_Api_Exception $th) {
                        $this->cocolis_die_on_api_error($th);
                        exit;
                    }

                    // The key is accepted by the API: the legacy credentials are not needed anymore.
                    $form_field['api_key'] = $api_key;
                    $form_field = WC_Cocolis_Api_Key_Migration::without_legacy_credentials($form_field);
                    WC_Cocolis_Api_Key_Migration::forget_pending_key($app_id, $password, $this->production_mode);
                    delete_option(WC_Cocolis_Api_Key_Migration::STATE_OPTION);

                    return $form_field;
                }

                /**
                 * Stop the settings from being saved, explaining what the API refused.
                 *
                 * @param WC_Cocolis_Api_Exception $th
                 */
                private function cocolis_die_on_api_error($th)
                {
                    if ($th->is_unauthorized()) {
                        // No key at all, or none could be created from the legacy credentials:
                        // the message already says what to do.
                        $message = 'unauthorized' === $th->get_api_code() || '' === $th->get_api_code()
                            ? __("The credentials provided are not recognized by the Cocolis API.", 'cocolis')
                            : $th->getMessage();

                        wp_die(esc_html($message), __("Authentication error on the API server", 'cocolis'), ['response' => 401, 'back_link' => true]);
                    }

                    wp_die(
                        esc_html(sprintf(
                            /* translators: %s: error message returned by the Cocolis API. */
                            __("The Cocolis API could not process the request, so your settings were not saved. Please try again later. Details: %s", 'cocolis'),
                            $th->getMessage()
                        )),
                        __("Error while contacting the Cocolis API", 'cocolis'),
                        ['response' => 503, 'back_link' => true]
                    );
                }

                /**
                 * Run a test quotation (can_match) so account-level issues, such as a
                 * missing Cocolis subscription, surface when the settings are saved
                 * instead of silently hiding the shipping rate at checkout.
                 *
                 * @param WC_Cocolis_Api_Client $client An authenticated client.
                 */
                public function cocolis_verify_account_can_match($client)
                {
                    try {
                        $postcode = trim((string) get_option('woocommerce_store_postcode'));
                        if (empty($postcode)) {
                            $postcode = '75011';
                        }
                        // 0.1 m3 and a 100 € declared value: the goal is only to surface
                        // account-level errors, not to get a realistic quotation.
                        $client->can_match($postcode, $postcode, 0.1, 10000);
                    } catch (WC_Cocolis_Api_Exception $th) {
                        if (!$th->is_unprocessable()) {
                            throw $th;
                        }

                        if ('missing_subscription' === $th->get_api_code()) {
                            wp_die(
                                __("Your credentials are valid, but your Cocolis account has no active subscription, so no shipping rate would be displayed. Please subscribe from your Cocolis account, then save these settings again.", 'cocolis'),
                                __("A Cocolis subscription is required", 'cocolis'),
                                ['response' => 422, 'back_link' => true]
                            );
                        }

                        wp_die(
                            esc_html(sprintf(
                                /* translators: %s: error message returned by the Cocolis API. */
                                __("Your credentials are valid, but the Cocolis API refused a test quotation: %s", 'cocolis'),
                                $th->getMessage()
                            )),
                            __("Error on a Cocolis test quotation", 'cocolis'),
                            ['response' => 422, 'back_link' => true]
                        );
                    }
                }


                /**
                 * Client for the Cocolis API v2, which only accepts an API key.
                 *
                 * @return WC_Cocolis_Api_Client
                 * @throws WC_Cocolis_Api_Exception When no API key is available.
                 */
                public function cocolis_authenticated_client()
                {
                    $prod = $this->get_option('production_mode') == "sandbox" ? false : true;

                    return new WC_Cocolis_Api_Client($this->cocolis_api_key(), $prod);
                }

                /**
                 * API key of the shop. Shops that were configured with an app-id and a
                 * password only get their key created here, once.
                 *
                 * @param bool $force_creation Try to create the key even when a recent attempt failed.
                 * @param bool $store          Store the created key in the module settings.
                 * @return string
                 * @throws WC_Cocolis_Api_Exception When no API key is available.
                 */
                public function cocolis_api_key($force_creation = false, $store = true)
                {
                    $api_key = trim((string) $this->get_option('api_key'));
                    if ('' !== $api_key) {
                        return $api_key;
                    }

                    if (!WC_Cocolis_Api_Key_Migration::has_legacy_credentials($this->settings)) {
                        throw new WC_Cocolis_Api_Exception(__('No Cocolis API key is configured.', 'cocolis'), 401, 'missing_api_key');
                    }

                    list($app_id, $password) = WC_Cocolis_Api_Key_Migration::legacy_credentials($this->settings);
                    // The key is created on, and only works with, the environment currently selected.
                    $prod = $this->get_option('production_mode') == "sandbox" ? false : true;

                    $api_key = WC_Cocolis_Api_Key_Migration::create_api_key($app_id, $password, $prod, $force_creation);

                    if ($store) {
                        WC_Cocolis_Api_Key_Migration::store_api_key($api_key, $app_id, $password, $prod);
                        $this->settings = WC_Cocolis_Api_Key_Migration::without_legacy_credentials($this->settings);
                        $this->settings['api_key'] = $api_key;
                    }

                    return $api_key;
                }

                /**
                 * Register Webhooks for status update
                 *
                 * @param WC_Cocolis_Api_Client|null $client Defaults to a client built from the stored settings.
                 */
                public function cocolis_register_webhooks($client = null)
                {
                    if (!$client) {
                        $client = $this->cocolis_authenticated_client();
                    }

                    try {
                        $webhooks = $client->get_webhooks();
                    } catch (WC_Cocolis_Api_Exception $th) {
                        if (!$th->is_forbidden()) {
                            throw $th;
                        }
                        // The key is valid, but its account may not manage webhooks: quotations
                        // and deliveries still work, only the order tracking updates are lost.
                        WC_Cocolis_Webhooks_Method::set_webhooks_forbidden(true);
                        return;
                    }

                    $required_events = [
                        'ride_published',
                        'ride_expired',
                        'offer_accepted',
                        'offer_cancelled',
                        'offer_completed',
                        'pickup_slot_accepted_by_sender',
                        'deposit_slot_accepted_by_recipient',
                        'ride_availabilities_pending'
                    ];

                    // Webhooks registered through the API v1 are the same records: they are
                    // listed here and updated in place.
                    $existing_webhooks = [];
                    foreach ($webhooks as $webhook) {
                        $existing_webhooks[(string) $webhook->getEvent()] = $webhook;
                    }

                    foreach ($required_events as $event) {
                        // rest_url() honors the permalink configuration (plain permalinks included).
                        $webhook_url = rest_url('cocolis/v1/webhook_' . $event);

                        if (isset($existing_webhooks[$event])) {
                            $existing_webhook = $existing_webhooks[$event];
                            // Cocolis deactivates a webhook whose URL kept failing.
                            if ($existing_webhook->getUrl() !== $webhook_url || !$existing_webhook->getActive()) {
                                $client->update_webhook($existing_webhook->getId(), $event, $webhook_url, true);
                            }
                        } else {
                            $client->create_webhook($event, $webhook_url, true);
                        }
                    }

                    WC_Cocolis_Webhooks_Method::set_webhooks_forbidden(false);

                    // Store the signing secret used to verify incoming webhook signatures.
                    WC_Cocolis_Webhooks_Method::refresh_signing_secret($client);
                }

                /**
                 * calculate_shipping function.
                 *
                 * @access public
                 * @param mixed $package
                 * @return void
                 */
                public function calculate_shipping($package = array())
                {
                    try {
                        $package = (object) $package;
                        $destination = (object) $package->destination;
                        $postcode = $destination->postcode;
                        $total = 0;
                        $dimensions = 0;
                        // Nothing to quote without a postcode or without products.
                        if (!empty($postcode) && !empty($package->contents)) {
                            $client = $this->cocolis_authenticated_client();
                            $products = $package->contents;
                            foreach ($products as $product) {
                                $product = (object) $product;
                                $width = (int) $product->data->get_width();
                                $length = (int) $product->data->get_length();
                                $height = (int) $product->data->get_height();

                                if ($width == 0 || $length == 0 || $height == 0) {
                                    // Use the default value of volume for delivery fees
                                    $width = $this->width;
                                    $length = $this->length;
                                    $height = $this->height;
                                    $dimensions += (($width * $length * $height) / pow(10, 6)) * (int) $product->quantity;
                                } else {
                                    $dimensions += (($width * $length * $height) / pow(10, 6)) * (int) $product->quantity;
                                }

                                $total += (float) $product->data->get_price() * (int) $product->quantity;
                            }


                            if ($dimensions < 0.01) {
                                $dimensions += 0.01;
                            }

                            $dimensions = round($dimensions, 2);

                            $match = $client->can_match(apply_filters('cocolis_store_postcode', get_option('woocommerce_store_postcode'), $product->data->get_id()), $postcode, $dimensions, (int) round($total * 100));

                            // Register the rate
                            if ($match->getResult() && $match->getEstimatedPrice()) {
                                $shipping_cost = ((float) $match->getEstimatedPrice()->getStandard()) / 100;

                                if ($shipping_cost > 0) {
                                    $rate = array(
                                        'id'   => 'cocolis',
                                        'label' => '<svg viewBox="0 0 136.1 40" width="84" height="26"><path d="M107.9 10.1c2 0 3.6-1.6 3.6-3.6s-1.6-3.6-3.6-3.6-3.6 1.6-3.6 3.6 1.6 3.6 3.6 3.6m12.4 9c.7 0 1.4 0 2 .1l-2.5-5.3c-.4-.1-.8-.1-1.3-.1-4.3 0-6.5 2.6-6.5 6.5 0 2.2 2 7.2 2 9 0 1.2-.8 1.9-2.3 1.9-.6 0-1.7 0-2.7-.2l2.5 5.3c.6.1 1.2.2 1.9.2 4.4 0 6.7-2.7 6.7-6.4 0-2.7-2-7.2-2-9-.1-1 .5-2 2.2-2m-11.5-4.9h-6.1l-3.1 11.5-7.4 4.3 7.2-26.8h-6.1L86.1 30c-.3 1.1-.3 1.7-.3 2.3 0 2.3 1.9 4.2 4.3 4.2 1.2 0 2.2-.5 3.2-1.1l4.9-2.8c.1 2.2 1.9 3.9 4.3 3.9 1.2 0 2.2-.5 3.2-1.1l1.4-.8 1.9-7.1-4.3 2.5 4.1-15.8zM74 30.9c-3.2 0-5.7-2.4-5.7-5.8 0-3.5 2.6-5.8 5.7-5.8 3.2 0 5.8 2.4 5.8 5.8s-2.6 5.8-5.8 5.8m0-17.2c-6.5 0-11.8 5.1-11.8 11.4 0 1.2.2 2.3.5 3.4C61 30 59.1 31 56.5 31c-3.8 0-6-2.7-6-5.9s2.3-5.8 6.4-5.8c.8 0 1.7 0 2.7.2l-2.7-5.7c-.4-.1-.9-.1-1.3-.1-5.9 0-11.1 5.3-11.1 11.5 0 6.4 4.8 11.2 11.8 11.2 3.6 0 6.5-1.5 9-3.9 2.2 2.4 5.3 3.9 8.8 3.9 6.5 0 11.8-5.1 11.8-11.4-.1-6.2-5.4-11.3-11.9-11.3" fill="#484867"></path><path d="M31.4 30.9c-3.2 0-5.7-2.4-5.7-5.8 0-3.5 2.6-5.8 5.7-5.8 3.2 0 5.8 2.4 5.8 5.8s-2.6 5.8-5.8 5.8m0-17.2c-6.5 0-11.8 5.1-11.8 11.4 0 1.2.2 2.3.5 3.4-1.7 1.5-3.6 2.5-6.2 2.5-3.8 0-6-2.7-6-5.9s2.3-5.8 6.4-5.8c.8 0 1.7 0 2.7.2l-2.7-5.7c-.4-.1-.9-.1-1.3-.1-5.9 0-11.2 5.3-11.2 11.5 0 6.4 4.8 11.2 11.8 11.2 3.6 0 6.5-1.5 9-3.9 2.2 2.4 5.3 3.9 8.8 3.9 6.5 0 11.8-5.1 11.8-11.4.1-6.2-5.3-11.3-11.8-11.3" fill="#0069D8"></path></svg> ' . $this->title,
                                        'cost' => $shipping_cost,
                                        // Copied by WooCommerce on the shipping line of the order, and
                                        // sent back to Cocolis when the ride is created. It stays
                                        // consistent with the price when WooCommerce caches the rate.
                                        'meta_data' => array(
                                            WC_Cocolis_Payment_Method::CAN_MATCH_ID_META => (string) $match->getId(),
                                            WC_Cocolis_Payment_Method::CAN_MATCH_PRICE_META => (int) $match->getEstimatedPrice()->getStandard(),
                                        ),
                                    );

                                    $this->add_rate($rate);
                                }
                            }
                        }
                    } catch (\Throwable $th) {
                        cocolis_log_error($th);
                        return false;
                    }
                }
            }
        }
    }

    /**
     * One-time upgrade routine, run when the stored version differs from the code version.
     */
    function cocolis_maybe_upgrade()
    {
        if (get_option('cocolis_plugin_version') === WC_COCOLIS_VERSION) {
            return;
        }

        // Invalidate the cached shipping rates, so that carts get rates computed
        // by this version (they carry the quotation id needed to create the ride).
        if (class_exists('WC_Cache_Helper')) {
            WC_Cache_Helper::get_transient_version('shipping', true);
        }

        // The settings form only has the API key since 1.4.0. Legacy app-id / password
        // values are only kept while they are needed to create the key (done below, through
        // the first API call), and the placeholders the form used to save are dropped.
        $settings = get_option(WC_Cocolis_Api_Key_Migration::SETTINGS_OPTION);
        if (is_array($settings) && (isset($settings['app_id']) || isset($settings['password']))) {
            $has_api_key = isset($settings['api_key']) && '' !== trim((string) $settings['api_key']);
            if ($has_api_key || !WC_Cocolis_Api_Key_Migration::has_legacy_credentials($settings)) {
                update_option(
                    WC_Cocolis_Api_Key_Migration::SETTINGS_OPTION,
                    WC_Cocolis_Api_Key_Migration::without_legacy_credentials($settings)
                );
            }
        }

        // Fetch the webhook signing secret so existing installs can verify
        // webhook signatures without having to re-save the settings.
        if (class_exists('WC_Cocolis_Webhooks_Method')) {
            WC_Cocolis_Webhooks_Method::refresh_signing_secret();
        }

        update_option('cocolis_plugin_version', WC_COCOLIS_VERSION, false);
    }

    add_action('admin_init', 'cocolis_maybe_upgrade');

    /**
     * Warn the merchant about what the plugin could not sort out by itself.
     */
    function cocolis_admin_notices()
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $settings_url = admin_url('admin.php?page=wc-settings&tab=shipping&section=cocolis');
        $messages = array();

        $error = WC_Cocolis_Api_Key_Migration::pending_error();
        if (WC_Cocolis_Api_Key_Migration::ERROR_UNAVAILABLE === $error) {
            $messages[] = sprintf(
                /* translators: %s: URL of the Cocolis settings page. */
                __('Cocolis now requires an API key. The plugin has not been able to create one from your former app-id / password yet, and will try again automatically. Until then, Cocolis shipping is not offered to your customers. You can also paste an API key in the <a href="%s">Cocolis settings</a>: you will find it in your Cocolis account, under "Integration > Api keys".', 'cocolis'),
                esc_url($settings_url)
            );
        } elseif ('' !== $error) {
            $messages[] = sprintf(
                /* translators: %s: URL of the Cocolis settings page. */
                __('Cocolis now requires an API key, and the plugin could not create one from your former app-id / password. Cocolis shipping is not offered to your customers until you paste an API key in the <a href="%s">Cocolis settings</a>: you will find it in your Cocolis account, under "Integration > Api keys".', 'cocolis'),
                esc_url($settings_url)
            );
        }

        if (WC_Cocolis_Webhooks_Method::are_webhooks_forbidden()) {
            $messages[] = __('Your Cocolis account is not allowed to manage webhooks, so the delivery tracking updates will not reach your orders. Shipping rates and delivery creation keep working. Please contact Cocolis to fix this, then save the Cocolis settings again.', 'cocolis');
        }

        foreach ($messages as $message) {
            echo '<div class="notice notice-error"><p><b>Cocolis</b> — ' . wp_kses($message, array('a' => array('href' => array()))) . '</p></div>';
        }
    }

    add_action('admin_notices', 'cocolis_admin_notices');

    /**
     * On activation, redirect to configuration of the plugin
     */
    function cocolis_activation_redirect($plugin)
    {
        if ($plugin == plugin_basename(__FILE__)) {
            exit(wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=shipping&section=cocolis')));
        }
    }

    /**
     * Class registration
     */
    function add_cocolis_shipping_method($methods)
    {
        $methods['cocolis'] = 'WC_Cocolis_Shipping_Method';
        return $methods;
    }

    /**
     * Adding icon to delivery mode and additionnal text
     */
    function cocolis_filter_woocommerce_cart_shipping_method_full_label($label, $method)
    {
        $default_label = $label;

        $label = '<svg version="1.1" id="Calque_1" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" x="0px" y="0px"
            viewBox="0 0 32 32" style="enable-background:new 0 0 32 32; vertical-align: middle;" width="42" height="42" xml:space="preserve">
            <style type="text/css">
                .st0{fill:#484867;}
                .st1{fill:#0069D8;}
                .st2{fill:#FFFFFF;}
            </style>
            <path class="st0" d="M23.6,25.8c0.3,0,0.6-0.3,0.6-0.6c0-0.3-0.3-0.6-0.6-0.6c-0.3,0-0.6,0.3-0.6,0.6C23,25.5,23.3,25.8,23.6,25.8z
                    M25.7,27.4c0.1,0,0.2,0,0.3,0l-0.4-0.9c-0.1,0-0.1,0-0.2,0c-0.7,0-1.1,0.4-1.1,1.1c0,0.4,0.3,1.2,0.3,1.6c0,0.2-0.1,0.3-0.4,0.3
                c-0.1,0-0.3,0-0.4,0l0.4,0.9c0.1,0,0.2,0,0.3,0c0.7,0,1.1-0.5,1.1-1.1c0-0.5-0.3-1.2-0.3-1.6C25.3,27.5,25.4,27.4,25.7,27.4
                L25.7,27.4z M23.8,26.5h-1l-0.5,2L21,29.2l1.2-4.6h-1L20,29.2c0,0.2,0,0.3,0,0.4c0,0.4,0.3,0.7,0.7,0.7c0.2,0,0.4-0.1,0.5-0.2
                l0.8-0.5c0,0.4,0.3,0.7,0.7,0.7c0.2,0,0.4-0.1,0.5-0.2l0.2-0.1l0.3-1.2l-0.7,0.4L23.8,26.5L23.8,26.5z M18,29.4
                c-0.5,0-0.9-0.4-0.9-1c0-0.6,0.4-1,0.9-1c0.5,0,1,0.4,1,1C18.9,29,18.5,29.4,18,29.4z M18,26.4c-1.1,0-2,0.9-2,2
                c0,0.2,0,0.4,0.1,0.6c-0.3,0.3-0.6,0.4-1,0.4c-0.6,0-1-0.5-1-1c0-0.6,0.4-1,1.1-1c0.1,0,0.3,0,0.4,0l-0.4-1c-0.1,0-0.1,0-0.2,0
                c-1,0-1.8,0.9-1.8,2c0,1.1,0.8,1.9,2,1.9c0.6,0,1.1-0.3,1.5-0.7c0.4,0.4,0.9,0.7,1.5,0.7c1.1,0,2-0.9,2-2
                C19.9,27.3,19.1,26.4,18,26.4"/>
            <path class="st1" d="M10.9,29.4c-0.5,0-0.9-0.4-0.9-1c0-0.6,0.4-1,0.9-1c0.5,0,1,0.4,1,1C11.9,29,11.4,29.4,10.9,29.4L10.9,29.4z
                    M10.9,26.4c-1.1,0-2,0.9-2,2C9,28.6,9,28.8,9,29c-0.3,0.3-0.6,0.4-1,0.4c-0.6,0-1-0.5-1-1c0-0.6,0.4-1,1.1-1c0.1,0,0.3,0,0.4,0
                l-0.4-1c-0.1,0-0.1,0-0.2,0c-1,0-1.9,0.9-1.9,2c0,1.1,0.8,1.9,2,1.9c0.6,0,1.1-0.3,1.5-0.7c0.4,0.4,0.9,0.7,1.5,0.7c1.1,0,2-0.9,2-2
                C12.9,27.3,12,26.4,10.9,26.4"/>
            <path class="st1" d="M16,23.2c-0.5,0-0.9-0.1-1.3-0.4l-7.5-4.4c-0.4-0.2-0.7-0.5-0.9-0.9C6.1,17.3,6,16.9,6,16.5V7.8
                c0-0.3,0.1-0.7,0.2-1c0.1-0.3,0.3-0.5,0.5-0.7l0,0C6.9,5.9,7,5.8,7.2,5.7l7.4-4.3C15.1,1.2,15.5,1,16,1c0.5,0,0.9,0.1,1.3,0.4
                l7.5,4.3c0.2,0.1,0.3,0.2,0.5,0.3c0.2,0.2,0.4,0.5,0.6,0.8C25.9,7.2,26,7.5,26,7.8v8.7c0,0.4-0.1,0.8-0.3,1.2
                c-0.2,0.4-0.5,0.7-0.9,0.9l-7.4,4.3C17,23.1,16.5,23.2,16,23.2L16,23.2z M18.5,7.7C18.5,7.7,18.5,7.7,18.5,7.7l-0.2-0.2"/>
            <path class="st2" d="M10.1,12.3c0,3.1,2.5,5.5,6,5.5c2.6,0,4.5-1.5,6-3.6l-1.4-1.6c-1.4,1.4-2.6,2.5-4.6,2.5c-1.9,0-3-1.3-3-2.9
                c0-1.6,1.2-2.8,3.3-2.8c0.4,0,0.9,0,1.4,0.1l-1.4-2.8c-0.2,0-0.5-0.1-0.7-0.1C12.8,6.6,10.1,9.2,10.1,12.3"/>
            </svg>
            <b> ' . $label;

        if ($method->id === "cocolis") {
            $label = $label . "</b> </br>" . __("Cocolis insurance included. <a target='_blank' href='https://www.cocolis.fr/static/docs/notice_information_COCOLIS_ACM.pdf'>Notice</a>", 'cocolis');
            return $label;
        }

        return $default_label;
    }

    /**
     * Multi translatation of the module
     */
    function cocolis_language_init()
    {
        load_plugin_textdomain('cocolis', false, 'cocolis/languages');
    }

    add_action('init', 'cocolis_language_init');

    add_filter('woocommerce_shipping_methods', 'add_cocolis_shipping_method');

    add_filter('woocommerce_cart_shipping_method_full_label', 'cocolis_filter_woocommerce_cart_shipping_method_full_label', 10, 2);

    add_action('activated_plugin', 'cocolis_activation_redirect');

    add_action('woocommerce_shipping_init', 'cocolis_shipping_method_init');
}
