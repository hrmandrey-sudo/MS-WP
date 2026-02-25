<?php
defined('ABSPATH') || exit;

/**
 * Counterparty management — search/create counterparties in MoySklad,
 * link WP users to MS counterparty via _ms_counterparty_id user meta.
 */
class MSC_Counterparty {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Nothing automatic — methods are called from order export
    }

    /**
     * Ensure a counterparty exists in MoySklad for the given WC order.
     *
     * Algorithm:
     * 1. If user has _ms_counterparty_id → return it.
     * 2. Search MS by email → if found, save & return.
     * 3. Create new counterparty → save & return.
     *
     * @param WC_Order $order
     * @return string|WP_Error  Counterparty href (for use in CustomerOrder) or error.
     */
    public static function ensure_counterparty($order) {
        $user_id = $order->get_user_id();
        $email   = $order->get_billing_email();

        if (!$email) {
            return new WP_Error('no_email', 'У заказа отсутствует email.');
        }

        // 1. Check saved counterparty ID
        if ($user_id) {
            $saved_id = get_user_meta($user_id, '_ms_counterparty_id', true);
            if ($saved_id) {
                MSC_Logger::debug('order', "Используем сохранённый контрагент: {$saved_id}");
                return self::build_href($saved_id);
            }
        }

        // 2. Search by email
        $found = MSC_Api::find_counterparty_by_email($email);
        if (is_wp_error($found)) {
            return $found;
        }

        if ($found) {
            $cp_id = MSC_Api::extract_uuid($found['meta']['href']);
            if ($user_id) {
                update_user_meta($user_id, '_ms_counterparty_id', $cp_id);
            }
            MSC_Logger::info('order', "Контрагент найден по email {$email}: {$cp_id}");
            return $found['meta']['href'];
        }

        // 3. Create new counterparty
        $name = trim($order->get_billing_company());
        if (!$name) {
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        }

        $phone = $order->get_billing_phone();

        // Gather extra info for description
        $desc_parts = [];
        if ($user_id) {
            $instagram = get_user_meta($user_id, '_client_instagram', true);
            $site      = get_user_meta($user_id, '_client_site', true);
            if ($instagram) {
                $desc_parts[] = 'Instagram: ' . $instagram;
            }
            if ($site) {
                $desc_parts[] = 'Сайт: ' . $site;
            }
        }

        $data = [
            'name'         => $name ?: $email,
            'email'        => $email,
            'companyType'  => 'individual',
        ];

        if ($phone) {
            $data['phone'] = $phone;
        }

        if (!empty($desc_parts)) {
            $data['description'] = implode("\n", $desc_parts);
        }

        $result = MSC_Api::create_counterparty($data);
        if (is_wp_error($result)) {
            MSC_Logger::error('order', 'Ошибка создания контрагента: ' . $result->get_error_message());
            return $result;
        }

        $cp_id = MSC_Api::extract_uuid($result['meta']['href']);
        if ($user_id) {
            update_user_meta($user_id, '_ms_counterparty_id', $cp_id);
        }

        MSC_Logger::info('order', "Создан контрагент: {$name} ({$cp_id})");
        return $result['meta']['href'];
    }

    /**
     * Build full counterparty href from UUID.
     */
    private static function build_href($uuid) {
        return MSC_Api::BASE_URL . 'entity/counterparty/' . $uuid;
    }
}
