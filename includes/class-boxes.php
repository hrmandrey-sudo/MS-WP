<?php
defined('ABSPATH') || exit;

/**
 * Box selling — UI on product page, cart/order calculations.
 *
 * Meta keys on product:
 *   _box_enabled        yes|no
 *   _box_qty            int (pieces per box)
 *   _box_price_mode     fixed|discount
 *   _box_price          decimal (if fixed)
 *   _box_discount_type  amount|percent|none
 *   _box_discount_value decimal
 */
class MSC_Boxes {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        if (get_option('msc_boxes_enabled', 'no') !== 'yes') {
            return;
        }

        // Frontend — product page
        add_action('woocommerce_before_add_to_cart_button', [$this, 'render_box_switcher']);
        add_filter('woocommerce_add_to_cart_validation', [$this, 'validate_add_to_cart'], 10, 3);
        add_filter('woocommerce_add_cart_item_data', [$this, 'add_cart_item_data'], 10, 3);

        // Cart display
        add_filter('woocommerce_get_item_data', [$this, 'display_cart_item_data'], 10, 2);
        add_action('woocommerce_before_calculate_totals', [$this, 'recalculate_cart_prices'], 20);

        // Order
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'save_order_item_meta'], 10, 4);

        // Enqueue frontend assets
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend']);
    }

    /* ── Frontend: product page switcher ─────────────────────────── */

    public function render_box_switcher() {
        global $product;
        if (!$product) {
            return;
        }

        $product_id = $product->get_id();
        $box_enabled = get_post_meta($product_id, '_box_enabled', true);
        if ($box_enabled !== 'yes') {
            return;
        }

        $box_qty        = (int) get_post_meta($product_id, '_box_qty', true);
        $box_price_mode = get_post_meta($product_id, '_box_price_mode', true);
        $box_price      = (float) get_post_meta($product_id, '_box_price', true);
        $box_disc_type  = get_post_meta($product_id, '_box_discount_type', true);
        $box_disc_value = (float) get_post_meta($product_id, '_box_discount_value', true);

        if ($box_qty < 1) {
            return;
        }

        $stock = $product->get_stock_quantity();
        $available_boxes = $stock !== null ? (int) floor($stock / $box_qty) : 0;
        $piece_price     = (float) $product->get_price();

        // Calculate box total price
        $box_total = self::calculate_box_total($piece_price, $box_qty, $box_price_mode, $box_price, $box_disc_type, $box_disc_value);

        $label_piece = esc_html(get_option('msc_boxes_label_piece', 'Штуки'));
        $label_box   = esc_html(get_option('msc_boxes_label_box', 'Коробки'));
        ?>
        <div class="msc-box-switcher" data-box-qty="<?php echo $box_qty; ?>"
             data-available-boxes="<?php echo $available_boxes; ?>"
             data-box-total="<?php echo $box_total; ?>"
             data-piece-price="<?php echo $piece_price; ?>">

            <div class="msc-box-toggle">
                <label>
                    <input type="radio" name="msc_purchase_mode" value="piece" checked />
                    <?php echo $label_piece; ?>
                </label>
                <label>
                    <input type="radio" name="msc_purchase_mode" value="box" />
                    <?php echo $label_box; ?>
                </label>
            </div>

            <div class="msc-box-info" style="display:none;">
                <p>В коробке: <strong><?php echo $box_qty; ?></strong> шт.</p>
                <p>Доступно коробок: <strong class="msc-avail-boxes"><?php echo $available_boxes; ?></strong></p>
                <p>Цена за коробку: <strong><?php echo wc_price($box_total); ?></strong></p>
                <input type="hidden" name="msc_boxes_count" value="1" />
                <label>
                    Кол-во коробок:
                    <input type="number" name="msc_boxes_count_input" value="1" min="1" max="<?php echo $available_boxes; ?>"
                           class="msc-boxes-count-input" style="width:70px;" />
                </label>
            </div>
        </div>
        <?php
    }

    /* ── Validate ─────────────────────────────────────────────────── */

    public function validate_add_to_cart($passed, $product_id, $quantity) {
        $mode = isset($_POST['msc_purchase_mode']) ? sanitize_key($_POST['msc_purchase_mode']) : 'piece';
        if ($mode !== 'box') {
            return $passed;
        }

        $box_qty   = (int) get_post_meta($product_id, '_box_qty', true);
        $boxes     = isset($_POST['msc_boxes_count_input']) ? absint($_POST['msc_boxes_count_input']) : 1;
        $needed    = $boxes * $box_qty;
        $product   = wc_get_product($product_id);
        $stock     = $product ? $product->get_stock_quantity() : 0;

        if ($needed > $stock) {
            wc_add_notice('Недостаточно товара для ' . $boxes . ' коробок.', 'error');
            return false;
        }

        return $passed;
    }

    /* ── Add custom data to cart item ─────────────────────────────── */

    public function add_cart_item_data($cart_item_data, $product_id, $variation_id) {
        $mode = isset($_POST['msc_purchase_mode']) ? sanitize_key($_POST['msc_purchase_mode']) : 'piece';
        if ($mode !== 'box') {
            return $cart_item_data;
        }

        $box_qty = (int) get_post_meta($product_id, '_box_qty', true);
        $boxes   = isset($_POST['msc_boxes_count_input']) ? absint($_POST['msc_boxes_count_input']) : 1;

        $cart_item_data['msc_purchase_mode'] = 'box';
        $cart_item_data['msc_boxes_count']   = $boxes;
        $cart_item_data['msc_box_qty']       = $box_qty;

        // Override quantity to be in pieces
        // Note: WC will read 'quantity' from the add-to-cart form,
        // we recalculate in recalculate_cart_prices.
        $cart_item_data['msc_real_qty'] = $boxes * $box_qty;

        return $cart_item_data;
    }

    /* ── Display box info in cart ──────────────────────────────────── */

    public function display_cart_item_data($item_data, $cart_item) {
        if (!empty($cart_item['msc_purchase_mode']) && $cart_item['msc_purchase_mode'] === 'box') {
            $item_data[] = [
                'key'   => 'Режим покупки',
                'value' => 'Коробка',
            ];
            $item_data[] = [
                'key'   => 'Коробок',
                'value' => $cart_item['msc_boxes_count'],
            ];
            $item_data[] = [
                'key'   => 'Штук в коробке',
                'value' => $cart_item['msc_box_qty'],
            ];
        }
        return $item_data;
    }

    /* ── Recalculate prices in cart ────────────────────────────────── */

    public function recalculate_cart_prices($cart) {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        foreach ($cart->get_cart() as $key => $item) {
            if (empty($item['msc_purchase_mode']) || $item['msc_purchase_mode'] !== 'box') {
                continue;
            }

            $product_id     = $item['product_id'];
            $box_qty        = (int) $item['msc_box_qty'];
            $boxes          = (int) $item['msc_boxes_count'];
            $piece_price    = (float) $item['data']->get_regular_price();

            $box_price_mode = get_post_meta($product_id, '_box_price_mode', true);
            $box_price_val  = (float) get_post_meta($product_id, '_box_price', true);
            $box_disc_type  = get_post_meta($product_id, '_box_discount_type', true);
            $box_disc_value = (float) get_post_meta($product_id, '_box_discount_value', true);

            $box_total = self::calculate_box_total($piece_price, $box_qty, $box_price_mode, $box_price_val, $box_disc_type, $box_disc_value);

            // Price per piece for WC (qty will be in pieces)
            $price_per_piece = $box_qty > 0 ? $box_total / $box_qty : $piece_price;

            // Set quantity to pieces
            $cart->cart_contents[$key]['quantity'] = $boxes * $box_qty;
            // Set price per piece
            $item['data']->set_price($price_per_piece);
        }
    }

    /* ── Save meta to order item ──────────────────────────────────── */

    public function save_order_item_meta($item, $cart_item_key, $values, $order) {
        if (!empty($values['msc_purchase_mode']) && $values['msc_purchase_mode'] === 'box') {
            $item->add_meta_data('purchase_mode', 'box');
            $item->add_meta_data('boxes_count', $values['msc_boxes_count']);
            $item->add_meta_data('box_qty', $values['msc_box_qty']);
        } else {
            $item->add_meta_data('purchase_mode', 'piece');
        }
    }

    /* ── Calculation helper ──────────────────────────────────────── */

    /**
     * Calculate total price for one box.
     *
     * @param float  $piece_price     Price per piece (regular).
     * @param int    $box_qty         Pieces per box.
     * @param string $mode            fixed | discount
     * @param float  $fixed_price     Fixed box price (if mode=fixed).
     * @param string $discount_type   amount | percent | none
     * @param float  $discount_value  Discount value.
     * @return float  Total price for one box.
     */
    public static function calculate_box_total($piece_price, $box_qty, $mode, $fixed_price, $discount_type, $discount_value) {
        if ($mode === 'fixed' && $fixed_price > 0) {
            return $fixed_price;
        }

        // Discount mode
        $base = $piece_price * $box_qty;

        if ($discount_type === 'amount' && $discount_value > 0) {
            return max(0, $base - $discount_value);
        }

        if ($discount_type === 'percent' && $discount_value > 0) {
            return $base * (1 - $discount_value / 100);
        }

        return $base;
    }

    /* ── Frontend assets ──────────────────────────────────────────── */

    public function enqueue_frontend() {
        if (!is_product()) {
            return;
        }
        wp_enqueue_script('msc-frontend', MSC_PLUGIN_URL . 'assets/js/frontend.js', ['jquery'], MSC_VERSION, true);
        wp_enqueue_style('msc-frontend', MSC_PLUGIN_URL . 'assets/css/frontend.css', [], MSC_VERSION);
    }
}
