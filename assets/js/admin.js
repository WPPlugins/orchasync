/* global orchasyncAdmin, jQuery */
(function ($) {
    'use strict';

    // Re-sync / Force Sync on the order page. The server answers with the
    // refreshed OrchaSync panel, so the new request shows up straight away.
    function send($btn, action, nonce, busyText, idleText) {
        var orderId = $btn.data('order-id');
        var $box    = $btn.closest('.orchasync-meta-box');

        $box.find('.orchasync-resync-btn, .orchasync-force-sync-btn').prop('disabled', true);
        $btn.text(busyText);

        $.post(orchasyncAdmin.ajaxUrl, { action: action, nonce: nonce, order_id: orderId })
            .done(function (response) {
                var data = response && response.data ? response.data : {};
                if (data.html) {
                    $box.replaceWith(data.html);
                    $box = $('.orchasync-meta-box[data-order-id="' + orderId + '"]');
                }
                notice($box, !!(response && response.success), data.message || (response && response.success ? orchasyncAdmin.i18n.success : orchasyncAdmin.i18n.error));
            })
            .fail(function () {
                notice($box, false, orchasyncAdmin.i18n.error);
            })
            .always(function () {
                $box.find('.orchasync-resync-btn, .orchasync-force-sync-btn').prop('disabled', false);
                $box.find('.orchasync-resync-btn').text(orchasyncAdmin.i18n.resync);
                $box.find('.orchasync-force-sync-btn').text(orchasyncAdmin.i18n.force);
            });
    }

    function notice($box, ok, msg) {
        $box.find('.orchasync-inline-notice').remove();
        var $n = $('<div class="orchasync-inline-notice" role="status"></div>')
            .addClass(ok ? 'is-ok' : 'is-err')
            .text((ok ? '✓ ' : '✕ ') + msg);
        $box.find('.orchasync-ob-actions').append($n);
        setTimeout(function () { $n.fadeOut(300, function () { $n.remove(); }); }, 5000);
    }

    $(document).on('click', '.orchasync-resync-btn', function () {
        send($(this), 'orchasync_resync_order', orchasyncAdmin.nonce, orchasyncAdmin.i18n.resyncing);
    });

    $(document).on('click', '.orchasync-force-sync-btn', function () {
        send($(this), 'orchasync_force_sync_order', orchasyncAdmin.nonceForceSyncOrder, orchasyncAdmin.i18n.forcing);
    });
}(jQuery));
