<?php

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * One-time conversion of the legacy app-id / password credentials into an API key.
 *
 * The API v2 only accepts API keys, and the settings form no longer has the
 * app-id / password fields. Shops that were configured with them still have
 * the values in their stored settings: the plugin signs in once on the API v1,
 * creates a key there, and only uses that key afterwards.
 */
class WC_Cocolis_Api_Key_Migration
{
    const SETTINGS_OPTION = 'woocommerce_cocolis_settings';

    /**
     * Option holding the outcome of the last failed attempt (never the credentials).
     */
    const STATE_OPTION = 'cocolis_api_key_migration';

    const LOCK_OPTION = 'cocolis_api_key_migration.lock';

    /**
     * Transient prefix for a key created while saving settings that were then rejected.
     */
    const PENDING_KEY_TRANSIENT = 'cocolis_pending_api_key_';

    // A lock older than this belongs to a request that died.
    const LOCK_TIMEOUT_IN_SECONDS = 60;

    // How long a request waits for the key being created by a concurrent request.
    const LOCK_WAIT_IN_SECONDS = 3;

    const ERROR_UNAUTHORIZED = 'unauthorized';
    const ERROR_REFUSED = 'refused';
    const ERROR_UNAVAILABLE = 'unavailable';

    /**
     * Legacy app-id / password, as array(app_id, password).
     *
     * Read from the raw stored settings, as the fields are no longer part of
     * the settings form. Shops supplying them through the cocolis_store_app_id /
     * cocolis_store_password filters are still honored.
     *
     * @param array|null $settings Module settings, read from the database when null.
     * @return string[]
     */
    public static function legacy_credentials($settings = null)
    {
        if (null === $settings) {
            $settings = get_option(self::SETTINGS_OPTION, array());
        }
        if (!is_array($settings)) {
            $settings = array();
        }

        $app_id = apply_filters('cocolis_store_app_id', isset($settings['app_id']) ? $settings['app_id'] : '');
        $password = apply_filters('cocolis_store_password', isset($settings['password']) ? $settings['password'] : '');

        return array(is_scalar($app_id) ? trim((string) $app_id) : '', is_scalar($password) ? (string) $password : '');
    }

    /**
     * Whether real legacy credentials are available. The former settings form
     * shipped with "app_id" / "password" as default values, which were saved as
     * they are by shops that only filled in an API key.
     *
     * @param array|null $settings Module settings, read from the database when null.
     */
    public static function has_legacy_credentials($settings = null)
    {
        list($app_id, $password) = self::legacy_credentials($settings);

        if ('' === $app_id || '' === $password) {
            return false;
        }

        return !('app_id' === $app_id && 'password' === $password);
    }

    /**
     * Drop the legacy credentials from a settings array.
     */
    public static function without_legacy_credentials(array $settings)
    {
        unset($settings['app_id'], $settings['password']);

        return $settings;
    }

    /**
     * Create an API key from the app-id / password pair, for the given environment.
     *
     * @param string $app_id
     * @param string $password
     * @param bool   $live  True for production, false for the sandbox. The key only works there.
     * @param bool   $force Ignore the back-off (the merchant explicitly asked, by saving the settings).
     * @return string The API key.
     * @throws WC_Cocolis_Api_Exception When no key could be obtained.
     */
    public static function create_api_key($app_id, $password, $live, $force = false)
    {
        $app_id = trim((string) $app_id);
        $password = (string) $password;
        $hash = self::credentials_hash($app_id, $password, $live);

        $key = self::pending_key($hash);
        if ('' !== $key) {
            return $key;
        }

        $state = self::get_state();
        $same_credentials = isset($state['hash']) && $state['hash'] === $hash;

        if (!$force && $same_credentials && isset($state['next_attempt']) && time() < (int) $state['next_attempt']) {
            // The attempt is recorded before it is made: it may still be running in another request.
            $key = self::is_locked() ? self::wait_for_key($hash) : '';
            if ('' !== $key) {
                return $key;
            }
            throw self::exception_for(isset($state['error']) ? $state['error'] : self::ERROR_UNAVAILABLE);
        }

        if (!self::acquire_lock()) {
            // Another request is creating the key: reuse it instead of creating a second one.
            $key = self::wait_for_key($hash);
            if ('' !== $key) {
                return $key;
            }
            throw self::exception_for(self::ERROR_UNAVAILABLE);
        }

        $attempts = $same_credentials && isset($state['attempts']) ? (int) $state['attempts'] + 1 : 1;

        try {
            // A concurrent request may have finished just before the lock was taken.
            $key = self::stored_key();
            if ('' === $key) {
                $key = self::pending_key($hash);
            }

            if ('' === $key) {
                // Recorded before calling the API, so that a request killed half-way still backs off.
                self::save_state($hash, $attempts, self::ERROR_UNAVAILABLE);

                $key = self::request_api_key($app_id, $password, $live);

                // Kept aside until the settings are stored, in case the caller cannot store them.
                set_transient(self::PENDING_KEY_TRANSIENT . $hash, $key, DAY_IN_SECONDS);
                delete_option(self::STATE_OPTION);
            }
        } catch (WC_Cocolis_Api_Exception $e) {
            self::save_state($hash, $attempts, self::error_for($e));
            self::release_lock();
            throw self::exception_for(self::error_for($e), $e);
        } catch (\Throwable $e) {
            self::release_lock();
            throw $e;
        }

        self::release_lock();

        return $key;
    }

