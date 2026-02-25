<?php
defined('ABSPATH') || exit;

/**
 * Admin settings page with tabs: Connection, Catalog, Stock, Orders, Boxes, Discounts, Currency, Logs.
 */
class MSC_Admin {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_ajax_msc_test_connection', [$this, 'ajax_test_connection']);
        add_action('wp_ajax_msc_load_brands', [$this, 'ajax_load_brands']);
        add_action('wp_ajax_msc_import_catalog', [$this, 'ajax_import_catalog']);
        add_action('wp_ajax_msc_import_stock', [$this, 'ajax_import_stock']);
        add_action('wp_ajax_msc_get_stores', [$this, 'ajax_get_stores']);
        add_action('wp_ajax_msc_clear_logs', [$this, 'ajax_clear_logs']);
    }

    /* ── Menu ─────────────────────────────────────────────────────── */

    public function add_menu() {
        add_submenu_page(
            'woocommerce',
            'МойСклад',
            'МойСклад',
            'manage_woocommerce',
            'msc-settings',
            [$this, 'render_page']
        );
    }

    /* ── Settings registration ────────────────────────────────────── */

    public function register_settings() {
        // Connection
        register_setting('msc_settings', 'msc_api_token');
        // Stock
        register_setting('msc_settings', 'msc_stock_mode');        // total | by_store
        register_setting('msc_settings', 'msc_stock_store_id');
        register_setting('msc_settings', 'msc_stock_schedule');    // disabled | hourly | twicedaily | daily
        // Orders
        register_setting('msc_settings', 'msc_order_auto_export'); // yes | no
        register_setting('msc_settings', 'msc_order_trigger');     // created | processing | completed
        // Boxes
        register_setting('msc_settings', 'msc_boxes_enabled');     // yes | no
        register_setting('msc_settings', 'msc_boxes_label_piece'); // default "Штуки"
        register_setting('msc_settings', 'msc_boxes_label_box');   // default "Коробки"
        // Discounts
        register_setting('msc_settings', 'msc_discount_enabled');  // yes | no
        // Currency
        register_setting('msc_settings', 'msc_usd_rate');          // decimal
        register_setting('msc_settings', 'msc_usd_rounding');      // int (decimals)
        // Brands
        register_setting('msc_settings', 'msc_selected_brands');   // serialised array
        register_setting('msc_settings', 'msc_show_brand_on_card');// yes | no
        // Debug
        register_setting('msc_settings', 'msc_debug_mode');        // yes | no
    }

    /* ── Assets ───────────────────────────────────────────────────── */

    public function enqueue_assets($hook) {
        if (strpos($hook, 'msc-settings') === false) {
            return;
        }
        wp_enqueue_style('msc-admin', MSC_PLUGIN_URL . 'assets/css/admin.css', [], MSC_VERSION);
        wp_enqueue_script('msc-admin', MSC_PLUGIN_URL . 'assets/js/admin.js', ['jquery'], MSC_VERSION, true);
        wp_localize_script('msc-admin', 'msc_admin', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('msc_admin_nonce'),
        ]);
    }

    /* ── Page rendering ───────────────────────────────────────────── */

    public function render_page() {
        $tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'connection';
        $tabs = [
            'connection' => 'Подключение',
            'catalog'    => 'Каталог',
            'stock'      => 'Остатки',
            'orders'     => 'Заказы',
            'boxes'      => 'Коробки',
            'discounts'  => 'Скидки',
            'currency'   => 'Валюты',
            'logs'       => 'Логи',
        ];
        ?>
        <div class="wrap msc-wrap">
            <h1>МойСклад — Настройки</h1>
            <nav class="nav-tab-wrapper">
                <?php foreach ($tabs as $slug => $label) : ?>
                    <a href="<?php echo esc_url(add_query_arg(['page' => 'msc-settings', 'tab' => $slug], admin_url('admin.php'))); ?>"
                       class="nav-tab <?php echo $tab === $slug ? 'nav-tab-active' : ''; ?>">
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </nav>
            <div class="msc-tab-content">
                <?php
                $method = 'tab_' . $slug;
                if ($tab && method_exists($this, 'tab_' . $tab)) {
                    $this->{'tab_' . $tab}();
                }
                ?>
            </div>
        </div>
        <?php
    }

    /* ── Tab: Connection ──────────────────────────────────────────── */

    private function tab_connection() {
        ?>
        <form method="post" action="options.php">
            <?php settings_fields('msc_settings'); ?>
            <table class="form-table">
                <tr>
                    <th>API-токен МойСклад</th>
                    <td>
                        <input type="password" name="msc_api_token" id="msc_api_token"
                               value="<?php echo esc_attr(get_option('msc_api_token', '')); ?>"
                               class="regular-text" autocomplete="off" />
                        <p class="description">Bearer-токен из настроек МС.</p>
                    </td>
                </tr>
                <tr>
                    <th>Режим отладки</th>
                    <td>
                        <label>
                            <input type="checkbox" name="msc_debug_mode" value="yes"
                                <?php checked(get_option('msc_debug_mode'), 'yes'); ?> />
                            Включить подробное логирование (debug)
                        </label>
                    </td>
                </tr>
            </table>
            <?php submit_button('Сохранить'); ?>
        </form>
        <hr />
        <button type="button" class="button button-secondary" id="msc-test-connection">Проверить соединение</button>
        <span id="msc-connection-result"></span>
        <?php
    }

    /* ── Tab: Catalog (brands + import) ───────────────────────────── */

    private function tab_catalog() {
        $brands   = get_option('msc_available_brands', []);
        $selected = (array) get_option('msc_selected_brands', []);
        ?>
        <h2>Бренды</h2>
        <button type="button" class="button" id="msc-load-brands">Загрузить бренды из МС</button>
        <span id="msc-brands-status"></span>

        <?php if (!empty($brands)) : ?>
            <form method="post" action="options.php">
                <?php settings_fields('msc_settings'); ?>
                <table class="form-table">
                    <tr>
                        <th>Выбранные бренды для импорта</th>
                        <td>
                            <fieldset>
                                <?php foreach ($brands as $brand) : ?>
                                    <label style="display:block;margin-bottom:4px;">
                                        <input type="checkbox" name="msc_selected_brands[]"
                                               value="<?php echo esc_attr($brand); ?>"
                                            <?php checked(in_array($brand, $selected, true)); ?> />
                                        <?php echo esc_html($brand); ?>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                        </td>
                    </tr>
                    <tr>
                        <th>Показывать бренд на карточке товара</th>
                        <td>
                            <label>
                                <input type="checkbox" name="msc_show_brand_on_card" value="yes"
                                    <?php checked(get_option('msc_show_brand_on_card'), 'yes'); ?> />
                                Да
                            </label>
                        </td>
                    </tr>
                </table>
                <?php submit_button('Сохранить бренды'); ?>
            </form>
        <?php endif; ?>

        <hr />
        <h2>Импорт каталога</h2>
        <button type="button" class="button button-primary" id="msc-import-catalog">Импорт каталога</button>
        <div id="msc-import-progress" style="margin-top:10px;"></div>
        <?php
    }

    /* ── Tab: Stock ────────────────────────────────────────────────── */

    private function tab_stock() {
        $mode     = get_option('msc_stock_mode', 'total');
        $store_id = get_option('msc_stock_store_id', '');
        $schedule = get_option('msc_stock_schedule', 'disabled');
        ?>
        <form method="post" action="options.php">
            <?php settings_fields('msc_settings'); ?>
            <table class="form-table">
                <tr>
                    <th>Режим остатков</th>
                    <td>
                        <select name="msc_stock_mode" id="msc_stock_mode">
                            <option value="total" <?php selected($mode, 'total'); ?>>Суммарно</option>
                            <option value="by_store" <?php selected($mode, 'by_store'); ?>>По складу</option>
                        </select>
                    </td>
                </tr>
                <tr id="msc-store-row" style="<?php echo $mode === 'by_store' ? '' : 'display:none'; ?>">
                    <th>Склад</th>
                    <td>
                        <select name="msc_stock_store_id" id="msc_stock_store_id">
                            <option value="">— загрузите склады —</option>
                        </select>
                        <button type="button" class="button" id="msc-load-stores">Загрузить склады</button>
                        <?php if ($store_id) : ?>
                            <p class="description">Сохранённый ID склада: <?php echo esc_html($store_id); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th>Расписание</th>
                    <td>
                        <select name="msc_stock_schedule">
                            <option value="disabled" <?php selected($schedule, 'disabled'); ?>>Отключено</option>
                            <option value="hourly" <?php selected($schedule, 'hourly'); ?>>Каждый час</option>
                            <option value="twicedaily" <?php selected($schedule, 'twicedaily'); ?>>2 раза в день</option>
                            <option value="daily" <?php selected($schedule, 'daily'); ?>>Ежедневно</option>
                        </select>
                    </td>
                </tr>
            </table>
            <?php submit_button('Сохранить'); ?>
        </form>
        <hr />
        <button type="button" class="button button-primary" id="msc-import-stock">Импорт остатков</button>
        <div id="msc-stock-progress" style="margin-top:10px;"></div>
        <?php
    }

    /* ── Tab: Orders ──────────────────────────────────────────────── */

    private function tab_orders() {
        $auto    = get_option('msc_order_auto_export', 'no');
        $trigger = get_option('msc_order_trigger', 'processing');
        ?>
        <form method="post" action="options.php">
            <?php settings_fields('msc_settings'); ?>
            <table class="form-table">
                <tr>
                    <th>Автоэкспорт заказов в МС</th>
                    <td>
                        <label>
                            <input type="checkbox" name="msc_order_auto_export" value="yes"
                                <?php checked($auto, 'yes'); ?> />
                            Включить
                        </label>
                    </td>
                </tr>
                <tr>
                    <th>Триггер экспорта</th>
                    <td>
                        <select name="msc_order_trigger">
                            <option value="created" <?php selected($trigger, 'created'); ?>>При создании заказа</option>
                            <option value="processing" <?php selected($trigger, 'processing'); ?>>При статусе «В обработке»</option>
                            <option value="completed" <?php selected($trigger, 'completed'); ?>>При статусе «Выполнен»</option>
                        </select>
                    </td>
                </tr>
            </table>
            <?php submit_button('Сохранить'); ?>
        </form>
        <?php
    }

    /* ── Tab: Boxes ───────────────────────────────────────────────── */

    private function tab_boxes() {
        $enabled    = get_option('msc_boxes_enabled', 'no');
        $label_pcs  = get_option('msc_boxes_label_piece', 'Штуки');
        $label_box  = get_option('msc_boxes_label_box', 'Коробки');
        ?>
        <form method="post" action="options.php">
            <?php settings_fields('msc_settings'); ?>
            <table class="form-table">
                <tr>
                    <th>Коробочный режим</th>
                    <td>
                        <label>
                            <input type="checkbox" name="msc_boxes_enabled" value="yes"
                                <?php checked($enabled, 'yes'); ?> />
                            Включить глобально
                        </label>
                    </td>
                </tr>
                <tr>
                    <th>Подпись «Штуки»</th>
                    <td><input type="text" name="msc_boxes_label_piece" value="<?php echo esc_attr($label_pcs); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th>Подпись «Коробки»</th>
                    <td><input type="text" name="msc_boxes_label_box" value="<?php echo esc_attr($label_box); ?>" class="regular-text" /></td>
                </tr>
            </table>
            <?php submit_button('Сохранить'); ?>
        </form>
        <?php
    }

    /* ── Tab: Discounts ───────────────────────────────────────────── */

    private function tab_discounts() {
        $enabled = get_option('msc_discount_enabled', 'no');
        ?>
        <form method="post" action="options.php">
            <?php settings_fields('msc_settings'); ?>
            <table class="form-table">
                <tr>
                    <th>Персональная скидка %</th>
                    <td>
                        <label>
                            <input type="checkbox" name="msc_discount_enabled" value="yes"
                                <?php checked($enabled, 'yes'); ?> />
                            Включить (поле появится в профиле пользователя)
                        </label>
                    </td>
                </tr>
            </table>
            <?php submit_button('Сохранить'); ?>
        </form>
        <?php
    }

    /* ── Tab: Currency ────────────────────────────────────────────── */

    private function tab_currency() {
        $rate     = get_option('msc_usd_rate', '');
        $rounding = get_option('msc_usd_rounding', '2');
        ?>
        <form method="post" action="options.php">
            <?php settings_fields('msc_settings'); ?>
            <table class="form-table">
                <tr>
                    <th>Курс USD (1 USD = ? KZT)</th>
                    <td><input type="number" step="0.01" name="msc_usd_rate" value="<?php echo esc_attr($rate); ?>" class="regular-text" /></td>
                </tr>
                <tr>
                    <th>Округление (знаков после запятой)</th>
                    <td><input type="number" min="0" max="4" name="msc_usd_rounding" value="<?php echo esc_attr($rounding); ?>" /></td>
                </tr>
            </table>
            <?php submit_button('Сохранить'); ?>
        </form>
        <p class="description">Shortcode переключателя: <code>[msc_currency_switcher]</code></p>
        <?php
    }

    /* ── Tab: Logs ─────────────────────────────────────────────────── */

    private function tab_logs() {
        $ctx  = isset($_GET['log_context']) ? sanitize_key($_GET['log_context']) : '';
        $logs = MSC_Logger::get_logs($ctx, 50);
        ?>
        <h2>Лог операций</h2>
        <form method="get" style="margin-bottom:10px;">
            <input type="hidden" name="page" value="msc-settings" />
            <input type="hidden" name="tab" value="logs" />
            <select name="log_context">
                <option value="">Все</option>
                <?php foreach (['import', 'export', 'api', 'brands', 'stock', 'order', 'general'] as $c) : ?>
                    <option value="<?php echo $c; ?>" <?php selected($ctx, $c); ?>><?php echo $c; ?></option>
                <?php endforeach; ?>
            </select>
            <button class="button">Фильтр</button>
        </form>
        <button type="button" class="button" id="msc-clear-logs" data-context="<?php echo esc_attr($ctx); ?>">Очистить логи</button>
        <table class="widefat striped" style="margin-top:10px;">
            <thead>
                <tr><th>Дата</th><th>Уровень</th><th>Контекст</th><th>Сообщение</th><th>Детали</th></tr>
            </thead>
            <tbody>
                <?php if (empty($logs)) : ?>
                    <tr><td colspan="5">Нет записей.</td></tr>
                <?php else : ?>
                    <?php foreach ($logs as $row) : ?>
                        <tr>
                            <td><?php echo esc_html($row['created_at']); ?></td>
                            <td><span class="msc-log-<?php echo esc_attr($row['level']); ?>"><?php echo esc_html($row['level']); ?></span></td>
                            <td><?php echo esc_html($row['context']); ?></td>
                            <td><?php echo esc_html($row['message']); ?></td>
                            <td><code style="max-width:300px;display:block;overflow:auto;font-size:11px;"><?php echo esc_html($row['details']); ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
        <?php
    }

    /* ══════════════════════════════════════════════════════════════
     * AJAX handlers
     * ══════════════════════════════════════════════════════════════ */

    public function ajax_test_connection() {
        check_ajax_referer('msc_admin_nonce', 'nonce');
        $result = MSC_Api::test_connection();
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        MSC_Logger::info('api', 'Соединение с МойСклад успешно');
        wp_send_json_success(['message' => 'Соединение установлено!']);
    }

    public function ajax_load_brands() {
        check_ajax_referer('msc_admin_nonce', 'nonce');
        $brands = MSC_Brands::fetch_brands_from_ms();
        if (is_wp_error($brands)) {
            wp_send_json_error(['message' => $brands->get_error_message()]);
        }
        update_option('msc_available_brands', $brands);
        MSC_Logger::info('brands', 'Загружено брендов: ' . count($brands));
        wp_send_json_success(['brands' => $brands, 'message' => 'Загружено: ' . count($brands) . ' брендов']);
    }

    public function ajax_import_catalog() {
        check_ajax_referer('msc_admin_nonce', 'nonce');
        $result = MSC_Import_Catalog::run();
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        wp_send_json_success($result);
    }

    public function ajax_import_stock() {
        check_ajax_referer('msc_admin_nonce', 'nonce');
        $result = MSC_Import_Stock::run();
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        wp_send_json_success($result);
    }

    public function ajax_get_stores() {
        check_ajax_referer('msc_admin_nonce', 'nonce');
        $stores = MSC_Api::get_stores();
        if (is_wp_error($stores)) {
            wp_send_json_error(['message' => $stores->get_error_message()]);
        }
        $list = [];
        foreach ($stores as $s) {
            $list[] = [
                'id'   => MSC_Api::extract_uuid($s['meta']['href']),
                'name' => $s['name'],
            ];
        }
        wp_send_json_success(['stores' => $list]);
    }

    public function ajax_clear_logs() {
        check_ajax_referer('msc_admin_nonce', 'nonce');
        $ctx = isset($_POST['context']) ? sanitize_key($_POST['context']) : '';
        MSC_Logger::clear($ctx);
        wp_send_json_success(['message' => 'Логи очищены']);
    }
}
