/**
 * WP AutoTranslate — Script pannello admin
 * Gestisce il test della chiave API via AJAX.
 */
jQuery(function ($) {
    'use strict';

    // --- Copia shortcode negli appunti ---
    $(document).on('click', '.wpat-sc-copy', function () {
        var $btn  = $(this);
        var text  = $btn.prev('.wpat-sc-code').data('copy');
        if ( ! text ) return;

        if ( navigator.clipboard && navigator.clipboard.writeText ) {
            navigator.clipboard.writeText( text ).then(function () {
                $btn.addClass('copied').text('✓ Copiato!');
                setTimeout(function () {
                    $btn.removeClass('copied').text('Copia');
                }, 2000);
            });
        } else {
            // Fallback per browser senza clipboard API
            var $tmp = $('<textarea>').val(text).appendTo('body').select();
            document.execCommand('copy');
            $tmp.remove();
            $btn.addClass('copied').text('✓ Copiato!');
            setTimeout(function () {
                $btn.removeClass('copied').text('Copia');
            }, 2000);
        }
    });

    // --- Test connessione API ---
    $('#wpat-test-btn').on('click', function () {
        var $btn    = $(this);
        var $result = $('#wpat-test-result');

        $btn.prop('disabled', true).text('⏳ Test in corso...');
        $result.hide().removeClass('wpat-test-ok wpat-test-error');

        $.post(wpat_admin.ajax_url, {
            action: 'wpat_test_api',
            nonce:  wpat_admin.nonce
        })
        .done(function (response) {
            if (response.success) {
                var d = response.data;
                $result
                    .addClass('wpat-test-ok')
                    .html(
                        '✅ <strong>Connessione riuscita!</strong><br>' +
                        '<span style="font-size:0.9em;color:#555;">' +
                        '"' + $('<div>').text(d.original).html() + '" → ' +
                        '"<strong>' + $('<div>').text(d.translated).html() + '</strong>"' +
                        ' (' + d.from + ' → ' + d.to + ')' +
                        '</span>'
                    )
                    .show();
            } else {
                $result
                    .addClass('wpat-test-error')
                    .html('❌ <strong>Errore:</strong> ' + response.data)
                    .show();
            }
        })
        .fail(function () {
            $result
                .addClass('wpat-test-error')
                .html('❌ Errore di connessione al server WordPress.')
                .show();
        })
        .always(function () {
            $btn.prop('disabled', false).text('🔍 Testa connessione');
        });
    });
});
