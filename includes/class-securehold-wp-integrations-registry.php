<?php
/**
 * Integrations registry: a small, extensible declaration point for the
 * Settings > Integrations page.
 *
 * Deliberately minimal — this is a registry, not a framework. Anything that
 * wants a card on the Integrations page (a native dependency like
 * WooCommerce, a third-party plugin bridge like MagePeople, a future
 * grouping-policy provider like Booking Activities) adds one array to the
 * 'securehold_integrations' filter. The page template (integrations-tab.php)
 * owns all rendering and PRO-gating decisions; this class owns nothing but
 * collecting and lightly normalizing the declarations.
 *
 * Declaration shape (all keys optional except 'slug' and 'name'):
 *   'slug'                 => string   Unique key, e.g. 'woocommerce'.
 *   'name'                 => string   Display name.
 *   'description'          => string   One or two sentences, plain text.
 *   'is_native'             => bool     True for a hard dependency of the plugin
 *                                       (WooCommerce) — never presented as an
 *                                       optional/experimental third-party add-on.
 *   'plugin_detected'       => bool|null  Whether the underlying plugin is
 *                                       active on this site (null when not
 *                                       applicable / always available).
 *   'tier'                  => string  'free' | 'pro'.
 *   'multi_hold_capable'    => bool     Whether this integration can act as a
 *                                       Multi-Hold grouping SOURCE.
 *   'grouping_source_key'   => string|null  Matches
 *                                       Securehold_Multi_Hold::grouping_source()
 *                                       values when multi_hold_capable is true.
 *   'provides_normalized_date' => bool  True when the integration hands the
 *                                       Scheduled strategy a normalized booking
 *                                       date itself (so no Date Meta Key is
 *                                       needed for the items it groups).
 *   'status'                => string  'available' | 'coming_soon' | 'not_detected'.
 *   'status_label'          => string|null  Override for the status badge text.
 *   'config_note'           => string|null  Short note shown under the card
 *                                       (e.g. what capability is/isn't active).
 *   'hide_capabilities'     => bool     True for a card that is not a Hold Group
 *                                       source (e.g. an external link): the
 *                                       plugin-detected and Multi-Hold status
 *                                       lines are not rendered.
 *   'cta'                   => array|null  External link button:
 *                                       array( 'label' => string, 'url' => string ).
 *
 * @package SecureHold
 * @since   3.5.0 (WooCommerce Native Multi-Hold / Integrations page)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Integrations_Registry {

    /**
     * Every declared integration, normalized (missing keys filled with
     * safe defaults so the template never has to isset()-check them all).
     *
     * @return array
     */
    public static function get_all() {
        $integrations = apply_filters( 'securehold_integrations', array() );
        if ( ! is_array( $integrations ) ) {
            return array();
        }

        $normalized = array();
        foreach ( $integrations as $integration ) {
            if ( ! is_array( $integration ) || empty( $integration['slug'] ) || empty( $integration['name'] ) ) {
                continue; // malformed declaration — skip rather than render a broken card
            }
            $normalized[ $integration['slug'] ] = wp_parse_args( $integration, array(
                'description'        => '',
                'is_native'          => false,
                'plugin_detected'    => null,
                'tier'               => 'free',
                'multi_hold_capable' => false,
                'grouping_source_key' => null,
                'provides_normalized_date' => false,
                'status'             => 'available',
                'status_label'       => null,
                'config_note'        => null,
                'hide_capabilities'  => false,
                'cta'                => null,
            ) );
        }

        return $normalized;
    }

    /**
     * The integration currently supplying the Scheduled strategy's date, if any.
     *
     * Non-null only when an integration that declares 'provides_normalized_date'
     * is the ACTIVE grouping source AND Multi-Hold can really originate groups
     * (PRO capability + "Multiple Hold Groups"). Only then does its own date
     * replace the Date Meta Key for the items it groups; in every other
     * configuration the Date Meta Key keeps its historical meaning.
     *
     * @since 3.5.2
     * @return array|null The normalized integration declaration, or null.
     */
    public static function get_date_provider() {
        if ( ! class_exists( 'Securehold_Multi_Hold' ) || ! Securehold_Multi_Hold::may_create_multiple_groups() ) {
            return null;
        }
        $source = Securehold_Multi_Hold::grouping_source();
        foreach ( self::get_all() as $integration ) {
            if ( ! empty( $integration['provides_normalized_date'] )
                && ! empty( $integration['multi_hold_capable'] )
                && ! empty( $integration['grouping_source_key'] )
                && $integration['grouping_source_key'] === $source ) {
                return $integration;
            }
        }
        return null;
    }

    /**
     * Booking Activities keeps its OWN business timezone setting (default: the
     * PHP timezone when BA first initialised, i.e. UTC on a fresh WordPress) and
     * does not follow later changes of the WordPress timezone. Its event times
     * are naive wall-clock values in THAT timezone — BA's own deadlines and
     * "started events" logic read them that way, and so does SecureHold's
     * adapter. When the two timezones differ, a booking shown by BA as 23:45
     * is 23:45 in the BA timezone, which is a different clock time in the
     * WordPress timezone. This returns a short explanation for the Integrations
     * card in that case, null when they agree (or cannot be compared).
     *
     * @since 3.5.2
     * @return string|null
     */
    public static function booking_activities_timezone_note() {
        if ( ! function_exists( 'bookacti_get_setting_value' ) || ! function_exists( 'wp_timezone' ) ) {
            return null;
        }
        $ba_name = bookacti_get_setting_value( 'bookacti_general_settings', 'timezone' );
        try {
            $ba_tz = new DateTimeZone( (string) $ba_name );
        } catch ( \Exception $e ) {
            return null;
        }
        $wp_tz = wp_timezone();
        $now   = new DateTime( 'now' );
        if ( $ba_tz->getOffset( $now ) === $wp_tz->getOffset( $now ) ) {
            return null;
        }
        return sprintf(
            /* translators: 1: Booking Activities timezone, 2: WordPress timezone */
            __( 'Timezone mismatch: Booking Activities is set to %1$s, WordPress to %2$s. SecureHold reads booking times in the Booking Activities timezone, exactly like Booking Activities does, so a booking can appear at a different clock time in the WordPress timezone. Set both to the same timezone (Booking Activities > Settings > General) for matching times.', 'securehold-security-deposit-holds' ),
            (string) $ba_name,
            function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : $wp_tz->getName()
        );
    }

    /**
     * Register FREE's own known integration declarations (WooCommerce,
     * MagePeople, Booking Activities). Called once from plugin bootstrap.
     *
     * @return void
     */
    public static function register_core_integrations() {
        add_filter( 'securehold_integrations', array( __CLASS__, 'declare_core_integrations' ) );
    }

    /**
     * @param array $integrations
     * @return array
     */
    public static function declare_core_integrations( $integrations ) {
        // WooCommerce — a hard dependency, never presented as an optional
        // third-party integration (mission section 11).
        $integrations[] = array(
            'slug'                => 'woocommerce',
            'name'                => __( 'WooCommerce', 'securehold-security-deposit-holds' ),
            'description'         => __( 'Native integration. SecureHold is a WooCommerce extension: this is always available, not an optional add-on.', 'securehold-security-deposit-holds' ),
            'is_native'           => true,
            'plugin_detected'     => class_exists( 'WooCommerce' ),
            'tier'                => 'free',
            'multi_hold_capable'  => true,
            'grouping_source_key' => 'woocommerce_order_item',
            'status'              => 'available',
        );

        // MagePeople — audited (WooCommerce Native Multi-Hold mission,
        // 2026-09-24, re-verified after rebasing this workspace onto
        // release/free-3.4.11): a real, opt-in bridge DOES exist —
        // Securehold_Config_Resolver::get_magepeople_settings(), gated by
        // its own 'securehold_magepeople_deposit_enabled' option (Settings
        // > Deposit Rules > Third-Party Compatibility), independent of the
        // PRO Rule Engine gate. Fixed-amount Rent Item deposits only;
        // percentage-type deposits are detected and ignored (fall through
        // to Category/Global). Deliberately NOT Multi-Hold capable — this
        // bridge resolves a single deposit candidate for the Rule Engine,
        // it does not group order items into Hold Groups (mission section
        // 15: "Ne lui attribue PAS automatiquement le Multi-Hold").
        $integrations[] = array(
            'slug'               => 'magepeople',
            'name'               => __( 'MagePeople Booking and Rental Manager', 'securehold-security-deposit-holds' ),
            'description'        => __( 'Optional bridge: when enabled, a Rent Item\'s fixed-amount Security Deposit is used automatically if no SecureHold Product Rule matches. Percentage-type deposits are not supported and are ignored.', 'securehold-security-deposit-holds' ),
            'is_native'          => false,
            // RBFW_Woocommerse is the class SecureHold's own bridge code
            // already references (class-securehold-wp-config-resolver.php
            // docblock, 'rbfw_' postmeta keys, 'rbfw_security_deposit'
            // filter in class-securehold-wp-woo.php) — reusing the same
            // verified name rather than guessing a new one.
            'plugin_detected'    => class_exists( 'RBFW_Woocommerse' ) || is_plugin_active_by_slug_guess( 'booking-and-rental-manager' ),
            'tier'               => 'free',
            'multi_hold_capable' => false,
            'status'             => ( get_option( 'securehold_magepeople_deposit_enabled', 'no' ) === 'yes' ) ? 'available' : 'not_detected',
            'status_label'       => ( get_option( 'securehold_magepeople_deposit_enabled', 'no' ) === 'yes' )
                ? __( 'Bridge active', 'securehold-security-deposit-holds' )
                : __( 'Bridge available, not enabled', 'securehold-security-deposit-holds' ),
            // Renders as a checkbox directly on this card (integrations-tab.php).
            // Same option, same save logic as before this moved off the Deposit
            // Rules tab — see settings-page.php's save handler.
            'toggle'             => array(
                'option'      => 'securehold_magepeople_deposit_enabled',
                'label'       => __( 'Use MagePeople security deposit amounts', 'securehold-security-deposit-holds' ),
                'description' => __( 'When a Rent Item (Booking and Rental Manager by MagePeople) has a fixed-amount Security Deposit configured, use it automatically instead of requiring a separate SecureHold Product Rule. An explicit SecureHold Product Rule always takes priority over this. Percentage-type MagePeople deposits are not supported yet and are ignored.', 'securehold-security-deposit-holds' ),
            ),
        );

        // Booking Activities — available since 3.6.0 (the adapter is loaded by the
        // bootstrap). A build that does not load the provider class still reports
        // "Coming soon". No claim of partnership or certification.
        $ba_booted = class_exists( 'Securehold_Booking_Activities_Provider' );
        $integrations[] = array(
            'slug'               => 'booking-activities',
            'name'               => __( 'Booking Activities', 'securehold-security-deposit-holds' ),
            'description'        => $ba_booted
                ? __( 'Each Booking Activities booking can originate its own Hold Group (Multiple Hold Groups, SecureHold PRO).', 'securehold-security-deposit-holds' )
                : __( 'A native Multi-Hold grouping source for Booking Activities bookings is in development.', 'securehold-security-deposit-holds' ),
            'is_native'          => false,
            'plugin_detected'    => function_exists( 'bookacti_wc_get_order_items_bookings' ),
            'tier'               => 'pro',
            'multi_hold_capable' => $ba_booted,
            'grouping_source_key' => 'booking_activities',
            'provides_normalized_date' => $ba_booted,
            'config_note'        => $ba_booted ? self::booking_activities_timezone_note() : null,
            'status'             => $ba_booted ? 'available' : 'coming_soon',
            'status_label'       => $ba_booted ? __( 'Available', 'securehold-security-deposit-holds' ) : __( 'Coming soon', 'securehold-security-deposit-holds' ),
        );

        // SecureHold Stripe App — optional, external. No install detection:
        // the app has no backend and WordPress cannot know whether it is
        // installed in the merchant's Stripe account.
        $integrations[] = array(
            'slug'              => 'stripe-app',
            'name'              => __( 'SecureHold for Stripe Dashboard', 'securehold-security-deposit-holds' ),
            'description'       => __( 'View and manage SecureHold security deposits directly from the Stripe Dashboard. SecureHold works without it.', 'securehold-security-deposit-holds' ),
            'is_native'         => false,
            'plugin_detected'   => null,
            'tier'              => 'free',
            'multi_hold_capable' => false,
            'status'            => 'available',
            'status_label'      => __( 'Optional', 'securehold-security-deposit-holds' ),
            'hide_capabilities' => true,
            'cta'               => array(
                'label' => __( 'Install Stripe App', 'securehold-security-deposit-holds' ),
                'url'   => SECUREHOLD_WP_URL_STRIPE_APP,
            ),
        );

        return $integrations;
    }
}

if ( ! function_exists( 'is_plugin_active_by_slug_guess' ) ) {
    /**
     * Best-effort, side-effect-free guess at whether a plugin folder is
     * active, without assuming any specific MagePeople main-file naming
     * (none is documented/verified — see class docblock). Never asserts a
     * capability the code does not have; used purely for the "plugin
     * detected" display line.
     *
     * @param string $slug_fragment Case-insensitive substring to match against active plugin paths.
     * @return bool
     */
    function is_plugin_active_by_slug_guess( $slug_fragment ) {
        if ( ! function_exists( 'get_option' ) ) {
            return false;
        }
        $active = (array) get_option( 'active_plugins', array() );
        foreach ( $active as $plugin_path ) {
            if ( stripos( $plugin_path, $slug_fragment ) !== false ) {
                return true;
            }
        }
        return false;
    }
}
