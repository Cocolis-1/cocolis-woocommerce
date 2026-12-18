<?php

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

use Cocolis\ApiV2\ObjectSerializer;
use Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Create;
use Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2CreateRequest;
use Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Update;
use Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2UpdateRequest;
use Cocolis\ApiV2\Model\CanMatchPublicV2Location;
use Cocolis\ApiV2\Model\CanMatchPublicV2Request;
use Cocolis\ApiV2\Model\RidePublicV2Create;
use Cocolis\ApiV2\Model\RidePublicV2CreateRequest;

/**
 * Error returned by the Cocolis API, or raised while trying to reach it.
 */
class WC_Cocolis_Api_Exception extends Exception
{
    private $http_status;
    private $api_code;

    /**
     * @param string $message     Human readable message, safe to display to the merchant.
     * @param int    $http_status HTTP status, 0 when the API could not be reached.
     * @param string $api_code    Value of the "code" field of the API answer, when any.
     */
    public function __construct($message, $http_status = 0, $api_code = '')
    {
        parent::__construct((string) $message);
        $this->http_status = (int) $http_status;
        $this->api_code = (string) $api_code;
    }

    public function get_http_status()
    {
        return $this->http_status;
    }

    public function get_api_code()
    {
        return $this->api_code;
    }

    /**
     * The API key is missing or not recognized.
     */
    public function is_unauthorized()
    {
        return 401 === $this->http_status;
    }

    /**
     * The API key is valid, but its account is not allowed to use the resource.
     */
    public function is_forbidden()
    {
        return 403 === $this->http_status;
    }

    public function is_unprocessable()
    {
        return 422 === $this->http_status;
    }

    /**
     * Network failure, timeout or server-side error: worth retrying later.
     */
    public function is_unavailable()
    {
        return 0 === $this->http_status || $this->http_status >= 500;
    }
}

/**
 * Client for the Cocolis public API v2.
 *
 * Requests are sent with the WordPress HTTP API, and the answers are mapped on
 * the models of the generated client (Cocolis\ApiV2\Model).
 */
class WC_Cocolis_Api_Client
{
    const PRODUCTION_URL = 'https://api.cocolis.fr';
    const SANDBOX_URL = 'https://sandbox-api.cocolis.fr';

    const FRONTEND_PRODUCTION_URL = 'https://www.cocolis.fr';
    const FRONTEND_SANDBOX_URL = 'https://sandbox.cocolis.fr';

    const DEFAULT_TIMEOUT = 10;
    // Shipping rates are computed while the customer waits for the cart or the checkout.
    const CAN_MATCH_TIMEOUT = 8;
    // The ride creation geocodes both addresses, and is safe to replay thanks to the idempotency key.
    const CREATE_RIDE_TIMEOUT = 15;

    const WEBHOOKS_PER_PAGE = 100;
    const WEBHOOKS_MAX_PAGES = 10;

    private $api_key;
    private $live;

    /**
     * @param string $api_key
     * @param bool   $live True for production, false for the sandbox.
     */
    public function __construct($api_key, $live)
    {
        $this->api_key = (string) $api_key;
        $this->live = (bool) $live;
    }

    public function is_live()
    {
        return $this->live;
    }

    public static function get_api_url($live)
    {
        return $live ? self::PRODUCTION_URL : self::SANDBOX_URL;
    }

    public static function get_frontend_url($live)
    {
        return $live ? self::FRONTEND_PRODUCTION_URL : self::FRONTEND_SANDBOX_URL;
    }

    /**
     * Request a quotation.
     *
     * @param string   $from_postal_code
     * @param string   $to_postal_code
     * @param float    $volume         In cubic meters.
     * @param int|null $external_price Value of the goods, in cents.
     * @return \Cocolis\ApiV2\Model\CanMatchPublicV2Default
     */
    public function can_match($from_postal_code, $to_postal_code, $volume, $external_price = null)
    {
        $params = array(
            'from' => new CanMatchPublicV2Location(array('postal_code' => (string) $from_postal_code)),
            'to' => new CanMatchPublicV2Location(array('postal_code' => (string) $to_postal_code)),
            'volume' => (float) $volume,
        );
        if (!empty($external_price)) {
            $params['external_price'] = (int) $external_price;
        }

        $response = $this->request('POST', '/rides/can_match', new CanMatchPublicV2Request($params), self::CAN_MATCH_TIMEOUT);

        return $this->hydrate_data($response, '\Cocolis\ApiV2\Model\CanMatchPublicV2Default');
    }

    /**
     * @param \Cocolis\ApiV2\Model\RidePublicV2Create $ride
     * @return \Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed
     */
    public function create_ride(RidePublicV2Create $ride)
    {
        $response = $this->request('POST', '/rides', new RidePublicV2CreateRequest(array('ride' => $ride)), self::CREATE_RIDE_TIMEOUT);

        return $this->hydrate_data($response, '\Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed');
    }

