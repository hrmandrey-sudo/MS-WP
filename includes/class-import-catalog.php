<?php
defined('ABSPATH') || exit;

/**
 * Catalog import — products & variants from MoySklad into WooCommerce.
 *
 * Filtering by selected brands.
 * Matching by _ms_uuid meta.
 */
class MSC_Import_Catalog {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Run the full catalog import.
     *
     * @return array|WP_Error  Summary stats or error.
     */
    public static function run() {
        $selected_brands = (array) get_option('msc_selected_brands', []);
        if (empty($selected_brands)) {
            return new WP_Error('no_brands', 'Не выбраны бренды для импорта.');
        }

        MSC_Logger::info('import', 'Начинаем импорт каталога. Бренды: ' . implode(', ', $selected_brands));

        $stats = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];

        // ── 1. Fetch all products from MS ──
        $ms_products = MSC_Api::get_products();
        if (is_wp_error($ms_products)) {
            MSC_Logger::error('import', 'Ошибка загрузки товаров: ' . $ms_products->get_error_message());
            return $ms_products;
        }

        // ── 2. Fetch all variants ──
        $ms_variants = MSC_Api::get_variants();
        if (is_wp_error($ms_variants)) {
            MSC_Logger::error('import', 'Ошибка загрузки модификаций: ' . $ms_variants->get_error_message());
            return $ms_variants;
        }

        // Index variants by product href
        $variants_by_product = [];
        foreach ($ms_variants as $v) {
            $product_href = isset($v['product']['meta']['href']) ? $v['product']['meta']['href'] : '';
            if ($product_href) {
                $variants_by_product[$product_href][] = $v;
            }
        }

        // ── 3. Process each product ──
        foreach ($ms_products as $ms_product) {
            $product_href = isset($ms_product['meta']['href']) ? $ms_product['meta']['href'] : '';
            $product_uuid = MSC_Api::extract_uuid($product_href);
            $product_name = isset($ms_product['name']) ? $ms_product['name'] : 'Без названия';

            $has_variants = !empty($variants_by_product[$product_href]);

            if ($has_variants) {
                // ── Variable product ──
                $result = self::import_variable_product($ms_product, $variants_by_product[$product_href], $selected_brands, $stats);
            } else {
                // ── Simple product ──
                $brand = MSC_Brands::extract_brand_from_product(
                    isset($ms_product['attributes']) ? $ms_product['attributes'] : []
                );

                if (!empty($brand) && !in_array($brand, $selected_brands, true)) {
                    $stats['skipped']++;
                    continue;
                }
                // If product has no brand attribute at all, skip (or import — policy choice)
                if (empty($brand)) {
                    $stats['skipped']++;
                    continue;
                }

                $result = self::import_simple_product($ms_product, $brand, $stats);
            }
        }

        $msg = sprintf(
            'Импорт завершён. Создано: %d, обновлено: %d, пропущено: %d, ошибок: %d',
            $stats['created'], $stats['updated'], $stats['skipped'], $stats['errors']
        );
        MSC_Logger::info('import', $msg);

