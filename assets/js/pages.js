/* OrchaSync admin pages: settings, logs, media in the cloud. */
(function ($) {
    'use strict';

    // Copy buttons.
    $(document).on('click', '[data-orchasync-copy]', function () {
        var $b = $(this);
        var label = $b.text();
        if (navigator.clipboard) {
            navigator.clipboard.writeText($b.attr('data-orchasync-copy')).then(function () {
                $b.text((window.orchasyncPages && orchasyncPages.copied) || 'Copied');
                setTimeout(function () { $b.text(label); }, 2000);
            });
        }
    });

    // Ask before a destructive button or form.
    $(document).on('click', 'button[data-orchasync-confirm], input[data-orchasync-confirm]', function (e) {
        if (!window.confirm($(this).attr('data-orchasync-confirm'))) {
            e.preventDefault();
        }
    });
    $(document).on('submit', 'form[data-orchasync-confirm]', function (e) {
        if (!window.confirm($(this).attr('data-orchasync-confirm'))) {
            e.preventDefault();
        }
    });

    // "Select all" checkboxes.
    $(document).on('change', '[data-orchasync-check-all]', function () {
        $($(this).attr('data-orchasync-check-all')).prop('checked', this.checked);
    });

    // Settings: extra fields sent with every order.
    $(document).on('click', '#orchasync-add-cf-row', function () {
        var $b = $(this);
        var op = $b.attr('data-option');
        var idx = $('#orchasync-cf-rows tr').length;
        while ($('#orchasync-cf-rows [name="' + op + '[custom_fields][' + idx + '][key]"]').length) { idx++; }
        var base = op + '[custom_fields][' + idx + ']';
        var $sel = $('<select class="orchasync-cf-vtype"></select>').attr('name', base + '[value_type]');
        ['static', 'order_meta', 'user_meta'].forEach(function (t) {
            $sel.append($('<option></option>').val(t).text($b.attr('data-l-' + t)));
        });
        var $row = $('<tr class="orchasync-cf-row"></tr>')
            .append($('<td></td>').append($('<input type="text" class="regular-text">').attr({ name: base + '[key]', placeholder: $b.attr('data-key-ph') })))
            .append($('<td></td>').append($sel))
            .append($('<td></td>').append($('<input type="text" class="regular-text orchasync-cf-val">').attr({ name: base + '[value]', placeholder: $b.attr('data-ph-static') })))
            .append($('<td></td>').append($('<button type="button" class="button orchasync-cf-remove">&#x2715;</button>')));
        $('#orchasync-cf-rows').append($row);
    });
    $(document).on('change', '.orchasync-cf-vtype', function () {
        var ph = $('#orchasync-add-cf-row').attr('data-ph-' + $(this).val()) || '';
        $(this).closest('tr').find('.orchasync-cf-val').attr('placeholder', ph);
    });
    $(document).on('click', '.orchasync-cf-remove', function () {
        $(this).closest('tr').remove();
    });

    // Logs: request / response viewer.
    function pretty(raw) {
        if (!raw) { return '(empty)'; }
        try { return JSON.stringify(JSON.parse(raw), null, 2); } catch (e) { return String(raw); }
    }
    function closeModal() {
        $('#orchasync-log-modal-backdrop').hide();
        $('#orchasync-log-modal').removeClass('is-open');
        $('body').css('overflow', '');
    }
    $(document).on('click', '.orchasync-view-log', function () {
        var $b = $(this);
        $('#orchasync-modal-log-id').text('#' + $b.attr('data-log-id'));
        $('#orchasync-modal-request').text(pretty($b.attr('data-request')));
        $('#orchasync-modal-response').text(pretty($b.attr('data-response')));
        $('#orchasync-log-modal-backdrop').show();
        $('#orchasync-log-modal').addClass('is-open');
        $('body').css('overflow', 'hidden');
    });
    $(document).on('click', '#orchasync-modal-close, #orchasync-log-modal-backdrop', closeModal);
    $(document).on('keydown', function (e) {
        if (e.key === 'Escape') { closeModal(); }
    });
}(jQuery));
