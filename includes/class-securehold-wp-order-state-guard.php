<?php
/**
 * A deposit must never stay executable on an order that cannot be paid.
 *
 * Real case this closes: a customer's card was declined at checkout. The
 * Stripe gateway had already written the declined card's pm_ on the order, the
 * order went pending -> failed, and that status change re-fired SecureHold's
 * creation hooks. The only guard was "no pm_", so a Scheduled placeholder (DB
 * row + WP-Cron event) was created for the FAILED order. The customer then
 * retried successfully on a new order, which got its own placeholder for the
 * SAME booking: two executable deposits for one booking, one of them on a
 * dead order and a card that was declined.
 *
 * Three rules, enforced in one place:
 *   1. CREATE nothing for an order whose status is non-payable.
 *   2. When an order BECOMES non-payable, cancel the deposits it already holds
 *      that have not been created at Stripe yet (scheduled / pending /
 *      pending_manual): unschedule the cron event, keep the row as 'cancelled'
 *      for the audit trail. Authorized / captured / released holds are never
 *      touched here.
 *   3. EXECUTE nothing for such an order (cron callback).
 *
 * A failed order can be paid again from its "Pay" link and then becomes
 * processing / completed / on-hold. A deposit cancelled ONLY because of the
 * order state is therefore marked, and removed again when the order becomes
 * payable, so the normal creation paths re-create it exactly once. Rows
 * cancelled for any other reason (admin, refund, booking cancelled) carry no
 * marker and are never reopened.
 *
 * Deliberately a deny-list, not an allow-list: pending (Blocks draft -> pending,
 * zero-total orders completed a moment later), on-hold (bank transfer, manual
 * capture, By Status trigger) and every custom status stay legitimate.
 *
 * @package SecureHold
 * @since   3.5.2
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Payable_Order_Guard {

    /** Marker stored in the row's metadata when the order state alone cancelled it. */
    const CANCEL_REASON = 'order_not_payable';

    /** Row statuses that exist only inside SecureHold (nothing created at Stripe yet). */
    private static $placeholder_statuses = array( 'scheduled', 'pending', 'pending_manual' );

    /** Statuses a failed order may be recovered to. */
    private static $recovery_statuses = array( 'processing', 'completed', 'on-hold' );

    /**
     * Orders for which the payment gateway confirmed a payment in THIS request
     * (woocommerce_pre_payment_complete). Per request on purpose: the proof is
     * consumed by the status hooks that payment_complete() fires right after.
     *
     * @since 3.7.1
     * @var array<int,bool>
     */
    private static $payment_confirmed = array();

    public static function register() {
        // Priority 1: before every creation hook (priority 5 / 10) on the same event.
        add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 1, 4 );
        add_action( 'woocommerce_payment_complete', array( __CLASS__, 'reopen_for_payable_order' ), 1, 1 );

        // 3.7.1. WooCommerce fires woocommerce_order_status_{to} BEFORE
        // woocommerce_order_status_changed and woocommerce_payment_complete. The
        // creation hooks on status_processing / status_completed ran first, read the
        // row this guard had cancelled as final and latched the request, so the
        // reopen above came too late: the deposit was never re-created. Reopen on
        // the status hooks themselves, ahead of the creation hooks.
        add_action( 'woocommerce_pre_payment_complete', array( __CLASS__, 'note_payment_confirmed' ), 1, 1 );
        foreach ( self::$recovery_statuses as $status ) {
            add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'reopen_for_payable_order' ), 1, 1 );
        }
    }

    /**
     * woocommerce_pre_payment_complete: the gateway reports a successful payment.
     * Fired by WC_Order::payment_complete() before it changes the status.
     *
     * @since 3.7.1
     * @param int $order_id
     */
    public static function note_payment_confirmed( $order_id ) {
        $order_id = (int) $order_id;
        if ( $order_id > 0 ) {
            self::$payment_confirmed[ $order_id ] = true;
        }
    }

    /**
     * Statuses on which an order can never carry an executable deposit.
     *
     * @return string[]
     */
    public static function non_payable_statuses() {
        $statuses = apply_filters( 'securehold_non_payable_order_statuses', array( 'failed', 'cancelled', 'trash', 'checkout-draft' ) );
        return is_array( $statuses ) ? array_map( 'strval', $statuses ) : array();
    }

    public static function is_non_payable_status( $status ) {
        return in_array( (string) $status, self::non_payable_statuses(), true );
    }

    /**
     * @param int $order_id
     * @return bool True when the order exists and its status is non-payable.
     */
    public static function order_is_non_payable( $order_id ) {
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
        return is_object( $order ) && method_exists( $order, 'get_status' ) && self::is_non_payable_status( $order->get_status() );
    }

    /**
     * Status-change hook (priority 1).
     *
     * @param int           $order_id
     * @param string        $from
     * @param string        $to
     * @param WC_Order|null $order
     */
    public static function on_status_changed( $order_id, $from = '', $to = '', $order = null ) {
        $order_id = (int) $order_id;
        if ( $order_id <= 0 ) {
            return;
        }
        if ( self::is_non_payable_status( $to ) ) {
            self::cancel_placeholders( $order_id, sprintf( 'order status "%s"', $to ), null, (string) $to );
            return;
        }
        // Back to a payable state from a non-payable one (a failed order paid again).
        if ( self::is_non_payable_status( $from ) && in_array( (string) $to, self::$recovery_statuses, true ) ) {
            self::reopen_for_payable_order( $order_id );
        }
    }

    /**
     * Cancels every not-yet-created deposit of this order (or of one group).
     * Idempotent: a row already cancelled is left alone.
     *
     * @param int         $order_id
     * @param string      $why       Human reason for the note / log.
     * @param string|null $only_group Restrict to one group_key (cron path); null = whole order.
     * @param string      $status    3.7.1: the non-payable status that caused it ('' when unknown).
     * @return int Number of rows cancelled.
     */
    public static function cancel_placeholders( $order_id, $why, $only_group = null, $status = '' ) {
        if ( ! class_exists( 'SecureHold_DB' ) || ! class_exists( 'Securehold_Scheduler' ) ) {
            return 0;
        }
        $cancelled = 0;
        // 3.7.1: the order's transaction id at cancellation time. A different,
        // non-empty one later is the gateway's proof of a new payment when it
        // does not go through payment_complete() (Stripe authorize-only -> on-hold).
        $order_at_cancel = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
        $txn_at_cancel   = ( is_object( $order_at_cancel ) && method_exists( $order_at_cancel, 'get_transaction_id' ) ) ? (string) $order_at_cancel->get_transaction_id() : '';
        foreach ( (array) SecureHold_DB::get_holds_for_order( $order_id ) as $hold ) {
            if ( ! in_array( $hold->status, self::$placeholder_statuses, true ) ) {
                continue;
            }
            if ( null !== $only_group && (string) $hold->group_key !== (string) $only_group ) {
                continue;
            }
            $group_key = ( isset( $hold->group_key ) && '' !== (string) $hold->group_key ) ? $hold->group_key : null;

            // Same lock the admin "Cancel Schedule" button takes: cancelling races the cron firing.
            $token = Securehold_Scheduler::acquire_hold_lock( $order_id, $group_key );
            if ( false === $token ) {
                continue; // A creation is in flight; execution is gated too and will cancel it.
            }
            try {
                $fresh = SecureHold_DB::get_hold( $hold->id );
                if ( ! $fresh || ! in_array( $fresh->status, self::$placeholder_statuses, true ) ) {
                    continue;
                }
                Securehold_Scheduler::cancel_scheduled_hold( $order_id, $group_key );
                $meta                    = self::decode_metadata( $fresh );
                $meta['cancelled_reason'] = self::CANCEL_REASON;
                $meta['transaction_id_at_cancel'] = $txn_at_cancel;
                $meta['cancelled_on_status']      = (string) $status;
                SecureHold_DB::update_hold( $fresh->id, array(
                    'status'   => 'cancelled',
                    'notes'    => sprintf(
                        /* translators: %s: reason, e.g. order status "failed" */
                        __( 'Cancelled: the order cannot be paid (%s). No hold was created.', 'securehold-security-deposit-holds' ),
                        $why
                    ),
                    'metadata' => wp_json_encode( $meta ),
                ) );
                $cancelled++;
            } finally {
                Securehold_Scheduler::release_hold_lock( $order_id, $token, $group_key );
            }
        }

        if ( $cancelled > 0 ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Order state guard: scheduled deposit cancelled', array(
                    'order_id' => $order_id,
                    'reason'   => $why,
                    'count'    => $cancelled,
                ), 'info' );
            }
            $order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
            if ( is_object( $order ) && method_exists( $order, 'add_order_note' ) ) {
                $order->add_order_note( __( 'SecureHold WP: the scheduled security deposit was cancelled because the order cannot be paid.', 'securehold-security-deposit-holds' ) );
                $order->update_meta_data( '_securehold_deposit_status', 'cancelled' );
                $order->delete_meta_data( '_securehold_deposit_next_run' );
                $order->save();
            }
        }
        return $cancelled;
    }

    /**
     * The order is payable again: drop only the rows this guard cancelled so the
     * normal creation hooks (which run right after, at priority 5 / 10) create
     * them once.
     *
     * 3.7.1: a row is reopened only when the deposit may really be created again:
     * the payment gateway confirmed a new payment, the order (or the order line of
     * that Hold Group) is not fully refunded, no integration vetoes automatic
     * creation, and no live row exists for the same group. A status change alone
     * (an administrator moving a failed order to Processing, a bank transfer
     * leaving it On hold) is not a payment: the row stays cancelled and the order
     * gets one note. Idempotent: the hooks may fire several times per request.
     *
     * @param int $order_id
     * @return int Rows removed.
     */
    public static function reopen_for_payable_order( $order_id ) {
        $order_id = (int) $order_id;
        if ( $order_id <= 0 || ! class_exists( 'SecureHold_DB' ) ) {
            return 0;
        }
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_status' ) || self::is_non_payable_status( $order->get_status() ) ) {
            return 0;
        }
        global $wpdb;
        $removed = 0;
        $refused = 0;
        $holds   = (array) SecureHold_DB::get_holds_for_order( $order_id );
        foreach ( $holds as $hold ) {
            if ( 'cancelled' !== $hold->status ) {
                continue;
            }
            $meta = self::decode_metadata( $hold );
            if ( empty( $meta['cancelled_reason'] ) || self::CANCEL_REASON !== $meta['cancelled_reason'] ) {
                continue; // cancelled by an admin, a refund or a booking: stays final.
            }
            $group_key = ( isset( $hold->group_key ) && '' !== (string) $hold->group_key ) ? $hold->group_key : null;
            $why       = self::reopen_refusal( $order, $hold, $meta, $group_key, $holds );
            if ( '' !== $why ) {
                if ( 'no_payment_confirmed' === $why && empty( $meta['reopen_refused'] ) ) {
                    $meta['reopen_refused'] = $why;
                    SecureHold_DB::update_hold( $hold->id, array( 'metadata' => wp_json_encode( $meta ) ) );
                    $refused++;
                }
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Order state guard: deposit row not reopened', array(
                        'order_id'  => $order_id,
                        'hold_id'   => $hold->id,
                        'group_key' => $group_key,
                        'reason'    => $why,
                    ), 'info' );
                }
                continue;
            }
            $wpdb->delete( $wpdb->prefix . 'securehold_holds', array( 'id' => (int) $hold->id ) );
            $removed++;
        }
        if ( $refused > 0 && method_exists( $order, 'add_order_note' ) ) {
            $order->add_order_note( __( 'SecureHold WP: the order can be paid again, but the payment gateway has not confirmed a new payment. The security deposit cancelled while the order could not be paid was not re-created automatically.', 'securehold-security-deposit-holds' ) );
            $order->save();
        }
        if ( $removed > 0 && method_exists( $order, 'get_meta' ) && 'cancelled' === $order->get_meta( '_securehold_deposit_status', true ) ) {
            // The cancellation above wrote this projection; the creation that follows
            // writes its own. Left in place, exports and diagnostics would keep reading
            // "cancelled" for a deposit that is scheduled again.
            $order->delete_meta_data( '_securehold_deposit_status' );
            $order->save();
        }
        if ( $removed > 0 && function_exists( 'securehold_log' ) ) {
            securehold_log( 'Order state guard: order payable again, deposit row reopened', array(
                'order_id' => $order_id,
                'count'    => $removed,
            ), 'info' );
        }
        return $removed;
    }

    /**
     * Why a row cancelled by this guard must stay cancelled, '' when it may reopen.
     *
     * @since 3.7.1
     * @param WC_Order    $order
     * @param object      $hold
     * @param array       $meta      Decoded row metadata.
     * @param string|null $group_key
     * @param object[]    $holds     Every row of the order.
     * @return string
     */
    private static function reopen_refusal( $order, $hold, array $meta, $group_key, array $holds ) {
        $order_id = (int) $order->get_id();

        // Another row of the same group is live (created, authorized, captured,
        // released or pending): the group already has its deposit.
        foreach ( $holds as $other ) {
            $other_group = ( isset( $other->group_key ) && '' !== (string) $other->group_key ) ? $other->group_key : null;
            if ( (int) $other->id !== (int) $hold->id && $other_group === $group_key && 'cancelled' !== $other->status ) {
                return 'group_has_live_row';
            }
        }

        // Fully refunded order, or fully refunded order line for a per-item group.
        if ( class_exists( 'Securehold_Deposit_Computation_Service' ) ) {
            if ( method_exists( 'Securehold_Deposit_Computation_Service', 'order_is_fully_refunded' )
                && Securehold_Deposit_Computation_Service::order_is_fully_refunded( $order ) ) {
                return 'order_fully_refunded';
            }
            $item_id = 0;
            if ( null !== $group_key && preg_match( '/^wc:item:(\d+)$/', (string) $group_key, $m ) ) {
                $item_id = (int) $m[1];
            } elseif ( ! empty( $meta['order_item_id'] ) ) {
                $item_id = (int) $meta['order_item_id'];
            }
            if ( $item_id && method_exists( 'Securehold_Deposit_Computation_Service', 'item_is_fully_refunded' )
                && Securehold_Deposit_Computation_Service::item_is_fully_refunded( $order, $item_id ) ) {
                return 'order_item_fully_refunded';
            }
        }

        // An integration forbids automatic creation (e.g. the booking was cancelled).
        if ( (bool) apply_filters( 'securehold_block_automatic_hold', false, $order_id, $group_key ) ) {
            return 'automatic_creation_blocked';
        }

        $on_status = isset( $meta['cancelled_on_status'] ) ? (string) $meta['cancelled_on_status'] : '';
        if ( '' === $on_status && isset( $hold->notes ) && preg_match( '/order status "([a-z_-]+)"/', (string) $hold->notes, $m ) ) {
            $on_status = $m[1]; // Row cancelled by 3.6.0 / 3.7.0, which did not store the status.
        }

        // The ORDER was cancelled (by an administrator, or unpaid and timed out): its
        // deposit stays cancelled, as the scheduler already does for every other
        // placeholder of a cancelled order. Only a payment failure is recoverable.
        if ( 'cancelled' === $on_status ) {
            return 'order_was_cancelled';
        }

        // Restored from the trash: the order goes back to the state it was paid in.
        // Restoring is not a new payment claim, so no new proof is asked for.
        if ( 'trash' === $on_status ) {
            return '';
        }

        // Proof of payment: payment_complete() in this request, or a new transaction id
        // written by the gateway since the cancellation (authorize-only gateways).
        if ( ! empty( self::$payment_confirmed[ $order_id ] ) ) {
            return '';
        }
        if ( array_key_exists( 'transaction_id_at_cancel', $meta ) && method_exists( $order, 'get_transaction_id' ) ) {
            $txn = (string) $order->get_transaction_id();
            if ( '' !== $txn && $txn !== (string) $meta['transaction_id_at_cancel'] ) {
                return '';
            }
        }
        return 'no_payment_confirmed';
    }

    private static function decode_metadata( $hold ) {
        if ( empty( $hold->metadata ) ) {
            return array();
        }
        $decoded = is_array( $hold->metadata ) ? $hold->metadata : json_decode( (string) $hold->metadata, true );
        return is_array( $decoded ) ? $decoded : array();
    }
}
