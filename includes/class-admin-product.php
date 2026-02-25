<?php
defined('ABSPATH') || exit;

/**
 * Product admin — box fields on the product edit screen.
 */
class MSC_Admin_Product {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Simple product tab
        add_filter('woocommerce_product_data_tabs', [$this, 'add_product_tab']);
        add_action('woocommerce_product_data_panels', [$this, 'render_product_panel']);
        add_action('woocommerce_process_product_meta', [$this, 'save_product_meta']);

        // Variation fields
        add_action('woocommerce_product_after_variable_attributes', [$this, 'render_variation_fields'], 10, 3);
        add_action('woocommerce_save_product_variation', [$this, 'save_variation_meta'], 10, 2);

        // Show MS UUID in product list
        add_filter('manage_edit-product_columns', [$this, 'add_columns']);
        add_action('manage_product_posts_custom_column', [$this, 'render_columns'], 10, 2);
    }

    /* ── Product data tab ─────────────────────────────────────────── */

    public function add_product_tab($tabs) {
        $tabs['msc_boxes'] = [
            'label'    => 'Коробки (МС)',
            'target'   => 'msc_boxes_panel',
            'class'    => ['show_if_simple', 'show_if_variable'],
            'priority' => 80,
        ];
        return $tabs;
    }

    public function render_product_panel() {
        global $post;
        $product_id = $post->ID;
        ?>
        <div id="msc_boxes_panel" class="panel woocommerce_options_panel">
            <div class="options_group">
                <p><strong>Связь с МойСклад</strong></p>
                <?php
                $ms_uuid = get_post_meta($product_id, '_ms_uuid', true);
                if ($ms_uuid) {
                    echo '<p class="form-field"><label>MS UUID</label><span><code>' . esc_html($ms_uuid) . '</code></span></p>';
                }
                ?>
            </div>

            <div class="options_group">
                <p><strong>Коробочные продажи</strong></p>
                <?php
                woocommerce_wp_checkbox([
                    'id'          => '_box_enabled',
                    'label'       => 'Продавать коробками',
                    'description' => 'Включить коробочный режим для этого товара',
                ]);

                woocommerce_wp_text_input([
                    'id'                => '_box_qty',
                    'label'             => 'Штук в коробке',
                    'type'              => 'number',
                    'custom_attributes' => ['min' => '1', 'step' => '1'],
                ]);

                woocommerce_wp_select([
                    'id'      => '_box_price_mode',
                    'label'   => 'Режим цены',
                    'options' => [
                        'discount' => 'Скидка за коробку',
                        'fixed'    => 'Фиксированная цена за коробку',
                    ],
                ]);

                woocommerce_wp_text_input([
                    'id'                => '_box_price',
                    'label'             => 'Фикс. цена за коробку (₸)',
                    'type'              => 'number',
                    'custom_attributes' => ['min' => '0', 'step' => '0.01'],
                    'description'       => 'Только для режима «Фиксированная цена»',
                ]);

                woocommerce_wp_select([
                    'id'      => '_box_discount_type',
                    'label'   => 'Тип скидки за коробку',
                    'options' => [
                        'none'    => 'Без скидки',
                        'amount'  => 'Сумма (₸)',
                        'percent' => 'Процент (%)',
                    ],
                ]);

                woocommerce_wp_text_input([
                    'id'                => '_box_discount_value',
                    'label'             => 'Значение скидки',
                    'type'              => 'number',
                    'custom_attributes' => ['min' => '0', 'step' => '0.01'],
                ]);
                ?>
            </div>
        </div>
        <?php
    }

    public function save_product_meta($product_id) {
        $fields = ['_box_enabled', '_box_qty', '_box_price_mode', '_box_price', '_box_discount_type', '_box_discount_value'];
        foreach ($fields as $field) {
            if (isset($_POST[$field])) {
                update_post_meta($product_id, $field, sanitize_text_field($_POST[$field]));
            } else {
                // Checkbox: not present means unchecked
                if ($field === '_box_enabled') {
                    update_post_meta($product_id, $field, 'no');
                }
            }
        }
    }

    /* ── Variation fields ─────────────────────────────────────────── */

    public function render_variation_fields($loop, $variation_data, $variation) {
        $var_id = $variation->ID;
        $ms_uuid = get_post_meta($var_id, '_ms_uuid', true);
        ?>
        <div class="form-row form-row-full">
            <?php if ($ms_uuid) : ?>
                <p><strong>MS UUID:</strong> <code><?php echo esc_html($ms_uuid); ?></code></p>
            <?php endif; ?>

            <p class="form-row form-row-first">
                <label>
                    <input type="checkbox" name="_var_box_enabled[<?php echo $loop; ?>]" value="yes"
                        <?php checked(get_post_meta($var_id, '_box_enabled', true), 'yes'); ?> />
                    Продавать коробками
                </label>
            </p>
            <p class="form-row form-row-last">
                <label>Штук в коробке</label>
                <input type="number" name="_var_box_qty[<?php echo $loop; ?>]" min="1"
                       value="<?php echo esc_attr(get_post_meta($var_id, '_box_qty', true)); ?>" />
            </p>
            <p class="form-row form-row-first">
                <label>Режим цены</label>
                <select name="_var_box_price_mode[<?php echo $loop; ?>]">
                    <option value="discount" <?php selected(get_post_meta($var_id, '_box_price_mode', true), 'discount'); ?>>Скидка</option>
                    <option value="fixed" <?php selected(get_post_meta($var_id, '_box_price_mode', true), 'fixed'); ?>>Фикс. цена</option>
                </select>
            </p>
            <p class="form-row form-row-last">
                <label>Фикс. цена / Скидка (значение)</label>
                <input type="number" step="0.01" name="_var_box_price[<?php echo $loop; ?>]"
                       value="<?php echo esc_attr(get_post_meta($var_id, '_box_price', true)); ?>" />
            </p>
            <p class="form-row form-row-first">
                <label>Тип скидки</label>
                <select name="_var_box_discount_type[<?php echo $loop; ?>]">
                    <option value="none" <?php selected(get_post_meta($var_id, '_box_discount_type', true), 'none'); ?>>Нет</option>
                    <option value="amount" <?php selected(get_post_meta($var_id, '_box_discount_type', true), 'amount'); ?>>Сумма ₸</option>
                    <option value="percent" <?php selected(get_post_meta($var_id, '_box_discount_type', true), 'percent'); ?>>%</option>
                </select>
            </p>
            <p class="form-row form-row-last">
                <label>Значение скидки</label>
                <input type="number" step="0.01" name="_var_box_discount_value[<?php echo $loop; ?>]"
                       value="<?php echo esc_attr(get_post_meta($var_id, '_box_discount_value', true)); ?>" />
            </p>
        </div>
        <?php
    }

    public function save_variation_meta($variation_id, $loop) {
        $fields = [
            '_box_enabled'        => "_var_box_enabled[{$loop}]",
            '_box_qty'            => "_var_box_qty[{$loop}]",
            '_box_price_mode'     => "_var_box_price_mode[{$loop}]",
            '_box_price'          => "_var_box_price[{$loop}]",
            '_box_discount_type'  => "_var_box_discount_type[{$loop}]",
            '_box_discount_value' => "_var_box_discount_value[{$loop}]",
        ];

        foreach ($fields as $meta_key => $post_key) {
            if (isset($_POST[str_replace("[{$loop}]", '', $post_key)][$loop])) {
                update_post_meta($variation_id, $meta_key, sanitize_text_field($_POST[str_replace("[{$loop}]", '', $post_key)][$loop]));
            } elseif ($meta_key === '_box_enabled') {
                update_post_meta($variation_id, $meta_key, 'no');
            }
        }
    }

    /* ── Product list columns ─────────────────────────────────────── */

    public function add_columns($columns) {
        $columns['ms_uuid'] = 'MS UUID';
        return $columns;
    }

    public function render_columns($column, $post_id) {
        if ($column === 'ms_uuid') {
            $uuid = get_post_meta($post_id, '_ms_uuid', true);
            echo $uuid ? '<code style="font-size:11px;">' . esc_html(substr($uuid, 0, 8)) . '…</code>' : '—';
        }
    }
}
