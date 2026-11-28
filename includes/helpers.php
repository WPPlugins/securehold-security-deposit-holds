<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function securehold_get_stripe_keys() {
    $mode = get_option('securehold_stripe_mode', 'test');
    
    if ($mode === 'live') {
        return array(
            'publishable' => get_option('securehold_stripe_live_publishable_key'),
            'secret' => get_option('securehold_stripe_live_secret_key'),
        );
    }
    
    return array(
        'publishable' => get_option('securehold_stripe_test_publishable_key'),
        'secret' => get_option('securehold_stripe_test_secret_key'),
    );
}

function securehold_format_currency($amount, $currency = 'usd') {
    return number_format($amount, 2) . ' ' . strtoupper($currency);
}

/**
 * SecureHold leveled logging system.
 *
 * Severity levels (ordered by importance):
 *   'error'   → Always logged. Failures, exceptions, broken state.
 *   'warning' → Always logged. Non-fatal issues, degraded paths.
 *   'info'    → Logged with reduced detail when debug OFF. Key lifecycle events.
 *   'debug'   → Only logged when "Enable Debug Logging" is ON.
 *
 * @param string $message  Human-readable log message (max 255 chars stored in DB).
 * @param array  $data     Structured context (key-value). Avoid raw Stripe args.
 * @param string $severity One of: 'error', 'warning', 'info', 'debug'.
 */
function securehold_log($message, $data = array(), $severity = 'info') {

    // ── Determine debug mode (cached per request) ──
    static $debug_enabled = null;
    if ($debug_enabled === null) {
        $debug_enabled = (get_option('securehold_enable_logging', 'no') === 'yes');
    }

    // ── Level gate: skip DEBUG entries when debug is OFF ──
    if ($severity === 'debug' && !$debug_enabled) {
        return;
    }

    // ── Scrub verbose data from INFO logs when debug is OFF ──
    $log_data = $data;
    if (!$debug_enabled && $severity === 'info' && is_array($log_data)) {
        // Keep only essential keys — strip verbose diagnostic context
        $essential_keys = array(
            'order_id', 'intent_id', 'customer_id', 'payment_method_id',
            'sfu', 'setup_future_usage', 'sfu_before', 'sfu_after',
            'diagnosis', 'injection_layer', 'pm_reusable',
            'error', 'reason', 'status', 'hold_id',
            // Rule Engine winner summary keys
            'source', 'timing', 'amount_resolved', 'fallbacks_count',
        );
        $log_data = array_intersect_key($log_data, array_flip($essential_keys));
    }

    // Write to the WooCommerce file logger.
    if (function_exists('wc_get_logger')) {
        $logger = wc_get_logger();
        $context = array('source' => 'securehold-stripe-deposits');
        $log_entry = $message;
        if (!empty($log_data)) {
            $log_entry .= ' ' . wp_json_encode($log_data);
        }
        $logger->log($severity, $log_entry, $context);
    }

    // Write to the plugin's database log table (used by the admin log viewer).
    global $wpdb;
    $table_name = $wpdb->prefix . 'securehold_logs';

    // Guard: table may be absent on a partially installed or freshly activated site.
    if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $table_name ) ) ) === $table_name ) {
        // Auto-extract order_id and hold_id from the data array when available,
        // so each row can be found by either indexed column. hold_id was part
        // of the schema from the start but never populated here — every caller
        // that already passes it (Securehold_Hold_State::log(), the webhook
        // handlers) had it silently dropped into the JSON blob only, with no
        // indexed way to ask "every log row for this one hold". Multi-Hold
        // engine, logs increment.
        $log_order_id = null;
        if (is_array($log_data) && !empty($log_data['order_id'])) {
            $log_order_id = intval($log_data['order_id']);
        }

        $log_hold_id = null;
        if (is_array($log_data) && !empty($log_data['hold_id'])) {
            $log_hold_id = intval($log_data['hold_id']);
        }

        $wpdb->insert(
            $table_name,
            array(
                'hold_id'    => $log_hold_id,
                'order_id'   => $log_order_id,
                'event_type' => 'system',
                'message'    => substr($message, 0, 255),
                'data'       => !empty($log_data) ? wp_json_encode($log_data) : null,
                'severity'   => $severity,
                'created_at' => current_time('mysql')
            ),
            array('%d', '%d', '%s', '%s', '%s', '%s', '%s')
        );
    }
}

