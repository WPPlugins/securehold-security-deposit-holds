<?php
/**
 * A security deposit needs a reusable Stripe payment method, whether or not
 * WooCommerce has anything to charge.
 *
 * DEFAULT (option securehold_collect_card_zero_total OFF): the checkout is left
 * exactly as WooCommerce builds it. A free order that ends up with no reusable
 * Stripe payment method stays a valid order; its deposit is flagged "required
 * but not secured" (see report_missing_payment_method()) and nothing is created
 * or scheduled.
 *
 * OPT-IN (option ON): the mechanism below.
 *
 * WooCommerce only shows payment gateways when the cart "needs payment"
 * (total > 0). On a free cart (free product, 100 % coupon) no gateway is
 * offered, so no card is ever collected and the deposit PaymentIntent has
 * nothing to run on. This class closes that gap WITHOUT a payment of its own:
 *
 *   1. When WooCommerce says "no payment needed" but a SecureHold deposit
 *      applies to the cart, the cart is reported as needing a payment method
 *      (woocommerce_cart_needs_payment). WooCommerce then shows its gateways
 *      and routes the checkout to the gateway's process_payment().
 *   2. WooCommerce Stripe Gateway (UPE, classic and Blocks) already handles
 *      an order whose total is 0: it confirms a SetupIntent for the selected
 *      (or saved) payment method, attaches it to the Stripe customer (created
 *      for guests), stores the pm_ id and the customer id on the order and
 *      completes the order with no charge. SecureHold only reads those
 *      meta afterwards, exactly as it does on a paid order.
 *
 * Nothing here creates a charge, a PaymentIntent, a SetupIntent or a Stripe
 * customer, and nothing touches the order total or taxes.
 *
 * A free cart with no applicable deposit is left strictly alone.
 *
 * @package SecureHold
 * @since   3.5.2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Payment_Method_Requirement {

    /** Merchant opt-in: ask for a card on free carts that carry a real deposit. Default OFF. */
    const OPTION = 'securehold_collect_card_zero_total';

    /** Failure code shown in the admin for a deposit that could not be secured for lack of a card. */
    const NOT_SECURED_CODE = 'no_payment_method';

    /** Order meta marking that the missing-payment-method note was written for a group. */
    const NOTED_META = '_securehold_no_payment_method_noted';

    /** Per-request memo: cart signature => bool. */
    private static $cart_memo = array();

    public static function register() {
        add_filter( 'woocommerce_cart_needs_payment', array( __CLASS__, 'filter_cart_needs_payment' ), 20, 2 );
        add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'restrict_gateways_to_stripe' ), 20 );

        // Checkout Blocks / Store API decides between "process the payment" and
        // "complete without payment" on the ORDER (WC_Order::needs_payment()), not
        // on the cart: the classic checkout asks the cart, Blocks asks the order.
        // For the one order SecureHold made the checkout ask a card for, the order
        // must also say it needs payment, or the gateway's process_payment() (and
        // its SetupIntent) never runs and the card the customer typed is dropped.
        add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'flag_store_api_order' ), 10, 1 );
        add_filter( 'woocommerce_order_needs_payment', array( __CLASS__, 'filter_order_needs_payment' ), 20, 3 );
    }

    /** Order ids (this request only) that the Store API must route through the Stripe gateway. */
    private static $store_api_orders = array();

    /**
     * @param WC_Order $order Order the Store API just created from the cart.
     * @return void
     */
    public static function flag_store_api_order( $order ) {
        if ( ! self::collection_enabled() || ! is_object( $order ) || ! method_exists( $order, 'get_total' ) ) {
            return;
        }
        $chosen = (string) $order->get_payment_method();
        if ( (float) $order->get_total() > 0 || ( '' !== $chosen && 'stripe' !== $chosen ) ) {
            return; // A paid order, or one that chose another gateway: left to WooCommerce.
        }
        if ( ! self::stripe_gateway_available() || ! self::order_deposit_applies( $order ) ) {
            return;
        }
        self::$store_api_orders[ (int) $order->get_id() ] = true;
    }

    /**
     * @param bool     $needs_payment WooCommerce's own answer.
     * @param WC_Order $order
     * @param array    $valid_statuses Statuses from which an order can be paid.
     * @return bool
     */
    public static function filter_order_needs_payment( $needs_payment, $order = null, $valid_statuses = array() ) {
        if ( $needs_payment || ! is_object( $order ) || empty( self::$store_api_orders[ (int) $order->get_id() ] ) ) {
            return $needs_payment;
        }
        $valid_statuses = ! empty( $valid_statuses ) ? $valid_statuses : array( 'pending', 'failed' );
        return $order->has_status( $valid_statuses );
    }

    /**
     * Where SecureHold itself is what makes the checkout ask for a payment
     * method (free cart, deposit applies), only the Stripe gateway may be
     * offered: any other gateway would complete the free order with no Stripe
     * PaymentMethod and leave the deposit with nothing to run on. WooCommerce
     * also rejects a posted payment method that is not in this list, so the
     * restriction holds server-side. Every other cart (paid, or free without a
     * deposit) keeps the merchant's full list untouched.
     *
     * @param array $gateways id => WC_Payment_Gateway
     * @return array
     */
    public static function restrict_gateways_to_stripe( $gateways ) {
        if ( ! is_array( $gateways ) || ! isset( $gateways['stripe'] ) ) {
            return $gateways;
        }
        if ( function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
            return $gateways;
        }
        if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ) {
            return $gateways;
        }
        $cart = ( function_exists( 'WC' ) && WC() ) ? WC()->cart : null;
        if ( ! self::cart_total_is_zero( $cart ) || ! self::cart_requires_payment_method( $cart ) ) {
            return $gateways;
        }
        return array( 'stripe' => $gateways['stripe'] );
    }

    private static function cart_total_is_zero( $cart ) {
        return is_object( $cart ) && method_exists( $cart, 'get_total' ) && (float) $cart->get_total( 'edit' ) <= 0;
    }

    /**
     * @param bool          $needs_payment WooCommerce's own answer.
     * @param WC_Cart|mixed $cart
     * @return bool
     */
    public static function filter_cart_needs_payment( $needs_payment, $cart = null ) {
        if ( $needs_payment ) {
            return $needs_payment; // A payment is due: the gateway is shown anyway, nothing to add.
        }
        return self::cart_requires_payment_method( $cart ) ? true : $needs_payment;
    }

    /** Whether the merchant opted in to card collection on free carts. */
    public static function collection_enabled() {
        return '1' === (string) get_option( self::OPTION, '' );
    }

    /**
     * Whether the opt-in is on, a SecureHold deposit above zero applies to this
     * cart and a Stripe gateway is there to collect the payment method for it.
     *
     * @param WC_Cart|mixed $cart
     * @return bool
     */
    public static function cart_requires_payment_method( $cart = null ) {
        if ( ! self::collection_enabled() ) {
            return false; // Default: SecureHold never touches the checkout.
        }
        if ( null === $cart && function_exists( 'WC' ) && WC() ) {
            $cart = WC()->cart;
        }
        if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
            return false;
        }

        $items = $cart->get_cart();
        if ( empty( $items ) ) {
            return false;
        }

        $signature = md5( wp_json_encode( array_map( function ( $item ) {
            return array(
                isset( $item['product_id'] ) ? $item['product_id'] : 0,
                isset( $item['variation_id'] ) ? $item['variation_id'] : 0,
                isset( $item['quantity'] ) ? $item['quantity'] : 1,
            );
        }, array_values( $items ) ) ) );
        if ( isset( self::$cart_memo[ $signature ] ) ) {
            return self::$cart_memo[ $signature ];
        }

        $result = false;
        self::load_computation_service();
        if ( self::stripe_gateway_available() && class_exists( 'Securehold_Deposit_Computation_Service' ) ) {
            // A free cart: a percentage deposit is 0, so only a deposit that can
            // really be positive makes the checkout ask for a card.
            $computed = method_exists( 'Securehold_Deposit_Computation_Service', 'compute_for_zero_total_cart' )
                ? Securehold_Deposit_Computation_Service::compute_for_zero_total_cart( $items )
                : Securehold_Deposit_Computation_Service::compute_for_cart( $items );
            $result   = ! empty( $computed['has_hold'] ) && (float) $computed['total_amount'] > 0;
        }

        /**
         * Last word on whether this cart needs a payment method for its deposit.
         *
         * @param bool  $result Whether a deposit payment method is required.
         * @param array $items  Cart items.
         */
        $result = (bool) apply_filters( 'securehold_cart_requires_payment_method', $result, $items );

        self::$cart_memo[ $signature ] = $result;
        return $result;
    }

    /**
     * The computation service is loaded lazily by the code that needs it. A
     * Store API (Checkout Blocks) request never reaches that code before it asks
     * whether the cart needs payment, so load it here instead of assuming.
     */
    private static function load_computation_service() {
        if ( ! class_exists( 'Securehold_Deposit_Computation_Service' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/services/class-securehold-wp-computation-service.php';
        }
    }

    /**
     * The Stripe gateway ('stripe') is registered, enabled and available. Read
     * from the registered gateways, never from the available-gateways list,
     * which would re-enter needs_payment() / this class's own filter.
     */
    private static function stripe_gateway_available() {
        if ( ! function_exists( 'WC' ) || ! WC() || ! method_exists( WC(), 'payment_gateways' ) ) {
            return false;
        }
        $all = WC()->payment_gateways()->payment_gateways();
        if ( ! isset( $all['stripe'] ) || ! is_object( $all['stripe'] ) ) {
            return false;
        }
        $gateway = $all['stripe'];
        return 'yes' === $gateway->enabled && ( ! method_exists( $gateway, 'is_available' ) || $gateway->is_available() );
    }

    /**
     * True when this order owed nothing to WooCommerce and the Stripe gateway
     * left no reusable pm_ reference on it, i.e. the deposit has no card to run
     * on and never will: the only source of a payment method on such an order
     * is the checkout step above. Paid orders are never judged here — their
     * payment data can still be arriving (see the missing_stripe_data retry).
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function order_lacks_payment_method( $order ) {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_total' ) ) {
            return false;
        }
        if ( (float) $order->get_total() > 0 ) {
            return false;
        }
        if ( ! class_exists( 'SecureHold_Stripe' ) || ! method_exists( 'SecureHold_Stripe', 'resolve_order_payment_reference' ) ) {
            return false;
        }
        $reference = SecureHold_Stripe::resolve_order_payment_reference( $order );
        return empty( $reference['usable'] );
    }

    /**
     * The gateway is DONE with this order: it reached processing/completed (what
     * WC_Order::payment_complete() leaves it in). Before that — "checkout-draft"
     * turning "pending" at the very start of a Checkout Blocks request, or
     * "pending" while the Stripe gateway is still confirming its SetupIntent — the
     * pm_/cus_ meta are simply not written yet, and an order without them says
     * nothing about whether a card will exist a moment later.
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function order_is_settled( $order ) {
        return is_object( $order ) && method_exists( $order, 'get_status' )
            && in_array( $order->get_status(), array( 'processing', 'completed' ), true );
    }

    /**
     * Whether a deposit applies to this order at all (rule resolved, amount
     * above zero, gate passed). Used so a free order with no deposit is never
     * reported as missing a payment method.
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function order_deposit_applies( $order ) {
        self::load_computation_service();
        if ( class_exists( 'Securehold_Config_Resolver' ) === false && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-config-resolver.php';
        }
        if ( ! class_exists( 'Securehold_Deposit_Gate' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-deposit-gate.php';
        }
        if ( ! class_exists( 'Securehold_Deposit_Computation_Service' ) ) {
            return false;
        }
        $config = Securehold_Deposit_Computation_Service::compute( $order );
        if ( empty( $config['deposit_amount_resolved'] ) || (float) $config['deposit_amount_resolved'] <= 0 ) {
            return false;
        }
        if ( class_exists( 'Securehold_Deposit_Gate' ) && ! Securehold_Deposit_Gate::should_require_deposit( $order ) ) {
            return false;
        }
        return true;
    }

    /**
     * Whether the admin should see this order as "deposit required but not
     * secured" (flag written by report_missing_payment_method()).
     *
     * @param WC_Order $order
     * @return bool
     */
    public static function is_not_secured( $order ) {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
            return false;
        }
        $noted = $order->get_meta( self::NOTED_META, true );
        return is_array( $noted ) && ! empty( $noted );
    }

    /**
     * Surface — once per Hold Group — that a deposit applies but no payment
     * method exists, instead of leaving a Scheduled placeholder that can never
     * run or a silent skip.
     *
     * @param WC_Order    $order
     * @param string|null $group_key
     * @return void
     */
    public static function report_missing_payment_method( $order, $group_key = null ) {
        if ( ! is_object( $order ) ) {
            return;
        }
        $noted = $order->get_meta( self::NOTED_META, true );
        $noted = is_array( $noted ) ? $noted : array();
        $key   = null !== $group_key ? (string) $group_key : '';
        if ( isset( $noted[ $key ] ) ) {
            return;
        }
        $noted[ $key ] = time();
        $order->update_meta_data( self::NOTED_META, $noted );
        $order->save();

        $order->add_order_note(
            __( 'SecureHold: security deposit required but not secured. No reusable Stripe payment method is available for this order, so no hold was created or scheduled. The order itself is unaffected.', 'securehold-security-deposit-holds' )
        );

        if ( class_exists( 'Securehold_Scheduler' ) && method_exists( 'Securehold_Scheduler', 'record_external_hold_failure' ) ) {
            Securehold_Scheduler::record_external_hold_failure( $order, self::NOT_SECURED_CODE, 'Free order without a collected Stripe payment method' );
        }
        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Payment method requirement: free order has no usable Stripe payment method — deposit not created', array(
                'order_id'  => method_exists( $order, 'get_id' ) ? $order->get_id() : 0,
                'group_key' => $group_key,
            ), 'warning' );
        }
    }
}
