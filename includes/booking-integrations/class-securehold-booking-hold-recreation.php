<?php
/**
 * Manual "Recreate Hold": a NEW hold generation for a Booking Integrations
 * Hold Group whose booking (or booking group) is active again after its
 * previous hold ended as released/cancelled.
 *
 * Never automatic: nothing in the Booking Integrations layer calls this on a
 * status change. An admin triggers it, and it means "create a new hold now" —
 * it never re-arms an old Scheduled/Delayed/By Status strategy.
 *
 * Stripe is only ever reached through the existing creation pipeline
 * (Securehold_Scheduler::create_hold_for_order() with force_execution); this
 * class has no Stripe code of its own. The previous hold row is never
 * modified: a NEW placeholder row with the same group_key is inserted first,
 * which gives the pipeline a fresh hold_id (so a fresh Stripe idempotency key,
 * see SecureHold_Stripe::build_idempotency_key()) and makes it the row
 * SecureHold_DB::get_hold_for_group() returns (ORDER BY id DESC).
 *
 * @package SecureHold
 * @since   3.5.1
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Booking_Hold_Recreation {

    /** Statuses a Hold Group's latest hold may have for a recreation to be offered. */
    const RECREATABLE_STATUSES = array( 'released', 'cancelled' );

    /**
     * Can this Hold Group get a new hold right now?
     *
     * Every input is read fresh: the provider's booking is reloaded and the
     * latest hold row of the group is re-read, so the answer is never based on
     * a stale page.
     *
     * @param int    $order_id
     * @param string $group_key
     * @return array { ok: bool, reason: string, hold: object|null, booking: Securehold_Normalized_Booking|null, resolved: array|null }
     */
    public static function eligibility( $order_id, $group_key ) {
        $result = array( 'ok' => false, 'reason' => '', 'hold' => null, 'booking' => null, 'resolved' => null );

        if ( ! class_exists( 'SecureHold_DB' ) || ! class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
            $result['reason'] = 'engine_unavailable';
            return $result;
        }

        if ( ! preg_match( '/^(bk|bkg):([^:]+):(.+)$/', (string) $group_key, $m ) ) {
            $result['reason'] = 'not_a_booking_group';
            return $result;
        }
        $provider_key = $m[2];

        $providers = Securehold_Booking_Integration_Manager::get_active_providers();
        if ( ! isset( $providers[ $provider_key ] ) ) {
            $result['reason'] = 'provider_inactive';
            return $result;
        }

        $hold = SecureHold_DB::get_hold_for_group( (int) $order_id, $group_key );
        if ( ! $hold ) {
            $result['reason'] = 'no_hold';
            return $result;
        }
        $result['hold'] = $hold;

        if ( ! in_array( $hold->status, self::RECREATABLE_STATUSES, true ) ) {
            $result['reason'] = 'latest_hold_not_recreatable';
            return $result;
        }

        $booking = null;
        foreach ( Securehold_Booking_Integration_Manager::get_bookings_for_order( (int) $order_id ) as $candidate ) {
            if ( $candidate->group_key() === $group_key ) {
                $booking = $candidate;
                break;
            }
        }
        if ( ! $booking ) {
            $result['reason'] = 'booking_not_found';
            return $result;
        }
        $result['booking'] = $booking;

        if ( empty( $booking->metadata['provider_state_active'] ) ) {
            $result['reason'] = 'booking_not_active';
            return $result;
        }

        // Today's rules, freshly resolved: the amount/config of the new hold is
        // whatever the grouping policy resolves NOW, never the old hold's.
        if ( ! class_exists( 'Securehold_Booking_Grouping_Policy' ) ) {
            $result['reason'] = 'policy_unavailable';
            return $result;
        }
        $resolved = Securehold_Booking_Grouping_Policy::get_resolved_group( (int) $order_id, $group_key );
        if ( ! $resolved ) {
            $result['reason'] = 'config_not_resolvable';
            return $result;
        }
        $result['resolved'] = $resolved;

        $result['ok'] = true;
        return $result;
    }

    /**
     * Create the new hold generation.
     *
     * @param int    $order_id
     * @param string $group_key
     * @param int    $expected_hold_id The hold the admin was looking at. If the group's latest hold is
     *                                 no longer that one, a new generation already exists: exit cleanly.
     * @return array { success: bool, code: string, hold_id: int|null }
     */
    public static function recreate( $order_id, $group_key, $expected_hold_id = 0 ) {
        $order_id = (int) $order_id;

        if ( ! class_exists( 'Securehold_Scheduler' ) ) {
            return self::fail( 'engine_unavailable' );
        }

        // Lock BEFORE anything is read or inserted (see
        // Securehold_Scheduler::acquire_recreation_lock() for why this is not
        // the creation lock the pipeline takes itself).
        $token = Securehold_Scheduler::acquire_recreation_lock( $order_id, $group_key );
        if ( false === $token ) {
            return self::fail( 'in_progress' );
        }

        try {
            $check = self::eligibility( $order_id, $group_key );

            if ( ! $check['ok'] ) {
                return self::fail( $check['reason'] );
            }

            $previous = $check['hold'];

            if ( $expected_hold_id && (int) $previous->id !== (int) $expected_hold_id ) {
                // A newer generation exists since the admin loaded the page.
                return self::fail( 'already_recreated' );
            }

            $resolved = $check['resolved'];
            $metadata = Securehold_Booking_Grouping_Policy::build_metadata( $check['booking'], $resolved['item_config'], $resolved['amount'] );
            $metadata['recreated_from_hold_id'] = (int) $previous->id;

            SecureHold_DB::insert_deposit( array(
                'order_id'          => $order_id,
                'group_key'         => $group_key,
                'customer_id'       => 'pending',
                'intent_id'         => 'recreate_' . $order_id . '_' . substr( md5( $group_key ), 0, 12 ) . '_' . ( (int) $previous->id ) . '_' . time(),
                'payment_method_id' => 'pending',
                'amount'            => $resolved['amount'],
                'captured_amount'   => 0,
                'currency'          => $resolved['currency'],
                'status'            => 'pending',
                'notes'             => __( 'Manual re-creation of this hold requested by an administrator.', 'securehold-security-deposit-holds' ),
                'metadata'          => wp_json_encode( $metadata ),
                'created_at'        => current_time( 'mysql' ),
            ) );

            $placeholder = SecureHold_DB::get_hold_for_group( $order_id, $group_key );
            if ( ! $placeholder || (int) $placeholder->id === (int) $previous->id ) {
                return self::fail( 'insert_failed' );
            }

            // The one and only way to Stripe: the existing creation pipeline,
            // force_execution = "create it now", amount/config re-resolved
            // inside it from today's rules.
            $scheduler = new Securehold_Scheduler();
            $outcome   = $scheduler->create_hold_for_order( $order_id, true, $group_key );

            $created = SecureHold_DB::get_hold( $placeholder->id );

            if ( $created && 'authorized' === $created->status ) {
                $order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
                if ( $order ) {
                    $order->add_order_note( sprintf(
                        /* translators: 1: new hold id, 2: previous hold id */
                        __( 'SecureHold WP: a new security deposit hold (#%1$d) was created manually for a re-activated booking. Previous hold: #%2$d.', 'securehold-security-deposit-holds' ),
                        (int) $created->id,
                        (int) $previous->id
                    ) );
                }
                return array( 'success' => true, 'code' => 'created', 'hold_id' => (int) $created->id );
            }

            if ( $created && 'pending' === $created->status ) {
                // The pipeline stopped without creating anything (gate, missing
                // payment data...): never leave an orphan placeholder that would
                // hide the button forever. 'cancelled' keeps it recreatable.
                SecureHold_DB::update_hold( $created->id, array(
                    'status' => 'cancelled',
                    'notes'  => __( 'Manual re-creation did not produce an authorization; see the order notes.', 'securehold-security-deposit-holds' ),
                ) );
            }

            return array(
                'success' => false,
                'code'    => is_wp_error( $outcome ) ? 'stripe_failed' : 'not_created',
                'hold_id' => $created ? (int) $created->id : null,
            );
        } finally {
            Securehold_Scheduler::release_recreation_lock( $order_id, $token, $group_key );
        }
    }

    /**
     * @param string $code
     * @return array
     */
    private static function fail( $code ) {
        return array( 'success' => false, 'code' => $code, 'hold_id' => null );
    }

    /**
     * Human wording for a result code (admin AJAX response).
     *
     * @param string $code
     * @return string
     */
    public static function message_for( $code ) {
        $messages = array(
            'created'                     => __( 'A new hold was created.', 'securehold-security-deposit-holds' ),
            'in_progress'                 => __( 'A re-creation for this hold is already in progress. Try again in a moment.', 'securehold-security-deposit-holds' ),
            'already_recreated'           => __( 'A new hold already exists for this booking. Reload the page.', 'securehold-security-deposit-holds' ),
            'latest_hold_not_recreatable' => __( 'A new hold already exists for this booking, or its latest hold cannot be re-created.', 'securehold-security-deposit-holds' ),
            'booking_not_active'          => __( 'The booking is not active in the booking plugin.', 'securehold-security-deposit-holds' ),
            'booking_not_found'           => __( 'The booking could not be found in the booking plugin.', 'securehold-security-deposit-holds' ),
            'provider_inactive'           => __( 'The booking plugin is not active.', 'securehold-security-deposit-holds' ),
            'config_not_resolvable'       => __( 'No deposit could be resolved for this booking with the current rules.', 'securehold-security-deposit-holds' ),
            'stripe_failed'               => __( 'Stripe refused the new hold. See the order notes.', 'securehold-security-deposit-holds' ),
            'not_created'                 => __( 'No hold was created. See the order notes.', 'securehold-security-deposit-holds' ),
        );

        return isset( $messages[ $code ] ) ? $messages[ $code ] : __( 'This hold cannot be re-created.', 'securehold-security-deposit-holds' );
    }
}
