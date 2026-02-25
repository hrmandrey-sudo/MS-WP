<?php
defined('ABSPATH') || exit;

/**
 * User profile fields — personal discount, MS counterparty link, client info.
 *
 * User meta:
 *   _ms_counterparty_id      string
 *   _client_phone             string
 *   _client_instagram         string
 *   _client_site              string
 *   _client_discount_percent  decimal
 */
class MSC_Admin_User {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Show fields on user edit screen
        add_action('show_user_profile', [$this, 'render_fields']);
        add_action('edit_user_profile', [$this, 'render_fields']);

        // Save fields
        add_action('personal_options_update', [$this, 'save_fields']);
        add_action('edit_user_profile_update', [$this, 'save_fields']);

        // Add column to users list
        add_filter('manage_users_columns', [$this, 'add_columns']);
        add_filter('manage_users_custom_column', [$this, 'render_column'], 10, 3);
    }

    /* ── Profile fields ───────────────────────────────────────────── */

    public function render_fields($user) {
        $discount  = get_user_meta($user->ID, '_client_discount_percent', true);
        $cp_id     = get_user_meta($user->ID, '_ms_counterparty_id', true);
        $phone     = get_user_meta($user->ID, '_client_phone', true);
        $instagram = get_user_meta($user->ID, '_client_instagram', true);
        $site      = get_user_meta($user->ID, '_client_site', true);
        ?>
        <h2>МойСклад — Клиент</h2>
        <table class="form-table">
            <?php if (get_option('msc_discount_enabled', 'no') === 'yes') : ?>
            <tr>
                <th><label for="msc_discount">Персональная скидка, %</label></th>
                <td>
                    <input type="number" id="msc_discount" name="_client_discount_percent"
                           value="<?php echo esc_attr($discount); ?>" min="0" max="100" step="0.1" class="small-text" />
                    <p class="description">Скидка применяется ко всем товарам в корзине.</p>
                </td>
            </tr>
            <?php endif; ?>
            <tr>
                <th><label for="msc_cp">ID контрагента МС</label></th>
                <td>
                    <input type="text" id="msc_cp" name="_ms_counterparty_id"
                           value="<?php echo esc_attr($cp_id); ?>" class="regular-text" />
                    <p class="description">UUID контрагента в МойСклад. Заполняется автоматически при первом заказе.</p>
                </td>
            </tr>
            <tr>
                <th><label for="msc_phone">Телефон клиента</label></th>
                <td>
                    <input type="text" id="msc_phone" name="_client_phone"
                           value="<?php echo esc_attr($phone); ?>" class="regular-text" />
                </td>
            </tr>
            <tr>
                <th><label for="msc_instagram">Instagram</label></th>
                <td>
                    <input type="text" id="msc_instagram" name="_client_instagram"
                           value="<?php echo esc_attr($instagram); ?>" class="regular-text"
                           placeholder="@username" />
                </td>
            </tr>
            <tr>
                <th><label for="msc_site">Сайт клиента</label></th>
                <td>
                    <input type="url" id="msc_site" name="_client_site"
                           value="<?php echo esc_attr($site); ?>" class="regular-text" />
                </td>
            </tr>
        </table>
        <?php
    }

    public function save_fields($user_id) {
        if (!current_user_can('edit_user', $user_id)) {
            return;
        }

        $fields = [
            '_client_discount_percent' => 'sanitize_text_field',
            '_ms_counterparty_id'      => 'sanitize_text_field',
            '_client_phone'            => 'sanitize_text_field',
            '_client_instagram'        => 'sanitize_text_field',
            '_client_site'             => 'esc_url_raw',
        ];

        foreach ($fields as $key => $sanitize) {
            if (isset($_POST[$key])) {
                update_user_meta($user_id, $key, call_user_func($sanitize, $_POST[$key]));
            }
        }
    }

    /* ── Users list column ────────────────────────────────────────── */

    public function add_columns($columns) {
        $columns['msc_discount'] = 'Скидка %';
        return $columns;
    }

    public function render_column($value, $column_name, $user_id) {
        if ($column_name === 'msc_discount') {
            $d = get_user_meta($user_id, '_client_discount_percent', true);
            return $d ? $d . '%' : '—';
        }
        return $value;
    }
}
