/**
 * SecureHold Admin - Metabox confirmation handler
 * Loaded only on WooCommerce order edit pages (classic + HPOS).
 * Handles data-confirm on Release buttons in the SecureHold order metabox.
 * Handle: securehold-admin-metabox
 */
jQuery(document).ready(function($) {
    $(document).on('click', 'button[data-confirm], input[data-confirm], a[data-confirm]', function(e) {
        var message = $(this).attr('data-confirm');
        if (message && !window.confirm(message)) {
            e.preventDefault();
            return false;
        }
    });
});
