<?php
defined('ABSPATH') || exit;

/**
 * Personal discount % per user.
 *
 * User meta: _client_discount_percent (decimal, 0–100).
 *
 * Rule: box price first, then personal discount applied on top.
 */
class MSC_Discount {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        if (get_option('msc_discount_enabled', 'no') !== 'yes') {
            return;
        }

        // Apply discount to cart
        add_action('woocommerce_before_calculate_totals', [$this, 'apply_discount'], 30); // after boxes (priority 20)

        // Show discount info in cart
        add_action('woocommerce_cart_totals_before_order_total', [$this, 'show_discount_notice']);
        add_action('woocommerce_review_order_before_order_total', [$this, 'show_discount_notice']);
    }

    /**
     * Get the current user's personal discount percentage.
     *
     * @param int $user_id  Optional. Defaults to current user.
     * @return float  Discount percent (0–100).
     */
    public static function get_user_discount($user_id = 0) {
        if (!$user_id) {
            $user_id = get_current_user_id();
        }
        if (!$user_id) {
            return 0;
        }
        $discount = (float) get_user_meta($user_id, '_client_discount_percent', true);
        return max(0, min(100, $discount));
    }

    /**
     * Apply personal discount to all cart items.
     * This runs AFTER box price recalculation (priority 30 > 20).
     */
    public function apply_discount($cart) {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        $discount = self::get_user_discount();
        if ($discount <= 0) {
            return;
        }

        $multiplier = 1 - ($discount / 100);

        foreach ($cart->get_cart() as $key => $item) {
            $current_price = (float) $item['data']->get_price();
            $new_price     = round($current_price * $multiplier, 2);
            $item['data']->set_price($new_price);
        }
    }

    /**
     * Show discount info before order total.
     */
    public function show_discount_notice() {
        $discount = self::get_user_discount();
        if ($discount <= 0) {
            return;
        }

        echo '<tr class="msc-personal-discount">';
        echo '<th>Персональная скидка</th>';
        echo '<td><strong>' . esc_html($discount) . '%</strong></td>';
        echo '</tr>';
    }
}
