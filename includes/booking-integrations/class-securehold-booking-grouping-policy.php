<?php
/**
 * The first real Booking Grouping Policy: "1 booking = 1 Hold Group".
 *
 * This is a POLICY, not an engine rule — it lives entirely in the Booking
 * Integrations layer, registered through the Multi-Hold engine's existing
 * extension points (securehold_multi_hold_grouping_policies,
 * securehold_skip_default_hold_group, securehold_resolve_hold_config). It
 * never becomes a general rule of the engine itself, and every hook here is
 * a no-op unless Securehold_Multi_Hold::may_create_multiple_groups() is
 * true — which itself requires the feature flag, the admin's own "Multiple
 * Hold Groups" choice, AND this policy being registered, none of which any
 * existing installation has by default.
 *
 * Supports all five timing strategies group-independently: 'immediate',
 * 'manual' and 'scheduled' are handled directly here (see
 * resolve_groups_for_order() / maybe_create_hold_groups()); 'delayed' and
 * 'status' are PRO-only strategies dispatched through the
 * 'securehold_create_hold_strategy' filter into Securehold_Pro_Strategy_Engine
 * — as of PRO 1.2.x that filter and PRO's strategy methods are group-aware
 * (@since 3.4.7, paired with a PRO-side change), so a booking resolving to
 * 'delayed' or 'status' schedules/waits independently for its own group_key
 * exactly like every other strategy. A resolved strategy this policy still
 * cannot schedule per-group (none today) falls back to the historical
 * whole-order single-hold path rather than silently mis-scheduling one
 * booking's deposit.
 *
 * @package SecureHold
 * @since   1.4.0 (Multi-Hold engine, Booking Integrations increment)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Booking_Grouping_Policy {

    // Renamed from 'booking_per_booking' to match the grouping SOURCE
    // naming convention introduced with securehold_multi_hold_grouping_source
    // (WooCommerce Native Multi-Hold increment) — a source key, not a
    // description of the algorithm. Cosmetic only: this class is not
    // require_once'd nor ::register()'d in this release (see bootstrap),
    // so the rename has no runtime effect until it is reactivated.
    const POLICY_KEY = 'booking_activities';

    /** Per-request memo: order_id => array of resolved groups, or null if not applicable. */
    private static $resolved = array();

    /**
     * Order meta: ids of the order items that carry NO booking, and are covered
     * by the order's default Hold (group_key = null) next to the booking Hold
     * Groups. Written once, before the order has any hold, so an order that
     * already had holds (placed before 3.7.0) never gains a new one.
     */
    const ORDINARY_ITEMS_META = '_securehold_booking_ordinary_items';

    /** Orders whose booking lines were resolved line by line (no fallback). */
    private static $split = array();

    /**
     * Wire every extension point this policy uses. Called once from plugin
     * bootstrap. Every hook registered here is inert unless
     * Securehold_Multi_Hold::may_create_multiple_groups() is true.
     *
     * @return void
     */
    public static function register() {
        add_filter( 'securehold_multi_hold_grouping_policies', array( __CLASS__, 'declare_policy' ) );
        add_filter( 'securehold_skip_default_hold_group', array( __CLASS__, 'maybe_skip_default' ), 10, 2 );
        add_filter( 'securehold_resolve_hold_config', array( __CLASS__, 'maybe_override_config' ), 10, 3 );
        // @since 3.7.1: a known, cancelled booking never gets an automatic deposit.
        add_filter( 'securehold_block_automatic_hold', array( __CLASS__, 'block_cancelled_booking' ), 15, 3 );

        // Same WooCommerce events Securehold_Core wires the engine's default
        // (group_key = null) hold creation to, at an earlier priority so a
        // decision for this order is already cached by the time that
        // default hook runs and asks securehold_skip_default_hold_group.
        add_action( 'woocommerce_payment_complete', array( __CLASS__, 'maybe_create_hold_groups' ), 5, 1 );
        add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'maybe_create_hold_groups' ), 5, 1 );
        add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'maybe_create_hold_groups' ), 5, 1 );
        add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'maybe_create_hold_groups' ), 5, 1 );
    }

    /**
     * Veto for an automatic creation of a booking Hold Group whose booking is
     * known to Booking Integrations and cancelled. Covers a retry scheduled
     * BEFORE the cancellation (missing Stripe data fallback) on a group the
     * cancellation leaves untouched ('failed' rows are never modified): without
     * the group in the resolved bookings, such a retry would fall back to the
     * order-wide configuration. The admin's manual creation is not affected
     * (the scheduler bypasses the veto for it), nor is "Re-create", which
     * requires the booking to be active again.
     *
     * @since 3.7.1
     * @param bool        $blocked
     * @param int         $order_id
     * @param string|null $group_key
     * @return bool
     */
    public static function block_cancelled_booking( $blocked = false, $order_id = 0, $group_key = null ) {
        if ( $blocked || ! is_string( $group_key ) || 0 !== strpos( $group_key, 'bk' ) || ! self::is_active_source() ) {
            return $blocked;
        }
        if ( ! class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
            return $blocked;
        }
        foreach ( Securehold_Booking_Integration_Manager::get_bookings_for_order( (int) $order_id ) as $booking ) {
            if ( $booking->group_key() === $group_key ) {
                return $booking->is_active() ? $blocked : true;
            }
        }
        return $blocked;
    }

    /**
     * @param array $policies
     * @return array
     */
    /**
     * @param array $policies
     * @return array
     */
    public static function declare_policy( $policies ) {
        $policies[] = array(
            'key'   => self::POLICY_KEY,
            'label' => __( 'One booking = one security deposit', 'securehold-security-deposit-holds' ),
        );
        return $policies;
    }

    /**
     * @param bool $skip
     * @param int  $order_id
     * @return bool
     */
    public static function maybe_skip_default( $skip, $order_id ) {
        if ( ! self::is_active_source() ) {
            return $skip; // Declared, but not the chosen grouping source — stay inert.
        }
        self::maybe_create_hold_groups( $order_id );

        // Mixed order: booking lines have their own Hold Groups, the default
        // hold covers the remaining lines (see maybe_override_config()).
        if ( ! empty( self::ordinary_item_ids( (int) $order_id ) ) ) {
            return $skip;
        }

        if ( ! empty( self::$resolved[ (int) $order_id ] ) ) {
            return true;
        }

        // A booking order whose bookings are ALL cancelled has no Hold Group
        // left to create. Without this, the default (null group) path would
        // authorize a brand-new order-wide hold on the customer's card at the
        // very moment the last booking is cancelled (e.g. the order flips to
        // cancelled, which re-fires the creation hooks).
        if ( class_exists( 'Securehold_Multi_Hold' ) && Securehold_Multi_Hold::may_create_multiple_groups() && class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
            $all = Securehold_Booking_Integration_Manager::get_bookings_for_order( (int) $order_id );
            if ( ! empty( $all ) && empty( array_filter( $all, function ( $b ) { return $b->is_active(); } ) ) ) {
                // Cancelled bookings leave the other products of the order
                // without any booking Hold Group: they keep their deposit.
                if ( self::remember_ordinary_items( (int) $order_id, $all ) ) {
                    return $skip;
                }
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Booking Integrations: every booking of this order is cancelled — default hold not created', array( 'order_id' => (int) $order_id ), 'info' );
                }
                return true;
            }
        }

        return $skip;
    }

    /**
     * "Am I the active grouping source?" Exactly one grouping policy may
     * originate Hold Groups at a time (securehold_multi_hold_grouping_source) —
     * this self-check is what stops this policy from also acting once it is
     * reactivated alongside another registered policy (e.g. WooCommerce
     * Native) that is not the chosen source.
     *
     * @return bool
     */
    private static function is_active_source() {
        return class_exists( 'Securehold_Multi_Hold' ) && Securehold_Multi_Hold::is_active_grouping_source( self::POLICY_KEY );
    }

    /**
     * @param array       $config
     * @param WC_Order    $order
     * @param string|null $group_key
     * @return array
     */
    public static function maybe_override_config( $config, $order, $group_key ) {
        if ( $group_key === null ) {
            // Deliberately independent of the current Grouping Source: a
            // scheduled default hold must not start charging the booking lines
            // because the setting changed after the order was placed.
            return $order ? self::config_for_ordinary_items( $config, $order ) : $config;
        }
        if ( ! $order || ! self::is_active_source() ) {
            return $config;
        }

        // A WP-Cron-deferred retry (e.g. the missing_stripe_data fallback in
        // Securehold_Scheduler) runs in its own PHP process, where this
        // per-request memo is still empty even though this exact order was
        // already resolved once earlier. Without this lazy re-resolve, this
        // filter silently no-ops and the retried group falls back to the
        // order-wide config instead of its own Hold Group's amount/timing.
        // resolve_groups_for_order() is pure (re-derives from the DB/bookings,
        // no side effect), so recomputing it here is safe and idempotent.
        $groups = self::ensure_resolved_groups( $order->get_id() );

        foreach ( $groups as $group ) {
            if ( $group['group_key'] === $group_key ) {
                // item_config already carries the same field shape compute()
                // returns (source/source_id/source_label/timing/delay_days/
                // date_field_key/scheduled_days/scheduled_direction/
                // trigger_status/fallbacks) via
                // Securehold_Deposit_Computation_Service::resolve_item_config() —
                // merged over $config so no key a downstream reader expects
                // is ever missing, then the qty-adjusted amount and a clear
                // aggregation_mode marker are applied last.
                return array_merge( $config, $group['item_config'], array(
                    'deposit_amount'          => (string) round( $group['amount'], 2 ),
                    'deposit_amount_resolved' => round( $group['amount'], 2 ),
                    'aggregation_mode'        => 'booking',
                    'metadata'                => self::build_metadata( $group['booking'], $group['item_config'], $group['amount'] ),
                ) );
            }
        }

        return $config;
    }

    /**
     * Resolve this order's Hold Groups (memoized per request) and, for the
     * 'immediate'/'manual' groups, let them run through the normal engine
     * entry point. 'scheduled' groups are scheduled directly here (see class
     * docblock for why). Does nothing at all unless multi-hold booking is
     * actually enabled end to end.
     *
     * @param int $order_id
     * @return void
     */
    public static function maybe_create_hold_groups( $order_id ) {
        $order_id = (int) $order_id;
        if ( $order_id <= 0 || array_key_exists( $order_id, self::$resolved ) ) {
            return; // already resolved earlier in this request (one of the four WC hooks already ran it)
        }
        if ( ! self::is_active_source() ) {
            return; // Declared, but not the chosen grouping source — stay inert.
        }
        // A failed / cancelled order must not get a Hold Group (the status change to
        // "failed" re-fires this hook while the gateway's pm_ is already on the order).
        if ( class_exists( 'Securehold_Payable_Order_Guard' ) && Securehold_Payable_Order_Guard::order_is_non_payable( $order_id ) ) {
            return;
        }

        $groups = self::ensure_resolved_groups( $order_id );

        if ( ! empty( self::$split[ $order_id ] ) ) {
            self::remember_ordinary_items( $order_id, Securehold_Booking_Integration_Manager::get_bookings_for_order( $order_id ) );
        }
        if ( empty( $groups ) ) {
            return; // nothing resolved — order falls through to the untouched default single-hold path
        }

        if ( ! class_exists( 'Securehold_Scheduler' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/cron/class-securehold-wp-scheduler.php';
        }
        $scheduler = new Securehold_Scheduler();

        // A free order whose checkout collected no reusable Stripe payment
        // method can never run a hold: no placeholder, no cron, one explicit
        // note per group (see Securehold_Payment_Method_Requirement).
        if ( class_exists( 'Securehold_Payment_Method_Requirement' ) ) {
            $sh_order = wc_get_order( $order_id );
            if ( $sh_order && Securehold_Payment_Method_Requirement::order_lacks_payment_method( $sh_order ) ) {
                if ( ! Securehold_Payment_Method_Requirement::order_is_settled( $sh_order ) ) {
                    // Gateway not finished yet (Blocks: status_changed draft -> pending fires
                    // before process_payment()). Judge nothing, and forget this request's
                    // memo so the payment_complete / processing hook of the SAME request
                    // resolves the groups again once the pm_ is on the order.
                    unset( self::$resolved[ $order_id ] );
                    return;
                }
                foreach ( $groups as $group ) {
                    if ( (float) $group['amount'] > 0 ) { // a deposit that resolves to 0 is not "required"
                        Securehold_Payment_Method_Requirement::report_missing_payment_method( $sh_order, $group['group_key'] );
                    }
                }
                return;
            }
        }

        foreach ( $groups as $group ) {
            if ( $group['timing'] === 'scheduled' ) {
                if ( $group['scheduled_timestamp'] <= time() ) {
                    // Same policy as the order-level Scheduled strategy
                    // (PRO: "Trigger time passed, creating hold now"): a
                    // trigger instant that is already behind us is never
                    // parked as a stale 'scheduled' row waiting on cron — the
                    // hold is created now, exactly as the cron callback would
                    // (force path, which re-applies this group's own config).
                    if ( function_exists( 'securehold_log' ) ) {
                        securehold_log( 'Booking Integrations: scheduled trigger time already passed — creating hold now', array(
                            'order_id'      => $order_id,
                            'group_key'     => $group['group_key'],
                            'scheduled_for' => gmdate( 'Y-m-d H:i:s', $group['scheduled_timestamp'] ),
                        ), 'info' );
                    }
                    $scheduler->create_hold_for_order( $order_id, true, $group['group_key'] );
                    continue;
                }
                self::schedule_group( $order_id, $group );
                continue;
            }
            // 'immediate', 'manual', 'delayed' and 'status': the normal engine
            // entry point, which calls back into maybe_override_config() above
            // for this specific group_key's amount/timing, then (for delayed/
            // status) into PRO's group-aware strategy engine via the
            // securehold_create_hold_strategy filter.
            $scheduler->create_hold_for_order( $order_id, false, $group['group_key'] );
        }
    }

    /**
     * The Hold Group this policy currently resolves for one group_key, freshly
     * computed with today's rules, or null when it does not resolve (policy
     * inactive, booking no longer active/ambiguous, zero amount...).
     *
     * @param int    $order_id
     * @param string $group_key
     * @return array|null  { group_key, booking, amount, currency, item_config, timing, ... }
     */
    public static function get_resolved_group( $order_id, $group_key ) {
        if ( ! self::is_active_source() ) {
            return null;
        }
        foreach ( self::ensure_resolved_groups( (int) $order_id ) as $group ) {
            if ( $group['group_key'] === $group_key ) {
                return $group;
            }
        }
        return null;
    }

    /**
     * Resolve this order's Hold Groups if not already memoized in this
     * request, and memoize the result either way (null when multi-hold
     * booking does not apply at all, so future calls in the same request
     * short-circuit instead of re-checking may_create_multiple_groups()).
     *
     * Pure memo-and-resolve, no hold-creation side effect — safe to call
     * from a read path (maybe_override_config()) as well as the
     * write/orchestration path (maybe_create_hold_groups()).
     *
     * @since 3.4.7
     * @param int $order_id
     * @return array Empty when not applicable to this order.
     */
    private static function ensure_resolved_groups( $order_id ) {
        $order_id = (int) $order_id;

        if ( array_key_exists( $order_id, self::$resolved ) ) {
            return ! empty( self::$resolved[ $order_id ] ) ? self::$resolved[ $order_id ] : array();
        }

        if ( $order_id <= 0 || ! class_exists( 'Securehold_Multi_Hold' ) || ! Securehold_Multi_Hold::may_create_multiple_groups() ) {
            self::$resolved[ $order_id ] = null;
            return array();
        }

        // An order already handled as a single hold keeps it (@since 3.7.1).
        if ( self::handled_as_single_hold( $order_id ) ) {
            self::$resolved[ $order_id ] = null;
            return array();
        }

        $groups = self::resolve_groups_for_order( $order_id );
        self::$resolved[ $order_id ] = $groups;

        return $groups;
    }

    /**
     * True when this order already has a deposit of its own (default group,
     * any status but 'failed') and no Hold Group of this policy: it was placed
     * or processed while the store used a single hold, or before this grouping
     * source was chosen. Such an order keeps its single hold. Without this, a
     * later hook on the order (status change, scheduled trigger, missing data
     * retry) would create one Hold Group per booking NEXT TO the existing
     * deposit: a second authorization on the customer's card.
     * A Multiple Hold Groups order with ordinary products also has a default
     * row, but always with its booking groups or the ordinary items meta.
     *
     * @since 3.7.1
     * @param int $order_id
     * @return bool
     */
    private static function handled_as_single_hold( $order_id ) {
        if ( ! class_exists( 'SecureHold_DB' ) || ! method_exists( 'SecureHold_DB', 'get_holds_for_order' ) ) {
            return false;
        }
        $has_default = false;
        foreach ( (array) SecureHold_DB::get_holds_for_order( (int) $order_id ) as $row ) {
            $group_key = isset( $row->group_key ) ? (string) $row->group_key : '';
            if ( '' !== $group_key ) {
                return false; // a Hold Group already exists: not a single hold order
            }
            if ( isset( $row->status ) && 'failed' !== $row->status ) {
                $has_default = true;
            }
        }
        if ( ! $has_default ) {
            return false;
        }
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
        if ( $order && method_exists( $order, 'get_meta' ) && ! empty( $order->get_meta( self::ORDINARY_ITEMS_META ) ) ) {
            return false;
        }
        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Booking Integrations: order already handled as a single hold — no Hold Group created', array( 'order_id' => (int) $order_id ), 'info' );
        }
        return true;
    }

    /**
     * Resolve every Hold Group this order should have, or an empty array if
     * this order does not qualify for booking multi-hold at all (no active
     * bookings, an ambiguous order item, an unresolvable product/amount, or
     * a resolved strategy this policy cannot schedule per-group).
     *
     * Whole-order fallback is deliberate (mission section 6): mixing some
     * items in booking multi-hold and one ambiguous item in the legacy path
     * on the SAME order would be confusing and is explicitly disallowed.
     *
     * @param int $order_id
     * @return array
     */
    private static function resolve_groups_for_order( $order_id ) {
        if ( ! class_exists( 'Securehold_Booking_Integration_Manager' ) ) {
            return array();
        }

        $bookings = array_filter(
            Securehold_Booking_Integration_Manager::get_bookings_for_order( $order_id ),
            function ( $b ) { return $b->is_active(); }
        );

        if ( empty( $bookings ) ) {
            return array();
        }

        // ── Ambiguity guard: more than one active booking on the same order item ──
        $by_item = array();
        foreach ( $bookings as $booking ) {
            $by_item[ $booking->order_item_id ][] = $booking;
        }
        foreach ( $by_item as $item_id => $item_bookings ) {
            if ( count( $item_bookings ) > 1 ) {
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( sprintf(
                        'Booking multi-hold skipped: order item %d contains %d active bookings; amount allocation is ambiguous. Falling back to legacy single-hold behavior.',
                        $item_id,
                        count( $item_bookings )
                    ), array(
                        'order_id'         => $order_id,
                        'order_item_id'    => $item_id,
                        'active_bookings'  => count( $item_bookings ),
                    ), 'warning' );
                }
                return array();
            }
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return array();
        }

        if ( ! class_exists( 'Securehold_Deposit_Computation_Service' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/services/class-securehold-wp-computation-service.php';
        }
        if ( ! class_exists( 'Securehold_Config_Resolver' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-config-resolver.php';
        }

        $policy = Securehold_Config_Resolver::get_active_policy();
        $engine = Securehold_Config_Resolver::get_engine_version();
        $groups = array();

        foreach ( $bookings as $booking ) {
            $item = $order->get_item( $booking->order_item_id );
            $product_id = $item ? $item->get_product_id() : 0;

            if ( ! $product_id ) {
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Booking multi-hold skipped: order item has no resolvable product. Falling back to legacy single-hold behavior.', array(
                        'order_id'      => $order_id,
                        'order_item_id' => $booking->order_item_id,
                        'provider'      => $booking->provider,
                        'booking_id'    => $booking->booking_id,
                    ), 'warning' );
                }
                return array();
            }

            // The ONE reuse point of the existing Rule Engine — never a
            // second implementation. Same call compute_per_item_aggregated()
            // itself makes for a plain order-level per-item aggregation.
            if ( method_exists( 'Securehold_Deposit_Computation_Service', 'is_product_excluded' ) && Securehold_Deposit_Computation_Service::is_product_excluded( $product_id ) ) {
                continue;
            }

            $item_config = Securehold_Deposit_Computation_Service::resolve_item_config( $product_id, $order, $policy, $engine );
            $unit_amount = (float) $item_config['deposit_amount_resolved'];
            $qty         = Securehold_Deposit_Computation_Service::effective_item_quantity( $order, $item );
            $amount      = $unit_amount * Securehold_Deposit_Computation_Service::line_quantity_factor( $qty );

            if ( $amount <= 0 ) {
                // Nothing to hold for this booking (excluded product, zero
                // rule, etc.) — not ambiguous, just genuinely zero. Skip it
                // without affecting the rest of the order's booking groups.
                continue;
            }

            $timing = $item_config['timing'];

            if ( ! in_array( $timing, array( 'immediate', 'manual', 'scheduled', 'delayed', 'status' ), true ) ) {
                // Any strategy this policy still cannot schedule per-group
                // (none today) — whole-order fallback rather than a silently
                // wrong schedule. 'delayed'/'status' are handled below like
                // 'immediate'/'manual': dispatched to create_hold_for_order()
                // with this group's own group_key, which now reaches PRO's
                // group-aware strategy engine (@since 3.4.7).
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( sprintf(
                        "Booking multi-hold skipped: resolved timing strategy '%s' for order item %d cannot be scheduled per Hold Group in this MVP. Falling back to legacy single-hold behavior.",
                        $timing,
                        $booking->order_item_id
                    ), array( 'order_id' => $order_id, 'order_item_id' => $booking->order_item_id, 'timing' => $timing ), 'warning' );
                }
                return array();
            }

            $scheduled_timestamp = null;
            if ( $timing === 'scheduled' ) {
                $scheduled_timestamp = self::resolve_scheduled_timestamp( $booking->start_datetime, $item_config );
                if ( $scheduled_timestamp === null ) {
                    if ( function_exists( 'securehold_log' ) ) {
                        securehold_log( 'Booking multi-hold skipped: booking start date could not be resolved to a schedulable timestamp. Falling back to legacy single-hold behavior.', array(
                            'order_id'   => $order_id,
                            'provider'   => $booking->provider,
                            'booking_id' => $booking->booking_id,
                        ), 'warning' );
                    }
                    return array();
                }
            }

            $groups[] = array(
                'group_key'  => $booking->group_key(),
                'booking'    => $booking,
                'amount'     => $amount,
                'currency'   => $order->get_currency(),
                'item_config' => $item_config,
                'timing'     => $timing,
                'scheduled_timestamp' => $scheduled_timestamp,
            );

            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Booking Integrations: Hold Group resolved', array(
                    'order_id'      => $order_id,
                    'provider'      => $booking->provider,
                    'booking_id'    => $booking->booking_id,
                    'order_item_id' => $booking->order_item_id,
                    'group_key'     => $booking->group_key(),
                    'amount'        => $amount,
                    'timing'        => $timing,
                    'booking_start' => $booking->start_datetime,
                    'scheduled_for' => $scheduled_timestamp ? gmdate( 'Y-m-d H:i:s', $scheduled_timestamp ) : null,
                ), 'info' );
            }
        }

        self::$split[ $order_id ] = true;
        return $groups;
    }

    /**
     * @param int $order_id
     * @return int[] Order item ids covered by the default hold of a mixed order.
     */
    private static function ordinary_item_ids( $order_id ) {
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
        if ( ! $order || ! method_exists( $order, 'get_meta' ) ) {
            return array();
        }
        $ids = $order->get_meta( self::ORDINARY_ITEMS_META );
        return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
    }

    /**
     * Store the order items that no booking (active or cancelled) is attached
     * to and that are not excluded from deposits.
     *
     * @param int                             $order_id
     * @param Securehold_Normalized_Booking[] $all_bookings
     * @return bool True when the order has ordinary lines to cover.
     */
    private static function remember_ordinary_items( $order_id, array $all_bookings ) {
        if ( ! empty( self::ordinary_item_ids( $order_id ) ) ) {
            return true;
        }
        $order = wc_get_order( $order_id );
        // An order that already has holds was handled before: never add one.
        if ( ! $order || ! method_exists( $order, 'get_meta' ) || ! class_exists( 'SecureHold_DB' ) || ! empty( SecureHold_DB::get_holds_for_order( $order_id ) ) ) {
            return false;
        }
        if ( ! class_exists( 'Securehold_Deposit_Computation_Service' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/services/class-securehold-wp-computation-service.php';
        }

        $booked = array();
        foreach ( $all_bookings as $booking ) {
            $booked[ (int) $booking->order_item_id ] = true;
        }

        $ids = array();
        foreach ( $order->get_items() as $item_id => $item ) {
            $product_id = method_exists( $item, 'get_product_id' ) ? (int) $item->get_product_id() : 0;
            if ( ! $product_id || isset( $booked[ (int) $item_id ] )
                || ( method_exists( 'Securehold_Deposit_Computation_Service', 'is_product_excluded' ) && Securehold_Deposit_Computation_Service::is_product_excluded( $product_id ) ) ) {
                continue;
            }
            $ids[] = (int) $item_id;
        }
        if ( empty( $ids ) ) {
            return false;
        }

        $order->update_meta_data( self::ORDINARY_ITEMS_META, $ids );
        $order->save();
        return true;
    }

    /**
     * The usual order computation (Aggregation Mode, product, category and
     * global rules), restricted to the ordinary lines of a mixed order.
     *
     * @param array    $config Whole-order configuration.
     * @param WC_Order $order
     * @return array
     */
    private static function config_for_ordinary_items( array $config, $order ) {
        $ids = self::ordinary_item_ids( $order->get_id() );
        if ( empty( $ids ) || ! class_exists( 'Securehold_Deposit_Computation_Service' ) ) {
            return $config;
        }

        $order_id = (int) $order->get_id();
        $keep     = array_flip( $ids );
        $restrict = function ( $items, $filtered_order ) use ( $order_id, $keep ) {
            if ( (int) $filtered_order->get_id() !== $order_id ) {
                return $items;
            }
            return array_filter( $items, function ( $item, $item_id ) use ( $keep ) {
                return ! method_exists( $item, 'get_product_id' ) || isset( $keep[ (int) $item_id ] );
            }, ARRAY_FILTER_USE_BOTH );
        };

        add_filter( 'woocommerce_order_get_items', $restrict, 10, 2 );
        try {
            return Securehold_Deposit_Computation_Service::compute( $order );
        } finally {
            remove_filter( 'woocommerce_order_get_items', $restrict, 10 );
        }
    }

    /**
     * Booking start date -> a real Unix timestamp, applying the same
     * scheduled_days/scheduled_direction offset the order-level Scheduled
     * strategy already supports (Securehold_Config_Resolver / PRO's own
     * schedule_scheduled_hold() use the identical arithmetic) — not a second
     * implementation of Scheduled, the same offset semantics reapplied to a
     * per-booking base date instead of an order-level one.
     *
     * Relies entirely on the provider adapter having already produced a
     * fully-qualified datetime string (timezone offset included) — this
     * class has no provider-specific timezone knowledge, by design.
     *
     * @param string|null $start_datetime  ISO 8601 string with offset, or null.
     * @param array       $item_config
     * @return int|null
     */
    private static function resolve_scheduled_timestamp( $start_datetime, $item_config ) {
        if ( empty( $start_datetime ) ) {
            return null;
        }

        try {
            // An offset-bearing string (what the provider adapter produces)
            // keeps its own offset; the WordPress timezone is only the
            // default for a naive string, never an implicit UTC.
            $base = function_exists( 'wp_timezone' ) ? new DateTime( $start_datetime, wp_timezone() ) : new DateTime( $start_datetime );
        } catch ( \Exception $e ) {
            return null;
        }

        $days      = isset( $item_config['scheduled_days'] ) ? (int) $item_config['scheduled_days'] : 0;
        $direction = isset( $item_config['scheduled_direction'] ) ? $item_config['scheduled_direction'] : 'before';

        $timestamp = $base->getTimestamp();

        if ( $days > 0 ) {
            $offset    = $days * DAY_IN_SECONDS;
            $timestamp = ( 'after' === $direction ) ? ( $timestamp + $offset ) : ( $timestamp - $offset );
        }

        return $timestamp;
    }

    /**
     * Directly create the 'scheduled' placeholder row and its WP-Cron event
     * for one Hold Group, using the group-aware primitives the Multi-Hold
     * engine already exposes (Securehold_Scheduler::schedule_hold_event(),
     * SecureHold_DB::insert_deposit()) — the same shape PRO's own
     * schedule_scheduled_hold() produces for the default group, reused here
     * rather than duplicated, minus the PRO dependency this policy cannot
     * take (see class docblock).
     *
     * @param int   $order_id
     * @param array $group
     * @return void
     */
    private static function schedule_group( $order_id, array $group ) {
        if ( ! class_exists( 'SecureHold_DB' ) || ! class_exists( 'Securehold_Scheduler' ) ) {
            return;
        }

        $existing = SecureHold_DB::get_hold_for_group( $order_id, $group['group_key'] );
        if ( $existing ) {
            return; // Already has a row for this group (re-entrant WC hook firing) — do not duplicate.
        }

        SecureHold_DB::insert_deposit( array(
            'order_id'          => $order_id,
            'group_key'         => $group['group_key'],
            'customer_id'       => 'pending',
            'intent_id'         => 'scheduled_' . $order_id . '_' . substr( md5( $group['group_key'] ), 0, 12 ) . '_' . time(),
            'payment_method_id' => 'pending',
            'amount'            => $group['amount'],
            'captured_amount'   => 0,
            'currency'          => $group['currency'],
            'status'            => 'scheduled',
            'scheduled_for'     => gmdate( 'Y-m-d H:i:s', $group['scheduled_timestamp'] ),
            'notes'             => sprintf(
                __( 'Scheduled from %1$s booking #%2$s.', 'securehold-security-deposit-holds' ),
                $group['booking']->provider,
                $group['booking']->booking_id
            ),
            'metadata'          => self::build_metadata( $group['booking'], $group['item_config'], $group['amount'] ),
            'created_at'        => current_time( 'mysql' ),
        ) );

        $outcome = Securehold_Scheduler::schedule_hold_event_checked( $group['scheduled_timestamp'], $order_id, $group['group_key'] );
        Securehold_Scheduler::note_schedule_outcome( $order_id, $group['group_key'], $outcome, 'booking-group' );
    }

    /**
     * Diagnostic-only JSON for the hold row's metadata column (Phase 13).
     * Never read by grouping/amount/timing/capture logic — admin UI and
     * support only. No new DB column: reuses the existing dormant one.
     *
     * With the group's resolved $item_config (and amount) it also freezes an
     * 'applied_config' snapshot — the shape the deposit detail page reads for
     * a Hold Group — so a group that is only Scheduled (no hold created yet,
     * no order-level snapshot) shows ITS rule instead of the live Global
     * fallback ("Immediate / Global").
     *
     * @param Securehold_Normalized_Booking $booking
     * @param array|null                    $item_config
     * @param float|null                    $amount
     * @return array
     */
    public static function build_metadata( Securehold_Normalized_Booking $booking, $item_config = null, $amount = null ) {
        $metadata = array(
            'provider'      => $booking->provider,
            'booking_id'    => $booking->booking_id,
            'order_item_id' => $booking->order_item_id,
            'booking_start' => $booking->start_datetime, // display-only, admin UI (Phase 14)
        );

        if ( 'booking_group' === $booking->kind ) {
            $metadata['kind'] = 'booking_group';
            if ( ! empty( $booking->metadata['booking_end'] ) ) {
                $metadata['booking_end'] = $booking->metadata['booking_end'];
            }
        }

        if ( ! empty( $booking->metadata['booking_group_id'] ) ) {
            $metadata['booking_group_id'] = $booking->metadata['booking_group_id'];
        }

        if ( is_array( $item_config ) && ! empty( $item_config ) ) {
            $resolved = null !== $amount ? round( (float) $amount, 2 ) : ( isset( $item_config['deposit_amount_resolved'] ) ? round( (float) $item_config['deposit_amount_resolved'], 2 ) : 0 );
            $metadata['applied_config'] = array(
                'aggregation_mode'        => 'booking',
                'policy'                  => class_exists( 'Securehold_Config_Resolver' ) ? Securehold_Config_Resolver::get_active_policy() : 'priority_chain',
                'source'                  => isset( $item_config['source'] ) ? $item_config['source'] : 'global',
                'source_id'               => isset( $item_config['source_id'] ) ? $item_config['source_id'] : 0,
                'source_label'            => isset( $item_config['source_label'] ) ? $item_config['source_label'] : '',
                'timing'                  => isset( $item_config['timing'] ) ? $item_config['timing'] : 'immediate',
                'deposit_amount'          => isset( $item_config['deposit_amount'] ) ? $item_config['deposit_amount'] : (string) $resolved,
                'deposit_amount_resolved' => $resolved,
                'delay_days'              => isset( $item_config['delay_days'] ) ? $item_config['delay_days'] : '',
                'date_field_key'          => isset( $item_config['date_field_key'] ) ? $item_config['date_field_key'] : '',
                'scheduled_days'          => isset( $item_config['scheduled_days'] ) ? $item_config['scheduled_days'] : '',
                'scheduled_direction'     => isset( $item_config['scheduled_direction'] ) ? $item_config['scheduled_direction'] : '',
                'trigger_status'          => isset( $item_config['trigger_status'] ) ? $item_config['trigger_status'] : '',
            );
        }

        return $metadata;
    }
}
