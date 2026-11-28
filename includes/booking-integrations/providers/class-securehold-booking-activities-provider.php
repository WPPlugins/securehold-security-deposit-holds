<?php
/**
 * Booking Activities adapter — as small as the interface allows.
 *
 * Everything Booking Activities-specific lives here: detecting the plugin,
 * calling its real public function, reading the real shape of its booking
 * objects (VERIFIED against the plugin's own source, WordPress.org SVN
 * trunk, 2026-09-18), and translating its business timezone setting into an
 * absolute datetime string. No grouping, amount, timing, Stripe or lock
 * logic lives here — that is the Manager's and the Grouping Policy's job.
 *
 * @package SecureHold
 * @since   1.4.0 (Multi-Hold engine, Booking Integrations increment)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Booking_Activities_Provider implements Securehold_Booking_Provider_Interface {

    const PROVIDER_KEY = 'booking-activities';

    /**
     * Wire this provider into the Booking Integrations layer. Called once
     * from plugin bootstrap. Registration alone changes nothing — every
     * hook below stays inert unless is_active() is also true AND
     * Securehold_Multi_Hold::may_create_multiple_groups() allows it.
     *
     * @return void
     */
    public static function register() {
        if ( ! class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
            return;
        }

        Securehold_Booking_Integration_Manager::register_provider( new self() );

        // bookacti_bookings_rescheduled is a FILTER, not an action (VERIFIED,
        // controller/controller-bookings.php,
        // bookacti_controller_reschedule_bookings()) — fires AFTER the new
        // dates are persisted. Must return $updated unchanged.
        add_filter( 'bookacti_bookings_rescheduled', array( __CLASS__, 'on_bookings_rescheduled' ), 10, 3 );

        // Real do_action() hooks (VERIFIED), fired after the DB write, from
        // exactly three controller functions: cancel, refund, change-status.
        add_action( 'bookacti_booking_status_changed', array( __CLASS__, 'on_booking_status_changed' ), 10, 3 );
        add_action( 'bookacti_booking_group_status_changed', array( __CLASS__, 'on_booking_group_status_changed' ), 10, 4 );
    }

    /** @return bool */
    public function is_active() {
        return function_exists( 'bookacti_wc_get_order_items_bookings' );
    }

    /** @return string */
    public function get_provider_key() {
        return self::PROVIDER_KEY;
    }

    /**
     * @param int $order_id
     * @return Securehold_Normalized_Booking[]
     */
    public function get_bookings_for_order( $order_id ) {
        if ( ! $this->is_active() ) {
            return array();
        }

        try {
            // VERIFIED signature: bookacti_wc_get_order_items_bookings( $order_id, $filters = array() )
            // VERIFIED return shape: array keyed by order_item_id => array of
            // { id, type: 'single'|'group', bookings: [...], booking_group: [] }
            $order_items_bookings = bookacti_wc_get_order_items_bookings( (int) $order_id );
        } catch ( \Throwable $e ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Booking Activities provider: bookacti_wc_get_order_items_bookings() threw', array(
                    'order_id' => $order_id,
                    'error'    => $e->getMessage(),
                ), 'error' );
            }
            return array();
        }

        if ( ! is_array( $order_items_bookings ) ) {
            return array();
        }

        $normalized = array();

        foreach ( $order_items_bookings as $order_item_id => $item_bookings ) {
            if ( ! is_array( $item_bookings ) ) {
                continue;
            }

            foreach ( $item_bookings as $entry ) {
                if ( empty( $entry['bookings'] ) || ! is_array( $entry['bookings'] ) ) {
                    continue;
                }

                // A booking group is ONE indivisible object (Booking Activities
                // maintainer's guidance): one normalized booking, one Hold Group,
                // identity = the group's own id. Its member bookings are never
                // normalized individually, so nothing can automate them one by one.
                if ( 'group' === $entry['type'] ) {
                    if ( ! empty( $entry['id'] ) ) {
                        $normalized[] = $this->normalize_booking_group( $entry, (int) $order_item_id, (int) $order_id );
                    }
                    continue;
                }

                foreach ( $entry['bookings'] as $booking ) {
                    $normalized[] = $this->normalize_booking( $booking, (int) $order_item_id, (int) $order_id );
                }
            }
        }

        return $normalized;
    }

    /**
     * @param object   $booking            VERIFIED properties: id, order_id, group_id,
     *                                     event_id, event_start, event_end, state, quantity.
     * @param int      $order_item_id
     * @param int      $order_id
     * @return Securehold_Normalized_Booking
     */
    private function normalize_booking( $booking, $order_item_id, $order_id ) {
        $status = ( isset( $booking->state ) && 'cancelled' === $booking->state ) ? 'cancelled' : 'active';

        $metadata = $this->state_metadata( isset( $booking->state ) ? $booking->state : null );

        return new Securehold_Normalized_Booking(
            self::PROVIDER_KEY,
            isset( $booking->id ) ? (int) $booking->id : 0,
            $order_id,
            $order_item_id,
            $this->normalize_datetime( isset( $booking->event_start ) ? $booking->event_start : null ),
            $status,
            $metadata
        );
    }

    /**
     * Raw Booking Activities state plus whether BA itself counts it as ACTIVE
     * (bookacti_get_active_booking_statuses(), VERIFIED 1.18.9, default
     * delivered/booked/pending; every other state — cancelled, refunded,
     * refund_requested — is inactive). Only the manual "Recreate Hold" action
     * reads provider_state_active; creation/cancellation logic keeps using the
     * normalized active/cancelled status unchanged.
     *
     * @param string|null $state
     * @return array
     */
    private function state_metadata( $state ) {
        $active_states = function_exists( 'bookacti_get_active_booking_statuses' )
            ? (array) bookacti_get_active_booking_statuses()
            : array( 'delivered', 'booked', 'pending' );

        return array(
            'provider_state'        => $state,
            'provider_state_active' => ( null !== $state && in_array( $state, $active_states, true ) ),
        );
    }

    /**
     * One booking group -> one normalized object.
     *
     * VERIFIED against Booking Activities 1.18.9: a group row carries its own
     * stored `state` (model-install.php, BOOKACTI_TABLE_BOOKING_GROUPS) but NO
     * start/end columns — those are MIN(event_start) / MAX(event_end) of its
     * member bookings, which is exactly what is computed here from the members
     * bookacti_wc_get_order_items_bookings() already returned.
     *
     * @param array $entry  { id, type: 'group', bookings: [...], booking_group: object|array }
     * @param int   $order_item_id
     * @param int   $order_id
     * @return Securehold_Normalized_Booking
     */
    private function normalize_booking_group( array $entry, $order_item_id, $order_id ) {
        $min_start = null;
        $max_end   = null;
        $all_cancelled = true;

        foreach ( $entry['bookings'] as $member ) {
            if ( ! empty( $member->event_start ) && ( null === $min_start || strcmp( $member->event_start, $min_start ) < 0 ) ) {
                $min_start = $member->event_start;
            }
            if ( ! empty( $member->event_end ) && ( null === $max_end || strcmp( $member->event_end, $max_end ) > 0 ) ) {
                $max_end = $member->event_end;
            }
            if ( ! isset( $member->state ) || 'cancelled' !== $member->state ) {
                $all_cancelled = false;
            }
        }

        $group_row   = isset( $entry['booking_group'] ) ? $entry['booking_group'] : null;
        $group_state = is_object( $group_row ) && isset( $group_row->state ) ? $group_row->state : null;

        // The group's own state is authoritative; members are only a fallback
        // when the group row was not returned.
        $cancelled = ( null !== $group_state ) ? ( 'cancelled' === $group_state ) : $all_cancelled;

        $metadata = $this->state_metadata( null !== $group_state ? $group_state : ( $all_cancelled ? 'cancelled' : null ) );
        $metadata['booking_group_id'] = (int) $entry['id'];
        $end      = $this->normalize_datetime( $max_end );
        if ( $end ) {
            $metadata['booking_end'] = $end;
        }

        return new Securehold_Normalized_Booking(
            self::PROVIDER_KEY,
            (int) $entry['id'],
            $order_id,
            $order_item_id,
            $this->normalize_datetime( $min_start ),
            $cancelled ? 'cancelled' : 'active',
            $metadata,
            'booking_group'
        );
    }

    /**
     * Booking Activities' event_start/event_end are naive datetime strings
     * (no offset) interpreted against ONE merchant-configured business
     * timezone — NOT WordPress's own site timezone, and NOT UTC (VERIFIED:
     * functions/functions-settings.php, setting key
     * bookacti_general_settings['timezone'], help text "Pick the timezone
     * corresponding to where your business takes place"; default falls back
     * to the server's PHP timezone at settings-init time, but the merchant
     * can set it independently afterward).
     *
     * Reads that setting through Booking Activities' own public accessor
     * (bookacti_get_setting_value(), VERIFIED to exist) rather than assuming
     * it equals WordPress's timezone. Falls back to WordPress's own site
     * timezone only if that setting is genuinely unavailable — a documented
     * fallback, not a blind assumption.
     *
     * @param string|null $event_start
     * @return string|null  ISO 8601 datetime WITH timezone offset, or null if unresolvable.
     */
    private function normalize_datetime( $event_start ) {
        if ( empty( $event_start ) ) {
            return null;
        }

        $timezone_name = function_exists( 'bookacti_get_setting_value' )
            ? bookacti_get_setting_value( 'bookacti_general_settings', 'timezone' )
            : null;

        try {
            $timezone = new DateTimeZone( $timezone_name ?: wp_timezone_string() );
            $datetime = new DateTime( $event_start, $timezone );
            return $datetime->format( DateTime::ATOM ); // ISO 8601 with offset, e.g. 2026-10-10T14:00:00+02:00
        } catch ( \Exception $e ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Booking Activities provider: could not resolve booking timezone', array(
                    'event_start' => $event_start,
                    'timezone'    => $timezone_name,
                    'error'       => $e->getMessage(),
                ), 'warning' );
            }
            return null;
        }
    }

    /**
     * apply_filters( 'bookacti_bookings_rescheduled', $updated, $selected_bookings, $new_selected_bookings )
     * VERIFIED: this is a FILTER, fired after the reschedule is persisted.
     * $updated['bookings'][$booking_id] carries old_event_start/new_event_start
     * (VERIFIED verbatim source, controller-bookings.php).
     *
     * Must return $updated UNCHANGED — this is a translation step to the
     * Manager, not a data transform.
     *
     * @param array $updated
     * @param array $selected_bookings
     * @param array $new_selected_bookings
     * @return array
     */
    public static function on_bookings_rescheduled( $updated, $selected_bookings, $new_selected_bookings ) {
        if ( empty( $updated['bookings'] ) || ! is_array( $updated['bookings'] ) ) {
            return $updated;
        }

        foreach ( $updated['bookings'] as $booking_id => $change ) {
            $order_id = self::order_id_for_booking( $booking_id, $selected_bookings );
            if ( ! $order_id ) {
                continue;
            }

            // A member of a booking group is not its own Hold Group: the group
            // is one indivisible object and Booking Activities has no group
            // reschedule flow, so a member move triggers no automation.
            if ( ! empty( $selected_bookings['bookings'][ $booking_id ]->group_id ) ) {
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Booking Activities: reschedule of a booking-group member ignored (no individual automation)', array(
                        'order_id' => $order_id, 'booking_id' => $booking_id,
                        'booking_group_id' => $selected_bookings['bookings'][ $booking_id ]->group_id,
                    ), 'info' );
                }
                continue;
            }

            $new_timestamp = self::resolve_new_timestamp( $change );

            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Booking Activities: reschedule event received', array(
                    'order_id'        => $order_id,
                    'booking_id'      => $booking_id,
                    'old_event_start' => isset( $change['old_event_start'] ) ? $change['old_event_start'] : null,
                    'new_event_start' => isset( $change['new_event_start'] ) ? $change['new_event_start'] : null,
                    'new_timestamp'   => $new_timestamp,
                ), 'info' );
            }

            if ( class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
                Securehold_Booking_Integration_Manager::handle_booking_rescheduled( self::PROVIDER_KEY, $booking_id, $order_id, $new_timestamp );
            }
        }

        return $updated;
    }

    /**
     * do_action( 'bookacti_booking_status_changed', $new_state, $booking, $args )
     * VERIFIED signature, fired after the DB write, from
     * bookacti_controller_cancel_bookings() / _refund_bookings() /
     * _change_bookings_status().
     *
     * @param string $new_state
     * @param object $booking  Has ->id, ->order_id (VERIFIED properties).
     * @param array  $args
     * @return void
     */
    public static function on_booking_status_changed( $new_state, $booking, $args = array() ) {
        if ( 'cancelled' !== $new_state || empty( $booking->id ) || empty( $booking->order_id ) ) {
            return;
        }

        if ( ! empty( $booking->group_id ) ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Booking Activities: cancellation of a booking-group member ignored (no individual automation)', array(
                    'order_id' => $booking->order_id, 'booking_id' => $booking->id, 'booking_group_id' => $booking->group_id,
                ), 'info' );
            }
            return;
        }

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Booking Activities: booking cancelled', array(
                'order_id'   => $booking->order_id,
                'booking_id' => $booking->id,
                'context'    => isset( $args['context'] ) ? $args['context'] : null,
            ), 'info' );
        }

        if ( class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
            Securehold_Booking_Integration_Manager::handle_booking_cancelled( self::PROVIDER_KEY, $booking->id, $booking->order_id );
        }
    }

    /**
     * do_action( 'bookacti_booking_group_status_changed', $new_state, $booking_group, $group_bookings, $args )
     * VERIFIED signature (1.18.9). The group is ONE indivisible object: its
     * cancellation targets ONLY its own Hold Group, never the member bookings.
     *
     * @param string $new_state
     * @param object $booking_group  Has ->id and ->order_id (VERIFIED group columns).
     * @param array  $group_bookings Member bookings (used only to find the order id as a fallback).
     * @param array  $args
     * @return void
     */
    public static function on_booking_group_status_changed( $new_state, $booking_group, $group_bookings, $args = array() ) {
        if ( 'cancelled' !== $new_state || empty( $booking_group->id ) ) {
            return;
        }

        $order_id = ! empty( $booking_group->order_id ) ? (int) $booking_group->order_id : 0;
        if ( ! $order_id && is_array( $group_bookings ) ) {
            foreach ( $group_bookings as $member ) {
                if ( ! empty( $member->order_id ) ) {
                    $order_id = (int) $member->order_id;
                    break;
                }
            }
        }
        if ( ! $order_id ) {
            return;
        }

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Booking Activities: booking group cancelled', array(
                'order_id'         => $order_id,
                'booking_group_id' => $booking_group->id,
                'context'          => isset( $args['context'] ) ? $args['context'] : null,
            ), 'info' );
        }

        if ( class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
            Securehold_Booking_Integration_Manager::handle_booking_group_cancelled( self::PROVIDER_KEY, $booking_group->id, $order_id );
        }
    }

    /**
     * @param int|string $booking_id
     * @param array      $selected_bookings  bookacti_get_selected_bookings() shape: ['bookings' => [id => booking_obj]].
     * @return int|null
     */
    private static function order_id_for_booking( $booking_id, $selected_bookings ) {
        if ( ! empty( $selected_bookings['bookings'][ $booking_id ]->order_id ) ) {
            return (int) $selected_bookings['bookings'][ $booking_id ]->order_id;
        }
        return null;
    }

    /**
     * @param array $change  $updated['bookings'][$booking_id], carries new_event_start (VERIFIED key).
     * @return int|null
     */
    private static function resolve_new_timestamp( $change ) {
        if ( empty( $change['new_event_start'] ) ) {
            return null;
        }

        $timezone_name = function_exists( 'bookacti_get_setting_value' )
            ? bookacti_get_setting_value( 'bookacti_general_settings', 'timezone' )
            : null;

        try {
            $timezone = new DateTimeZone( $timezone_name ?: wp_timezone_string() );
            $datetime = new DateTime( $change['new_event_start'], $timezone );
            return $datetime->getTimestamp();
        } catch ( \Exception $e ) {
            return null;
        }
    }
}
