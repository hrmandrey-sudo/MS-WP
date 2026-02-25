/**
 * MS Connector — Admin JS
 */
(function ($) {
    'use strict';

    var nonce = msc_admin.nonce;
    var ajaxUrl = msc_admin.ajax_url;

    /* ── Test connection ──────────────────────────────────────────── */
    $('#msc-test-connection').on('click', function () {
        var $btn = $(this), $result = $('#msc-connection-result');
        $btn.prop('disabled', true);
        $result.text('Проверяем…').css('color', '#666');

        $.post(ajaxUrl, { action: 'msc_test_connection', nonce: nonce }, function (resp) {
            if (resp.success) {
                $result.text(resp.data.message).css('color', 'green');
            } else {
                $result.text('Ошибка: ' + resp.data.message).css('color', 'red');
            }
            $btn.prop('disabled', false);
        }).fail(function () {
            $result.text('Сетевая ошибка').css('color', 'red');
            $btn.prop('disabled', false);
        });
    });

    /* ── Load brands ──────────────────────────────────────────────── */
    $('#msc-load-brands').on('click', function () {
        var $btn = $(this), $status = $('#msc-brands-status');
        $btn.prop('disabled', true);
        $status.text('Загрузка брендов из МойСклад…').css('color', '#666');

        $.post(ajaxUrl, { action: 'msc_load_brands', nonce: nonce }, function (resp) {
            if (resp.success) {
                $status.text(resp.data.message).css('color', 'green');
                // Reload page to show new brand checkboxes
                setTimeout(function () { location.reload(); }, 1000);
            } else {
                $status.text('Ошибка: ' + resp.data.message).css('color', 'red');
            }
            $btn.prop('disabled', false);
        }).fail(function () {
            $status.text('Сетевая ошибка').css('color', 'red');
            $btn.prop('disabled', false);
        });
    });

    /* ── Import catalog ───────────────────────────────────────────── */
    $('#msc-import-catalog').on('click', function () {
        var $btn = $(this), $progress = $('#msc-import-progress');
        $btn.prop('disabled', true);
        $progress.html('<span style="color:#666;">Импорт каталога… Это может занять время.</span>');

        $.post(ajaxUrl, { action: 'msc_import_catalog', nonce: nonce }, function (resp) {
            if (resp.success) {
                $progress.html('<span style="color:green;">' + resp.data.message + '</span>');
            } else {
                $progress.html('<span style="color:red;">Ошибка: ' + resp.data.message + '</span>');
            }
            $btn.prop('disabled', false);
        }).fail(function () {
            $progress.html('<span style="color:red;">Сетевая ошибка</span>');
            $btn.prop('disabled', false);
        });
    });

    /* ── Import stock ─────────────────────────────────────────────── */
    $('#msc-import-stock').on('click', function () {
        var $btn = $(this), $progress = $('#msc-stock-progress');
        $btn.prop('disabled', true);
        $progress.html('<span style="color:#666;">Импорт остатков…</span>');

        $.post(ajaxUrl, { action: 'msc_import_stock', nonce: nonce }, function (resp) {
            if (resp.success) {
                $progress.html('<span style="color:green;">' + resp.data.message + '</span>');
            } else {
                $progress.html('<span style="color:red;">Ошибка: ' + resp.data.message + '</span>');
            }
            $btn.prop('disabled', false);
        }).fail(function () {
            $progress.html('<span style="color:red;">Сетевая ошибка</span>');
            $btn.prop('disabled', false);
        });
    });

    /* ── Load stores ──────────────────────────────────────────────── */
    $('#msc-load-stores').on('click', function () {
        var $btn = $(this);
        $btn.prop('disabled', true).text('Загрузка…');

        $.post(ajaxUrl, { action: 'msc_get_stores', nonce: nonce }, function (resp) {
            if (resp.success && resp.data.stores) {
                var $sel = $('#msc_stock_store_id');
                $sel.empty().append('<option value="">— выберите —</option>');
                resp.data.stores.forEach(function (s) {
                    $sel.append('<option value="' + s.id + '">' + s.name + '</option>');
                });
            }
            $btn.prop('disabled', false).text('Загрузить склады');
        }).fail(function () {
            $btn.prop('disabled', false).text('Загрузить склады');
        });
    });

    /* ── Stock mode toggle ────────────────────────────────────────── */
    $('#msc_stock_mode').on('change', function () {
        $('#msc-store-row').toggle($(this).val() === 'by_store');
    });

    /* ── Clear logs ───────────────────────────────────────────────── */
    $('#msc-clear-logs').on('click', function () {
        if (!confirm('Очистить логи?')) return;
        var ctx = $(this).data('context') || '';
        $.post(ajaxUrl, { action: 'msc_clear_logs', nonce: nonce, context: ctx }, function (resp) {
            if (resp.success) {
                location.reload();
            }
        });
    });

})(jQuery);
