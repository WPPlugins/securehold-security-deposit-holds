<?php
/**
 * Request-scoped bypass of WooCommerce Stripe's
 * Checkout Sessions (Optimized Checkout) for the one checkout SecureHold has
 * made ask for a card on a free cart.
 *
 * Why: WooCommerce Stripe 11.2.0 routes a checkout that carries
 * `wc_stripe_checkout_session_id` to a `mode=payment` Checkout Session. For a
 * total of 0 that session has no PaymentIntent, so the gateway never completes
 * the order. Without Checkout Sessions the same gateway saves the card with a
 * SetupIntent and completes the order natively (validated on a real site).
 *
 * What: the merchant's real setting is NEVER written. A non-persistent filter
 * on `option_woocommerce_stripe_settings` presents `optimized_checkout_element
 * = no` to the gateway, and only while ALL of these hold:
 *   - Card collection for free orders is ON,
 *   - the WooCommerce cart total is 0,
 *   - a SecureHold deposit above 0 applies and the Stripe gateway is there,
 *   - the chosen gateway is Stripe (or none chosen yet),
 *   - the merchant's stored setting really has Optimized Checkout enabled.
 * Every other request/cart sees the stored settings untouched.
 *
 * @package SecureHold
 * @since   3.5.2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Checkout_Sessions_Bypass {

    const FILTER_TAG = 'option_woocommerce_stripe_settings';
    const SETTING    = 'optimized_checkout_element';

    /** The filter is attached (late: once the cart is loaded). */
    private static $armed = false;
    /** Re-entrancy guard: our own checks read the same option. */
    private static $busy = false;
    /** Decision memo: cart state signature => bool. */
    private static $memo = array();
    /** Trace state for this request. */
    private static $trace = array();

    public static function register() {
        // Armed as late as possible: the cart (and the shopper's session) exist.
        add_action( 'woocommerce_cart_loaded_from_session', array( __CLASS__, 'arm' ), 99 );
        add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'disarm' ), 99 );
        add_action( 'shutdown', array( __CLASS__, 'disarm' ), 0 );
    }

    public static function arm() {
        if ( self::$armed ) {
            return;
        }
        add_filter( self::FILTER_TAG, array( __CLASS__, 'filter_settings' ), 99 );
        self::$armed = true;
    }

    /** Removes the filter and writes the end-of-request trace. */
    public static function disarm() {
        if ( ! self::$armed ) {
            return;
        }
        $applied = ! empty( self::$trace['applied'] );
        $after   = null;
        $stored  = null;
        if ( $applied ) {
            // Evaluated while still armed: what the gateway sees in this context.
            $after = self::checkout_sessions_available();
        }
        remove_filter( self::FILTER_TAG, array( __CLASS__, 'filter_settings' ), 99 );
        self::$armed = false;
        if ( $applied ) {
            // Evaluated after removal: the merchant's real, untouched setting.
            $stored = self::checkout_sessions_available();
            self::log( 'filter removed', array(
                'is_checkout_sessions_available_during' => $after,
                'is_checkout_sessions_available_stored' => $stored,
                'stored_setting_unchanged'              => true === $stored,
            ) );
        }
    }

    /**
     * @param mixed $settings Value of the woocommerce_stripe_settings option.
     * @return mixed
     */
    public static function filter_settings( $settings ) {
        if ( self::$busy || ! is_array( $settings ) || ! isset( $settings[ self::SETTING ] ) || 'yes' !== $settings[ self::SETTING ] ) {
            return $settings; // Nothing to bypass: stay out of the way.
        }
        self::$busy = true;
        try {
            $apply = self::should_bypass();
        } catch ( \Throwable $e ) {
            $apply = false;
        }
        self::$busy = false;

        if ( ! $apply ) {
            return $settings;
        }
        $settings[ self::SETTING ] = 'no';
        return $settings;
    }

    /**
     * All five conditions. Called with the re-entrancy guard raised, so every
     * option read below sees the stored settings.
     *
     * @return bool
     */
    private static function should_bypass() {
        if ( ! function_exists( 'WC' ) || ! WC() || ! class_exists( 'Securehold_Payment_Method_Requirement' ) ) {
            return false;
        }
        if ( function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
            return false;
        }
        if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
            return false;
        }
        $cart = WC()->cart;
        if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) || ! method_exists( $cart, 'get_total' ) ) {
            return false;
        }
        if ( ! Securehold_Payment_Method_Requirement::collection_enabled() ) {
            return false;
        }
        $items = $cart->get_cart();
        if ( empty( $items ) ) {
            return false;
        }
        $total = (float) $cart->get_total( 'edit' );
        if ( $total > 0 ) {
            return false; // A paid cart keeps Optimized Checkout.
        }
        $chosen = self::chosen_gateway();
        if ( '' !== $chosen && 'stripe' !== $chosen ) {
            return false;
        }

        $signature = md5( wp_json_encode( array( $total, $chosen, array_keys( $items ), self::quantities( $items ) ) ) );
        if ( isset( self::$memo[ $signature ] ) ) {
            return self::$memo[ $signature ];
        }

        $requires = (bool) Securehold_Payment_Method_Requirement::cart_requires_payment_method( $cart );
        self::$memo[ $signature ] = $requires;

        if ( $requires && empty( self::$trace['applied'] ) ) {
            self::$trace['applied'] = true;
            self::log( 'filter applied', array(
                'context'                          => self::context(),
                'cart_total'                       => $total,
                'deposit_applies'                  => true,
                'card_collection'                  => 'on',
                'chosen_gateway'                   => '' === $chosen ? '(none yet)' : $chosen,
                'is_checkout_sessions_available_before' => self::checkout_sessions_available(),
                'checkout_session_existed_before'  => self::checkout_session_exists(),
            ) );
        }
        return $requires;
    }

    private static function quantities( $items ) {
        $q = array();
        foreach ( $items as $key => $item ) {
            $q[ $key ] = isset( $item['quantity'] ) ? $item['quantity'] : 1;
        }
        return $q;
    }

    private static function chosen_gateway() {
        if ( WC()->session && is_callable( array( WC()->session, 'get' ) ) ) {
            $chosen = WC()->session->get( 'chosen_payment_method' );
            if ( is_string( $chosen ) ) {
                return $chosen;
            }
        }
        return '';
    }

    /** The real helper, read while the guard is raised (stored settings). */
    private static function checkout_sessions_available() {
        if ( class_exists( 'WC_Stripe_Helper' ) && method_exists( 'WC_Stripe_Helper', 'is_checkout_sessions_available' ) ) {
            return (bool) WC_Stripe_Helper::is_checkout_sessions_available();
        }
        return null;
    }

    /** Whether the gateway already holds a Checkout Session for this shopper (no secret read). */
    private static function checkout_session_exists() {
        if ( ! class_exists( 'WC_Stripe_Checkout_Session_Manager' ) || ! method_exists( 'WC_Stripe_Checkout_Session_Manager', 'get_instance' ) ) {
            return null;
        }
        try {
            $data = WC_Stripe_Checkout_Session_Manager::get_instance()->get_current_data();
            return ! empty( $data['session_id'] );
        } catch ( \Throwable $e ) {
            return null;
        }
    }

    /** Where in the request we are (route / ajax action / page), without query strings. */
    private static function context() {
        $uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
        $uri = (string) strtok( $uri, '?' );
        if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() && isset( $_REQUEST['action'] ) ) {
            return 'ajax:' . sanitize_key( (string) wp_unslash( $_REQUEST['action'] ) );
        }
        return ( defined( 'REST_REQUEST' ) && REST_REQUEST ? 'rest:' : 'page:' ) . $uri . ' @' . ( function_exists( 'current_filter' ) ? current_filter() : '' );
    }

    private static function log( $message, $data ) {
        if ( function_exists( 'securehold_log' ) ) {
            // Diagnostic only: written when debug logging is ON, silent otherwise.
            securehold_log( 'Checkout Sessions bypass: ' . $message, $data, 'debug' );
        }
    }
}