    /**
     * Store the key in the module settings and drop the legacy credentials,
     * unless the settings changed in the meantime.
     *
     * @return bool True when the settings now hold the key.
     */
    public static function store_api_key($key, $app_id, $password, $live)
    {
        $settings = self::fresh_settings();
        $hash = self::credentials_hash($app_id, $password, $live);

        $stored_key = isset($settings['api_key']) ? trim((string) $settings['api_key']) : '';
        if ('' !== $stored_key) {
            return $stored_key === $key;
        }

        list($stored_app_id, $stored_password) = self::legacy_credentials($settings);
        if (self::credentials_hash($stored_app_id, $stored_password, self::is_live($settings)) !== $hash) {
            return false;
        }

        $settings = self::without_legacy_credentials($settings);
        $settings['api_key'] = $key;
        update_option(self::SETTINGS_OPTION, $settings);
        self::forget_pending_key($app_id, $password, $live);

        // Carts computed before the key was available may have cached the absence of a Cocolis rate.
        if (class_exists('WC_Cache_Helper')) {
            WC_Cache_Helper::get_transient_version('shipping', true);
        }

        return true;
    }

    public static function forget_pending_key($app_id, $password, $live)
    {
        delete_transient(self::PENDING_KEY_TRANSIENT . self::credentials_hash($app_id, $password, $live));
    }

    /**
     * Failure to report to the merchant, if any: one of the ERROR_* constants,
     * or an empty string when nothing went wrong.
     */
    public static function pending_error()
    {
        $settings = get_option(self::SETTINGS_OPTION, array());
        if (!is_array($settings)) {
            return '';
        }

        $api_key = isset($settings['api_key']) ? trim((string) $settings['api_key']) : '';
        if ('' !== $api_key || !self::has_legacy_credentials($settings)) {
            return '';
        }

        list($app_id, $password) = self::legacy_credentials($settings);
        $state = self::get_state();
        if (empty($state['error']) || empty($state['hash'])
            || $state['hash'] !== self::credentials_hash($app_id, $password, self::is_live($settings))) {
            return '';
        }

        return (string) $state['error'];
    }

    public static function is_live($settings)
    {
        return !(isset($settings['production_mode']) && 'sandbox' === $settings['production_mode']);
    }

    /**
     * Sign in on the API v1 and create a key there.
     *
     * @return string
     * @throws WC_Cocolis_Api_Exception
     */
    private static function request_api_key($app_id, $password, $live)
    {
        $base_url = WC_Cocolis_Api_Client::get_api_url($live) . '/api/v1/';
        // Runs at most once per back-off period, but possibly while a customer waits for the cart.
        $timeout = (is_admin() || (defined('DOING_CRON') && DOING_CRON)) ? 10 : 5;
        $user_agent = 'cocolis-woocommerce/' . (defined('WC_COCOLIS_VERSION') ? WC_COCOLIS_VERSION : 'unknown');

        $sign_in = wp_remote_post($base_url . 'app_auth/sign_in', array(
            'timeout' => $timeout,
            'redirection' => 0,
            'user-agent' => $user_agent,
            'headers' => array('Accept' => 'application/json'),
            'body' => array('app_id' => $app_id, 'password' => $password),
        ));
        self::check_response($sign_in);

        $auth_headers = array('Accept' => 'application/json', 'token-type' => 'Bearer');
        foreach (array('access-token', 'client', 'uid', 'expiry') as $header) {
            $value = wp_remote_retrieve_header($sign_in, $header);
            if (is_array($value)) {
                $value = reset($value);
            }
            $auth_headers[$header] = (string) $value;
        }
        if ('' === $auth_headers['access-token'] || '' === $auth_headers['client'] || '' === $auth_headers['uid']) {
            throw new WC_Cocolis_Api_Exception('Unexpected response when signing in.', 200, 'unexpected_response');
        }

        $creation = wp_remote_post($base_url . 'applications/api_keys', array(
            'timeout' => $timeout,
            'redirection' => 0,
            'user-agent' => $user_agent,
            'headers' => $auth_headers,
        ));
        self::check_response($creation);

        $body = json_decode((string) wp_remote_retrieve_body($creation), true);
        $token = '';
        if (is_array($body)) {
            if (isset($body['token'])) {
                $token = $body['token'];
            } elseif (isset($body['data']['token'])) {
                $token = $body['data']['token'];
            }
        }
        if (!is_string($token) || '' === trim($token)) {
            throw new WC_Cocolis_Api_Exception('Unexpected response when creating the API key.', 200, 'unexpected_response');
        }

        return trim($token);
    }