function securehold_get_woocommerce_stripe_keys() {
    $stripe_settings = get_option('woocommerce_stripe_settings');
    $testmode = (!empty($stripe_settings['testmode']) && $stripe_settings['testmode'] === 'yes');
    
    if ($testmode) {
        $secret_key = !empty($stripe_settings['test_secret_key']) ? $stripe_settings['test_secret_key'] : '';
        $publishable_key = !empty($stripe_settings['test_publishable_key']) ? $stripe_settings['test_publishable_key'] : '';
    } else {
        $secret_key = !empty($stripe_settings['secret_key']) ? $stripe_settings['secret_key'] : '';
        $publishable_key = !empty($stripe_settings['publishable_key']) ? $stripe_settings['publishable_key'] : '';
    }
    
    return array(
        'secret' => $secret_key,
        'publishable' => $publishable_key,
        'testmode' => $testmode
    );
}

/**
 * Compare SecureHold mode vs WooCommerce Stripe Gateway mode.
 * Reads only wp_options — no API call, no side effects.
 * 'gateway_active' is false when the WooCommerce Stripe plugin has never been configured.
 *
 * @return array {
 *   securehold:     'test'|'live',
 *   woocommerce:    'test'|'live'|null,
 *   gateway_active: bool,
 *   aligned:        bool,
 * }
 */
function securehold_get_stripe_mode_status() {
    $sh_mode = get_option( 'securehold_stripe_mode', 'test' );

    // Force WooCommerce to load gateway class files before checking class existence.
    // WooCommerce lazily initializes payment gateways; class_exists( 'WC_Gateway_Stripe' )
    // returns false until payment_gateways() is called. Guards prevent fatal error if WooCommerce is absent.
    if ( function_exists( 'WC' ) && WC() && method_exists( WC(), 'payment_gateways' ) ) {
        WC()->payment_gateways()->payment_gateways();
    }

    $gateway_active = class_exists( 'WC_Gateway_Stripe' );

    if ( $gateway_active ) {
        $wc_settings = get_option( 'woocommerce_stripe_settings', array() );
        $wc_mode     = ( ! empty( $wc_settings['testmode'] ) && $wc_settings['testmode'] === 'yes' )
            ? 'test'
            : 'live';
    } else {
        $wc_mode = null;
    }

    return array(
        'securehold'     => $sh_mode,
        'woocommerce'    => $wc_mode,
        'gateway_active' => $gateway_active,
        'aligned'        => $gateway_active && ( $sh_mode === $wc_mode ),
    );
}

if ( ! function_exists( 'securehold_rule_engine_enabled' ) ) {
    /**
     * Returns true when the premium Rule Engine is available and enabled.
     *
     * PRO registers: add_filter( 'securehold_rule_engine_enabled', '__return_true' );
     * Future: replace __return_true with securehold_feature_enabled('rule_engine') check.
     *
     * @since 4.6.0
     * @return bool
     */
    function securehold_rule_engine_enabled() {
        if ( function_exists( 'securehold_feature_enabled' ) ) {
            return securehold_feature_enabled( 'rule_engine' );
        }
        return (bool) apply_filters( 'securehold_rule_engine_enabled', false );
    }
}

