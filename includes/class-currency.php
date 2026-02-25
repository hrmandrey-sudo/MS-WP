<?php
defined('ABSPATH') || exit;

/**
 * Currency switcher KZT/USD — display only.
 *
 * - Stores selected currency in a cookie (msc_currency).
 * - Shortcode [msc_currency_switcher] renders a toggle.
 * - Filters woocommerce_get_price_html to show USD equivalent.
 * - All DB values remain in KZT.
 */
class MSC_Currency {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_shortcode('msc_currency_switcher', [$this, 'render_switcher']);

        // AJAX handler for currency toggle
        add_action('wp_ajax_msc_set_currency', [$this, 'ajax_set_currency']);
        add_action('wp_ajax_nopriv_msc_set_currency', [$this, 'ajax_set_currency']);

        // Price display filter
        add_filter('woocommerce_get_price_html', [$this, 'filter_price_html'], 100, 2);

        // Cart item price
        add_filter('woocommerce_cart_item_price', [$this, 'filter_cart_price'], 100, 3);

        // Cart subtotal
        add_filter('woocommerce_cart_subtotal', [$this, 'filter_subtotal'], 100, 3);

        // Enqueue frontend JS
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);

        // Widget registration
        add_action('widgets_init', function () {
            register_widget('MSC_Currency_Widget');
        });
    }

    /**
     * Get active display currency from cookie.
     *
     * @return string  "KZT" or "USD"
     */
    public static function get_active_currency() {
        return isset($_COOKIE['msc_currency']) && $_COOKIE['msc_currency'] === 'USD' ? 'USD' : 'KZT';
    }

    /**
     * Get the USD rate (1 USD = X KZT).
     */
    public static function get_rate() {
        return (float) get_option('msc_usd_rate', 0);
    }

    /**
     * Get rounding decimals for USD.
     */
    public static function get_rounding() {
        return (int) get_option('msc_usd_rounding', 2);
    }

    /**
     * Convert KZT amount to USD for display.
     */
    public static function convert_to_usd($kzt_amount) {
        $rate = self::get_rate();
        if ($rate <= 0) {
            return $kzt_amount;
        }
        return round($kzt_amount / $rate, self::get_rounding());
    }

    /**
     * Format a USD price string.
     */
    public static function format_usd($amount) {
        $decimals = self::get_rounding();
        return '$' . number_format($amount, $decimals, '.', ' ');
    }

    /* ── Shortcode ────────────────────────────────────────────────── */

    public function render_switcher($atts = []) {
        $active = self::get_active_currency();
        ob_start();
        ?>
        <div class="msc-currency-switcher" data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
            <button type="button" class="msc-curr-btn <?php echo $active === 'KZT' ? 'active' : ''; ?>" data-currency="KZT">₸ KZT</button>
            <button type="button" class="msc-curr-btn <?php echo $active === 'USD' ? 'active' : ''; ?>" data-currency="USD">$ USD</button>
        </div>
        <?php
        return ob_get_clean();
    }

    /* ── AJAX ─────────────────────────────────────────────────────── */

    public function ajax_set_currency() {
        $currency = isset($_POST['currency']) && $_POST['currency'] === 'USD' ? 'USD' : 'KZT';
        setcookie('msc_currency', $currency, time() + YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), false);
        wp_send_json_success(['currency' => $currency]);
    }

    /* ── Price filters ────────────────────────────────────────────── */

    public function filter_price_html($price_html, $product) {
        if (self::get_active_currency() !== 'USD' || self::get_rate() <= 0) {
            return $price_html;
        }

        $kzt = (float) $product->get_price();
        if ($kzt <= 0) {
            return $price_html;
        }

        $usd = self::convert_to_usd($kzt);
        return '<span class="msc-price-usd">' . esc_html(self::format_usd($usd)) . '</span>';
    }

    public function filter_cart_price($price_html, $cart_item, $cart_item_key) {
        if (self::get_active_currency() !== 'USD' || self::get_rate() <= 0) {
            return $price_html;
        }

        $kzt = (float) $cart_item['data']->get_price();
        $usd = self::convert_to_usd($kzt);
        return '<span class="msc-price-usd">' . esc_html(self::format_usd($usd)) . '</span>';
    }

    public function filter_subtotal($subtotal, $compound, $cart) {
        if (self::get_active_currency() !== 'USD' || self::get_rate() <= 0) {
            return $subtotal;
        }

        $kzt_total = (float) $cart->get_subtotal();
        $usd = self::convert_to_usd($kzt_total);
        return '<span class="msc-price-usd">' . esc_html(self::format_usd($usd)) . '</span>';
    }

    /* ── Scripts ──────────────────────────────────────────────────── */

    public function enqueue_scripts() {
        wp_enqueue_script('msc-frontend', MSC_PLUGIN_URL . 'assets/js/frontend.js', ['jquery'], MSC_VERSION, true);
        wp_localize_script('msc-frontend', 'msc_currency', [
            'ajax_url'  => admin_url('admin-ajax.php'),
            'rate'      => self::get_rate(),
            'rounding'  => self::get_rounding(),
            'active'    => self::get_active_currency(),
        ]);
    }
}

/* ── Widget ───────────────────────────────────────────────────────── */

class MSC_Currency_Widget extends WP_Widget {

    public function __construct() {
        parent::__construct('msc_currency_widget', 'МС: Переключатель валют', [
            'description' => 'Переключатель KZT/USD',
        ]);
    }

    public function widget($args, $instance) {
        echo $args['before_widget'];
        echo do_shortcode('[msc_currency_switcher]');
        echo $args['after_widget'];
    }

    public function form($instance) {
        echo '<p>Переключатель KZT ↔ USD. Настройки курса: WooCommerce → МойСклад → Валюты.</p>';
    }
}
