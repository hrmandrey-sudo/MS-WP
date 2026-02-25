<?php
defined('ABSPATH') || exit;

/**
 * Brands — fetch from MoySklad variant attributes, register WP taxonomy, filter imports.
 */
class MSC_Brands {

    const TAXONOMY = 'product_brand';

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('init', [$this, 'register_taxonomy']);
        // Show brand on product card (if enabled)
        if (get_option('msc_show_brand_on_card', 'no') === 'yes') {
            add_action('woocommerce_single_product_summary', [$this, 'show_brand_on_card'], 6);
            add_action('woocommerce_shop_loop_item_title', [$this, 'show_brand_in_loop'], 4);
        }
    }

    /* ── Taxonomy ─────────────────────────────────────────────────── */

    public function register_taxonomy() {
        register_taxonomy(self::TAXONOMY, 'product', [
            'labels' => [
                'name'          => 'Бренды',
                'singular_name' => 'Бренд',
                'search_items'  => 'Найти бренд',
                'all_items'     => 'Все бренды',
                'edit_item'     => 'Редактировать бренд',
                'add_new_item'  => 'Добавить бренд',
            ],
            'hierarchical' => false,
            'show_ui'      => true,
            'show_in_rest' => true,
            'rewrite'      => ['slug' => 'brand'],
        ]);
    }

    /* ── Fetch brands from MoySklad ──────────────────────────────── */

    /**
     * Walk through all variants and collect unique values of the "Бренд" attribute.
     *
     * @return string[]|WP_Error  Array of unique brand names or error.
     */
    public static function fetch_brands_from_ms() {
        MSC_Logger::info('brands', 'Начинаем загрузку брендов из МС...');

        // 1. Try via variant attributes
        $variants = MSC_Api::get_all('entity/variant', ['limit' => 1000]);
        if (is_wp_error($variants)) {
            return $variants;
        }

        $brands = [];

        foreach ($variants as $variant) {
            if (empty($variant['characteristics'])) {
                continue;
            }
            foreach ($variant['characteristics'] as $char) {
                $name = mb_strtolower(trim($char['name']));
                if (in_array($name, ['бренд', 'brand', 'брэнд'], true)) {
                    $val = trim($char['value']);
                    if ($val !== '') {
                        $brands[$val] = true;
                    }
                }
            }
        }

        // 2. Also scan product attributes (some shops store brand there)
        $products = MSC_Api::get_all('entity/product', ['limit' => 1000]);
        if (!is_wp_error($products)) {
            foreach ($products as $product) {
                if (empty($product['attributes'])) {
                    continue;
                }
                foreach ($product['attributes'] as $attr) {
                    $name = mb_strtolower(trim($attr['name']));
                    if (in_array($name, ['бренд', 'brand', 'брэнд'], true)) {
                        $val = isset($attr['value']) ? trim($attr['value']) : '';
                        // value can be a string or an object with 'name'
                        if (is_array($val) && isset($val['name'])) {
                            $val = $val['name'];
                        }
                        if ($val !== '') {
                            $brands[$val] = true;
                        }
                    }
                }
            }
        }

        $brand_list = array_keys($brands);
        sort($brand_list);

        MSC_Logger::info('brands', 'Найдено уникальных брендов: ' . count($brand_list), $brand_list);
        return $brand_list;
    }

    /**
     * Get brand value from a variant's characteristics.
     *
     * @param array $characteristics  Variant characteristics array from MS API.
     * @return string  Brand name or empty string.
     */
    public static function extract_brand_from_variant($characteristics) {
        if (empty($characteristics)) {
            return '';
        }
        foreach ($characteristics as $char) {
            $name = mb_strtolower(trim($char['name']));
            if (in_array($name, ['бренд', 'brand', 'брэнд'], true)) {
                return trim($char['value']);
            }
        }
        return '';
    }

    /**
     * Get brand value from a product's attributes.
     */
    public static function extract_brand_from_product($attributes) {
        if (empty($attributes)) {
            return '';
        }
        foreach ($attributes as $attr) {
            $name = mb_strtolower(trim($attr['name']));
            if (in_array($name, ['бренд', 'brand', 'брэнд'], true)) {
                $val = isset($attr['value']) ? $attr['value'] : '';
                if (is_array($val) && isset($val['name'])) {
                    return trim($val['name']);
                }
                return trim((string) $val);
            }
        }
        return '';
    }

    /**
     * Assign brand taxonomy term to a WooCommerce product.
     *
     * @param int    $product_id  WP product post ID.
     * @param string $brand_name  Brand name.
     */
    public static function assign_brand($product_id, $brand_name) {
        if (empty($brand_name)) {
            return;
        }
        // Create term if not exists
        $term = get_term_by('name', $brand_name, self::TAXONOMY);
        if (!$term) {
            $result = wp_insert_term($brand_name, self::TAXONOMY);
            if (is_wp_error($result)) {
                return;
            }
            $term_id = $result['term_id'];
        } else {
            $term_id = $term->term_id;
        }

        wp_set_object_terms($product_id, [(int) $term_id], self::TAXONOMY);
    }

    /* ── Frontend display ────────────────────────────────────────── */

    public function show_brand_on_card() {
        global $product;
        $terms = get_the_terms($product->get_id(), self::TAXONOMY);
        if ($terms && !is_wp_error($terms)) {
            $names = wp_list_pluck($terms, 'name');
            echo '<div class="msc-product-brand"><strong>Бренд:</strong> ' . esc_html(implode(', ', $names)) . '</div>';
        }
    }

    public function show_brand_in_loop() {
        global $product;
        $terms = get_the_terms($product->get_id(), self::TAXONOMY);
        if ($terms && !is_wp_error($terms)) {
            $names = wp_list_pluck($terms, 'name');
            echo '<span class="msc-loop-brand">' . esc_html(implode(', ', $names)) . '</span>';
        }
    }
}