if ( ! function_exists( 'securehold_pro_automations_enabled' ) ) {
    /**
     * Returns true when the PRO automation engine is available and enabled.
     * Controls: delayed, scheduled, status-based strategies, configurable auto-release.
     *
     * Resolution order:
     *   1. If the centralized feature flag system is available, delegate to it.
     *   2. Otherwise fall back to the legacy filter (PRO registers __return_true).
     *
     * @since 4.7.0
     * @return bool
     */
    function securehold_pro_automations_enabled() {
        if ( function_exists( 'securehold_feature_enabled' ) ) {
            return securehold_feature_enabled( 'deposit_automation' );
        }
        return (bool) apply_filters( 'securehold_pro_automations_enabled', false );
    }
}

if ( ! function_exists( 'securehold_frontend_pro_enabled' ) ) {
    /**
     * Returns true when PRO frontend features are available and enabled.
     *
     * Controls:
     *   - My Account tab (endpoint, menu item, content rendering)
     *   - Advanced checkout message variables (all except {amount}), style, position
     *   - [securehold_my_deposits] shortcode rendering
     *   - [securehold_checkout_message] shortcode rendering
     *
     * Resolution order:
     *   1. If the centralized feature flag system is available, delegate to it.
     *   2. Otherwise fall back to the legacy filter (PRO registers __return_true).
     *
     * @since 5.5.0
     * @return bool
     */
    function securehold_frontend_pro_enabled() {
        if ( function_exists( 'securehold_feature_enabled' ) ) {
            return securehold_feature_enabled( 'frontend' );
        }
        return (bool) apply_filters( 'securehold_frontend_pro_enabled', false );
    }
}

if ( ! function_exists( 'securehold_feature_enabled' ) ) {
    /**
     * Centralized feature flag resolver.
     *
     * Returns true when a named feature is enabled for the current runtime.
     * PRO plugin enables PRO features via the 'securehold_feature_enabled' filter.
     * A future license system can restrict features by adding a higher-priority filter.
     *
     * @since 5.6.0
     * @param  string $feature  Feature slug: 'rule_engine', 'deposit_automation',
     *                          'frontend', 'dashboard', 'logs', 'tools', 'extensions',
     *                          'multi_hold_groups'.
     *                          Unknown slugs return false by default.
     * @return bool
     */
    function securehold_feature_enabled( $feature ) {
        static $defaults = array(
            'rule_engine'        => false,
            'deposit_automation' => false,
            'frontend'           => false,
            'dashboard'          => false,
            'logs'               => false,
            'tools'              => false,
            'extensions'         => false,
            // Capability to CREATE new Multi-Hold Groups (PRO-only). Never
            // gates reading/administering Hold Groups that already exist —
            // see Securehold_Multi_Hold::may_create_multiple_groups().
            'multi_hold_groups'  => false,
        );

        $default = isset( $defaults[ $feature ] ) ? $defaults[ $feature ] : false;

        return (bool) apply_filters( 'securehold_feature_enabled', $default, $feature );
    }
}

if ( ! function_exists( 'securehold_license_diagnostics' ) ) {
    /**
     * Non-sensitive PRO license diagnostics, for the Support Bundle.
     *
     * FREE never references Securehold_License_Manager directly — PRO
     * registers add_filter( 'securehold_license_diagnostics', ... ) when it
     * loads (same decoupling as securehold_feature_enabled()). With PRO
     * absent, or before its filter is registered, this returns the default
     * shape below rather than an empty array, so callers never have to
     * special-case a missing key.
     *
     * @since 3.4.7
     * @return array
     */
    function securehold_license_diagnostics() {
        $default = array( 'pro_present' => false );

        return (array) apply_filters( 'securehold_license_diagnostics', $default );
    }
}

if ( ! function_exists( 'securehold_license_status' ) ) {
    /**
     * Returns the current stored license status for SecureHold PRO.
     *
     * Read-only helper. Makes no API call and has no side effects.
     * Returns 'inactive' when no license data is stored.
     *
     * Possible values: 'valid' | 'invalid' | 'expired' | 'inactive' | 'unknown'
     *                  'not_found' | 'conflict'
     *
     * @since 5.7.0
     * @return string
     */
    function securehold_license_status() {
        $data = get_option( 'securehold_pro_license', array() );
        return ! empty( $data['status'] ) ? (string) $data['status'] : 'inactive';
    }
}

