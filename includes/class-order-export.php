<?php
defined('ABSPATH') || exit;

/**
 * Export WooCommerce orders to MoySklad as CustomerOrder documents.
 *
 * Order meta:
 *   ms_export_status       pending|success|error
 *   ms_customerorder_id    UUID of created CustomerOrder
 *   ms_export_error        Last error message
 */
class MSC_Order_Export {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Auto-export hooks
        if (get_option('msc_order_auto_export', 'no') === 'yes') {
            $trigger = get_option('msc_order_trigger', 'processing');
            switch ($trigger) {
                case 'created':
                    add_action('woocommerce_new_order', [$this, 'auto_export'], 20, 1);
                    break;
                case 'processing':
                    add_action('woocommerce_order_status_processing', [$this, 'auto_export'], 20, 1);
                    break;
                case 'completed':
                    add_action('woocommerce_order_status_completed', [$this, 'auto_export'], 20, 1);
                    break;
            }
        }

        // Admin: manual export button + AJAX
        add_action('woocommerce_order_actions', [$this, 'add_order_action']);
        add_action('woocommerce_order_action_msc_export_order', [$this, 'manual_export']);
        add_action('add_meta_boxes', [$this, 'add_meta_box']);
        add_action('wp_ajax_msc_export_single_order', [$this, 'ajax_export_single']);
    }

    /* ── Auto-export callback ─────────────────────────────────────── */

    public function auto_export($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        // Don't re-export
        $status = $order->get_meta('ms_export_status');
        if ($status === 'success') {
            return;
        }

        self::export($order);
    }

    /* ── Manual export via order action dropdown ──────────────────── */

    public function add_order_action($actions) {
        $actions['msc_export_order'] = 'Экспорт в МойСклад';
        return $actions;
    }

    public function manual_export($order) {
        self::export($order);
    }

    /* ── AJAX single order export ─────────────────────────────────── */

    public function ajax_export_single() {
        check_ajax_referer('msc_admin_nonce', 'nonce');

        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        $order = wc_get_order($order_id);
        if (!$order) {
            wp_send_json_error(['message' => 'Заказ не найден.']);
        }

        $result = self::export($order);
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        wp_send_json_success(['message' => 'Заказ экспортирован!', 'ms_id' => $result]);
    }

    /* ── Meta box on order edit screen ────────────────────────────── */

    public function add_meta_box() {
        $screen = class_exists('\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController')
            ? wc_get_page_screen_id('shop-order')
            : 'shop_order';

        add_meta_box(
            'msc_order_export_box',
            'МойСклад',
            [$this, 'render_meta_box'],
            $screen,
            'side',
            'default'
        );
    }

    public function render_meta_box($post_or_order) {
        $order = ($post_or_order instanceof WC_Order) ? $post_or_order : wc_get_order($post_or_order->ID);
        if (!$order) {
            return;
        }

        $status  = $order->get_meta('ms_export_status');
        $ms_id   = $order->get_meta('ms_customerorder_id');
        $error   = $order->get_meta('ms_export_error');

        echo '<div class="msc-order-meta">';

        if ($status === 'success') {
            echo '<p style="color:green;">Экспортирован</p>';
            echo '<p>ID в МС: <code>' . esc_html($ms_id) . '</code></p>';
        } elseif ($status === 'error') {
            echo '<p style="color:red;">Ошибка: ' . esc_html($error) . '</p>';
        } else {
            echo '<p>Не экспортирован</p>';
        }

        echo '<button type="button" class="button msc-export-order-btn" data-order-id="' . esc_attr($order->get_id()) . '">';
        echo $status === 'success' ? 'Повторный экспорт' : 'Экспортировать в МС';
        echo '</button>';
        echo '<span class="msc-export-result"></span>';
        echo '</div>';

        // Inline script for the button
        ?>
        <script>
        jQuery(function($){
            $('.msc-export-order-btn').on('click', function(){
                var $btn = $(this), orderId = $btn.data('order-id');
                $btn.prop('disabled', true).text('Отправка...');
                $.post(ajaxurl, {
                    action: 'msc_export_single_order',
                    nonce: '<?php echo wp_create_nonce('msc_admin_nonce'); ?>',
                    order_id: orderId
                }, function(resp){
                    if(resp.success){
                        $btn.siblings('.msc-export-result').html('<span style="color:green;">'+resp.data.message+'</span>');
                    } else {
                        $btn.siblings('.msc-export-result').html('<span style="color:red;">'+resp.data.message+'</span>');
                    }
                    $btn.prop('disabled', false).text('Экспортировать в МС');
                });
            });
        });
        </script>
        <?php
    }

    /* ══════════════════════════════════════════════════════════════
     * Core export logic
     * ══════════════════════════════════════════════════════════════ */

    /**
     * Export a WC order to MoySklad as CustomerOrder.
     *
     * @param WC_Order $order
     * @return string|WP_Error  MS CustomerOrder UUID or error.
     */
    public static function export($order) {
        $order_id = $order->get_id();
        MSC_Logger::info('export', "Начинаем экспорт заказа #{$order_id}");

        $order->update_meta_data('ms_export_status', 'pending');
        $order->save();

        // 1. Ensure counterparty
        $cp_href = MSC_Counterparty::ensure_counterparty($order);
        if (is_wp_error($cp_href)) {
            self::mark_error($order, $cp_href->get_error_message());
            return $cp_href;
        }

        // 2. Build positions
        $positions = [];
        foreach ($order->get_items() as $item) {
            /** @var WC_Order_Item_Product $item */
            $product_id  = $item->get_variation_id() ?: $item->get_product_id();
            $ms_uuid     = get_post_meta($product_id, '_ms_uuid', true);

            if (!$ms_uuid) {
                MSC_Logger::warning('export', "Товар #{$product_id} не имеет _ms_uuid, пропускаем");
                continue;
            }

            $quantity = $item->get_quantity();
            $price    = (float) $item->get_total() / max(1, $quantity); // price per piece after all discounts

            // MS expects price in kopecks (×100)
            $price_kopecks = (int) round($price * 100);

            $position = [
                'quantity'   => $quantity,
                'price'      => $price_kopecks,
                'assortment' => [
                    'meta' => [
                        'href'      => self::build_assortment_href($ms_uuid, $product_id),
                        'type'      => self::get_assortment_type($product_id),
                        'mediaType' => 'application/json',
                    ],
                ],
            ];

            $positions[] = $position;
        }

        if (empty($positions)) {
            self::mark_error($order, 'Нет позиций с привязкой к МС');
            return new WP_Error('no_positions', 'Нет позиций для экспорта.');
        }

        // 3. Build comment with box info
        $comment = self::build_comment($order);

        // 4. Create CustomerOrder
        $data = [
            'name'         => (string) $order_id,
            'organization' => self::get_organization(),
            'agent'        => [
                'meta' => [
                    'href'      => $cp_href,
                    'type'      => 'counterparty',
                    'mediaType' => 'application/json',
                ],
            ],
            'positions'    => $positions,
        ];

        if ($comment) {
            $data['description'] = $comment;
        }

        $result = MSC_Api::create_customer_order($data);
        if (is_wp_error($result)) {
            self::mark_error($order, $result->get_error_message());
            return $result;
        }

        $ms_order_id = MSC_Api::extract_uuid($result['meta']['href']);

        $order->update_meta_data('ms_export_status', 'success');
        $order->update_meta_data('ms_customerorder_id', $ms_order_id);
        $order->update_meta_data('ms_export_error', '');
        $order->save();

        MSC_Logger::info('export', "Заказ #{$order_id} экспортирован. MS ID: {$ms_order_id}");
        return $ms_order_id;
    }

    /* ── Helpers ──────────────────────────────────────────────────── */

    private static function mark_error($order, $message) {
        $order->update_meta_data('ms_export_status', 'error');
        $order->update_meta_data('ms_export_error', $message);
        $order->save();
        MSC_Logger::error('export', "Ошибка экспорта заказа #{$order->get_id()}: {$message}");
    }

    /**
     * Build assortment href — product or variant.
     */
    private static function build_assortment_href($uuid, $product_id) {
        $type = get_post_meta($product_id, '_ms_type', true);
        $entity = ($type === 'variant') ? 'variant' : 'product';
        return MSC_Api::BASE_URL . 'entity/' . $entity . '/' . $uuid;
    }

    private static function get_assortment_type($product_id) {
        $type = get_post_meta($product_id, '_ms_type', true);
        return ($type === 'variant') ? 'variant' : 'product';
    }

    /**
     * Build a comment string with box information.
     */
    private static function build_comment($order) {
        $parts = [];
        $parts[] = 'WooCommerce заказ #' . $order->get_id();

        foreach ($order->get_items() as $item) {
            $mode = $item->get_meta('purchase_mode');
            if ($mode === 'box') {
                $boxes   = $item->get_meta('boxes_count');
                $box_qty = $item->get_meta('box_qty');
                $parts[] = sprintf(
                    '%s: %d коробок × %d шт.',
                    $item->get_name(),
                    $boxes,
                    $box_qty
                );
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Get organization meta (first org from MS).
     * Cached in transient for 1 hour.
     */
    private static function get_organization() {
        $cached = get_transient('msc_organization_meta');
        if ($cached) {
            return $cached;
        }

        $result = MSC_Api::get('entity/organization', ['limit' => 1]);
        if (is_wp_error($result) || empty($result['rows'][0])) {
            // Fallback — will cause MS to use default org
            return [];
        }

        $org = [
            'meta' => $result['rows'][0]['meta'],
        ];

        set_transient('msc_organization_meta', $org, HOUR_IN_SECONDS);
        return $org;
    }
}
