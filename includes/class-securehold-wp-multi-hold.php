<?php
/**
 * Multi-Hold engine: native "Hold Structure" option and rollout gate.
 *
 * This class decides nothing about WHICH line items become which Hold
 * Group — that is a grouping policy's job, and no grouping policy ships in
 * SecureHold core. It only answers whether the engine is even allowed to
 * originate more than the one default group a Single-Hold-per-Order
 * commande has always had.
 *
 * Selecting "Multiple Hold Groups" in Settings does not, by itself, split
 * any order: may_create_multiple_groups() is also false until some
 * extension registers a grouping policy via the
 * 'securehold_multi_hold_grouping_policies' filter AND that same policy is
 * the active grouping_source(). A fresh install's behaviour therefore never
 * changes without four independent, explicit things happening — the
 * option, the engine flag, a real policy registered as the active source,
 * and the PRO 'multi_hold_groups' capability.
 *
 * @package SecureHold
 * @since   1.4.0 (Multi-Hold engine, admin UI / rollout increment)
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Multi_Hold {

    /**
     * Feature flag for the engine's automatic multi-group behaviour.
     *
     * The locking, scheduling, Data Access and Stripe primitives added by
     * the Multi-Hold engine are always present and safe — every one of them
     * defaults to the exact legacy single-hold key/behaviour when called
     * with no group_key, which every production call site still does. This
     * flag gates the one thing that is NOT dormant by construction: whether
     * a future grouping policy is allowed to originate a non-default
     * group_key for an ordinary order at all.
     *
     * @return bool
     */
    public static function is_engine_enabled() {
        return (bool) apply_filters( 'securehold_multi_hold_engine_enabled', true );
    }

    /**
     * The native "Hold Structure" setting.
     *
     * @return string 'single_order_hold' (default) or 'multiple_hold_groups'.
     */
    public static function hold_structure() {
        $value = get_option( 'securehold_hold_structure', 'single_order_hold' );
        return in_array( $value, array( 'single_order_hold', 'multiple_hold_groups' ), true )
            ? $value
            : 'single_order_hold';
    }

    /**
     * @return bool True when the merchant selected "Multiple Hold Groups".
     */
    public static function is_multi_hold_selected() {
        return self::hold_structure() === 'multiple_hold_groups';
    }

    /**
     * The active grouping SOURCE — which registered policy, if any, is
     * allowed to originate Hold Groups for this site right now.
     *
     * Exactly one source can be active at a time. This is what stops
     * WooCommerce Native and (when eventually reactivated) Booking
     * Activities from both trying to split the same order: every grouping
     * policy's own hook callbacks self-check
     * `self::grouping_source() === self::POLICY_KEY` before doing anything,
     * so a policy that is merely *registered* (declared via the
     * 'securehold_multi_hold_grouping_policies' filter) but not the active
     * source stays fully inert.
     *
     * Default: 'woocommerce_order_item' — the only grouping policy this
     * release ships enabled, so choosing "Multiple Hold Groups" + PRO with
     * no explicit choice yet made still does something reasonable instead
     * of silently splitting nothing (mission section 13).
     *
     * @since 3.5.0
     * @return string
     */
    public static function grouping_source() {
        $value = get_option( 'securehold_multi_hold_grouping_source', 'woocommerce_order_item' );
        return ( is_string( $value ) && $value !== '' ) ? $value : 'woocommerce_order_item';
    }

    /**
     * Every grouping policy currently DECLARED (registered on the filter),
     * regardless of whether it is the active source.
     *
     * @since 3.5.0
     * @return array List of {key, label} arrays.
     */
    public static function declared_grouping_policies() {
        $policies = apply_filters( 'securehold_multi_hold_grouping_policies', array() );
        return is_array( $policies ) ? array_values( array_filter( $policies, function ( $p ) {
            return is_array( $p ) && ! empty( $p['key'] );
        } ) ) : array();
    }

    /**
     * Whether the ACTIVE grouping source (see grouping_source()) is itself
     * one of the declared policies.
     *
     * Intentionally source-aware, not "is any policy registered at all": a
     * site could have more than one grouping policy declared (e.g. once
     * Booking Activities is reactivated alongside WooCommerce Native) while
     * only one of them is the chosen source. Checking the match here, not
     * just presence, is what keeps "exactly one active source" true even if
     * a future misconfiguration leaves grouping_source() pointing at a
     * source nothing declares — May_create_multiple_groups() then correctly
     * stays false instead of falling back to whichever policy happens to be
     * registered.
     *
     * @return bool
     */
    public static function has_grouping_policy() {
        $source = self::grouping_source();
        foreach ( self::declared_grouping_policies() as $policy ) {
            if ( $policy['key'] === $source ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Convenience for a grouping policy's own hook callbacks: "am I the
     * active source?" A policy must call this (or equivalent) before
     * originating any Hold Group — see class docblocks on
     * Securehold_Pro_Woocommerce_Native_Grouping_Policy and
     * Securehold_Booking_Grouping_Policy.
     *
     * @since 3.5.0
     * @param string $policy_key
     * @return bool
     */
    public static function is_active_grouping_source( $policy_key ) {
        return self::grouping_source() === $policy_key;
    }

    /**
     * Whether the engine may actually originate more than one Hold Group
     * for an order right now.
     *
     * This is the SINGLE point that gates the CREATION of new Multi-Hold
     * structures. It never gates reading, capturing, releasing, cancelling
     * a schedule, logging, emailing, or the cron/retry lifecycle of a hold
     * that already exists — those all go through SecureHold_DB /
     * Securehold_Scheduler directly and stay available with no PRO check,
     * by design (see class-securehold-wp-db.php, class-securehold-wp-scheduler.php).
     *
     * All four of the following must be true:
     *   - the engine feature flag (developer-only, defaults true)
     *   - the admin's own "Multiple Hold Groups" opt-in
     *   - a real grouping policy being registered
     *   - the 'multi_hold_groups' PRO capability, resolved through the
     *     existing securehold_feature_enabled() resolver — no separate
     *     license check is duplicated here; PRO enables this slug the same
     *     way it already enables 'rule_engine', 'deposit_automation', etc.
     *     (securehold-pro/admin/class-securehold-pro-admin.php::enable_pro_features()).
     *
     * Any single provider/policy that tries to originate a non-default
     * group_key goes through Securehold_Booking_Grouping_Policy (or any
     * future policy) → ensure_resolved_groups() → this method. There is no
     * other path to a new Hold Group, so a provider cannot bypass the PRO
     * capability by calling SecureHold_DB / Securehold_Scheduler directly —
     * doing so does not, by itself, register a group_key anyone reads.
     *
     * @return bool
     */
    public static function may_create_multiple_groups() {
        return self::is_engine_enabled()
            && self::is_multi_hold_selected()
            && self::has_grouping_policy()
            && securehold_feature_enabled( 'multi_hold_groups' );
    }

    /**
     * Order meta of a booking order whose ordinary products keep the default
     * hold next to the booking Hold Groups (Booking Integrations).
     */
    const ORDINARY_ITEMS_META = '_securehold_booking_ordinary_items';

    /**
     * Registers the Hold Structure guard on the automatic-creation veto.
     *
     * @since 3.7.1
     * @return void
     */
    public static function register_structure_guard() {
        add_filter( 'securehold_block_automatic_hold', array( __CLASS__, 'block_structure_change' ), 30, 3 );
        add_filter( 'securehold_skip_default_hold_group', array( __CLASS__, 'keep_single_hold' ), 99, 2 );
    }

    /**
     * Oldest row of each kind for an order, 'failed' rows left out.
     *
     * @param int $order_id
     * @return array{0:int|null,1:int|null} [ first default row id, first Hold Group row id ]
     */
    private static function first_rows( $order_id ) {
        $first_default = null;
        $first_group   = null;
        if ( ! class_exists( 'SecureHold_DB' ) || ! method_exists( 'SecureHold_DB', 'get_holds_for_order' ) ) {
            return array( null, null );
        }
        foreach ( (array) SecureHold_DB::get_holds_for_order( (int) $order_id ) as $row ) {
            if ( isset( $row->status ) && 'failed' === (string) $row->status ) {
                continue;
            }
            $id = isset( $row->id ) ? (int) $row->id : 0;
            if ( '' === ( isset( $row->group_key ) ? (string) $row->group_key : '' ) ) {
                $first_default = ( null === $first_default ) ? $id : min( $first_default, $id );
            } else {
                $first_group = ( null === $first_group ) ? $id : min( $first_group, $id );
            }
        }
        return array( $first_default, $first_group );
    }

    /**
     * A grouping policy activated after an order got its default hold must not
     * skip that hold (filter securehold_skip_default_hold_group, after every
     * policy): the Hold Groups it would create instead are vetoed by
     * block_structure_change(), and the order would end up with no deposit
     * (e.g. a Delayed / Scheduled single hold whose trigger runs after the
     * switch to Multiple Hold Groups).
     *
     * @since 3.7.1
     * @param bool $skip
     * @param int  $order_id
     * @return bool
     */
    public static function keep_single_hold( $skip = false, $order_id = 0 ) {
        if ( ! $skip ) {
            return $skip;
        }
        list( $first_default, $first_group ) = self::first_rows( $order_id );
        if ( null !== $first_default && ( null === $first_group || $first_default < $first_group ) ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Hold Structure guard: this order keeps its single hold', array( 'order_id' => (int) $order_id ), 'info' );
            }
            return false;
        }
        return $skip;
    }

    /**
     * Hold Structure guard for AUTOMATIC creation (filter
     * securehold_block_automatic_hold). An order keeps the structure it was
     * first given a deposit under, whatever the store's current Hold
     * Structure or Grouping Source:
     * - default hold (group_key null): vetoed when the order's oldest row
     *   (any status but 'failed') is a Hold Group row;
     * - a Hold Group: vetoed when the order's oldest row (any status but
     *   'failed') is a default hold row.
     * A Hold Group placeholder written after the switch (PRO order items,
     * Scheduled / Delayed) is vetoed at its trigger and stays 'scheduled'
     * without any Stripe call; the order's own default hold still runs.
     * Without it, switching between a single hold and Multiple Hold Groups
     * let a later hook (status change, scheduled trigger, missing data retry)
     * place a second authorization on the customer's card, whatever the
     * grouping policy (Booking Activities, WooCommerce order items, ...).
     *
     * Never vetoed: a booking order with ordinary products (both kinds are
     * expected there), an administrator's "Recreate Hold" for that group, and
     * the administrator's own "Create hold" (the scheduler does not ask this
     * filter for it). 'failed' rows never held money and are ignored.
     *
     * @since 3.7.1
     * @param bool        $blocked
     * @param int         $order_id
     * @param string|null $group_key
     * @return bool
     */
    public static function block_structure_change( $blocked = false, $order_id = 0, $group_key = null ) {
        if ( $blocked || ! class_exists( 'SecureHold_DB' ) || ! method_exists( 'SecureHold_DB', 'get_holds_for_order' ) ) {
            return $blocked;
        }
        $rows = (array) SecureHold_DB::get_holds_for_order( (int) $order_id );
        if ( empty( $rows ) ) {
            return $blocked;
        }

        $target        = ( null === $group_key ) ? '' : (string) $group_key;
        $first_default = null;
        $first_group   = null;
        $own_latest    = null;
        foreach ( $rows as $row ) {
            $key    = isset( $row->group_key ) ? (string) $row->group_key : '';
            $id     = isset( $row->id ) ? (int) $row->id : 0;
            $status = isset( $row->status ) ? (string) $row->status : '';
            if ( '' !== $target && $key === $target && ( null === $own_latest || $id > (int) $own_latest->id ) ) {
                $own_latest = $row;
            }
            if ( 'failed' === $status ) {
                continue;
            }
            if ( '' === $key ) {
                $first_default = ( null === $first_default ) ? $id : min( $first_default, $id );
            } else {
                $first_group = ( null === $first_group ) ? $id : min( $first_group, $id );
            }
        }

        if ( '' === $target ) {
            $veto = ( null !== $first_group && ( null === $first_default || $first_group < $first_default ) );
        } else {
            if ( $own_latest && 'pending' === ( isset( $own_latest->status ) ? $own_latest->status : '' )
                && 0 === strpos( (string) ( isset( $own_latest->intent_id ) ? $own_latest->intent_id : '' ), 'recreate_' ) ) {
                return $blocked;
            }
            $veto = ( null !== $first_default && ( null === $first_group || $first_default < $first_group ) );
        }
        if ( ! $veto ) {
            return $blocked;
        }

        $order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
        if ( $order && method_exists( $order, 'get_meta' ) && ! empty( $order->get_meta( self::ORDINARY_ITEMS_META ) ) ) {
            return $blocked;
        }

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Hold Structure guard: this order already has a deposit under another Hold Structure — automatic creation skipped', array(
                'order_id'  => (int) $order_id,
                'group_key' => $group_key,
            ), 'info' );
        }
        return true;
    }
}