if ( ! function_exists( 'securehold_license_is_valid' ) ) {
    /**
     * Returns true when the stored SecureHold PRO license allows feature access.
     *
     * 'valid'   — license confirmed active.
     * 'unknown' — grace period: server unreachable after 7+ consecutive check
     *             failures; features remain enabled to avoid disruption.
     *
     * All other statuses (inactive, invalid, expired, not_found, conflict) → false.
     * Makes no API call and has no side effects.
     *
     * @since 5.8.0
     * @return bool
     */
    function securehold_license_is_valid() : bool {
        return in_array( securehold_license_status(), array( 'valid', 'unknown' ), true );
    }
}


if ( ! function_exists( 'securehold_validate_stripe_key' ) ) {
    /**
     * Check that a Stripe key carries one of the expected prefixes.
     *
     * Lived in admin/views/settings-page.php, so it only existed while that page
     * rendered — which is why the Setup Wizard, saving the same credentials
     * through a different screen, validated nothing at all.
     *
     * Prefix agreement is a cheap sanity check, not proof of anything: a well
     * formed key can still belong to another account or another test
     * environment. Securehold_Stripe_Context answers that question.
     *
     * @since 3.4.4
     *
     * @param string $value    Submitted key.
     * @param array  $prefixes Accepted prefixes.
     * @return bool
     */
    function securehold_validate_stripe_key( $value, array $prefixes ) {
        foreach ( $prefixes as $prefix ) {
            if ( strncmp( $value, $prefix, strlen( $prefix ) ) === 0 ) {
                return true;
            }
        }
        return false;
    }
}

if ( ! function_exists( 'securehold_stripe_key_prefixes' ) ) {
    /**
     * Accepted key prefixes for a given mode.
     *
     * Restricted keys (rk_) are accepted: they are a legitimate, tighter-scoped
     * way to run SecureHold, even though they may be denied Account access.
     *
     * @since 3.4.4
     *
     * @param string $mode 'test' or 'live'.
     * @return array publishable, secret.
     */
    function securehold_stripe_key_prefixes( $mode ) {
        return ( $mode === 'live' )
            ? array( 'publishable' => array( 'pk_live_' ), 'secret' => array( 'sk_live_', 'rk_live_' ) )
            : array( 'publishable' => array( 'pk_test_' ), 'secret' => array( 'sk_test_', 'rk_test_' ) );
    }
}

if ( ! function_exists( 'securehold_get_webhook_url' ) ) {
    /**
     * The SecureHold webhook endpoint URL.
     *
     * Single source of truth, matching the route registered by
     * Securehold_Webhook::register_routes(). Diagnostics used to compose their
     * own strings, and one of them still printed /wc-api/securehold_webhook/ —
     * a path this plugin has never registered — which sent support looking for a
     * webhook problem that did not exist.
     *
     * @since 3.4.4
     * @return string
     */
    function securehold_get_webhook_url() {
        return rest_url( 'securehold/v1/webhook' );
    }
}

if ( ! function_exists( 'securehold_format_utc_datetime' ) ) {
    /**
     * Render a UTC "Y-m-d H:i:s" column value (expires_at, scheduled_for) in the
     * WordPress timezone.
     *
     * SecureHold stores TWO kinds of datetimes: created_at / authorized_at /
     * captured_at / released_at and the log table use current_time('mysql')
     * (already site-local, shown as-is), while expires_at and scheduled_for are
     * gmdate() values. date_i18n() on a real timestamp prints UTC; wp_date()
     * applies the site timezone.
     *
     * @since 3.5.2
     * @param string      $utc_datetime 'Y-m-d H:i:s' in UTC.
     * @param string|null $format       Defaults to the site date + time formats.
     * @return string Empty when the value cannot be parsed.
     */
    function securehold_format_utc_datetime( $utc_datetime, $format = null ) {
        $ts = strtotime( (string) $utc_datetime . ' UTC' );
        if ( ! $ts ) {
            return '';
        }
        if ( null === $format ) {
            $format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
        }
        return wp_date( $format, $ts );
    }
}

