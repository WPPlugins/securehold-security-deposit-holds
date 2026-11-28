<?php
/**
 * Quantity / refund reconciliation for item-linked Hold Groups.
 *
 * WooCommerce is the only source of truth for an order line's quantity: it
 * changes when an admin edits the line, when a quantity is (partially)
 * refunded, and when such a refund is deleted. Booking plugins that mirror
 * the WooCommerce quantity (Booking Activities does) are never listened to.
 *
 * Scope: Hold Groups that are tied to ONE order line (group_key set, with the
 * line id in the hold metadata — WooCommerce Native and booking groups). The
 * default group (group_key = null, the historical single order hold) is never
 * touched here.
 *
 * What it does, per hold status, once the effective quantity of its line
 * (quantity minus refunded quantity) is known:
 *
 *   effective quantity = 0 (line fully refunded)
 *     scheduled | authorized | captured -> the existing cancellation lifecycle
 *         (Securehold_Booking_Integration_Manager::handle_hold_group_cancelled):
 *         schedule cancelled / PaymentIntent released / captured left alone
 *         with a note.
 *     pending | pending_manual -> cancelled (nothing was ever authorized).
 *
 *   effective quantity > 0
 *     scheduled -> its informational amount follows the new quantity (the real
 *         amount is recomputed from the live line when the hold is created).
 *     authorized -> NEVER modified. If the amount the current quantity would
 *         produce differs, one order note tells the admin to review it.
 *     anything else -> untouched.
 *
 * A deleted refund never recreates anything: a hold that was released or
 * cancelled stays so; a new authorization is an explicit admin action.
 *
 * @package SecureHold
 * @since   3.5.2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Quantity_Reconciler {

    /** @var array<int,bool> Orders currently being reconciled (re-entrancy guard). */
    private static $running = array();

    /**
     * @return void
     */
    public static function register() {
        add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_order_refunded' ), 20, 2 );
        add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'on_refund_deleted' ), 20, 2 );
        add_action( 'woocommerce_saved_order_items', array( __CLASS__, 'on_items_saved' ), 20, 2 );
    }

    /**
     * @param int $order_id
     * @param int $refund_id
     * @return void
     */
    public static function on_order_refunded( $order_id, $refund_id = 0 ) {
        self::reconcile_order( $order_id );
    }

    /**
     * @param int $refund_id
     * @param int $order_id
     * @return void
     */
    public static function on_refund_deleted( $refund_id, $order_id ) {
        self::reconcile_order( $order_id );
    }

    /**
     * @param int   $order_id
     * @param array $items
     * @return void
     */
    public static function on_items_saved( $order_id, $items = array() ) {
        self::reconcile_order( $order_id );
    }

    /**
     * Reconcile every item-linked Hold Group of one order.
     *
     * @param int $order_id
     * @return void
     */
    public static function reconcile_order( $order_id ) {
        $order_id = (int) $order_id;
        if ( $order_id <= 0 || isset( self::$running[ $order_id ] ) ) {
            return;
        }
        if ( ! class_exists( 'SecureHold_DB' ) || ! function_exists( 'wc_get_order' ) ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        $holds = SecureHold_DB::get_holds_for_order( $order_id );
        if ( empty( $holds ) ) {
            return;
        }

        self::$running[ $order_id ] = true;
        try {
            foreach ( $holds as $hold ) {
                self::reconcile_hold( $order, $hold );
            }
        } finally {
            unset( self::$running[ $order_id ] );
        }
    }

    /**
     * @param WC_Order $order
     * @param object   $hold
     * @return void
     */
    private static function reconcile_hold( $order, $hold ) {
        if ( empty( $hold->group_key ) ) {
            return; // default group: out of scope by design
        }

        $item_id = self::order_item_id_for_hold( $hold );
        if ( ! $item_id ) {
            return;
        }

        $item = $order->get_item( $item_id );
        if ( ! $item ) {
            // A line that cannot be found is not evidence of a refund: never
            // act on it (a transient lookup failure must not release money).
            return;
        }

        if ( ! class_exists( 'Securehold_Deposit_Computation_Service' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/services/class-securehold-wp-computation-service.php';
        }
        if ( ! class_exists( 'Securehold_Deposit_Computation_Service' ) ) {
            return;
        }

        $effective = Securehold_Deposit_Computation_Service::effective_item_quantity( $order, $item );
        $status    = (string) $hold->status;
        $order_id  = (int) $order->get_id();

        // ── Line fully refunded ──
        if ( $effective <= 0 ) {
            if ( in_array( $status, array( 'scheduled', 'authorized', 'captured' ), true ) && class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
                Securehold_Booking_Integration_Manager::handle_hold_group_cancelled( 'woocommerce', $hold->group_key, $order_id, 'refund' );
            } elseif ( in_array( $status, array( 'pending', 'pending_manual' ), true ) ) {
                SecureHold_DB::update_hold( $hold->id, array(
                    'status' => 'cancelled',
                    'notes'  => __( 'Cancelled: the order item was fully refunded before this hold was created.', 'securehold-security-deposit-holds' ),
                ) );
                self::log( 'Quantity reconciliation: fully refunded line, pending hold cancelled', $order_id, $hold );
            }
            return;
        }

        // ── Quantity still live ──
        if ( ! in_array( $status, array( 'scheduled', 'authorized' ), true ) ) {
            return;
        }

        $expected = self::expected_amount( $order, $item, $effective );
        if ( null === $expected || $expected <= 0 || abs( $expected - (float) $hold->amount ) < 0.005 ) {
            return;
        }

        if ( 'scheduled' === $status ) {
            SecureHold_DB::update_hold( $hold->id, array( 'amount' => $expected ) );
            self::log( 'Quantity reconciliation: scheduled hold amount follows the new quantity', $order_id, $hold, array(
                'effective_quantity' => $effective,
                'previous_amount'    => (float) $hold->amount,
                'new_amount'         => $expected,
            ) );
            return;
        }

        // authorized: never touched. One note per (hold, quantity, expected amount).
        $flag  = '_securehold_qty_noted_' . (int) $hold->id;
        $stamp = $effective . ':' . $expected;
        if ( (string) $order->get_meta( $flag ) === $stamp ) {
            return;
        }
        $order->add_order_note( sprintf(
            /* translators: 1: hold id, 2: authorized amount, 3: amount the current quantity and rules would produce */
            __( 'SecureHold WP: an order item changed after its security deposit was authorized (hold #%1$d: %2$s authorized, %3$s expected for the current quantity and deposit rules). The authorization was NOT modified; release and recreate it manually if needed.', 'securehold-security-deposit-holds' ),
            (int) $hold->id,
            wp_strip_all_tags( wc_price( $hold->amount, array( 'currency' => $hold->currency ) ) ),
            wp_strip_all_tags( wc_price( $expected, array( 'currency' => $hold->currency ) ) )
        ) );
        $order->update_meta_data( $flag, $stamp );
        $order->save();
        self::log( 'Quantity reconciliation: authorized hold differs from current quantity — note only, no change', $order_id, $hold, array(
            'effective_quantity' => $effective,
            'authorized_amount'  => (float) $hold->amount,
            'expected_amount'    => $expected,
        ) );
    }

    /**
     * Amount the line's CURRENT effective quantity would hold: the resolved
     * unit deposit through the one shared quantity multiplier.
     *
     * @param WC_Order      $order
     * @param WC_Order_Item $item
     * @param int|float     $effective
     * @return float|null Null when the unit deposit cannot be resolved.
     */
    private static function expected_amount( $order, $item, $effective ) {
        $product_id = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
        if ( ! $product_id || ! class_exists( 'Securehold_Config_Resolver' ) ) {
            return null;
        }
        $item_config = Securehold_Deposit_Computation_Service::resolve_item_config(
            $product_id,
            $order,
            Securehold_Config_Resolver::get_active_policy(),
            Securehold_Config_Resolver::get_engine_version()
        );
        if ( ! is_array( $item_config ) || ! isset( $item_config['deposit_amount_resolved'] ) ) {
            return null;
        }
        return round( (float) $item_config['deposit_amount_resolved'] * Securehold_Deposit_Computation_Service::line_quantity_factor( $effective ), 2 );
    }

    /**
     * The order line a Hold Group belongs to: hold metadata first, then the
     * WooCommerce Native key shape ("wc:item:{id}").
     *
     * @param object $hold
     * @return int 0 when the hold is not tied to a line.
     */
    private static function order_item_id_for_hold( $hold ) {
        if ( ! empty( $hold->metadata ) ) {
            $metadata = is_array( $hold->metadata ) ? $hold->metadata : json_decode( (string) $hold->metadata, true );
            if ( is_array( $metadata ) && ! empty( $metadata['order_item_id'] ) ) {
                return (int) $metadata['order_item_id'];
            }
        }
        if ( preg_match( '/^wc:item:(\d+)$/', (string) $hold->group_key, $m ) ) {
            return (int) $m[1];
        }
        return 0;
    }

    private static function log( $message, $order_id, $hold, array $extra = array() ) {
        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( $message, array_merge( array(
                'order_id'  => $order_id,
                'hold_id'   => $hold->id,
                'group_key' => $hold->group_key,
                'status'    => $hold->status,
            ), $extra ), 'info' );
        }
    }
}
