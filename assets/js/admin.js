/**
 * Admin JavaScript
 *
 * @package NivoSearch
 * @since 1.1.0
 */

// No admin JavaScript needed - settings page is static HTML
jQuery(document).ready(function ($) {
    $('.nivo-color-picker').wpColorPicker({
        defaultColor: false,
        change: function (event, ui) {
            // Propagate the chosen colour to the live preview.
            // admin-preview.js listens for native 'input' events on the settings
            // column, so we dispatch one here — more reliable than relying on the
            // iris:change jQuery event bubbling across the DOM.
            var el = event.target;
            if ( el ) {
                el.value = ui.color.toString();
                el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
            }
        },
        clear: function () { },
        hide: true,
        palettes: true
    });

    // Show a sub-option (taxonomy list, custom field keys) only while its toggle is on.
    // style.display, not the hidden attribute: .nivo-setting-row sets display:flex.
    $('[data-nivo-reveal]').each(function () {
        var toggle = this;
        var target = document.getElementById( toggle.getAttribute( 'data-nivo-reveal' ) );
        if ( ! target ) {
            return;
        }
        var sync = function () {
            target.style.display = toggle.checked ? '' : 'none';
        };
        $( toggle ).on( 'change', sync );
        sync();
    });

});