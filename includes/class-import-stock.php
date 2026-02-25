<?php
defined('ABSPATH') || exit;

/**
 * Stock import — sync stock levels from MoySklad into WooCommerce.
 *
 * Modes: "total" (sum all warehouses) / "by_store" (specific warehouse).
 */
class MSC_Import_Stock {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('msc_stock_sync_cron', [__CLASS__, 'run']);
    }

    /**
     * Run the stock import.
     *
     * @return array|WP_Error  Summary stats or error.
     */
    public static function run() {
        $mode     = get_option('msc_stock_mode', 'total');
        $store_id = get_option('msc_stock_store_id', '');

        MSC_Logger::info('stock', "Начинаем импорт остатков. Режим: {$mode}");

        if ($mode === 'by_store' && empty($store_id)) {
            $err = 'Режим «по складу», но склад не выбран.';
            MSC_Logger::error('stock', $err);
            return new WP_Error('no_store', $err);
        }

        // MSC_Api::get_stock() uses get_all() which returns the rows array directly
        $stock_data = MSC_Api::get_stock($mode === 'by_store' ? $store_id : '');
        if (is_wp_error($stock_data)) {
            MSC_Logger::error('stock', 'Ошибка API: ' . $stock_data->get_error_message());
            return $stock_data;
        }

        $stats = ['updated' => 0, 'skipped' => 0];

        // Build stock map: uuid => quantity
        // For total mode the API already returns one aggregated row per assortment.
        // For by_store mode the API filters by store.
        $stock_map = [];

        foreach ($stock_data as $row) {
            $href = isset($row['meta']['href']) ? $row['meta']['href'] : '';
            $uuid = MSC_Api::extract_uuid($href);
            if (!$uuid) {
                $stats['skipped']++;
                continue;
            }

            $qty = isset($row['stock']) ? (int) $row['stock'] : 0;

            // Accumulate (normally one row per assortment, but just in case)
            if (!isset($stock_map[$uuid])) {
                $stock_map[$uuid] = 0;
            }
            $stock_map[$uuid] += $qty;
        }

        // Update WooCommerce products
        foreach ($stock_map as $uuid => $quantity) {
            $product_id = MSC_Import_Catalog::find_product_by_uuid($uuid);
            if (!$product_id) {
                $stats['skipped']++;
                continue;
            }

            $product = wc_get_product($product_id);
            if (!$product) {
                $stats['skipped']++;
                continue;
            }

            $product->set_manage_stock(true);
            $product->set_stock_quantity(max(0, $quantity));
            $product->save();

            $stats['updated']++;
            MSC_Logger::debug('stock', "Обновлён остаток: {$product_id} → {$quantity} шт. (uuid: {$uuid})");
        }

        $msg = sprintf('Импорт остатков завершён. Обновлено: %d, пропущено: %d', $stats['updated'], $stats['skipped']);
        MSC_Logger::info('stock', $msg);

        return ['message' => $msg, 'stats' => $stats];
    }
}