        return ['message' => $msg, 'stats' => $stats];
    }

    /* ── Simple product ──────────────────────────────────────────── */

    private static function import_simple_product($ms_product, $brand, &$stats) {
        $uuid = MSC_Api::extract_uuid($ms_product['meta']['href']);
        $name = isset($ms_product['name']) ? $ms_product['name'] : '';
        $sku  = isset($ms_product['article']) ? $ms_product['article'] : '';
        $price = self::extract_price($ms_product);

        // Find existing WC product by _ms_uuid
        $existing_id = self::find_product_by_uuid($uuid);

        try {
            if ($existing_id) {
                $product = wc_get_product($existing_id);
                if (!$product) {
                    $product = new WC_Product_Simple();
                }
            } else {
                $product = new WC_Product_Simple();
            }

            $product->set_name($name);
            if ($sku) {
                $product->set_sku($sku);
            }
            $product->set_regular_price($price);
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_manage_stock(true);

            $id = $product->save();

            update_post_meta($id, '_ms_uuid', $uuid);
            update_post_meta($id, '_ms_type', 'product');

            MSC_Brands::assign_brand($id, $brand);

            if ($existing_id) {
                $stats['updated']++;
            } else {
                $stats['created']++;
            }

            MSC_Logger::debug('import', ($existing_id ? 'Обновлён' : 'Создан') . " товар: {$name} ({$uuid})");
        } catch (\Exception $e) {
            $stats['errors']++;
            MSC_Logger::error('import', "Ошибка при импорте {$name}: " . $e->getMessage());
        }
    }

    /* ── Variable product ────────────────────────────────────────── */

    private static function import_variable_product($ms_product, $ms_variants, $selected_brands, &$stats) {
        // Determine brand from first variant
        $brand = '';
        foreach ($ms_variants as $v) {
            $brand = MSC_Brands::extract_brand_from_variant(
                isset($v['characteristics']) ? $v['characteristics'] : []
            );
            if ($brand) {
                break;
            }
        }

        // Fallback to product attributes
        if (!$brand) {
            $brand = MSC_Brands::extract_brand_from_product(
                isset($ms_product['attributes']) ? $ms_product['attributes'] : []
            );
        }

        if (!empty($brand) && !in_array($brand, $selected_brands, true)) {
            $stats['skipped'] += 1 + count($ms_variants);
            return;
        }
        if (empty($brand)) {
            $stats['skipped'] += 1 + count($ms_variants);
            return;
        }

        $product_href = $ms_product['meta']['href'];
        $product_uuid = MSC_Api::extract_uuid($product_href);
        $product_name = isset($ms_product['name']) ? $ms_product['name'] : '';

        // Find or create parent variable product
        $existing_id = self::find_product_by_uuid($product_uuid);

        try {
            if ($existing_id) {
                $product = wc_get_product($existing_id);
                if (!$product || !$product->is_type('variable')) {
                    // Convert to variable if needed
                    wp_set_object_terms($existing_id, 'variable', 'product_type');
                    $product = new WC_Product_Variable($existing_id);
                }
            } else {
                $product = new WC_Product_Variable();
            }

            $product->set_name($product_name);
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');

            // Build variant attributes — collect characteristics names (except brand)
            $attr_values = []; // attr_name => [values]
            foreach ($ms_variants as $v) {
                if (empty($v['characteristics'])) {
                    continue;
                }
                foreach ($v['characteristics'] as $char) {
                    $char_name = trim($char['name']);
                    if (in_array(mb_strtolower($char_name), ['бренд', 'brand', 'брэнд'], true)) {
                        continue;
                    }
                    $attr_values[$char_name][] = trim($char['value']);
                }
            }

            // Register WC attributes on the parent product
            $wc_attrs = [];
            foreach ($attr_values as $attr_name => $values) {
                $unique_values = array_unique($values);
                $slug = sanitize_title($attr_name);

                $attribute = new WC_Product_Attribute();
                $attribute->set_name($attr_name);
                $attribute->set_options($unique_values);
                $attribute->set_visible(true);
                $attribute->set_variation(true);
                $wc_attrs[] = $attribute;
            }
            $product->set_attributes($wc_attrs);

            $parent_id = $product->save();

            update_post_meta($parent_id, '_ms_uuid', $product_uuid);
            update_post_meta($parent_id, '_ms_type', 'product');

            MSC_Brands::assign_brand($parent_id, $brand);

            if ($existing_id) {
                $stats['updated']++;
            } else {
                $stats['created']++;
            }

            // ── Import each variant as a WC variation ──
            foreach ($ms_variants as $v) {
                self::import_variation($parent_id, $v, $stats);
            }

        } catch (\Exception $e) {
            $stats['errors']++;
            MSC_Logger::error('import', "Ошибка при импорте {$product_name}: " . $e->getMessage());
        }
    }

    /* ── Variation ────────────────────────────────────────────────── */

    private static function import_variation($parent_id, $ms_variant, &$stats) {
        $uuid  = MSC_Api::extract_uuid($ms_variant['meta']['href']);
        $name  = isset($ms_variant['name']) ? $ms_variant['name'] : '';
        $sku   = isset($ms_variant['article']) ? $ms_variant['article'] : '';
        $price = self::extract_price($ms_variant);

        $existing_id = self::find_product_by_uuid($uuid);

        try {
            if ($existing_id) {
                $variation = new WC_Product_Variation($existing_id);
            } else {
                $variation = new WC_Product_Variation();
                $variation->set_parent_id($parent_id);
            }

            if ($sku) {
                $variation->set_sku($sku);
            }
            $variation->set_regular_price($price);
            $variation->set_manage_stock(true);
            $variation->set_status('publish');

            // Set variation attributes (excluding brand)
            $attrs = [];
            if (!empty($ms_variant['characteristics'])) {
                foreach ($ms_variant['characteristics'] as $char) {
                    $char_name = trim($char['name']);
                    if (in_array(mb_strtolower($char_name), ['бренд', 'brand', 'брэнд'], true)) {
                        continue;
                    }
                    $slug = sanitize_title($char_name);
                    $attrs[$char_name] = trim($char['value']);
                }
            }
            $variation->set_attributes($attrs);

            $var_id = $variation->save();

            update_post_meta($var_id, '_ms_uuid', $uuid);
            update_post_meta($var_id, '_ms_type', 'variant');

            if ($existing_id) {
                $stats['updated']++;
            } else {
                $stats['created']++;
            }

            MSC_Logger::debug('import', ($existing_id ? 'Обновлена' : 'Создана') . " вариация: {$name} ({$uuid})");

        } catch (\Exception $e) {
            $stats['errors']++;
            MSC_Logger::error('import', "Ошибка вариации {$name}: " . $e->getMessage());
        }
    }

    /* ── Helpers ──────────────────────────────────────────────────── */

    /**
     * Extract sale price from MS product/variant.
     * MoySklad stores prices in kopecks (×100).
     */
    private static function extract_price($ms_entity) {
        if (empty($ms_entity['salePrices'])) {
            return '0';
        }
        // First sale price
        $price_raw = $ms_entity['salePrices'][0]['value'];
        // MS stores in kopecks (100 = 1 currency unit)
        return number_format($price_raw / 100, 2, '.', '');
    }

    /**
     * Find WooCommerce product/variation by MS UUID.
     *
     * @param string $uuid
     * @return int|null  Post ID or null.
     */
    public static function find_product_by_uuid($uuid) {
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_ms_uuid' AND meta_value = %s LIMIT 1",
            $uuid
        ));
        return $id ? (int) $id : null;
    }
}
