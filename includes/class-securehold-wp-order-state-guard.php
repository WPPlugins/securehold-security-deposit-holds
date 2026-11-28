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

    public static function register() {
        // Priority 1: before every creation hook (priority 5 / 10) on the same event.
        add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 1, 4 );
        add_action( 'woocommerce_payment_complete', array( __CLASS__, 'reopen_for_payable_order' ), 1, 1 );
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
            self::cancel_placeholders( $order_id, sprintf( 'order status "%s"', $to ) );
            return;
        }
        // Back to a payable state from a non-payable one (a failed order paid again).
        if ( self::is_non_payable_status( $from ) && in_array( (string) $to, array( 'processing', 'completed', 'on-hold' ), true ) ) {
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
     * @return int Number of rows cancelled.
     */
    public static function cancel_placeholders( $order_id, $why, $only_group = null ) {
        if ( ! class_exists( 'SecureHold_DB' ) || ! class_exists( 'Securehold_Scheduler' ) ) {
            return 0;
        }
        $cancelled = 0;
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
     * @param int $order_id
     * @return int Rows removed.
     */
    public static function reopen_for_payable_order( $order_id ) {
        $order_id = (int) $order_id;
        if ( $order_id <= 0 || ! class_exists( 'SecureHold_DB' ) || self::order_is_non_payable( $order_id ) ) {
            return 0;
        }
        global $wpdb;
        $removed = 0;
        foreach ( (array) SecureHold_DB::get_holds_for_order( $order_id ) as $hold ) {
            if ( 'cancelled' !== $hold->status ) {
                continue;
            }
            $meta = self::decode_metadata( $hold );
            if ( empty( $meta['cancelled_reason'] ) || self::CANCEL_REASON !== $meta['cancelled_reason'] ) {
                continue; // cancelled by an admin, a refund or a booking: stays final.
            }
            $wpdb->delete( $wpdb->prefix . 'securehold_holds', array( 'id' => (int) $hold->id ) );
            $removed++;
        }
        if ( $removed > 0 && function_exists( 'securehold_log' ) ) {
            securehold_log( 'Order state guard: order payable again, deposit row reopened', array(
                'order_id' => $order_id,
                'count'    => $removed,
            ), 'info' );
        }
        return $removed;
    }

    private static function decode_metadata( $hold ) {
        if ( empty( $hold->metadata ) ) {
            return array();
        }
        $decoded = is_array( $hold->metadata ) ? $hold->metadata : json_decode( (string) $hold->metadata, true );
        return is_array( $decoded ) ? $decoded : array();
    }
}