if ( ! function_exists( 'securehold_scheduled_hold_state' ) ) {
    /**
     * Where a Scheduled hold stands relative to its WP-Cron event.
     *
     *   'future'  : event pending, due time ahead
     *   'overdue' : event still pending but already due (WP-Cron has not run it yet)
     *   'missing' : no event exists for this hold
     *   'none'    : not a Scheduled hold (authorized, captured, released...) — no
     *               Scheduled/Overdue state must be shown
     *
     * @since 3.5.2
     * @param string   $hold_status
     * @param int|bool $cron_timestamp wp_next_scheduled() result (false when none).
     * @param int|null $now
     * @return string
     */
    function securehold_scheduled_hold_state( $hold_status, $cron_timestamp, $now = null ) {
        if ( 'scheduled' !== $hold_status ) {
            return 'none';
        }
        if ( ! $cron_timestamp ) {
            return 'missing';
        }
        $now = null === $now ? time() : (int) $now;
        return ( (int) $cron_timestamp <= $now ) ? 'overdue' : 'future';
    }
}

if ( ! function_exists( 'securehold_hold_amount_label' ) ) {
    /**
     * Payment Details label for a hold's amount: only a hold that reached
     * Stripe holds an "Authorized Amount".
     *
     * @since 3.5.2
     * @param string $hold_status
     * @return string
     */
    function securehold_hold_amount_label( $hold_status ) {
        if ( in_array( $hold_status, array( 'authorized', 'captured', 'released' ), true ) ) {
            return __( 'Authorized Amount', 'securehold-security-deposit-holds' );
        }
        if ( 'scheduled' === $hold_status ) {
            return __( 'Scheduled Amount', 'securehold-security-deposit-holds' );
        }
        return __( 'Hold Amount', 'securehold-security-deposit-holds' );
    }
}

if ( ! function_exists( 'securehold_date_key_display' ) ) {
    /**
     * How the Applied Configuration shows "Date Meta Key" for one hold.
     * A booking-integration Hold Group (group key bk: / bkg:) takes its date
     * from the provider, so the configured meta key never served and must not
     * look like it did.
     *
     * @since 3.5.2
     * @param string|null $group_key
     * @param mixed       $metadata  Hold metadata (JSON string or array).
     * @param string      $meta_key  The stored/configured meta key.
     * @return array{used: bool, text: string}
     */
    function securehold_date_key_display( $group_key, $metadata, $meta_key ) {
        if ( is_string( $group_key ) && preg_match( '/^bkg?:([^:]+):/', $group_key, $m ) ) {
            $decoded  = is_array( $metadata ) ? $metadata : json_decode( (string) $metadata, true );
            $provider = ( is_array( $decoded ) && ! empty( $decoded['provider'] ) ) ? $decoded['provider'] : $m[1];
            $name     = ucwords( str_replace( '-', ' ', $provider ) );
            return array(
                'used' => false,
                /* translators: %s = integration name, e.g. Booking Activities */
                'text' => sprintf( __( 'Not used (date provided by %s)', 'securehold-security-deposit-holds' ), $name ),
            );
        }
        return array( 'used' => true, 'text' => (string) $meta_key );
    }
}

if ( ! function_exists( 'securehold_label_has_id' ) ) {
    /**
     * True when a rule label already shows the rule id ("Name (#66)", "Name #66"),
     * so the admin does not print the same "#66" a second time after it.
     *
     * @param string     $label
     * @param int|string $id
     * @return bool
     */
    function securehold_label_has_id( $label, $id ) {
        return 1 === preg_match( '/#' . preg_quote( (string) $id, '/' ) . '\)?\s*$/', (string) $label );
    }
}
