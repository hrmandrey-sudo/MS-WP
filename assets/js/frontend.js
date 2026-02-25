/**
 * MS Connector — Frontend JS
 *
 * Handles:
 * 1. Box/piece switcher on product page
 * 2. Currency switcher (KZT/USD)
 */
(function ($) {
    'use strict';

    /* ══════════════════════════════════════════════════════════════
     * 1. Box / Piece switcher
     * ══════════════════════════════════════════════════════════════ */

    var $switcher = $('.msc-box-switcher');
    if ($switcher.length) {
        var $boxInfo  = $switcher.find('.msc-box-info');
        var $qtyInput = $switcher.find('.msc-boxes-count-input');
        var boxQty    = parseInt($switcher.data('box-qty'), 10) || 1;
        var availBoxes = parseInt($switcher.data('available-boxes'), 10) || 0;

        $switcher.find('input[name="msc_purchase_mode"]').on('change', function () {
            var mode = $(this).val();
            if (mode === 'box') {
                $boxInfo.slideDown(200);
                // Update WC quantity field
                var boxes = parseInt($qtyInput.val(), 10) || 1;
                updateWcQuantity(boxes * boxQty);
            } else {
                $boxInfo.slideUp(200);
                updateWcQuantity(1);
            }
        });

        $qtyInput.on('change input', function () {
            var boxes = parseInt($(this).val(), 10) || 1;
            // Clamp
            if (boxes < 1) boxes = 1;
            if (boxes > availBoxes && availBoxes > 0) boxes = availBoxes;
            $(this).val(boxes);
            updateWcQuantity(boxes * boxQty);
        });

        function updateWcQuantity(qty) {
            // Try to update WooCommerce's quantity input
            var $wcQty = $('form.cart').find('input[name="quantity"]');
            if ($wcQty.length) {
                $wcQty.val(qty);
            }
        }
    }

    /* ══════════════════════════════════════════════════════════════
     * 2. Currency switcher
     * ══════════════════════════════════════════════════════════════ */

    $(document).on('click', '.msc-curr-btn', function (e) {
        e.preventDefault();
        var $btn = $(this);
        var currency = $btn.data('currency');
        var $container = $btn.closest('.msc-currency-switcher');
        var ajaxUrl = $container.data('ajax-url');

        // Visual switch
        $container.find('.msc-curr-btn').removeClass('active');
        $btn.addClass('active');

        // Save via AJAX + cookie
        $.post(ajaxUrl, {
            action: 'msc_set_currency',
            currency: currency
        }, function () {
            // Reload page to re-render prices
            location.reload();
        });
    });

})(jQuery);