    /**
     * @param array|WP_Error $response
     * @throws WC_Cocolis_Api_Exception
     */
    private static function check_response($response)
    {
        if (is_wp_error($response)) {
            throw new WC_Cocolis_Api_Exception($response->get_error_message(), 0, 'http_request_failed');
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            // The body is not relayed: it is not meant for the merchant, and the request carried credentials.
            throw new WC_Cocolis_Api_Exception('HTTP ' . $status, $status);
        }
    }

    private static function error_for(WC_Cocolis_Api_Exception $e)
    {
        if ($e->is_unauthorized()) {
            return self::ERROR_UNAUTHORIZED;
        }

        return $e->is_unavailable() ? self::ERROR_UNAVAILABLE : self::ERROR_REFUSED;
    }

    /**
     * Exception thrown to the callers: refused credentials read as an
     * authentication failure, anything else as a temporary one.
     */
    private static function exception_for($error, $previous = null)
    {
        $message = __('No Cocolis API key could be created from the former app-id / password. Please enter an API key in the Cocolis settings.', 'cocolis');
        if ($previous instanceof WC_Cocolis_Api_Exception) {
            $message .= ' (' . $previous->getMessage() . ')';
        }

        if (self::ERROR_UNAUTHORIZED === $error) {
            return new WC_Cocolis_Api_Exception($message, 401, 'api_key_migration_unauthorized');
        }

        // Not reported as a 403: for the callers that means "account not allowed to manage webhooks".
        return new WC_Cocolis_Api_Exception($message, 0, 'api_key_migration_' . $error);
    }

    private static function get_state()
    {
        $state = get_option(self::STATE_OPTION, array());

        return is_array($state) ? $state : array();
    }

    private static function save_state($hash, $attempts, $error)
    {
        // Refused credentials will not fix themselves: only check again once a day.
        $delays = array(5 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS, DAY_IN_SECONDS);
        $delay = self::ERROR_UNAVAILABLE === $error ? $delays[min(max(1, (int) $attempts), count($delays)) - 1] : DAY_IN_SECONDS;

        update_option(self::STATE_OPTION, array(
            'hash' => $hash,
            'attempts' => (int) $attempts,
            'error' => $error,
            'next_attempt' => time() + $delay,
        ), false);
    }

    /**
     * Fingerprint of the credentials and their environment: the back-off starts
     * over when any of them changes.
     */
    private static function credentials_hash($app_id, $password, $live)
    {
        return wp_hash(($live ? 'production' : 'sandbox') . '|' . trim((string) $app_id) . '|' . (string) $password);
    }

    /**
     * Settings as stored in the database, bypassing what this request cached.
     */
    private static function fresh_settings()
    {
        wp_cache_delete(self::SETTINGS_OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');

        $settings = get_option(self::SETTINGS_OPTION, array());

        return is_array($settings) ? $settings : array();
    }

    private static function stored_key()
    {
        $settings = self::fresh_settings();

        return isset($settings['api_key']) ? trim((string) $settings['api_key']) : '';
    }

    private static function pending_key($hash)
    {
        $key = get_transient(self::PENDING_KEY_TRANSIENT . $hash);

        return !empty($key) && is_string($key) ? $key : '';
    }

    private static function wait_for_key($hash)
    {
        $deadline = microtime(true) + self::LOCK_WAIT_IN_SECONDS;

        do {
            usleep(300000);

            $key = self::stored_key();
            if ('' === $key) {
                // fresh_settings() just dropped the cached options, transients included.
                $key = self::pending_key($hash);
            }
            if ('' !== $key) {
                return $key;
            }
        } while (microtime(true) < $deadline);

        return '';
    }

    /**
     * Same approach as WP_Upgrader::create_lock(): the INSERT IGNORE only
     * succeeds for one of several concurrent requests.
     */
    private static function acquire_lock()
    {
        global $wpdb;

        $query = $wpdb->prepare(
            "INSERT IGNORE INTO `$wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no') /* LOCK */",
            self::LOCK_OPTION,
            time()
        );

        if (!$wpdb->query($query)) {
            if (self::is_locked()) {
                return false;
            }

            // Left over by a request that died, or released in the meantime: try once more.
            self::release_lock();
            if (!$wpdb->query($query)) {
                return false;
            }
        }

        return true;
    }

    private static function is_locked()
    {
        wp_cache_delete(self::LOCK_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        $locked_at = get_option(self::LOCK_OPTION);

        return $locked_at && (int) $locked_at > time() - self::LOCK_TIMEOUT_IN_SECONDS;
    }

    private static function release_lock()
    {
        global $wpdb;

        $wpdb->delete($wpdb->options, array('option_name' => self::LOCK_OPTION));
        wp_cache_delete(self::LOCK_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
    }
}
