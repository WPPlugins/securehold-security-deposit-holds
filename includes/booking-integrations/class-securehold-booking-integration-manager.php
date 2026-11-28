<?php
/**
 * Booking Integration Manager — the one place that knows about registered
 * booking provider adapters, independent of which ones actually ship.
 *
 * Owns: provider registration/detection, normalized-booking retrieval,
 * order-item collision prevention across simultaneous providers, and
 * routing a provider's own reschedule/cancel events to the engine through
 * the existing Multi-Hold public API. Never calls Stripe directly.
 *
 * @package SecureHold
 * @since   1.4.0 (Multi-Hold engine, Booking Integrations increment)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Booking_Integration_Manager {

    /** @var Securehold_Booking_Provider_Interface[] */
    private static $providers = array();

    /**
     * Register a provider adapter. Safe to call unconditionally at plugin
     * bootstrap — registration is not the same as being active; that is
     * checked per-call via is_active().
     *
     * @param Securehold_Booking_Provider_Interface $provider
     * @return void
     */
    public static function register_provider( Securehold_Booking_Provider_Interface $provider ) {
        self::$providers[ $provider->get_provider_key() ] = $provider;
    }

    /** @return Securehold_Booking_Provider_Interface[] Every registered provider, active or not. */
    public static function get_registered_providers() {
        return self::$providers;
    }

    /** @return Securehold_Booking_Provider_Interface[] Only providers currently active. */
    public static function get_active_providers() {
        return array_filter( self::$providers, function ( $provider ) {
            try {
                return (bool) $provider->is_active();
            } catch ( \Throwable $e ) {
                // A misbehaving adapter must never break checkout or admin.
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Booking Integrations: provider is_active() threw', array(
                        'provider' => $provider->get_provider_key(),
                        'error'    => $e->getMessage(),
                    ), 'error' );
                }
                return false;
            }
        } );
    }

    /**
     * Every active booking for one order, across every active provider,
     * with order_item collisions between providers detected and excluded
     * rather than silently double-counted.
     *
     * @param int $order_id
     * @return Securehold_Normalized_Booking[]  Keyed numerically, not by order_item_id
     *                                          (an order_item can carry more than one booking).
     */
    public static function get_bookings_for_order( $order_id ) {
        $order_id = (int) $order_id;

        // Two passes on purpose: a collision can only be known once every
        // provider has been asked, so a single pass that excludes on first
        // sight of a conflict would still leave the FIRST provider's
        // booking for that item already added — this collects everything
        // first, then drops any order_item claimed by more than one
        // distinct provider, before anything is returned.
        $by_item = array(); // order_item_id => [ Securehold_Normalized_Booking, ... ]

        foreach ( self::get_active_providers() as $provider ) {
            try {
                $provider_bookings = $provider->get_bookings_for_order( $order_id );
            } catch ( \Throwable $e ) {
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Booking Integrations: provider get_bookings_for_order() threw', array(
                        'provider' => $provider->get_provider_key(),
                        'order_id' => $order_id,
                        'error'    => $e->getMessage(),
                    ), 'error' );
                }
                continue;
            }

            if ( ! is_array( $provider_bookings ) ) {
                continue;
            }

            foreach ( $provider_bookings as $booking ) {
                if ( ! ( $booking instanceof Securehold_Normalized_Booking ) ) {
                    continue;
                }
                $by_item[ $booking->order_item_id ][] = $booking;
            }
        }

        $bookings = array();

        foreach ( $by_item as $item_id => $item_bookings ) {
            $providers_for_item = array_unique( array_map( function ( $b ) { return $b->provider; }, $item_bookings ) );

            if ( count( $providers_for_item ) > 1 ) {
                // Two different providers both claim the same order item.
                // Phase 11: never guess which one is "right" — exclude every
                // booking on it rather than risk double-processing or a
                // wrong amount resolution. The order still falls back safely
                // through the normal single-hold path for this item.
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Booking Integrations: order item claimed by more than one provider, excluded', array(
                        'order_id'      => $order_id,
                        'order_item_id' => $item_id,
                        'providers'     => array_values( $providers_for_item ),
                    ), 'warning' );
                }
                continue;
            }

            foreach ( $item_bookings as $booking ) {
                $bookings[] = $booking;
            }
        }

        return $bookings;
    }

    /**
     * Retrieve the hold row for one specific booking, via the Multi-Hold
     * engine's own unambiguous group lookup — never a bare order_id read.
     *
     * @param string     $provider
     * @param int|string $booking_id
     * @param int        $order_id
     * @return object|null  Row from securehold_holds, or null if none exists yet.
     */
    public static function get_hold_for_booking( $provider, $booking_id, $order_id ) {
        if ( ! class_exists( 'SecureHold_DB' ) ) {
            return null;
        }
        $group_key = 'bk:' . $provider . ':' . $booking_id;
        return SecureHold_DB::get_hold_for_group( (int) $order_id, $group_key );
    }

    /**
     * Route a provider's "this booking was rescheduled" event to the engine.
     *
     * No financial automation lives here — only the scheduled-vs-not-yet
     * distinction the Multi-Hold engine's own status model already makes.
     *
     * @param string     $provider
     * @param int|string $booking_id
     * @param int        $order_id
     * @param int|null   $new_timestamp  Unix timestamp already resolved by the caller
     *                                   (a provider adapter, which alone knows how to
     *                                   read its own datetime/timezone correctly).
     *                                   Null means "could not resolve a new schedule
     *                                   time" — the event is only logged, nothing acted on.
     * @return void
     */
    public static function handle_booking_rescheduled( $provider, $booking_id, $order_id, $new_timestamp ) {
        $hold = self::get_hold_for_booking( $provider, $booking_id, $order_id );

        if ( ! $hold ) {
            return; // No Hold Group exists yet for this booking — nothing to reschedule.
        }

        $group_key = 'bk:' . $provider . ':' . $booking_id;

        if ( $hold->status === 'scheduled' && $new_timestamp !== null && class_exists( 'Securehold_Scheduler' ) ) {
            if ( ! Securehold_Scheduler::reschedule_hold( (int) $order_id, (int) $new_timestamp, $group_key ) ) {
                // WordPress refused the new event; the row and its metadata must keep
                // describing the event that is (or is not) actually pending.
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Booking Integrations: reschedule refused by WordPress — hold left unchanged', array(
                        'order_id'  => $order_id,
                        'group_key' => $group_key,
                    ), 'warning' );
                }
                return;
            }
            if ( class_exists( 'SecureHold_DB' ) ) {
                // scheduled_for drives the actual cron re-fire and was already
                // correct; the diagnostic-only metadata JSON (admin display,
                // e.g. "Booking start:") is a separate column update_hold()
                // never merges automatically, so it stayed frozen at whatever
                // the hold's original creation set it to. Re-encode it here
                // with the same shape build_metadata() produces, updating only
                // booking_start — every other key (provider, booking_id,
                // order_item_id, booking_group_id) is preserved as-is.
                $metadata = json_decode( $hold->metadata, true );
                if ( ! is_array( $metadata ) ) {
                    $metadata = array();
                }
                $metadata['booking_start'] = gmdate( 'c', $new_timestamp );

                SecureHold_DB::update_hold( $hold->id, array(
                    'scheduled_for' => gmdate( 'Y-m-d H:i:s', $new_timestamp ),
                    'metadata'      => wp_json_encode( $metadata ),
                ) );
            }
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Booking Integrations: reschedule applied', array(
                    'order_id'   => $order_id,
                    'hold_id'    => $hold->id,
                    'provider'   => $provider,
                    'booking_id' => $booking_id,
                    'group_key'  => $group_key,
                    'new_run_at' => $new_timestamp,
                ), 'info' );
            }
            return;
        }

        if ( in_array( $hold->status, array( 'authorized', 'captured', 'released', 'failed', 'cancelled' ), true ) ) {
            // No financial automation, ever, for a booking moved after its
            // hold left the 'scheduled' state — a human decides what (if
            // anything) happens next.
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Booking Integrations: booking rescheduled after hold left scheduled state — no automatic action taken', array(
                    'order_id'    => $order_id,
                    'hold_id'     => $hold->id,
                    'hold_status' => $hold->status,
                    'provider'    => $provider,
                    'booking_id'  => $booking_id,
                ), 'warning' );
            }
        }
    }

    /**
     * Route a provider's "this booking was cancelled" event to the engine.
     *
     * @param string     $provider
     * @param int|string $booking_id
     * @param int        $order_id
     * @return void
     */
    public static function handle_booking_cancelled( $provider, $booking_id, $order_id ) {
        self::handle_hold_group_cancelled( $provider, Securehold_Normalized_Booking::build_group_key( $provider, $booking_id ), $order_id );
    }

    /**
     * Route a provider's "this booking GROUP was cancelled" event. The group
     * is one indivisible object with its own Hold Group; its member bookings
     * are never processed individually.
     *
     * @param string     $provider
     * @param int|string $booking_group_id
     * @param int        $order_id
     * @return void
     */
    public static function handle_booking_group_cancelled( $provider, $booking_group_id, $order_id ) {
        self::handle_hold_group_cancelled( $provider, Securehold_Normalized_Booking::build_group_key( $provider, $booking_group_id, 'booking_group' ), $order_id );
    }

    /**
     * Apply a cancellation to ONE Hold Group, identified by its group_key.
     *
     * Never reads the WooCommerce order status and never touches a sibling
     * hold: the hold is resolved by (order_id, group_key) alone.
     *
     * scheduled  -> cancel that group's schedule/placeholder only.
     * authorized -> release that PaymentIntent only (terminal lock, re-read,
     *               Stripe cancel, Securehold_Hold_State — same sequence as the
     *               admin release handler, no second Stripe path).
     * captured   -> never any financial action; log + one order note.
     * anything else (released/cancelled/failed/...) -> idempotent no-op.
     *
     * @param string $provider
     * @param string $group_key
     * @param int    $order_id
     * @param string $reason   'booking' (default: the provider cancelled the booking) or
     *                         'refund' (a WooCommerce order line was fully refunded —
     *                         same lifecycle, only the wording of the notes differs).
     * @return void
     */
    public static function handle_hold_group_cancelled( $provider, $group_key, $order_id, $reason = 'booking' ) {
        if ( ! class_exists( 'SecureHold_DB' ) ) {
            return;
        }

        $hold = SecureHold_DB::get_hold_for_group( (int) $order_id, $group_key );

        if ( ! $hold ) {
            return;
        }

        $context = array(
            'order_id'  => $order_id,
            'hold_id'   => $hold->id,
            'provider'  => $provider,
            'group_key' => $group_key,
            'reason'    => $reason,
        );

        if ( $hold->status === 'scheduled' && class_exists( 'Securehold_Scheduler' ) ) {
            Securehold_Scheduler::cancel_scheduled_hold( (int) $order_id, $group_key );
            SecureHold_DB::update_hold( $hold->id, array(
                'status' => 'cancelled',
                'notes'  => ( 'refund' === $reason )
                    ? __( 'Cancelled: the order item was fully refunded before this hold was created.', 'securehold-security-deposit-holds' )
                    : __( 'Cancelled: the underlying booking was cancelled before this hold was created.', 'securehold-security-deposit-holds' ),
            ) );
            self::log( 'Booking Integrations: booking cancelled, scheduled hold cancelled', $context, 'info' );
            return;
        }

        if ( $hold->status === 'authorized' ) {
            self::release_authorized_hold( $hold, $context, $reason );
            return;
        }

        if ( $hold->status === 'captured' ) {
            $order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
            $flag  = '_securehold_booking_cancel_noted_' . (int) $hold->id;
            if ( $order && ! $order->get_meta( $flag ) ) {
                $order->add_order_note( sprintf(
                    ( 'refund' === $reason )
                        /* translators: %s: formatted amount */
                        ? __( 'SecureHold WP: an order item was fully refunded but its security deposit of %s was already captured. No automatic action was taken; handle it manually if needed.', 'securehold-security-deposit-holds' )
                        /* translators: %s: formatted amount */
                        : __( 'SecureHold WP: a booking was cancelled but its security deposit of %s was already captured. No automatic action was taken; handle it manually if needed.', 'securehold-security-deposit-holds' ),
                    wp_strip_all_tags( wc_price( $hold->amount, array( 'currency' => $hold->currency ) ) )
                ) );
                $order->update_meta_data( $flag, 1 );
                $order->save();
            }
            self::log( 'Booking Integrations: booking cancelled but hold already captured — no automatic action', $context, 'warning' );
            return;
        }

        self::log( 'Booking Integrations: booking cancelled, hold not releasable — no-op', $context + array( 'hold_status' => $hold->status ), 'debug' );
    }

    /**
     * @param object $hold
     * @param array  $context
     * @param string $reason 'booking' or 'refund' (wording of the notes only).
     * @return void
     */
    private static function release_authorized_hold( $hold, array $context, $reason = 'booking' ) {
        $refund = ( 'refund' === $reason );
        if ( ! class_exists( 'Securehold_Scheduler' ) || ! class_exists( 'SecureHold_Stripe' ) || ! class_exists( 'Securehold_Hold_State' ) ) {
            self::log( 'Booking Integrations: release engine unavailable — no automatic action', $context, 'warning' );
            return;
        }

        $order_id = (int) $hold->order_id;
        $token    = Securehold_Scheduler::acquire_terminal_lock( $order_id, $hold->id );

        if ( $token === false ) {
            self::log( 'Booking Integrations: terminal operation already running on this hold — release skipped', $context, 'warning' );
            return;
        }

        try {
            // Re-read by this hold's own id after the lock: a concurrent
            // capture/release may have finished while this request waited.
            $fresh = SecureHold_DB::get_hold( $hold->id );
            $hold  = $fresh ? $fresh : $hold;

            if ( $hold->status !== 'authorized' ) {
                self::log( 'Booking Integrations: hold no longer authorized after lock — no-op', $context + array( 'hold_status' => $hold->status ), 'debug' );
                return;
            }

            $order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;

            if ( empty( $hold->intent_id ) ) {
                self::log( 'Booking Integrations: authorized hold has no PaymentIntent id — release skipped', $context, 'error' );
                return;
            }

            $result = SecureHold_Stripe::cancel_payment_intent( $hold->intent_id );

            if ( is_wp_error( $result ) ) {
                $code = $result->get_error_code();

                if ( $code === 'already_canceled' ) {
                    $state = Securehold_Hold_State::transition( $hold, 'released', array( 'source' => 'booking' ) );
                } elseif ( $code === 'already_captured' ) {
                    Securehold_Hold_State::transition( $hold, 'captured', array( 'source' => 'booking' ) );
                    if ( $order ) {
                        $order->add_order_note( $refund
                            ? __( 'SecureHold WP: an order item was fully refunded but its security deposit turned out to be already captured at Stripe. No release was possible; handle it manually if needed.', 'securehold-security-deposit-holds' )
                            : __( 'SecureHold WP: a booking was cancelled but its security deposit turned out to be already captured at Stripe. No release was possible; handle it manually if needed.', 'securehold-security-deposit-holds' ) );
                    }
                    self::log( 'Booking Integrations: PaymentIntent already captured at Stripe — hold aligned, no release', $context, 'warning' );
                    return;
                } else {
                    if ( $order ) {
                        $order->add_order_note( sprintf(
                            $refund
                                /* translators: %s: error message */
                                ? __( 'SecureHold WP: an order item was fully refunded but its security deposit could not be released automatically (%s). Release it manually.', 'securehold-security-deposit-holds' )
                                /* translators: %s: error message */
                                : __( 'SecureHold WP: a booking was cancelled but its security deposit could not be released automatically (%s). Release it manually.', 'securehold-security-deposit-holds' ),
                            $result->get_error_message()
                        ) );
                    }
                    self::log( 'Booking Integrations: automatic release failed', $context + array( 'error' => $result->get_error_message() ), 'error' );
                    return;
                }
            } else {
                $state = Securehold_Hold_State::transition( $hold, 'released', array(
                    'occurred_at' => isset( $result->canceled_at ) ? (int) $result->canceled_at : null,
                    'source'      => 'booking',
                ) );
            }

            if ( empty( $state['applied'] ) ) {
                return;
            }

            if ( $order ) {
                $order->add_order_note( sprintf(
                    $refund
                        /* translators: %s: formatted amount */
                        ? __( 'SecureHold WP: security deposit of %s released automatically because its order item was fully refunded.', 'securehold-security-deposit-holds' )
                        /* translators: %s: formatted amount */
                        : __( 'SecureHold WP: security deposit of %s released automatically because its booking was cancelled.', 'securehold-security-deposit-holds' ),
                    wp_strip_all_tags( wc_price( $hold->amount, array( 'currency' => $hold->currency ) ) )
                ) );
            }

            if ( class_exists( 'Securehold_Email_Manager' ) ) {
                $payload = (object) array(
                    'id'        => $hold->id,
                    'amount'    => (float) $hold->amount,
                    'currency'  => $hold->currency,
                    'intent_id' => $hold->intent_id,
                );
                Securehold_Email_Manager::fire_email( 'securehold_deposit_released', $order_id, $payload );
                Securehold_Email_Manager::fire_email( 'securehold_admin_hold_released', $order_id, $payload );
            }

            self::log( 'Booking Integrations: booking cancelled, authorized hold released', $context, 'info' );
        } finally {
            Securehold_Scheduler::release_terminal_lock( $order_id, $token, $hold->id );
        }
    }

    private static function log( $message, array $context, $severity ) {
        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( $message, $context, $severity );
        }
    }
}