    /**
     * @param int|string $ride_id
     * @return \Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed
     */
    public function get_ride($ride_id)
    {
        $response = $this->request('GET', '/rides/' . rawurlencode((string) $ride_id));

        return $this->hydrate_data($response, '\Cocolis\ApiV2\Model\RidePublicV2OwnedDetailed');
    }

    /**
     * @param int|string $ride_id
     */
    public function delete_ride($ride_id)
    {
        $this->request('DELETE', '/rides/' . rawurlencode((string) $ride_id));
    }

    /**
     * @return \Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default[]
     */
    public function get_webhooks()
    {
        $webhooks = array();

        for ($page = 1; $page <= self::WEBHOOKS_MAX_PAGES; $page++) {
            $response = $this->request('GET', '/webhooks?page=' . $page . '&per_page=' . self::WEBHOOKS_PER_PAGE);
            $items = isset($response['data']) && is_array($response['data']) ? $response['data'] : array();

            foreach ($items as $item) {
                $webhook = self::hydrate($item, '\Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default');
                if ($webhook) {
                    $webhooks[] = $webhook;
                }
            }

            // The list is only followed when the API says there are more pages.
            $metadata = isset($response['metadata']) && is_array($response['metadata']) ? $response['metadata'] : array();
            if (empty($items) || !isset($metadata['total_count'], $metadata['current_page'], $metadata['per_page'])) {
                break;
            }
            if ((int) $metadata['current_page'] * (int) $metadata['per_page'] >= (int) $metadata['total_count']) {
                break;
            }
        }

        return $webhooks;
    }

    /**
     * @return \Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default
     */
    public function create_webhook($event, $url, $active = true)
    {
        $webhook = new ApiApplicationWebhookPublicV2Create(array('event' => $event, 'url' => $url, 'active' => (bool) $active));
        $response = $this->request('POST', '/webhooks', new ApiApplicationWebhookPublicV2CreateRequest(array('webhook' => $webhook)));

        return $this->hydrate_data($response, '\Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default');
    }

    /**
     * @return \Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default
     */
    public function update_webhook($webhook_id, $event, $url, $active = true)
    {
        $webhook = new ApiApplicationWebhookPublicV2Update(array('event' => $event, 'url' => $url, 'active' => (bool) $active));
        $response = $this->request(
            'PUT',
            '/webhooks/' . rawurlencode((string) $webhook_id),
            new ApiApplicationWebhookPublicV2UpdateRequest(array('webhook' => $webhook))
        );

        return $this->hydrate_data($response, '\Cocolis\ApiV2\Model\ApiApplicationWebhookPublicV2Default');
    }

    /**
     * Fetch the secret used to sign webhook payloads (X-Cocolis-Signature header).
     *
     * @return string
     */
    public function get_webhook_signing_secret()
    {
        $response = $this->request('GET', '/application/webhook_signing_secret');

        if (!isset($response['data']['webhook_signing_secret']) || !is_string($response['data']['webhook_signing_secret'])) {
            throw new WC_Cocolis_Api_Exception('Unexpected response when fetching the webhook signing secret.', 200, 'unexpected_response');
        }

        return $response['data']['webhook_signing_secret'];
    }

    /**
     * Send a request to the API and return the decoded answer envelope
     * (code, message, display_message, data, metadata).
     *
     * @param string     $method
     * @param string     $path    Path below /api/v2, with its query string when any.
     * @param mixed      $body    Model or array sent as JSON, null for no body.
     * @param int|null   $timeout In seconds.
     * @return array
     * @throws WC_Cocolis_Api_Exception
     */
    public function request($method, $path, $body = null, $timeout = null)
    {
        if ('' === $this->api_key) {
            throw new WC_Cocolis_Api_Exception(__('No Cocolis API key is configured.', 'cocolis'), 401, 'missing_api_key');
        }

        /**
         * Filters the timeout, in seconds, of a request to the Cocolis API.
         *
         * @param int    $timeout
         * @param string $method
         * @param string $path
         */
        $timeout = (int) apply_filters('cocolis_api_timeout', null === $timeout ? self::DEFAULT_TIMEOUT : $timeout, $method, $path);

        $args = array(
            'method' => $method,
            'timeout' => max(1, $timeout),
            'redirection' => 0,
            'user-agent' => 'cocolis-woocommerce/' . (defined('WC_COCOLIS_VERSION') ? WC_COCOLIS_VERSION : 'unknown'),
            'headers' => array(
                'X-API-KEY' => $this->api_key,
                'Accept' => 'application/json',
            ),
        );

        if (null !== $body) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode(ObjectSerializer::sanitizeForSerialization($body));
        }

