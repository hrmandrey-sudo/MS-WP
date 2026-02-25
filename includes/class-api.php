<?php
defined('ABSPATH') || exit;

/**
 * МойСклад REST API v1.2 wrapper.
 *
 * Docs: https://dev.moysklad.ru/doc/api/remap/1.2/
 */
class MSC_Api {

    private static $instance = null;
    const BASE_URL = 'https://api.moysklad.ru/api/remap/1.2/';
    const LIMIT    = 1000; // max rows per request

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /* ------------------------------------------------------------------
     * Low-level HTTP
     * ----------------------------------------------------------------*/

    private static function get_token() {
        return get_option('msc_api_token', '');
    }

    private static function headers() {
        return [
            'Authorization' => 'Bearer ' . self::get_token(),
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json;charset=utf-8',
        ];
    }

    /**
     * GET request with pagination support.
     *
     * @param string $endpoint  Relative endpoint (e.g. "entity/product").
     * @param array  $params    Query params.
     * @return array|WP_Error   Decoded JSON body or WP_Error.
     */
    public static function get($endpoint, $params = []) {
        $url = self::BASE_URL . ltrim($endpoint, '/');
        if ($params) {
            $url = add_query_arg($params, $url);
        }

        MSC_Logger::debug('api', "GET {$url}");

        $response = wp_remote_get($url, [
            'headers' => self::headers(),
            'timeout' => 30,
        ]);

        return self::handle_response($response, 'GET', $url);
    }

    /**
     * POST request.
     */
    public static function post($endpoint, $body = []) {
        $url = self::BASE_URL . ltrim($endpoint, '/');

        MSC_Logger::debug('api', "POST {$url}", $body);

        $response = wp_remote_post($url, [
            'headers' => self::headers(),
            'body'    => wp_json_encode($body, JSON_UNESCAPED_UNICODE),
            'timeout' => 30,
        ]);

        return self::handle_response($response, 'POST', $url);
    }

    /**
     * PUT request.
     */
    public static function put($endpoint, $body = []) {
        $url = self::BASE_URL . ltrim($endpoint, '/');

        MSC_Logger::debug('api', "PUT {$url}", $body);

        $response = wp_remote_request($url, [
            'method'  => 'PUT',
            'headers' => self::headers(),
            'body'    => wp_json_encode($body, JSON_UNESCAPED_UNICODE),
            'timeout' => 30,
        ]);

        return self::handle_response($response, 'PUT', $url);
    }

    private static function handle_response($response, $method, $url) {
        if (is_wp_error($response)) {
            MSC_Logger::error('api', "{$method} error: " . $response->get_error_message(), ['url' => $url]);
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code >= 400) {
            $msg = isset($body['errors'][0]['error']) ? $body['errors'][0]['error'] : "HTTP {$code}";
            MSC_Logger::error('api', "{$method} {$url} → {$code}: {$msg}", $body);
            return new WP_Error('msc_api_error', $msg, ['status' => $code, 'body' => $body]);
        }

        return $body;
    }

    /* ------------------------------------------------------------------
     * Paginated fetching (handles offset automatically)
     * ----------------------------------------------------------------*/

    /**
     * Fetch ALL rows from a paginated endpoint.
     *
     * @param string $endpoint
     * @param array  $extra_params  Additional query params (filter, expand, etc.).
     * @return array  All rows merged.
     */
    public static function get_all($endpoint, $extra_params = []) {
        $all   = [];
        $offset = 0;

        do {
            $params = array_merge($extra_params, [
                'limit'  => self::LIMIT,
                'offset' => $offset,
            ]);

            $result = self::get($endpoint, $params);
            if (is_wp_error($result)) {
                return $result;
            }

            $rows = isset($result['rows']) ? $result['rows'] : [];
            $all  = array_merge($all, $rows);

            $total = isset($result['meta']['size']) ? (int) $result['meta']['size'] : 0;
            $offset += self::LIMIT;
        } while ($offset < $total);

        return $all;
    }

    /* ------------------------------------------------------------------
     * Convenience helpers
     * ----------------------------------------------------------------*/

    /** Test connection — returns employee info or WP_Error. */
    public static function test_connection() {
        return self::get('entity/employee', ['limit' => 1]);
    }

    /** Get list of warehouses. */
    public static function get_stores() {
        return self::get_all('entity/store');
    }

    /** Get products. */
    public static function get_products($params = []) {
        return self::get_all('entity/product', $params);
    }

    /** Get variants (modifications). */
    public static function get_variants($params = []) {
        return self::get_all('entity/variant', $params);
    }

    /** Get stock report. */
    public static function get_stock($store_id = '') {
        $params = [];
        if ($store_id) {
            $params['filter'] = 'store=' . self::BASE_URL . 'entity/store/' . $store_id;
        }
        return self::get_all('report/stock/all', $params);
    }

    /** Search counterparty by email. */
    public static function find_counterparty_by_email($email) {
        $result = self::get('entity/counterparty', [
            'filter' => 'email=' . $email,
            'limit'  => 1,
        ]);
        if (is_wp_error($result)) {
            return $result;
        }
        return !empty($result['rows'][0]) ? $result['rows'][0] : null;
    }

    /** Create counterparty. */
    public static function create_counterparty($data) {
        return self::post('entity/counterparty', $data);
    }

    /** Create CustomerOrder. */
    public static function create_customer_order($data) {
        return self::post('entity/customerorder', $data);
    }

    /**
     * Extract UUID from an href like
     * "https://api.moysklad.ru/api/remap/1.2/entity/product/xxxxxxxx-..."
     */
    public static function extract_uuid($href) {
        if (preg_match('/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/', $href, $m)) {
            return $m[1];
        }
        return '';
    }
}