        $response = wp_remote_request(self::get_api_url($this->live) . '/api/v2' . $path, $args);

        if (is_wp_error($response)) {
            throw new WC_Cocolis_Api_Exception($response->get_error_message(), 0, 'http_request_failed');
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($decoded)) {
            $decoded = array();
        }

        if ($status < 200 || $status >= 300) {
            throw new WC_Cocolis_Api_Exception(
                self::error_message($decoded, $status),
                $status,
                isset($decoded['code']) && is_scalar($decoded['code']) ? (string) $decoded['code'] : ''
            );
        }

        return $decoded;
    }

    /**
     * Build a readable message from an error envelope. The readable text is
     * usually in display_message, with message left null.
     */
    private static function error_message(array $decoded, $status)
    {
        $parts = array();

        foreach (array('display_message', 'message', 'error') as $key) {
            if (!empty($decoded[$key]) && is_string($decoded[$key])) {
                $parts[] = $decoded[$key];
                break;
            }
        }

        // Validation errors come as { field: [messages] } in data.
        if (isset($decoded['data']) && is_array($decoded['data'])) {
            foreach ($decoded['data'] as $field => $messages) {
                $messages = array_filter((array) $messages, 'is_scalar');
                if (!empty($messages)) {
                    $parts[] = (is_string($field) ? $field . ': ' : '') . implode(', ', $messages);
                }
            }
        }

        if (empty($parts) && !empty($decoded['code']) && is_scalar($decoded['code'])) {
            $parts[] = (string) $decoded['code'];
        }

        if (empty($parts)) {
            $parts[] = 'HTTP ' . $status;
        }

        return implode(' — ', $parts);
    }

    private function hydrate_data(array $response, $type)
    {
        $model = self::hydrate(isset($response['data']) ? $response['data'] : null, $type);

        if (!is_object($model)) {
            throw new WC_Cocolis_Api_Exception('Unexpected response from the Cocolis API.', 200, 'unexpected_response');
        }

        return $model;
    }

    /**
     * Map decoded JSON on a generated model.
     *
     * Unlike the generated ObjectSerializer::deserialize(), this never throws:
     * unknown enum values are kept as they are, and missing or invalid fields
     * are left null, so that the plugin keeps working when the API evolves.
     *
     * @param mixed  $data Decoded JSON (associative arrays).
     * @param string $type Type as declared by the generated models.
     * @return mixed
     */
    public static function hydrate($data, $type)
    {
        if (null === $data) {
            return null;
        }

        if ('[]' === substr($type, -2)) {
            $item_type = substr($type, 0, -2);
            $items = array();
            foreach (is_array($data) ? $data : array() as $item) {
                $items[] = self::hydrate($item, $item_type);
            }
            return $items;
        }

        if (preg_match('/^array<[^,]+,(.+)>$/', $type, $matches)) {
            $items = array();
            foreach (is_array($data) ? $data : array() as $key => $item) {
                $items[$key] = self::hydrate($item, $matches[1]);
            }
            return $items;
        }

        switch ($type) {
            case 'int':
            case 'integer':
                if (!is_numeric($data)) {
                    return null;
                }
                // Some amounts are documented as integers but answered as floats.
                return (float) $data == (int) $data ? (int) $data : (float) $data;
            case 'float':
            case 'double':
            case 'number':
                return is_numeric($data) ? (float) $data : null;
            case 'bool':
            case 'boolean':
                return is_scalar($data) ? (bool) $data : null;
            case 'string':
                return is_scalar($data) ? (string) $data : null;
            case '\DateTime':
                try {
                    return is_string($data) && '' !== $data ? new \DateTime($data) : null;
                } catch (\Exception $e) {
                    return null;
                }
            case '\SplFileObject':
                return null;
            case 'mixed':
            case 'object':
            case 'array':
                return $data;
        }

        if (!class_exists($type)) {
            return $data;
        }

        if (method_exists($type, 'getAllowableEnumValues')) {
            return is_scalar($data) ? $data : null;
        }

        if (!is_array($data) || !method_exists($type, 'openAPITypes')) {
            return null;
        }

        $model = new $type();
        $setters = $type::setters();
        $attributes = $type::attributeMap();

        foreach ($type::openAPITypes() as $property => $property_type) {
            if (!isset($setters[$property], $attributes[$property]) || !isset($data[$attributes[$property]])) {
                continue;
            }

            try {
                $value = self::hydrate($data[$attributes[$property]], $property_type);
                if (null !== $value) {
                    $model->{$setters[$property]}($value);
                }
            } catch (\Throwable $e) {
                // The setters validate enums and formats: an unexpected value must not break the answer.
                continue;
            }
        }

        return $model;
    }
}
