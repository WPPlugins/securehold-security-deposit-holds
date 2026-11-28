<?php
/**
 * Hold scheduling and auto-release engine.
 *
 * Orchestrates hold creation across all timing strategies (immediate, delayed,
 * scheduled, status-based) and manages the WP-Cron job for auto-releasing
 * expired holds before Stripe's 7-day PaymentIntent expiration.
 *
 * @package SecureHold_WP
 * @since   1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Scheduler {

    /**
     * Lifetime of the cross-request hold-creation lock, in seconds.
     *
     * Sized to outlast one full creation run rather than to throttle retries.
     * A run issues a bounded series of Stripe calls (retrieve / detach / attach /
     * customer update / intent create, plus the clone fallback), each of which
     * normally answers in well under a second. 90s leaves ample room for a slow
     * Stripe round-trip while keeping a lock orphaned by a fatal error or a
     * killed worker short enough that no merchant is left blocked.
     *
     * This is NOT a retry cooldown: the lock is released on every exit path,
     * including failure, so a deliberate retry after a real Stripe error is
     * available immediately. The TTL only ever applies to a crashed process.
     *
     * @since 3.4.4
     */
    const HOLD_LOCK_TTL = 90;

    /**
     * Fallback retry window after a 'missing_stripe_data' failure.
     *
     * The only thing that has ever retried a hold after this specific failure
     * is an incidental LATER re-fire of one of the four WooCommerce hooks this
     * class listens on (woocommerce_payment_complete and the three order
     * status hooks) — which happens reliably when several of them fire in
     * sequence within the same checkout request, or when a Stripe webhook
     * later calls $order->payment_complete() again. Neither is guaranteed:
     * order #71 (sienna-hornet-244266.hostingersite.com, real-world Multi-Hold
     * retest) reused a saved payment method, completed in one hook pass, and
     * received no later webhook — so its two Hold Groups reached
     * 'missing_stripe_data' and were never retried at all, silently. Order #72
     * (fresh card entry) happened to get a webhook-driven second pass and
     * succeeded. This is not Booking- or Multi-Hold-specific: a legacy
     * single-hold order taking the same checkout path would lose its one hold
     * exactly the same way — confirmed by reading the code path, which treats
     * every group_key (including null) identically.
     *
     * This constant is the bounded, group-aware safety net: reuses the
     * existing scheduled-hold WP-Cron primitive (schedule_hold_event() /
     * execute_force_hold(), already built for the 'scheduled' timing
     * strategy) rather than a new queue or job system.
     *
     * @since 3.4.6
     */
    const MISSING_STRIPE_DATA_RETRY_DELAY = 30;

    /**
     * Maximum number of fallback retries per (order_id, group_key) after
     * 'missing_stripe_data'. Bounded so a merchant whose order genuinely never
     * gets a valid payment method (e.g. a truly incompatible Stripe setup)
     * does not get retried forever — after this many attempts the existing
     * '_securehold_hold_failed' marker and support-bundle surface remain the
     * path to a human decision, exactly as before this fix for any other
     * terminal failure.
     *
     * @since 3.4.6
     */
    const MISSING_STRIPE_DATA_MAX_RETRIES = 3;

    /**
     * Register WP-Cron action hooks.
     *
     * @since 1.0.0
     */
    public function __construct() {
        // accepted_args = 2: a legacy event scheduled with array($order_id) still
        // calls execute_force_hold($order_id) — WordPress only passes as many
        // args as the event actually carries. A Multi-Hold event scheduled with
        // array($order_id, $group_key) now also reaches its second parameter.
        add_action('securehold_trigger_scheduled_hold', array($this, 'execute_force_hold'), 10, 2);
        add_action('securehold_auto_release_cron', array($this, 'process_auto_release'));
    }

    /**
     * Schedule or unschedule the recurring auto-release cron based on the feature toggle.
     *
     * Called on plugin activation and on each admin page load as a safety net.
     * The cron hook is 'securehold_auto_release_cron', running twice daily.
     *
     * @since 2.0.0
     *
     * @return void
     */
    public static function schedule_auto_release_cron() {
        $auto_release = get_option('securehold_auto_release', 'no');

        if ($auto_release === 'yes') {
            if (!wp_next_scheduled('securehold_auto_release_cron')) {
                wp_schedule_event(time(), 'twicedaily', 'securehold_auto_release_cron');
                if (function_exists('securehold_log')) {
                    securehold_log('Auto-release cron scheduled (twicedaily)', array(), 'debug');
                }
            }
        } else {
            // If disabled, clear the cron
            $timestamp = wp_next_scheduled('securehold_auto_release_cron');
            if ($timestamp) {
                wp_unschedule_event($timestamp, 'securehold_auto_release_cron');
                if (function_exists('securehold_log')) {
                    securehold_log('Auto-release cron unscheduled (feature disabled)', array(), 'debug');
                }
            }
        }
    }

    /**
     * Cron callback: release all authorized holds that have passed their expiration date.
     *
     * Queries the database for expired holds, cancels each one on Stripe,
     * updates the DB row to 'released', and fires the release email notification.
     *
     * @since 2.0.0
     *
     * @return void
     */
    public function process_auto_release() {
        $auto_release = get_option('securehold_auto_release', 'no');
        if ($auto_release !== 'yes') {
            return;
        }

        if (!class_exists('SecureHold_DB') || !class_exists('SecureHold_Stripe')) {
            if (function_exists('securehold_log')) {
                securehold_log('Auto-release: Required classes not available', array(), 'error');
            }
            return;
        }

        $expiring_holds = SecureHold_DB::get_expiring_holds();

        if (empty($expiring_holds)) {
            if (function_exists('securehold_log')) {
                securehold_log('Auto-release cron: No expired holds found', array(), 'debug');
            }
            return;
        }

        if (function_exists('securehold_log')) {
            securehold_log('Auto-release cron: Processing expired holds', array('count' => count($expiring_holds)), 'info');
        }

        foreach ($expiring_holds as $hold) {
            $this->release_single_hold($hold);
        }
    }

    /**
     * Move a hold to a terminal state on the auto-release path through
     * Securehold_Hold_State, the one place a deposit changes state, so the
     * order meta _securehold_deposit_status is projected like on the admin and
     * webhook paths and only one of several concurrent callers applies.
     *
     * Before 3.5.4 this path wrote the holds table directly: the order kept
     * reading "authorized" after the hold was released, and a repeated or
     * concurrent call repeated the note, the emails and released_at.
     *
     * @since 3.5.4
     *
     * @param object   $hold        Fresh hold row.
     * @param string   $to          'released' or 'captured'.
     * @param string   $note        Hold note stored when the transition applies.
     * @param int|null $occurred_at Moment Stripe reports, when it gives one.
     * @return bool True when this call moved the state (it may then write notes and send emails).
     */
    private static function settle_auto_release_state($hold, $to, $note, $occurred_at = null) {
        if (class_exists('Securehold_Hold_State')) {
            $result = Securehold_Hold_State::transition($hold, $to, array('source' => 'scheduler', 'occurred_at' => $occurred_at));
            if (empty($result['applied'])) {
                return false;
            }
            SecureHold_DB::update_hold($hold->id, array('notes' => $note));
            return true;
        }

        // Older installs without the state helper: previous behaviour.
        $fields = array('status' => $to, 'notes' => $note);
        if ('released' === $to) {
            $fields['released_at'] = current_time('mysql');
        }
        SecureHold_DB::update_hold($hold->id, $fields);
        return true;
    }

    /**
     * Release a single hold: cancel on Stripe, update DB, notify.
     *
     * Serialised per hold with the same terminal lock as the admin capture and
     * release, so a cron run, a webhook and an admin click on the same hold
     * contend instead of all reaching Stripe. The hold is re-read by its id
     * under the lock; one that is no longer authorized is left alone without a
     * Stripe call. A hold is marked released only when Stripe confirms the
     * PaymentIntent is canceled.
     *
     * @since 2.0.0
     * @since 3.5.4 Terminal lock, re-read under the lock, Stripe status confirmed, state through Securehold_Hold_State.
     *
     * @param object $hold  Database row from securehold_holds.
     * @return bool          True on success, false on failure or when nothing was released.
     */
    public function release_single_hold($hold) {
        $intent_id = $hold->intent_id;
        $order_id = $hold->order_id;

        // Skip fake/pending intents (manual mode placeholders)
        if (strpos($intent_id, 'pending_manual_') === 0 || strpos($intent_id, 'failed_') === 0) {
            if (function_exists('securehold_log')) {
                securehold_log('Auto-release: Skipping non-Stripe intent', array('intent_id' => $intent_id, 'order_id' => $order_id), 'debug');
            }
            return false;
        }

        $terminal_token = self::acquire_terminal_lock($order_id, $hold->id);
        if ($terminal_token === false) {
            // Another release or capture is running for this very hold; the next run will see its result.
            if (function_exists('securehold_log')) {
                securehold_log('Auto-release: terminal operation already in progress, skipped', array('order_id' => $order_id, 'hold_id' => $hold->id), 'debug');
            }
            return false;
        }

        try {
            return $this->release_single_hold_locked($hold);
        } finally {
            self::release_terminal_lock($order_id, $terminal_token, $hold->id);
        }
    }

    /**
     * The body of release_single_hold(), run while holding the terminal lock.
     *
     * @since 3.5.4
     *
     * @param object $hold Hold row as selected by the caller (may be stale).
     * @return bool
     */
    private function release_single_hold_locked($hold) {
        // Re-read by this hold's own id: it may have been released, captured or cancelled since it was selected.
        if (method_exists('SecureHold_DB', 'get_hold')) {
            $fresh = SecureHold_DB::get_hold($hold->id);
            if ($fresh) {
                $hold = $fresh;
            }
        }
        $intent_id = $hold->intent_id;
        $order_id = $hold->order_id;

        if ($hold->status !== 'authorized') {
            if (function_exists('securehold_log')) {
                securehold_log('Auto-release: skipped, hold is no longer authorized', array('order_id' => $order_id, 'hold_id' => $hold->id, 'status' => $hold->status), 'debug');
            }
            return 'released' === $hold->status;
        }

        // Cancel on Stripe
        $result = SecureHold_Stripe::cancel_payment_intent($intent_id);

        if (is_wp_error($result)) {
            $error_code = $result->get_error_code();

            // If already canceled on Stripe, just update our DB
            if ($error_code === 'already_canceled') {
                self::settle_auto_release_state($hold, 'released', __('Auto-released (already canceled on Stripe).', 'securehold-security-deposit-holds'));
                return true;
            }

            // If already captured, mark accordingly
            if ($error_code === 'already_captured') {
                self::settle_auto_release_state($hold, 'captured', __('Was already captured on Stripe when auto-release attempted.', 'securehold-security-deposit-holds'));
                return false;
            }

            if (function_exists('securehold_log')) {
                securehold_log('Auto-release failed', array(
                    'order_id' => $order_id,
                    'intent_id' => $intent_id,
                    'error' => $result->get_error_message()
                ), 'error');
            }

            // Add order note about failure
            $order = wc_get_order($order_id);
            if ($order) {
                $order->add_order_note(sprintf(
                    'SecureHold WP: Auto-release failed - %s',
                    $result->get_error_message()
                ));
            }
            return false;
        }

        // A hold is released only when Stripe says the PaymentIntent is canceled.
        if (!is_object($result) || !isset($result->status) || 'canceled' !== $result->status) {
            if (function_exists('securehold_log')) {
                securehold_log('Auto-release: Stripe did not confirm the cancellation', array(
                    'order_id' => $order_id,
                    'intent_id' => $intent_id,
                    'stripe_status' => (is_object($result) && isset($result->status)) ? (string) $result->status : 'unknown',
                ), 'error');
            }
            $order = wc_get_order($order_id);
            if ($order) {
                $order->add_order_note('SecureHold WP: Auto-release not confirmed by Stripe - the deposit was left as it was.');
            }
            return false;
        }

        // Success: update DB and the order projection through the single state helper.
        // When another caller already finalised this hold the transition does not
        // apply: no second note, no second email, no rewritten timestamp.
        $occurred_at = isset($result->canceled_at) ? (int) $result->canceled_at : null;
        if (!self::settle_auto_release_state($hold, 'released', __('Automatically released at its auto-release deadline.', 'securehold-security-deposit-holds'), $occurred_at)) {
            return true;
        }

        // Add order note
        $order = wc_get_order($order_id);
        if ($order) {
            $formatted_amount = wc_price($hold->amount, array('currency' => $hold->currency));
            $order->add_order_note(sprintf(
                'SecureHold WP: Security deposit of %s automatically released (auto-release deadline reached).',
                wp_strip_all_tags($formatted_amount)
            ));
        }

        // Notify the customer that their security deposit has been released.
        self::fire_email( 'securehold_deposit_released', $order_id, $hold );

        // Notify the admin that the hold was auto-released.
        self::fire_email( 'securehold_admin_hold_released', $order_id, $hold );

        if (function_exists('securehold_log')) {
            securehold_log('Auto-released hold', array(
                'order_id' => $order_id,
                'intent_id' => $intent_id,
                'amount' => $hold->amount
            ), 'info');
        }

        return true;
    }

    /**
     * Cron callback: execute a previously deferred hold for an order, or for
     * one specific Hold Group within it.
     *
     * Fired by the 'securehold_trigger_scheduled_hold' single cron event.
     *
     * @since 2.0.0
     * @since 1.4.0 (Multi-Hold engine, scheduling increment) Added $group_key.
     *              An event scheduled before this change carries only
     *              $order_id — accepted_args = 2 on the add_action() in the
     *              constructor means WordPress simply does not pass a second
     *              argument for those, and $group_key keeps its default.
     *
     * @param int         $order_id  WooCommerce order ID.
     * @param string|null $group_key Opaque Hold Group identifier, or null for the default group.
     * @return void
     */
    public function execute_force_hold($order_id, $group_key = null) {
        // An integration vetoed automatic creation (see the securehold_block_automatic_hold
        // filter): do not even flip the order to "executing".
        if ( self::is_automatic_creation_blocked( $order_id, $group_key ) ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Cron: deferred hold skipped (automatic hold creation blocked by an integration)', array( 'order_id' => $order_id, 'group_key' => $group_key, 'event_consumed' => true ), 'info' );
            }
            return;
        }

        // Failed / cancelled / refunded / trashed orders are already vetoed by
        // is_automatic_creation_blocked() above (3.5.4): the event is consumed and the
        // hold rows are left untouched, because 'failed' and 'trash' are recoverable.
        // The r18 QA build cancelled the placeholders here instead; that behaviour is
        // NOT carried over so that PRO's failed-order recovery keeps working.

        // Downgrade safety: a deferred hold scheduled by PRO must not run in FREE if PRO
        // automations are no longer active. Skip cleanly without touching the DB row or
        // calling Stripe, so it can be re-processed if PRO is re-enabled.
        $sh_saved_strategy = '';
        $sh_order          = wc_get_order( $order_id );

        // The order was permanently deleted: no hold can be created for it (the
        // creation path refuses it below). Say so, and do not write the row note
        // "creating hold now" or the 'executing' meta further down, which would
        // claim the opposite. The pending event is already consumed.
        if ( $sh_order ) {
            $sh_saved_strategy = $sh_order->get_meta( '_securehold_timing_strategy', true );
        } elseif ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Cron: deferred hold skipped (the order no longer exists)', array( 'order_id' => $order_id, 'group_key' => $group_key ), 'info' );
        }
        if ( ! $sh_saved_strategy ) {
            $sh_saved_strategy = get_post_meta( $order_id, '_securehold_timing_strategy', true );
        }
        if ( in_array( $sh_saved_strategy, array( 'delayed', 'scheduled', 'status' ), true )
            && ! securehold_pro_automations_enabled() ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log(
                    'execute_force_hold: PRO automations not active — skipping deferred hold.',
                    array( 'order_id' => $order_id, 'group_key' => $group_key, 'strategy' => $sh_saved_strategy ),
                    'warning'
                );
            }
            return;
        }

        if (function_exists('securehold_log')) {
            securehold_log('Cron: Executing scheduled hold', array('order_id' => $order_id, 'group_key' => $group_key), 'info');
        }

        // Update the scheduled placeholder to "executing" state — THIS group's
        // row, never an arbitrary one of the order.
        if (class_exists('SecureHold_DB')) {
            $existing = SecureHold_DB::get_hold_for_group($order_id, $group_key);
            if ($existing && $existing->status === 'scheduled' && $sh_order) {
                SecureHold_DB::update_hold($existing->id, array(
                    'notes' => __('Cron triggered — creating hold now...', 'securehold-security-deposit-holds'),
                ));
            }
        }

        // Update order meta
        $order = wc_get_order($order_id);
        if ($order) {
            $order->update_meta_data('_securehold_deposit_status', 'executing');
            $order->save();
        }

        $this->create_hold_for_order($order_id, true, $group_key);

        self::log_consumed_without_hold( $order_id, $group_key );
    }

    /**
     * After the cron callback ran: if the placeholder is still Scheduled with no
     * PaymentIntent, the (single-use) event is gone and no hold exists. The
     * creation path answers "true" for several benign skips (creation lock held,
     * already handled in this request, blocked by an integration), which made
     * this outcome invisible. Logging only: nothing is rescheduled or retried.
     *
     * @since 3.5.4
     *
     * @param int         $order_id
     * @param string|null $group_key
     * @return void
     */
    private static function log_consumed_without_hold( $order_id, $group_key ) {
        if ( ! class_exists( 'SecureHold_DB' ) || ! function_exists( 'securehold_log' ) ) {
            return;
        }
        $row = SecureHold_DB::get_hold_for_group( $order_id, $group_key );
        if ( ! $row || 'scheduled' !== $row->status ) {
            return;
        }
        $intent = isset( $row->intent_id ) ? (string) $row->intent_id : '';
        if ( 0 === strpos( $intent, 'pi_' ) || 0 === strpos( $intent, 'seti_' ) ) {
            return;
        }
        $order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
        securehold_log( 'Cron: the scheduled event ran but no hold was created — the event is consumed and the deposit is still Scheduled with no pending event', array(
            'order_id'     => $order_id,
            'group_key'    => $group_key,
            'order_status' => $order ? $order->get_status() : null,
            'next_event'   => (bool) self::find_scheduled_hold( $order_id, $group_key ),
        ), 'warning' );
    }

    /**
     * Args WordPress stores for a scheduled hold event, and the same args a
     * lookup or cancellation must pass back for wp_next_scheduled() /
     * wp_unschedule_event() to match it.
     *
     * WP-Cron identifies a single event by hook name AND its exact args
     * array — group_key = null yields array($order_id), byte-identical to
     * every event this scheduler has ever created, so a legacy lookup/cancel
     * still finds it. A non-null key extends the array rather than replacing
     * it, so two Hold Groups of the same order produce two distinct args
     * arrays and are never mistaken for one another.
     *
     * @since 1.4.0 (Multi-Hold engine, scheduling increment)
     *
     * @param int         $order_id
     * @param string|null $group_key
     * @return array
     */
    public static function scheduled_hold_args( $order_id, $group_key = null ) {
        $order_id = (int) $order_id;
        return ( $group_key === null ) ? array( $order_id ) : array( $order_id, $group_key );
    }

    /**
     * Timestamp of a specific scheduled hold event, or false if none exists.
     *
     * @since 1.4.0 (Multi-Hold engine, scheduling increment)
     *
     * @param int         $order_id
     * @param string|null $group_key
     * @return int|false
     */
    public static function find_scheduled_hold( $order_id, $group_key = null ) {
        return wp_next_scheduled( 'securehold_trigger_scheduled_hold', self::scheduled_hold_args( $order_id, $group_key ) );
    }

    /**
     * Schedule one hold event, guarded the same way every existing caller
     * already guards its own wp_schedule_single_event() call: only if no
     * event with these exact args is pending yet.
     *
     * Return contract (unchanged, callers depend on it): true once the
     * scheduling call has been made, false only when an event with these exact
     * args was already pending. It is NOT a success flag — a failed
     * wp_schedule_single_event() still returns true here. The real result is
     * recorded in the SecureHold log instead (observability only, no retry):
     *
     *   - "event scheduled"          wp_schedule_single_event() did not report a failure.
     *   - "event NOT scheduled"      it returned false or a WP_Error (a
     *                                pre_schedule_event veto, a failed write of
     *                                the cron option, an invalid timestamp).
     *   - "already pending"          the guard above skipped the call.
     *
     * The log deliberately does not re-read the cron option afterwards: an
     * event due now can legitimately be picked up and removed by a concurrent
     * cron request before any such check, so "missing afterwards" is not
     * evidence of a failure. Only the call's own result is.
     *
     * @since 1.4.0 (Multi-Hold engine, scheduling increment)
     *
     * @param int         $timestamp
     * @param int         $order_id
     * @param string|null $group_key
     * @return bool  True when the scheduling call was made, false when one already existed.
     */
    public static function schedule_hold_event( $timestamp, $order_id, $group_key = null ) {
        // Contract unchanged: true once the scheduling call was made (whatever
        // WordPress answered), false only when an event was already pending.
        // Callers that must know what WordPress really answered use
        // schedule_hold_event_checked().
        return 'already_pending' !== self::schedule_hold_event_checked( $timestamp, $order_id, $group_key );
    }

    /**
     * Same scheduling as schedule_hold_event(), but reports what happened.
     *
     * Performs exactly the same single wp_schedule_single_event() call (no
     * retry, no second attempt) and returns the outcome instead of folding
     * it into a boolean:
     *
     *   'scheduled'          WordPress accepted the event.
     *   'already_pending'    An event for this (order_id, group_key) exists; nothing was called.
     *   'duplicate_rejected' WordPress refused because an identical event is pending
     *                        within ten minutes of the requested time. An event exists.
     *   'failed'             WordPress returned false or a WP_Error: NO event was
     *                        persisted by this call.
     *
     * @since 3.5.4
     *
     * @param int         $timestamp
     * @param int         $order_id
     * @param string|null $group_key
     * @return string One of the outcomes above.
     */
    public static function schedule_hold_event_checked( $timestamp, $order_id, $group_key = null ) {
        if ( self::find_scheduled_hold( $order_id, $group_key ) ) {
            self::log_schedule_result( 'already_pending', $timestamp, $order_id, $group_key );
            return 'already_pending';
        }

        // $wp_error = true only changes how a failure is reported (WP_Error
        // instead of false) so its code and message can be logged; the
        // scheduling behavior itself is identical. Ignored by WordPress < 5.7.
        $result = wp_schedule_single_event( $timestamp, 'securehold_trigger_scheduled_hold', self::scheduled_hold_args( $order_id, $group_key ), true );

        // Only an explicit false or a WP_Error is a failure. WordPress < 5.1
        // returned nothing on success, so a non-false, non-error value is not one.
        $failed = ( false === $result ) || ( $result instanceof WP_Error );

        self::log_schedule_result( $failed ? 'failed' : 'scheduled', $timestamp, $order_id, $group_key, $result );

        if ( ! $failed ) {
            return 'scheduled';
        }

        return ( $result instanceof WP_Error && 'duplicate_event' === $result->get_error_code() ) ? 'duplicate_rejected' : 'failed';
    }

    /**
     * Make a scheduling failure visible on the order, and clear that signal
     * once the event is known to exist.
     *
     * Order meta and an order note only: no deposit state changes, no Stripe,
     * no scheduling. The meta (_securehold_schedule_failed, keyed by group)
     * records that WordPress refused the event, until one exists again.
     *
     * @since 3.5.4
     *
     * @param int|WC_Order $order     Order or order id.
     * @param string|null  $group_key Null for the default group.
     * @param string       $outcome   Result of schedule_hold_event_checked() / reschedule.
     * @param string       $origin    Short label of the calling path.
     * @return void
     */
    public static function note_schedule_outcome( $order, $group_key, $outcome, $origin ) {
        if ( ! function_exists( 'wc_get_order' ) ) {
            return;
        }
        $order = is_object( $order ) ? $order : wc_get_order( (int) $order );
        if ( ! $order ) {
            return;
        }

        $key   = ( null === $group_key || '' === (string) $group_key ) ? '_default' : (string) $group_key;
        $flags = $order->get_meta( '_securehold_schedule_failed', true );
        $flags = is_array( $flags ) ? $flags : array();

        if ( 'failed' !== $outcome ) {
            if ( isset( $flags[ $key ] ) && in_array( $outcome, array( 'scheduled', 'already_pending', 'duplicate_rejected' ), true ) ) {
                unset( $flags[ $key ] );
                if ( $flags ) {
                    $order->update_meta_data( '_securehold_schedule_failed', $flags );
                } else {
                    $order->delete_meta_data( '_securehold_schedule_failed' );
                }
                $order->save();
            }
            return;
        }

        // Repeated failures for the same group update the flag but do not pile up
        // order notes: the first note already says the deposit will not run on its own.
        $already       = isset( $flags[ $key ] );
        $flags[ $key ] = array(
            'at'     => time(),
            'origin' => (string) $origin,
            'count'  => $already ? (int) ( isset( $flags[ $key ]['count'] ) ? $flags[ $key ]['count'] : 1 ) + 1 : 1,
        );
        $order->update_meta_data( '_securehold_schedule_failed', $flags );
        if ( ! $already ) {
            $order->add_order_note( __( 'SecureHold WP: the scheduled security deposit could not be registered with WordPress cron. It will not run on its own. See the SecureHold logs.', 'securehold-security-deposit-holds' ) );
        }
        $order->save();
    }

    /**
     * Record the outcome of one schedule_hold_event() call. Logging only.
     *
     * @param string                $outcome   'scheduled' | 'failed' | 'already_pending'.
     * @param int                   $timestamp Requested run time.
     * @param int                   $order_id
     * @param string|null           $group_key
     * @param bool|WP_Error|null    $result    Raw wp_schedule_single_event() result (false or WP_Error when $outcome is 'failed').
     * @return void
     */
    private static function log_schedule_result( $outcome, $timestamp, $order_id, $group_key, $result = null, $operation = 'schedule' ) {
        if ( ! function_exists( 'securehold_log' ) ) {
            return;
        }

        $context = array(
            'order_id'  => $order_id,
            'group_key' => $group_key,
            'run_at'    => $timestamp,
            'outcome'   => $outcome,
        );

        // Only the non-default operation is named, so the existing
        // schedule_hold_event() log context stays exactly as it was.
        if ( 'schedule' !== $operation ) {
            $context['operation'] = $operation;
        }

        if ( 'already_pending' === $outcome ) {
            securehold_log( 'Scheduler: hold event already pending, not scheduled again', $context, 'debug' );
            return;
        }

        if ( 'scheduled' === $outcome ) {
            securehold_log( 'Scheduler: hold event scheduled', $context, 'debug' );
            return;
        }

        // WordPress refuses an event when an identical one (same hook and args)
        // is already pending within ten minutes of the requested time. That is
        // not a persistence failure: an event exists. Say so, but still warn,
        // because the requested time was not honoured.
        if ( $result instanceof WP_Error && 'duplicate_event' === $result->get_error_code() ) {
            $context['outcome']       = 'duplicate_rejected';
            $context['result']        = 'WP_Error';
            $context['error_code']    = $result->get_error_code();
            $context['error_message'] = $result->get_error_message();
            securehold_log( 'Scheduler: hold event not scheduled — WordPress reported an identical event already pending', $context, 'warning' );
            return;
        }

        // wp_schedule_single_event() returned false or a WP_Error: the event
        // was NOT scheduled, whatever schedule_hold_event() returns to its caller.
        $context['result'] = ( false === $result ) ? 'false' : 'WP_Error';
        if ( $result instanceof WP_Error ) {
            $context['error_code']    = $result->get_error_code();
            $context['error_message'] = $result->get_error_message();
        }
        securehold_log( 'Scheduler: hold event NOT scheduled — wp_schedule_single_event() reported a failure', $context, 'warning' );
    }

    /**
     * Cancel one specific scheduled hold event without touching any other
     * group's event on the same order.
     *
     * No Booking or grouping logic lives here — this only knows how to find
     * and remove the one WP-Cron event matching (order_id, group_key). A
     * caller (a future Booking Rescheduler, an admin action) decides when
     * cancelling is the right response to a reschedule or a cancellation.
     *
     * @since 1.4.0 (Multi-Hold engine, scheduling increment)
     *
     * @param int         $order_id
     * @param string|null $group_key Null targets the default group's own event.
     * @return bool  True when an event was found and removed, false if none existed.
     */
    public static function cancel_scheduled_hold( $order_id, $group_key = null ) {
        $args      = self::scheduled_hold_args( $order_id, $group_key );
        $timestamp = wp_next_scheduled( 'securehold_trigger_scheduled_hold', $args );

        if ( ! $timestamp ) {
            return false;
        }

        wp_unschedule_event( $timestamp, 'securehold_trigger_scheduled_hold', $args );

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Scheduler: cancelled scheduled hold', array(
                'order_id'  => $order_id,
                'group_key' => $group_key,
            ), 'info' );
        }

        return true;
    }

    /**
     * Move one specific scheduled hold event to a new time, leaving every
     * other group's event on the same order untouched.
     *
     * Implemented as cancel-then-reschedule rather than an in-place WP-Cron
     * update, because WordPress has no API to change a pending event's own
     * timestamp — only to remove one and add another.
     *
     * @since 1.4.0 (Multi-Hold engine, scheduling increment)
     *
     * @param int         $order_id
     * @param int         $new_timestamp
     * @param string|null $group_key
     * @return bool  True when the new event was persisted. False when WordPress refused it: the
     *               previous event is then restored if it was still in the future (@since 3.5.4).
     */
    public static function reschedule_hold( $order_id, $new_timestamp, $group_key = null ) {
        $args         = self::scheduled_hold_args( $order_id, $group_key );
        $previous_ts  = wp_next_scheduled( 'securehold_trigger_scheduled_hold', $args );
        $had_event    = self::cancel_scheduled_hold( $order_id, $group_key );

        // $wp_error = true changes how a failure is reported, never what
        // WordPress schedules.
        $result = wp_schedule_single_event( $new_timestamp, 'securehold_trigger_scheduled_hold', $args, true );

        if ( ( false === $result ) || ( $result instanceof WP_Error ) ) {
            self::log_schedule_result( 'failed', $new_timestamp, $order_id, $group_key, $result, 'reschedule' );

            // Put the previous event back so a refused reschedule does not
            // leave the hold with NO event. This restores the state that
            // existed a moment ago; it is not a retry of the new time. Only
            // a still-future event is restored: a due one would execute a
            // hold creation that nobody asked for at this moment.
            $restored = false;
            if ( $had_event && $previous_ts && (int) $previous_ts > time() ) {
                $restore = wp_schedule_single_event( (int) $previous_ts, 'securehold_trigger_scheduled_hold', $args, true );
                $restored = ! ( false === $restore || $restore instanceof WP_Error );
            }
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( $restored
                    ? 'Scheduler: reschedule refused — previous event restored'
                    : 'Scheduler: reschedule left the hold without a pending event', array(
                    'order_id'               => $order_id,
                    'group_key'              => $group_key,
                    'previous_event_removed' => (bool) $had_event,
                    'previous_event_restored' => $restored,
                ), 'warning' );
            }
            // A duplicate_event refusal means an identical event is pending: the hold has one.
            $is_duplicate = ( $result instanceof WP_Error ) && 'duplicate_event' === $result->get_error_code();
            if ( ! $restored && ! $is_duplicate ) {
                self::note_schedule_outcome( $order_id, $group_key, 'failed', 'reschedule' );
            }

            return false;
        }

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Scheduler: rescheduled hold', array(
                'order_id'   => $order_id,
                'group_key'  => $group_key,
                'new_run_at' => $new_timestamp,
            ), 'info' );
        }

        return true;
    }

    /**
     * True only while the admin's explicit "Create hold" button runs. Exempts
     * that deliberate human action from the automatic-creation veto.
     *
     * @since 3.5.4
     * @var bool
     */
    public static $manual_admin_creation = false;

    /**
     * An order is being permanently deleted (hook woocommerce_before_delete_order,
     * same signature in HPOS and legacy storage; it runs while the order still
     * exists). Its pending holds can never be created, so cancel them and remove
     * their cron events instead of leaving "Scheduled" rows that point nowhere.
     *
     * Only placeholders are touched: scheduled / pending / pending_manual /
     * failed rows that carry no real Stripe id (pi_ / seti_). Authorized,
     * Captured, Released and Cancelled rows are never changed, and nothing is
     * released automatically. No order note is written (the order is going
     * away). Trashing is not deleting: this is not hooked to the trash, so an
     * order restored from the trash keeps its pending deposit. Idempotent.
     *
     * @since 3.5.4
     *
     * @param int $order_id WooCommerce order ID.
     * @return void
     */
    public static function cancel_pending_holds_for_deleted_order( $order_id ) {
        $order_id = (int) $order_id;
        if ( $order_id <= 0 || ! class_exists( 'SecureHold_DB' ) ) {
            return;
        }

        $cancelled = 0;

        // The default group's event may exist before any row does.
        self::cancel_scheduled_hold( $order_id, null );

        foreach ( (array) SecureHold_DB::get_holds_for_order( $order_id ) as $hold ) {
            $group_key = isset( $hold->group_key ) && '' !== (string) $hold->group_key ? $hold->group_key : null;
            self::cancel_scheduled_hold( $order_id, $group_key );

            $intent     = (string) ( ! empty( $hold->intent_id ) ? $hold->intent_id : ( isset( $hold->stripe_payment_intent_id ) ? $hold->stripe_payment_intent_id : '' ) );
            $has_intent = 0 === strpos( $intent, 'pi_' ) || 0 === strpos( $intent, 'seti_' );
            if ( $has_intent || ! in_array( $hold->status, array( 'scheduled', 'pending', 'pending_manual', 'failed' ), true ) ) {
                continue;
            }

            SecureHold_DB::update_hold( $hold->id, array(
                'status' => 'cancelled',
                'notes'  => __( 'Cancelled: the WooCommerce order was permanently deleted before this hold was created.', 'securehold-security-deposit-holds' ),
            ) );
            $cancelled++;
        }

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Scheduler: order deleted in WooCommerce — pending holds cancelled', array(
                'order_id'  => $order_id,
                'cancelled' => $cancelled,
            ), 'info' );
        }
    }

    /**
     * True when the administrator's explicit "Create hold" click may bypass a status veto for
     * this order: the click flag is set AND the order's current status is one of $statuses.
     * A trashed order or a checkout draft is never in these lists, so it stays refused.
     *
     * @since 3.6.0
     * @param int      $order_id
     * @param string[] $statuses WooCommerce statuses (without the wc- prefix) the click may override.
     * @return bool
     */
    private static function manual_override_applies( $order_id, array $statuses ) {
        if ( ! self::$manual_admin_creation || ! function_exists( 'wc_get_order' ) ) {
            return false;
        }
        $order = wc_get_order( (int) $order_id );
        return is_object( $order ) && method_exists( $order, 'get_status' ) && in_array( (string) $order->get_status(), $statuses, true );
    }

    /**
     * Whether an integration forbids AUTOMATIC hold creation for this order
     * (filter securehold_block_automatic_hold). Always false during the admin's
     * explicit "Create hold" action.
     *
     * @since 3.5.4
     *
     * @param int         $order_id
     * @param string|null $group_key
     * @return bool
     */
    private static function is_automatic_creation_blocked( $order_id, $group_key = null ) {
        $blocking_status = self::order_status_blocks_creation( $order_id );

        // A trashed order is never charged, whoever asks: the admin's explicit
        // "Create hold" click is exempt from the cancelled / refunded / failed
        // veto (a human decides there), but not from this one. The order has to be
        // restored first. A deleted order cannot get a hold at all: the creation
        // path refuses it before any Stripe call.
        if ( 'trash' === $blocking_status ) {
            return true;
        }

        if ( self::$manual_admin_creation ) {
            return false;
        }

        if ( '' !== $blocking_status ) {
            return true;
        }

        return (bool) apply_filters( 'securehold_block_automatic_hold', false, (int) $order_id, $group_key );
    }

    /**
     * WooCommerce statuses under which no AUTOMATIC hold may be created. Read
     * live from the order, never persisted: 'failed' and 'trash' in particular
     * are recoverable (the customer can retry payment, the merchant can restore
     * the order), so the block lifts by itself if the order later reaches a
     * payable/paid status. Nothing is changed on the hold rows meanwhile.
     *
     * @since 3.5.4
     * @var string[]
     */
    const CREATION_BLOCKING_STATUSES = array( 'cancelled', 'refunded', 'failed', 'trash' );

    /**
     * @since 3.5.4
     *
     * @param int $order_id
     * @return bool
     */
    private static function order_status_blocks_creation( $order_id ) {
        if ( ! function_exists( 'wc_get_order' ) ) {
            return '';
        }

        $order = wc_get_order( (int) $order_id );

        // The blocking status itself ('' when nothing blocks), so the caller can
        // tell a trashed order from a cancelled one. Truthy exactly when blocked.
        return ( $order && in_array( $order->get_status(), self::CREATION_BLOCKING_STATUSES, true ) ) ? $order->get_status() : '';
    }

    /**
     * WooCommerce moved an order to cancelled or refunded (hooks
     * woocommerce_order_status_cancelled / _refunded): cancel every hold that
     * does not exist yet and remove its cron event. This is the path for
     * changes made in WooCommerce itself, which integrations such as WP Travel
     * Engine never announce.
     *
     * Only placeholders are touched (scheduled / pending / failed rows that
     * carry no PaymentIntent), the same set and the same 'cancelled' status the
     * admin's "Cancel Schedule" action uses. An Authorized
     * hold is never released here, Captured / Released / Cancelled rows and
     * pending_manual placeholders stay as they are. Idempotent: a second event
     * finds nothing left to cancel and writes no second note.
     *
     * Not hooked to 'failed': that status can recover. The live status veto
     * above already blocks creation while it lasts.
     *
     * @since 3.5.4
     *
     * @param int $order_id WooCommerce order ID.
     * @return void
     */
    public static function cancel_pending_holds_for_closed_order( $order_id ) {
        $order_id = (int) $order_id;
        $order    = $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;

        // The hook can be stale (status changed again in the same request).
        if ( ! $order || ! in_array( $order->get_status(), array( 'cancelled', 'refunded' ), true ) ) {
            return;
        }

        $status    = $order->get_status();
        $cancelled = 0;
        $holds     = class_exists( 'SecureHold_DB' ) ? SecureHold_DB::get_holds_for_order( $order_id ) : array();

        // The default group's event may exist before any row does.
        self::cancel_scheduled_hold( $order_id, null );

        foreach ( $holds as $hold ) {
            $group_key = isset( $hold->group_key ) && '' !== (string) $hold->group_key ? $hold->group_key : null;
            self::cancel_scheduled_hold( $order_id, $group_key );

            // Placeholder rows carry a synthetic intent_id ('scheduled_…', 'pending_…',
            // 'failed_…'); only a real Stripe object id means money is in play.
            $intent     = (string) ( ! empty( $hold->intent_id ) ? $hold->intent_id : ( isset( $hold->stripe_payment_intent_id ) ? $hold->stripe_payment_intent_id : '' ) );
            $has_intent = 0 === strpos( $intent, 'pi_' ) || 0 === strpos( $intent, 'seti_' );
            if ( $has_intent || ! in_array( $hold->status, array( 'scheduled', 'pending', 'failed' ), true ) ) {
                continue;
            }

            SecureHold_DB::update_hold( $hold->id, array(
                'status' => 'cancelled',
                'notes'  => 'refunded' === $status
                    ? __( 'Cancelled: the WooCommerce order was refunded before this hold was created.', 'securehold-security-deposit-holds' )
                    : __( 'Cancelled: the WooCommerce order was cancelled before this hold was created.', 'securehold-security-deposit-holds' ),
            ) );
            $cancelled++;
        }

        if ( $cancelled > 0 ) {
            $order->update_meta_data( '_securehold_deposit_status', 'cancelled' );
            $order->delete_meta_data( '_securehold_deposit_next_run' );
            $order->add_order_note( 'refunded' === $status
                ? __( 'SecureHold WP: the order was refunded — the pending security deposit was cancelled.', 'securehold-security-deposit-holds' )
                : __( 'SecureHold WP: the order was cancelled — the pending security deposit was cancelled.', 'securehold-security-deposit-holds' ) );
            $order->save();
        }

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Scheduler: order closed in WooCommerce — pending holds cancelled', array(
                'order_id'  => $order_id,
                'status'    => $status,
                'cancelled' => $cancelled,
            ), 'info' );
        }
    }

    /**
     * Main entry point for hold creation across all timing strategies.
     *
     * Idempotence wrapper. Every caller reaches hold creation through here:
     * WooCommerce status hooks, the order metabox, the manual AJAX button,
     * execute_force_hold() (cron), and the PRO retry tool. Two guards ensure a
     * single logical creation per order, whatever the entry point:
     *
     *   Level 1 — per-request static guard. Neutralises repeat calls inside one
     *   PHP request. This covers legacy (non-HPOS) order saves, where the
     *   metabox handler runs on both save_post_shop_order and
     *   woocommerce_process_shop_order_meta, and re-entrancy through
     *   woocommerce_order_status_changed fired by $order->save() below.
     *
     *   Level 2 — cross-request lock. Covers genuine concurrency that a static
     *   variable cannot see: parallel AJAX requests, cron overlapping with an
     *   admin action, or several PHP workers on the same order.
     *
     * Both guards return true — the convention already used by the "skipped"
     * paths in run_hold_creation() — meaning "nothing to do, handled elsewhere".
     * They never mask a genuine failure: the lock is released on every exit
     * path, so a deliberate retry after a real Stripe error still works
     * immediately.
     *
     * @since 1.0.0
     * @since 3.4.4 Added the two idempotence guards.
     *
     * @param int         $order_id        WooCommerce order ID.
     * @param bool        $force_execution Skip the deduplication guard and re-execute immediately.
     *                                     Used by execute_force_hold() when a cron-deferred hold fires.
     * @param string|null $group_key       Opaque Hold Group identifier. Null (the default) is the
     *                                     implicit default group — every existing caller passes
     *                                     nothing, so this is dormant until a caller opts in.
     * @return bool|WP_Error|void  True when skipped or already handled, WP_Error on
     *                             Stripe failure, void otherwise.
     */
    public function create_hold_for_order($order_id, $force_execution = false, $group_key = null) {

        $order_id = (int) $order_id;
        if ( $order_id <= 0 ) {
            return false;
        }

        // ── Fully refunded: never eligible for an automatic hold ──
        // Runs before every other path (WooCommerce hooks, grouping policies,
        // cron, retries, forced runs): the Refunded status change itself
        // re-fires the creation hooks, and a refund can leave the grouping
        // policy with no group at all, which would otherwise fall through to
        // an order-wide default hold on the customer's card.
        if ( self::is_ineligible_after_refund( $order_id, $group_key ) && ! self::manual_override_applies( $order_id, array( 'refunded' ) ) ) {
            return true;
        }

        // ── Failed / cancelled / trashed order: never eligible ──
        // The status change to "failed" itself re-fires these creation hooks,
        // and the gateway may already have stored the declined card's pm_.
        // Covers every strategy (PRO ones are reached through this method too)
        // and the cron / forced paths.
        // The administrator's explicit "Create hold" click (self::$manual_admin_creation) is a human
        // decision and keeps the 3.5.4 contract: allowed on a failed or cancelled order, never on a
        // trashed one or a checkout draft. Every automatic route stays blocked.
        if ( class_exists( 'Securehold_Payable_Order_Guard' ) && Securehold_Payable_Order_Guard::order_is_non_payable( $order_id )
            && ! self::manual_override_applies( $order_id, array( 'failed', 'cancelled' ) ) ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: Skipped (order cannot be paid)', array( 'order_id' => $order_id, 'group_key' => $group_key ), 'info' );
            }
            return true;
        }

        // ── Booking Integrations extension point ──
        // Scoped to group_key === null (the DEFAULT group) only: it never
        // affects a call that already targets a specific group (a booking's
        // own Hold Group, force_execution retries, etc.). An external
        // grouping policy that already decided this order's real Hold
        // Groups — and already called create_hold_for_order() once per
        // group with its own group_key — uses this filter to say so, so the
        // default single-hold creation the WooCommerce hooks would
        // otherwise still trigger for this order does not ALSO run and add
        // an unwanted extra hold on top of the booking-specific ones.
        // Default false: no callback registered means zero behaviour change
        // for every commande and every existing installation.
        if ( $group_key === null && apply_filters( 'securehold_skip_default_hold_group', false, $order_id ) ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: Skipped (default group handled by an external grouping policy)', array(
                    'order_id' => $order_id,
                ), 'debug' );
            }
            return true;
        }

        // ── Automatic-creation veto ──
        // An integration that knows the booking behind this order no longer
        // exists (e.g. cancelled in a booking plugin) can forbid AUTOMATIC hold
        // creation here, even when no hold row exists yet to mark as cancelled.
        // One entry point, so it covers every automatic route at once: the
        // WooCommerce status hooks (Immediate / By Status), the missing-data
        // retries (fast and WP-Cron), and the Scheduled / Delayed cron events.
        // The admin's explicit "Create hold" button sets $manual_admin_creation
        // and is a deliberate human decision, so it is not vetoed. Default
        // false: no callback registered means zero behaviour change.
        if ( self::is_automatic_creation_blocked( $order_id, $group_key ) ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: Skipped (automatic hold creation blocked by an integration)', array(
                    'order_id'  => $order_id,
                    'group_key' => $group_key,
                    'force'     => $force_execution,
                ), 'info' );
            }
            return true;
        }

        // ── Level 1: per-request guard ──
        // Keyed by (order_id, group_key) rather than order_id alone, so a
        // legitimate second call for a DIFFERENT group of the same order is
        // never mistaken for re-entrancy on the first. group_key = null keeps
        // the exact legacy key ("{order_id}|"), so a Single-Hold-per-Order
        // commande behaves identically to before this change.
        static $in_flight = array();
        $in_flight_key = $order_id . '|' . ( $group_key !== null ? (string) $group_key : '' );

        if ( array_key_exists( $in_flight_key, $in_flight ) ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: Skipped (already handled in this request)', array(
                    'order_id'  => $order_id,
                    'group_key' => $group_key,
                    'force'     => $force_execution,
                ), 'debug' );
            }
            return true;
        }

        // ── Level 2: cross-request lock ──
        $lock_token = self::acquire_hold_lock( $order_id, $group_key );

        if ( $lock_token === false ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: Skipped (hold creation already in progress)', array(
                    'order_id'  => $order_id,
                    'group_key' => $group_key,
                    'force'     => $force_execution,
                ), 'warning' );
            }
            return true;
        }

        // The first veto ran before the lock. An order can be trashed or cancelled
        // in the meantime (cron against an admin action), so ask again now that no
        // other creation can run, and before Stripe. The latch is not set yet, so
        // only the lock needs releasing.
        if ( self::is_automatic_creation_blocked( $order_id, $group_key ) ) {
            self::release_hold_lock( $order_id, $lock_token, $group_key );
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: Skipped (automatic hold creation blocked, rechecked under the lock)', array(
                    'order_id'  => $order_id,
                    'group_key' => $group_key,
                ), 'info' );
            }
            return true;
        }

        $in_flight[ $in_flight_key ] = true;

        try {
            $result = $this->run_hold_creation( $order_id, $force_execution, $group_key );

            // Blocks moves a draft order to pending before it calls Stripe, so
            // the first attempt runs with no PaymentIntent and no
            // PaymentMethod and fails for want of data that arrives moments
            // later. Measured on staging: the premature call ran 4.7 seconds
            // before three further hooks fired in the same request, all with
            // both values present, and all three were turned away by this
            // guard. Holding it while the run is in flight is right; holding
            // it after that failure is what left the deposit uncreated.
            //
            // Only this one error code is transient. Anything else — a Stripe
            // refusal, a gate decision — is an answer, and keeps the latch.
            if ( is_wp_error( $result ) && $result->get_error_code() === 'missing_stripe_data' ) {
                unset( $in_flight[ $in_flight_key ] );
            }

            return $result;
        } finally {
            // Released on success, on WP_Error and on any uncaught throwable, so
            // a legitimate retry is never blocked by a leftover lock. Conditional
            // on our own token: a run whose lock expired and was reclaimed must
            // not delete the new holder's row on its way out.
            self::release_hold_lock( $order_id, $lock_token, $group_key );
        }
    }

    /**
     * True (and logged) when the order, or the order line this Hold Group
     * belongs to, is fully refunded. Existing holds are never touched here:
     * releasing them is the quantity reconciler's job.
     *
     * @since 3.5.2
     * @param int         $order_id
     * @param string|null $group_key
     * @return bool
     */
    private static function is_ineligible_after_refund( $order_id, $group_key ) {
        if ( ! function_exists( 'wc_get_order' ) ) {
            return false;
        }
        if ( ! class_exists( 'Securehold_Deposit_Computation_Service' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/services/class-securehold-wp-computation-service.php';
        }
        if ( ! class_exists( 'Securehold_Deposit_Computation_Service' )
            || ! method_exists( 'Securehold_Deposit_Computation_Service', 'order_is_fully_refunded' ) ) {
            return false;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return false;
        }

        $reason = '';
        if ( Securehold_Deposit_Computation_Service::order_is_fully_refunded( $order ) ) {
            $reason = 'order fully refunded';
        } elseif ( null !== $group_key ) {
            $item_id = 0;
            if ( preg_match( '/^wc:item:(\\d+)$/', (string) $group_key, $m ) ) {
                $item_id = (int) $m[1];
            } elseif ( class_exists( 'SecureHold_DB' ) ) {
                $hold = SecureHold_DB::get_hold_for_group( $order_id, $group_key );
                if ( $hold && ! empty( $hold->metadata ) ) {
                    $meta = is_array( $hold->metadata ) ? $hold->metadata : json_decode( (string) $hold->metadata, true );
                    $item_id = ( is_array( $meta ) && ! empty( $meta['order_item_id'] ) ) ? (int) $meta['order_item_id'] : 0;
                }
            }
            if ( $item_id && Securehold_Deposit_Computation_Service::item_is_fully_refunded( $order, $item_id ) ) {
                $reason = 'order item fully refunded';
            }
        }

        if ( '' === $reason ) {
            return false;
        }
        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Scheduler: Skipped (' . $reason . ')', array(
                'order_id'  => $order_id,
                'group_key' => $group_key,
            ), 'info' );
        }
        return true;
    }

    /**
     * Acquire the cross-request hold-creation lock for an order.
     *
     * Mutual exclusion rests on a single INSERT IGNORE: MySQL either creates the
     * row or it does not, and the affected-row count says which happened. No
     * read precedes it, so no two callers can both conclude the row was absent.
     *
     * This replaces an add_option() based acquisition. That worked while
     * WordPress compiled add_option() to an INSERT ... ON DUPLICATE KEY UPDATE
     * whose UPDATE was a no-op, making a collision report zero affected rows.
     * WordPress 7.1 writes option_value and autoload in that UPDATE, so a
     * collision now reports rows changed and add_option() returns true — leaving
     * only its cache-backed get_option() pre-check, which is not atomic and which
     * two concurrent callers can both pass.
     *
     * The stored value is an ownership token and an expiry, nothing else: no
     * order data, no credential.
     *
     * @since 3.4.4
     *
     * @param int $order_id WooCommerce order ID.
     * @return string|false Owner token when acquired, false when another process holds it.
     */
    private static function acquire_lock( $lock_key ) {
        global $wpdb;

        $token    = self::new_lock_token();
        $value    = $token . '|' . ( time() + self::HOLD_LOCK_TTL );

        // INSERT IGNORE: one row created, or none. Never an overwrite.
        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')",
                $lock_key,
                $value
            )
        );

        // Direct SQL bypasses the options cache, so a later get_option() for this
        // name would otherwise answer from a stale 'notoptions' entry.
        self::forget_lock_cache( $lock_key );

        if ( $inserted ) {
            return $token;
        }

        // A row exists. Take it over only if it has expired, and only by swapping
        // the exact value we just read: if another process got there first, its
        // write changed the value and this UPDATE matches nothing.
        $current = $wpdb->get_var(
            $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s LIMIT 1", $lock_key )
        );

        if ( $current === null ) {
            // Released between the INSERT and this read. Leave it to the next
            // attempt rather than looping.
            return false;
        }

        $expires_at = self::lock_expiry( $current );

        if ( $expires_at > time() ) {
            return false;
        }

        $swapped = $wpdb->query(
            $wpdb->prepare(
                "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s",
                $value,
                $lock_key,
                $current
            )
        );

        self::forget_lock_cache( $lock_key );

        if ( ! $swapped ) {
            // Someone else reclaimed it first.
            return false;
        }

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Scheduler: Reclaimed stale hold lock', array(
                'order_id'   => $order_id,
                'expired_at' => $expires_at,
                'ttl'        => self::HOLD_LOCK_TTL,
            ), 'warning' );
        }

        return $token;
    }

    /**
     * Release the lock, but only if we still own it.
     *
     * The delete is conditional on the exact token written at acquisition. A
     * process whose lock expired and was reclaimed by someone else must not be
     * able to delete the new owner's row on its way out — which an unconditional
     * delete would do, handing a third process a lock the second still believes
     * it holds.
     *
     * @since 3.4.4
     *
     * @param int         $order_id WooCommerce order ID.
     * @param string|null $token    Token returned by acquire_hold_lock().
     * @return void
     */
    private static function release_lock( $lock_key, $token = null ) {
        global $wpdb;

        if ( empty( $token ) ) {
            return;
        }

        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` LIKE %s",
                $lock_key,
                $wpdb->esc_like( $token . '|' ) . '%'
            )
        );

        self::forget_lock_cache( $lock_key );
    }

    /**
     * Random ownership token. Not a secret — it identifies a holder, and never
     * carries order or credential data.
     *
     * @since 3.4.4
     * @return string
     */
    private static function new_lock_token() {
        if ( function_exists( 'wp_generate_uuid4' ) ) {
            return wp_generate_uuid4();
        }

        return uniqid( 'sh', true );
    }

    /**
     * Expiry timestamp encoded in a stored lock value.
     *
     * Values written before this format existed carry a bare timestamp; those are
     * read as an acquisition time so they still expire rather than blocking an
     * order forever.
     *
     * @since 3.4.4
     *
     * @param string $value Stored option value.
     * @return int Unix timestamp.
     */
    private static function lock_expiry( $value ) {
        $value = (string) $value;

        if ( strpos( $value, '|' ) !== false ) {
            $parts = explode( '|', $value, 2 );
            return (int) $parts[1];
        }

        return (int) $value + self::HOLD_LOCK_TTL;
    }

    /**
     * Drop the options-cache entries for a lock written through direct SQL.
     *
     * @since 3.4.4
     *
     * @param string $lock_key Option name.
     * @return void
     */
    private static function forget_lock_cache( $lock_key ) {
        if ( function_exists( 'wp_cache_delete' ) ) {
            wp_cache_delete( $lock_key, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
        }
    }

    /**
     * Option name backing the hold-creation lock for an order, or for one
     * specific Hold Group within it.
     *
     * $group_key = null (every caller before the Multi-Hold engine, and every
     * Single-Hold-per-Order commande after it) returns the exact legacy key,
     * so nothing already relying on that string changes. A non-null key is
     * hashed rather than concatenated raw: group_key is an opaque value a
     * future grouping policy controls, not text this class should trust to be
     * short or option-name-safe, and a fixed-length suffix rules out two
     * different keys ever colliding by producing the same option name.
     *
     * @since 3.4.4
     * @since 1.4.0 (Multi-Hold engine, locking increment) Added $group_key.
     *
     * @param int         $order_id  WooCommerce order ID.
     * @param string|null $group_key Opaque Hold Group identifier, or null for the default group.
     * @return string
     */
    private static function hold_lock_key( $order_id, $group_key = null ) {
        $order_id = (int) $order_id;

        if ( $group_key === null || $group_key === '' ) {
            return 'securehold_hold_lock_' . $order_id;
        }

        return 'securehold_hold_lock_' . $order_id . '_' . substr( md5( (string) $group_key ), 0, 12 );
    }

    /**
     * Key for the lock covering the terminal operations (capture, release) on
     * one hold.
     *
     * Deliberately distinct from the creation lock: a deposit still being
     * created must not block a capture, and the two belong to different phases
     * of the deposit's life.
     *
     * $hold_id = null keeps the exact legacy, order-wide key — every caller
     * before the Multi-Hold engine, and every Single-Hold-per-Order commande
     * after it. A non-null id scopes the lock to that one hold: capturing
     * Hold A and releasing Hold B are independent operations on independent
     * Stripe objects and must not contend for the same lock. Capture and
     * release of the SAME hold still share one key, so those two continue to
     * contend for it instead of both reaching Stripe — the id is a more
     * stable identity than group_key here because capture/release already
     * address a specific row by its own id, never by group_key.
     *
     * @since 3.4.4
     * @since 1.4.0 (Multi-Hold engine, locking increment) Added $hold_id.
     *
     * @param int      $order_id
     * @param int|null $hold_id  Primary key of the targeted hold row, or null for the legacy key.
     * @return string
     */
    private static function terminal_lock_key( $order_id, $hold_id = null ) {
        $order_id = (int) $order_id;

        if ( empty( $hold_id ) ) {
            return 'securehold_terminal_lock_' . $order_id;
        }

        return 'securehold_terminal_lock_' . $order_id . '_' . (int) $hold_id;
    }

    /**
     * Acquire the creation lock. Thin wrapper over the shared primitive.
     *
     * @param int         $order_id
     * @param string|null $group_key Opaque Hold Group identifier, or null for the default group.
     * @return string|false Owner token, or false when someone else holds it.
     */
    public static function acquire_hold_lock( $order_id, $group_key = null ) {
        return self::acquire_lock( self::hold_lock_key( $order_id, $group_key ) );
    }

    /**
     * @param int         $order_id
     * @param string|null $token     Token returned by acquire_hold_lock().
     * @param string|null $group_key Must match the value passed to acquire_hold_lock().
     * @return void
     */
    public static function release_hold_lock( $order_id, $token = null, $group_key = null ) {
        self::release_lock( self::hold_lock_key( $order_id, $group_key ), $token );
    }

    /**
     * Lock serialising a manual "Recreate Hold" for one Hold Group.
     *
     * Deliberately NOT the creation lock: the creation pipeline this action
     * calls (create_hold_for_order()) takes that one itself, so holding it here
     * would make the pipeline skip. This one covers the whole check-insert-
     * create sequence; the creation lock still covers the pipeline run.
     *
     * @param int         $order_id
     * @param string|null $group_key
     * @return string|false Owner token, or false when someone else holds it.
     */
    public static function acquire_recreation_lock( $order_id, $group_key = null ) {
        return self::acquire_lock( 'securehold_recreate_lock_' . (int) $order_id . '_' . substr( md5( (string) $group_key ), 0, 12 ) );
    }

    /**
     * @param int         $order_id
     * @param string|null $token
     * @param string|null $group_key Must match acquire_recreation_lock().
     * @return void
     */
    public static function release_recreation_lock( $order_id, $token = null, $group_key = null ) {
        self::release_lock( 'securehold_recreate_lock_' . (int) $order_id . '_' . substr( md5( (string) $group_key ), 0, 12 ), $token );
    }

    /**
     * Acquire the lock guarding capture and release.
     *
     * Staging showed two simultaneous captures both reaching Stripe, with only
     * Stripe's own refusal preventing a double charge. The protection worked
     * but was borrowed, not designed. This is the same atomic mechanism the
     * creation path has used since the lock was made atomic — one
     * implementation, several keys.
     *
     * @param int      $order_id
     * @param int|null $hold_id  Primary key of the targeted hold row, or null for the legacy key.
     * @return string|false
     */
    public static function acquire_terminal_lock( $order_id, $hold_id = null ) {
        return self::acquire_lock( self::terminal_lock_key( $order_id, $hold_id ) );
    }

    /**
     * @param int         $order_id
     * @param string|null $token   Token returned by acquire_terminal_lock().
     * @param int|null    $hold_id Must match the value passed to acquire_terminal_lock().
     * @return void
     */
    public static function release_terminal_lock( $order_id, $token = null, $hold_id = null ) {
        self::release_lock( self::terminal_lock_key( $order_id, $hold_id ), $token );
    }

    /**
     * Record that a deposit was due and could not be created.
     *
     * Staging showed an order charged in full with no deposit and nothing on
     * the order to say so — the only trace was one row in the log table, which
     * nobody reads until a customer complains. This marker is what the support
     * bundle and the admin notice read.
     *
     * Deliberately written even for the transient failure Blocks produces on
     * every order: the retry a moment later deletes it again, and an order that
     * never reaches that retry is exactly the one worth surfacing.
     *
     * @param WC_Order $order  Order the deposit was due on.
     * @param string   $code   Machine-readable reason.
     * @param string   $detail Human-readable detail. Never a Stripe payload.
     * @return void
     */
    private static function record_hold_failure( $order, $code, $detail ) {
        if ( ! $order || ! method_exists( $order, 'update_meta_data' ) ) {
            return;
        }

        $order->update_meta_data( '_securehold_hold_failed', array(
            // Unique per call, regardless of how many failures land in the
            // same second with the same code/detail (Multi-Hold, or a fast
            // retry re-failing moments later) — this is what the admin
            // notice's Dismiss identifies a specific occurrence by, rather
            // than 'at'/'code'/'detail', none of which are guaranteed
            // distinct between two genuinely separate failures.
            'failure_id' => wp_generate_uuid4(),
            'code'       => $code,
            'detail'     => $detail,
            'at'         => current_time( 'mysql' ),
        ) );
        $order->save();
    }

    /**
     * Public entry to record a hold failure raised outside this class (e.g. a
     * free order with no payment method), in the exact shape the admin notice
     * and its Dismiss action read.
     *
     * @since 3.5.2
     * @param WC_Order $order
     * @param string   $code
     * @param string   $detail
     * @return void
     */
    public static function record_external_hold_failure( $order, $code, $detail ) {
        self::record_hold_failure( $order, $code, $detail );
    }

    /**
     * Bounded, group-aware fallback retry after 'missing_stripe_data'.
     *
     * The only reason a hold retries at all today is an incidental later
     * re-fire of one of the four WooCommerce hooks this class listens on —
     * fine when it happens, but nothing guarantees it does (see the constant
     * docblock for the real order this was found on). This closes that gap
     * with the smallest possible primitive: the exact WP-Cron event and
     * callback already built for the 'scheduled' timing strategy
     * (schedule_hold_event() / execute_force_hold(), reached through the
     * unchanged 'securehold_trigger_scheduled_hold' hook), never a new queue.
     *
     * Keyed by (order_id, group_key), never by order_id alone, so a
     * commande's other Hold Groups are neither delayed nor duplicated by one
     * group's retry — each group gets its own bounded attempt count and its
     * own cron event, exactly like every other Multi-Hold primitive.
     *
     * Deliberately narrow: only 'missing_stripe_data' schedules a retry. A
     * genuine Stripe refusal (record_hold_failure( ..., 'stripe_error', ... ))
     * is an answer, not a transient gap, and must keep going through the
     * existing failed-deposit surfacing instead.
     *
     * @since 3.4.6
     *
     * @param WC_Order    $order
     * @param int         $order_id
     * @param string|null $group_key
     * @return void
     */
    private static function maybe_schedule_missing_stripe_data_retry( $order, $order_id, $group_key ) {
        if ( ! class_exists( 'SecureHold_DB' ) ) {
            return;
        }

        // A hold already reaching a terminal state must never be retried into
        // existence again — the same guard run_hold_creation() itself opens
        // with, checked here too because this path can be reached from a
        // retry that raced a manual admin action.
        $existing = SecureHold_DB::get_hold_for_group( $order_id, $group_key );
        if ( $existing && in_array( $existing->status, array( 'authorized', 'captured', 'released', 'cancelled' ), true ) ) {
            return;
        }

        $dedup_key = $group_key !== null ? (string) $group_key : '';

        $retries = $order->get_meta( '_securehold_missing_data_retries', true );
        if ( ! is_array( $retries ) ) {
            $retries = array();
        }
        $attempt = isset( $retries[ $dedup_key ] ) ? (int) $retries[ $dedup_key ] : 0;

        if ( $attempt >= self::MISSING_STRIPE_DATA_MAX_RETRIES ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: missing_stripe_data — max fallback retries reached, no further automatic attempt', array(
                    'order_id'  => $order_id,
                    'group_key' => $group_key,
                    'attempts'  => $attempt,
                ), 'warning' );
            }
            return;
        }

        $retries[ $dedup_key ] = $attempt + 1;
        $order->update_meta_data( '_securehold_missing_data_retries', $retries );
        $order->save();

        $scheduled = self::schedule_hold_event( time() + self::MISSING_STRIPE_DATA_RETRY_DELAY, $order_id, $group_key );

        if ( function_exists( 'securehold_log' ) ) {
            securehold_log( 'Scheduler: missing_stripe_data — fallback retry scheduled', array(
                'order_id'   => $order_id,
                'group_key'  => $group_key,
                'attempt'    => $attempt + 1,
                'max'        => self::MISSING_STRIPE_DATA_MAX_RETRIES,
                'delay'      => self::MISSING_STRIPE_DATA_RETRY_DELAY,
                // false only means an event for this exact (order_id, group_key)
                // was already pending — never an error. A natural hook re-fire
                // or a prior retry may have gotten there first.
                'newly_scheduled' => $scheduled,
            ), 'info' );
        }
    }

    /**
     * Fast-path retry: re-attempt a 'missing_stripe_data' hold the moment
     * WooCommerce Stripe finishes persisting the data that was missing,
     * instead of waiting for the next WP-Cron tick of the scheduled
     * fallback above.
     *
     * Fired on 'wc_gateway_stripe_process_response', which the WooCommerce
     * Stripe gateway calls (since v3.1.9, 2017) at the end of
     * process_response() — after it has stored the payment method / charge
     * data on the order — from every path that resolves a charge or intent:
     * classic checkout, the redirect/3DS confirm controller, every webhook
     * branch, and the Blocks/UPE gateway (saved cards, subscriptions,
     * pre-orders included). A SetupIntent-only flow with no charge never
     * reaches process_response(), but that path is already covered by the
     * existing 'woocommerce_payment_complete' hook.
     *
     * Purely additive: this never replaces the WP-Cron fallback scheduled by
     * maybe_schedule_missing_stripe_data_retry(), never touches its retry
     * counter (that quota belongs to the scheduled fallback only — a fast
     * retry that itself fails still goes through run_hold_creation() and
     * increments it exactly as before), and never re-derives which Hold
     * Groups need retrying: it simply reads the same
     * '_securehold_missing_data_retries' map the scheduled retry already
     * maintains (cleared per-group on success by run_hold_creation()), so a
     * group with no pending missing_stripe_data entry costs nothing here.
     *
     * Duplicate-PaymentIntent safety comes entirely from primitives that
     * already exist: create_hold_for_order()'s cross-request lock and
     * per-request guard, plus run_hold_creation()'s own terminal-status
     * check for this exact group_key — both run unchanged, so this fast
     * path racing the WP-Cron retry (or firing twice itself) can never
     * result in two calls reaching Stripe for the same group.
     *
     * @since 3.5.0
     *
     * @param object   $response Stripe charge/intent response object (unused —
     *                            only the order's own persisted state matters here).
     * @param WC_Order $order
     * @return void
     */
    public function maybe_fast_retry_missing_stripe_data( $response, $order ) {
        if ( ! $order || ! is_object( $order ) || ! method_exists( $order, 'get_payment_method' ) ) {
            return;
        }

        if ( strpos( $order->get_payment_method(), 'stripe' ) === false ) {
            return;
        }

        $retries = $order->get_meta( '_securehold_missing_data_retries', true );
        if ( ! is_array( $retries ) || empty( $retries ) ) {
            return;
        }

        $order_id = $order->get_id();

        foreach ( array_keys( $retries ) as $dedup_key ) {
            $group_key = ( '' === $dedup_key ) ? null : $dedup_key;

            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: missing_stripe_data, fast-path retry triggered by wc_gateway_stripe_process_response', array(
                    'order_id'  => $order_id,
                    'group_key' => $group_key,
                ), 'info' );
            }

            $this->create_hold_for_order( $order_id, true, $group_key );
        }
    }

    /**
     * Actual hold creation. Reached only through create_hold_for_order(),
     * which owns the idempotence guards.
     *
     * @since 3.4.4 Extracted unchanged from create_hold_for_order().
     *
     * @param int         $order_id        WooCommerce order ID.
     * @param bool        $force_execution Skip the 60-second deduplication guard.
     * @param string|null $group_key       Opaque Hold Group identifier, or null for the
     *                                     default group. Every existing call site passes
     *                                     nothing, so this is dormant until a caller (a
     *                                     future grouping policy) opts a commande in.
     * @return bool|WP_Error|void
     */
    private function run_hold_creation($order_id, $force_execution = false, $group_key = null) {

        $order = wc_get_order($order_id);
        if (!$order) return false;

        // Last gate before anything is resolved or sent to Stripe: this is the
        // order object the hold would be built from, read under the lock. A
        // trashed order is refused for every caller, the manual override included.
        if ( 'trash' === $order->get_status() ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: Skipped (the order is in the trash)', array( 'order_id' => $order_id, 'group_key' => $group_key ), 'info' );
            }
            return true;
        }

        // ── Entry point log ──
        if (function_exists('securehold_log')) {
            securehold_log('Scheduler: create_hold_for_order CALLED', array(
                'order_id'        => $order_id,
                'force_execution' => $force_execution,
                'order_status'    => $order->get_status(),
                'payment_method'  => $order->get_payment_method(),
            ), 'debug');
        }

        if (!$force_execution) {
            // Keyed by group_key (empty string for the default/legacy group),
            // never by order_id alone: a commande with more than one Hold
            // Group must let each group occupy its OWN 60-second window. A
            // single order-wide timestamp meant the first group to reach the
            // Stripe call anywhere in the same request stamped the order for
            // every other group too, so the second group's legitimate retry
            // was turned away by a window that was never its own — the exact
            // cause of order #68 losing Booking A's hold while Booking B's
            // succeeded. Reading a legacy bare timestamp (pre-fix) as the
            // default group's own entry keeps existing installs unaffected.
            $attempt_stamps = $order->get_meta('_securehold_attempt_made', true);
            if (!is_array($attempt_stamps)) {
                $attempt_stamps = empty($attempt_stamps) ? array() : array('' => $attempt_stamps);
            }
            $dedup_key = $group_key !== null ? (string) $group_key : '';
            $attempt_timestamp = isset($attempt_stamps[$dedup_key]) ? $attempt_stamps[$dedup_key] : null;

            if (!empty($attempt_timestamp) && (time() - (int)$attempt_timestamp) < 60) {
                if (function_exists('securehold_log')) {
                    securehold_log('Scheduler: Skipped (dedup < 60s)', array('order_id' => $order_id, 'group_key' => $group_key), 'debug');
                }
                return true;
            }

            // The stamp itself is written much further down, just before the
            // hold PaymentIntent is created. It used to be written here, before
            // anything had been resolved, which meant a run that never reached
            // Stripe still burned the window: on Blocks the premature attempt
            // stamped the order and the retry four seconds later was turned
            // away by this very check. This guard exists to stop us hammering
            // Stripe, and an attempt that never reached Stripe has nothing to
            // throttle.
        }

        if (class_exists('SecureHold_DB')) {
            // Targets THIS group's own row, never "a" row of the order: on a
            // commande with more than one Hold Group, Group B being final
            // must not be read as Group A already being done, or vice versa.
            $existing = SecureHold_DB::get_hold_for_group($order_id, $group_key);
            // 'cancelled' is a deliberate admin action, not a transient failure —
            // unlike 'failed' (which a later WC hook re-fire is meant to retry),
            // an explicit cancellation must not be silently overridden by an
            // incidental status-change hook creating a hold anyway.
            if ($existing && in_array($existing->status, array('authorized', 'captured', 'released', 'cancelled'))) {
                if (function_exists('securehold_log')) {
                    securehold_log('Scheduler: Skipped (deposit already final)', array(
                        'order_id'  => $order_id,
                        'group_key' => $group_key,
                        'status'    => $existing->status,
                    ), 'debug');
                }
                return true;
            }
            // 'scheduled', 'pending_manual', 'pending', 'failed' entries are non-final — continue
        }

        // A free order with no reusable Stripe payment method: when a deposit above
        // zero really applies it is flagged "required but not secured" (once) and
        // nothing is created, scheduled or retried — a retry cannot conjure a card.
        // A free order with no deposit (or a deposit that resolves to 0) is untouched.
        if ( class_exists( 'Securehold_Payment_Method_Requirement' )
            && Securehold_Payment_Method_Requirement::order_lacks_payment_method( $order ) ) {
            if ( $force_execution ) {
                // Cron / admin re-run: the flag was raised when the order was processed;
                // a forced run never judges whether a deposit applies, and never retries.
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Scheduler: Skipped (free order without a Stripe payment method)', array( 'order_id' => $order_id, 'group_key' => $group_key ), 'info' );
                }
                return false;
            }
            if ( ! Securehold_Payment_Method_Requirement::order_is_settled( $order ) ) {
                // The gateway has not finished with this order (Checkout Blocks fires
                // status_changed draft -> pending BEFORE it runs process_payment()).
                // Nothing to judge yet: the payment_complete / processing hook that
                // follows the gateway's SetupIntent will come back here.
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Scheduler: Waiting for the gateway (free order not settled yet)', array( 'order_id' => $order_id, 'group_key' => $group_key, 'status' => $order->get_status() ), 'debug' );
                }
                // The same transient answer as missing_stripe_data (it IS the Stripe data not
                // being there yet), WITHOUT the retry cron: create_hold_for_order() releases
                // its per-request latch on this code so the hook that follows the gateway
                // in the SAME request is not turned away. No retry is scheduled.
                return new WP_Error( 'missing_stripe_data', 'Free order: waiting for the payment gateway to finish (no retry scheduled)' );
            }
            if ( Securehold_Payment_Method_Requirement::order_deposit_applies( $order ) ) {
                Securehold_Payment_Method_Requirement::report_missing_payment_method( $order, $group_key );
                return true;
            }
        }

        $payment_method = $order->get_payment_method();
        if (strpos($payment_method, 'stripe') === false) {
            if (function_exists('securehold_log')) {
                securehold_log('Scheduler: Skipped (not Stripe)', array(
                    'order_id'       => $order_id,
                    'payment_method' => $payment_method,
                ), 'debug');
            }
            return false;
        }

        if (!$force_execution) {
            // ── Resolve configuration via Computation Service (aggregation-aware) ──
            // Delegates to Config Resolver in per_order mode; aggregates per-item in per_item_aggregated mode.
            if (!class_exists('Securehold_Deposit_Computation_Service') && defined('SECUREHOLD_PLUGIN_DIR')) {
                require_once SECUREHOLD_PLUGIN_DIR . 'includes/services/class-securehold-wp-computation-service.php';
            }
            if (!class_exists('Securehold_Config_Resolver') && defined('SECUREHOLD_PLUGIN_DIR')) {
                require_once SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-config-resolver.php';
            }

            $config = Securehold_Deposit_Computation_Service::compute($order);

            // Booking Integrations extension point: compute() resolves an
            // ORDER-WIDE config (per_order or per_item_aggregated, per the
            // merchant's own aggregation setting) — correct for the default
            // group, but not aware of any other group_key. A grouping policy
            // that already resolved a specific booking's own amount/timing
            // (reusing Securehold_Deposit_Computation_Service::resolve_item_config()
            // on that booking's order item — never a second Rule Engine)
            // overrides the config for THAT group only through this filter.
            // Default: returns $config unchanged, so every existing
            // installation (group_key always null) is unaffected.
            $config = apply_filters( 'securehold_resolve_hold_config', $config, $order, $group_key );
            $strategy = $config['timing'];

            // ── Persist FULL configuration snapshot for frozen history display ──
            // Every value displayed in "Applied Configuration" is stored at creation
            // time so the block is 100 % deterministic and never reads live settings.
            $resolved_aggregation = isset( $config['aggregation_mode'] ) ? $config['aggregation_mode'] : 'per_order';
            $resolved_policy      = isset( $config['policy'] ) ? $config['policy'] : 'priority_chain';

            // Core triad
            $order->update_meta_data( '_securehold_aggregation_mode', $resolved_aggregation );
            $order->update_meta_data( '_securehold_rule_policy', $resolved_policy );
            $order->update_meta_data( '_securehold_timing_strategy', $strategy );

            // Source provenance
            $order->update_meta_data( '_securehold_source', $config['source'] );
            $order->update_meta_data( '_securehold_source_id', (string) $config['source_id'] );
            $order->update_meta_data( '_securehold_source_label', $config['source_label'] );

            // Deposit amount (raw config string, e.g. "300" or "10%")
            $order->update_meta_data( '_securehold_deposit_amount', $config['deposit_amount'] );

            // Strategy-specific parameters
            $order->update_meta_data( '_securehold_delay_days', $config['delay_days'] );
            $order->update_meta_data( '_securehold_date_field_key', $config['date_field_key'] );
            $order->update_meta_data( '_securehold_scheduled_days', $config['scheduled_days'] );
            $order->update_meta_data( '_securehold_scheduled_direction', $config['scheduled_direction'] );
            $order->update_meta_data( '_securehold_trigger_status', $config['trigger_status'] );

            // Operational settings snapshotted at creation time
            $order->update_meta_data( '_securehold_auto_release_days', get_option( 'securehold_auto_release_days', '7' ) );
            $order->update_meta_data( '_securehold_stripe_mode', get_option( 'securehold_stripe_mode', 'test' ) );

            // Per-item specific: persist breakdown and winner.
            if ( 'per_item_aggregated' === $resolved_aggregation && ! empty( $config['item_breakdown'] ) ) {
                $order->update_meta_data( '_securehold_item_breakdown', $config['item_breakdown'] );
                if ( ! empty( $config['winner_item'] ) ) {
                    $order->update_meta_data( '_securehold_winner_item', $config['winner_item'] );
                }
            }

            $order->save();

            // Debug logging for full snapshot persistence
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Aggregation snapshot persisted', array(
                    'order_id'         => $order_id,
                    'aggregation_mode' => $resolved_aggregation,
                    'rule_policy'      => $resolved_policy,
                    'final_strategy'   => $strategy,
                    'source'           => $config['source'],
                    'deposit_amount'   => $config['deposit_amount'],
                ), 'debug' );
            }

            if (function_exists('securehold_log')) {
                securehold_log('Scheduler: Config resolved (single source)', array(
                    'order_id'        => $order_id,
                    'source'          => $config['source'],
                    'source_id'       => $config['source_id'],
                    'source_label'    => $config['source_label'],
                    'strategy'        => $strategy,
                    'amount_raw'      => $config['deposit_amount'],
                    'amount_resolved' => $config['deposit_amount_resolved'],
                    'aggregation'     => isset( $config['aggregation_mode'] ) ? $config['aggregation_mode'] : 'per_order',
                    'fallbacks'       => isset($config['fallbacks']) ? $config['fallbacks'] : array(),
                ), 'debug');
            }

            // ── Centralized Deposit Gate (non-force path) ──
            // Gate must be evaluated before ANY hold creation attempt.
            // Checks: min cart threshold (wc_format_decimal), product/category exclusions, amount > 0.
            if ( ! class_exists( 'Securehold_Deposit_Gate' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
                require_once SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-deposit-gate.php';
            }
            if ( class_exists( 'Securehold_Deposit_Gate' ) && ! Securehold_Deposit_Gate::should_require_deposit( $order ) ) {
                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Scheduler: GATE BLOCKED — deposit skipped (non-force path)', array(
                        'order_id' => $order_id,
                    ), 'info' );
                }
                $order->add_order_note(
                    __( 'SecureHold WP: Security deposit skipped — order does not meet deposit requirements (threshold, exclusions, or zero amount).', 'securehold-security-deposit-holds' )
                );
                return true;
            }

            /**
             * Extension point for additional hold-creation strategies.
             *
             * Add-ons may hook here to handle strategies beyond the built-in
             * Immediate and Manual modes. Returning true signals that the strategy
             * has been fully handled and the scheduler should stop processing it.
             *
             * @since 4.5.0
             * @param bool        $handled    Whether the strategy has been handled (default false).
             * @param string      $strategy   Strategy key (e.g. 'immediate', 'manual').
             * @param int         $order_id   WooCommerce order ID.
             * @param array       $config     Resolved configuration payload from Computation Service.
             * @param string|null $group_key  Opaque Hold Group identifier, or null for the
             *                                default group. Added so a grouping policy's
             *                                delayed/status bookings can be scheduled
             *                                independently instead of forcing a whole-order
             *                                fallback (@since 3.4.7). A handler registered
             *                                with the pre-3.4.7 4-argument signature keeps
             *                                working unchanged — WordPress simply never
             *                                passes it the 5th argument.
             */
            $strategy_handled = apply_filters( 'securehold_create_hold_strategy', false, $strategy, $order_id, $config, $group_key );
            if ( true === $strategy_handled ) {
                return true;
            }

            // Built-in strategies are Immediate and Manual. Any other strategy that
            // was not handled by an extension is a no-op here — the scheduler stops
            // without creating a hold.
            if ( ! in_array( $strategy, array( 'immediate', 'manual' ), true ) ) {
                return true;
            }

            // MANUAL MODE: Create pending entry and stop
            if ($strategy === 'manual') {
                // Check if a pending entry already exists — for THIS group, not
                // an arbitrary one of the order.
                if (class_exists('SecureHold_DB')) {
                    $existing = SecureHold_DB::get_hold_for_group($order_id, $group_key);
                    if ($existing) {
                        return true; // Already has an entry
                    }

                    // Create pending_manual entry
                    $pending_data = array(
                        'order_id' => $order_id,
                        'group_key' => $group_key,
                        'customer_id' => $order->get_meta('_stripe_customer_id', true) ?: 'pending',
                        'intent_id' => 'pending_manual_' . $order_id . '_' . time(),
                        'payment_method_id' => $order->get_meta('_stripe_source_id', true) ?: 'pending',
                        'amount' => 0,
                        'captured_amount' => 0,
                        'currency' => $order->get_currency(),
                        'status' => 'pending_manual',
                        'notes' => __('Awaiting manual hold creation by admin.', 'securehold-security-deposit-holds'),
                        // Diagnostic-only (Booking Integrations, e.g. provider/booking_id) —
                        // set only when a caller's config override provides it.
                        'metadata' => isset( $config['metadata'] ) ? $config['metadata'] : null,
                        'created_at' => current_time('mysql')
                    );
                    SecureHold_DB::insert_deposit($pending_data);

                    $order->update_meta_data('_securehold_deposit_status', 'pending_manual');
                    $order->update_meta_data('_securehold_timing_strategy', 'manual');
                    $order->save();

                    if ( function_exists( 'securehold_log' ) ) {
                        securehold_log( 'Strategy meta set', array( 'order_id' => $order_id, 'timing' => 'manual' ), 'debug' );
                    }

                    $order->add_order_note(__('SecureHold WP: Manual mode - Awaiting admin action to create security deposit.', 'securehold-security-deposit-holds'));

                    if (function_exists('securehold_log')) {
                        securehold_log('Scheduler: Manual mode — pending_manual row created', array('order_id' => $order_id), 'info');
                    }
                }
                return true; // Stop here, don't create hold automatically
            }

            // At this point the strategy is Immediate — proceed with immediate hold creation.

            // Ensure _securehold_timing_strategy is always set for filter/display consistency.
            $existing_strategy_meta = $order->get_meta( '_securehold_timing_strategy', true );
            if ( empty( $existing_strategy_meta ) ) {
                $order->update_meta_data( '_securehold_timing_strategy', $strategy );
                $order->save();

                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Strategy meta set', array(
                        'order_id' => $order_id,
                        'timing'   => $strategy,
                    ), 'debug' );
                }
            }

            if (function_exists('securehold_log')) {
                securehold_log('Scheduler: Proceeding to hold creation', array(
                    'order_id' => $order_id,
                    'strategy' => $strategy,
                    'source'   => $config['source'],
                ), 'info');
            }
        }

        // ── Resolve Stripe data (guest-first approach) ──
        // Uses the full resolution chain: order meta → PaymentIntent → create guest customer
        $customer_id = '';
        $payment_method_id = '';

        if (class_exists('SecureHold_Stripe') && method_exists('SecureHold_Stripe', 'resolve_stripe_data_for_order')) {
            $stripe_data = SecureHold_Stripe::resolve_stripe_data_for_order($order);
            $customer_id = $stripe_data['customer_id'];
            $payment_method_id = $stripe_data['payment_method_id'];

            if (function_exists('securehold_log')) {
                securehold_log('Scheduler: Stripe data resolution', array(
                    'order_id' => $order_id,
                    'source' => $stripe_data['source'],
                    'has_customer' => !empty($customer_id),
                    'has_pm' => !empty($payment_method_id),
                    'is_guest' => $order->get_customer_id() == 0,
                ), 'debug');
            }
        } else {
            // Fallback when the Stripe wrapper is unavailable. Reads through the
            // canonical resolver rather than repeating a fallback order of its
            // own, so a legacy reference is refused here too.
            $customer_id       = $order->get_meta('_stripe_customer_id', true);
            $payment_method_id = ( class_exists('SecureHold_Stripe') && method_exists('SecureHold_Stripe', 'get_payment_method_token_from_order') )
                ? SecureHold_Stripe::get_payment_method_token_from_order($order)
                : '';
        }

        if (empty($customer_id) || empty($payment_method_id)) {
            if (function_exists('securehold_log')) {
                securehold_log('Missing Stripe data after full resolution chain', array(
                    'order_id' => $order_id,
                    'has_customer_id' => !empty($customer_id),
                    'has_payment_method' => !empty($payment_method_id),
                    'is_guest' => $order->get_customer_id() == 0,
                    'order_payment_method' => $order->get_payment_method(),
                ), 'error');
            }
            $order->add_order_note(sprintf(
                'SecureHold WP: Could not create security deposit — missing Stripe data (customer: %s, payment method: %s). This may happen if the payment gateway did not save the required data.',
                !empty($customer_id) ? 'found' : 'missing',
                !empty($payment_method_id) ? 'found' : 'missing'
            ));
            self::record_hold_failure( $order, 'missing_stripe_data', 'Stripe customer or payment method not available yet' );
            self::maybe_schedule_missing_stripe_data_retry( $order, $order_id, $group_key );

            return new WP_Error('missing_stripe_data', 'Missing Stripe data after full resolution');
        }

        // ── Resolve amount via Computation Service (aggregation-aware) ──
        // For force_execution (cron callback), resolver was not called above,
        // so we must resolve here to get the correct amount.
        if (!class_exists('Securehold_Deposit_Computation_Service') && defined('SECUREHOLD_PLUGIN_DIR')) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/services/class-securehold-wp-computation-service.php';
        }
        if (!class_exists('Securehold_Config_Resolver') && defined('SECUREHOLD_PLUGIN_DIR')) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-config-resolver.php';
        }

        // Use existing $config if available (non-force path), otherwise resolve fresh.
        if (!isset($config)) {
            $config = Securehold_Deposit_Computation_Service::compute($order);
            // Same Booking Integrations override point as the non-force path
            // above — this is the branch a booking's own scheduled cron
            // actually runs through (force_execution = true), so a group's
            // resolved amount/timing must be re-applied here too.
            $config = apply_filters( 'securehold_resolve_hold_config', $config, $order, $group_key );

            // Force-execution path: persist aggregation metadata if per_item_aggregated.
            if ( ! empty( $config['aggregation_mode'] ) && $config['aggregation_mode'] === 'per_item_aggregated' && ! empty( $config['item_breakdown'] ) ) {
                $order->update_meta_data( '_securehold_aggregation_mode', 'per_item_aggregated' );
                $order->update_meta_data( '_securehold_item_breakdown', $config['item_breakdown'] );
                if ( ! empty( $config['winner_item'] ) ) {
                    $order->update_meta_data( '_securehold_winner_item', $config['winner_item'] );
                }
                $order->save();

                if ( function_exists( 'securehold_log' ) ) {
                    securehold_log( 'Force-exec: Aggregation metadata persisted', array(
                        'order_id'        => $order_id,
                        'aggregation'     => 'per_item_aggregated',
                        'items_count'     => count( $config['item_breakdown'] ),
                        'total'           => $config['deposit_amount_resolved'],
                        'winner_strategy' => $config['timing'],
                    ), 'debug' );
                }
            }
        }

        // Safety net: ensure _securehold_timing_strategy is always persisted.
        // Normally set during placeholder creation, but force_execution path may
        // reach here without the earlier block (e.g. cron callback).
        $current_strategy_meta = $order->get_meta( '_securehold_timing_strategy', true );
        if ( empty( $current_strategy_meta ) ) {
            $order->update_meta_data( '_securehold_timing_strategy', $config['timing'] );
            $order->save();

            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Strategy meta set', array(
                    'order_id' => $order_id,
                    'timing'   => $config['timing'],
                    'context'  => 'safety_net',
                ), 'debug' );
            }
        }

        // ── Centralized Deposit Gate (force-execution path) ──
        // Gate must be evaluated before ANY hold creation attempt.
        // Covers: cron callbacks, diagnostics retry tool, manual re-trigger.
        if ( ! class_exists( 'Securehold_Deposit_Gate' ) && defined( 'SECUREHOLD_PLUGIN_DIR' ) ) {
            require_once SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-deposit-gate.php';
        }
        if ( class_exists( 'Securehold_Deposit_Gate' ) && ! Securehold_Deposit_Gate::should_require_deposit( $order ) ) {
            if ( function_exists( 'securehold_log' ) ) {
                securehold_log( 'Scheduler: GATE BLOCKED — deposit skipped (force path)', array(
                    'order_id' => $order_id,
                ), 'info' );
            }
            $order->add_order_note(
                __( 'SecureHold WP: Security deposit skipped — order does not meet deposit requirements (threshold, exclusions, or zero amount).', 'securehold-security-deposit-holds' )
            );
            return true;
        }

        $amount = $config['deposit_amount_resolved'];
        $currency = $order->get_currency();

        // ── DEBUG LOG: Final config before hold creation ──
        if (function_exists('securehold_log')) {
            securehold_log('Scheduler: FINAL config before hold creation', array(
                'order_id'          => $order_id,
                'source'            => $config['source'],
                'source_id'         => $config['source_id'],
                'source_label'      => $config['source_label'],
                'timing'            => $config['timing'],
                'deposit_amount'    => $config['deposit_amount'],
                'amount_resolved'   => $amount,
                'delay_days'        => $config['delay_days'],
                'trigger_status'    => $config['trigger_status'],
                'fallbacks'         => isset($config['fallbacks']) ? $config['fallbacks'] : array(),
                'currency'          => $currency,
            ), 'debug');
        }

        if (!class_exists('SecureHold_Stripe')) {
            if (defined('SECUREHOLD_PLUGIN_DIR')) {
                require_once SECUREHOLD_PLUGIN_DIR . 'includes/stripe/class-securehold-wp-stripe.php';
            }
        }

        // Last safe point before the only call that creates anything at
        // Stripe. Everything needed is resolved, the gate has passed, and the
        // amount is known — so this is a real attempt and it should occupy the
        // deduplication window checked at the top of this method.
        //
        // Still confined to the non-force path: the admin metabox, the cron
        // callback and the PRO retry tool deliberately bypass the window, and
        // stamping the order here would start throttling them.
        if (!$force_execution) {
            // Same per-group map the check above reads. Only THIS group's
            // entry is stamped — sibling groups in the same commande keep
            // their own independent window, open or already occupied.
            $attempt_stamps = $order->get_meta('_securehold_attempt_made', true);
            if (!is_array($attempt_stamps)) {
                $attempt_stamps = empty($attempt_stamps) ? array() : array('' => $attempt_stamps);
            }
            $dedup_key = $group_key !== null ? (string) $group_key : '';
            $attempt_stamps[$dedup_key] = time();
            $order->update_meta_data('_securehold_attempt_made', $attempt_stamps);
            $order->save();
        }

        // A placeholder for THIS group (scheduled/pending_manual/failed) may
        // already exist — its id is the stable identity build_idempotency_key()
        // prefers, and the one Stripe metadata should report. Immediate's very
        // first attempt has none yet; the fallback in build_idempotency_key()
        // covers that case (order_id, group_key).
        $existing_hold_for_group = class_exists('SecureHold_DB') ? SecureHold_DB::get_hold_for_group($order_id, $group_key) : null;
        $hold_id_for_stripe      = $existing_hold_for_group ? $existing_hold_for_group->id : null;

        $intent = SecureHold_Stripe::create_payment_intent($amount, $currency, $customer_id, $payment_method_id, $order_id, $hold_id_for_stripe, $group_key);

        if (is_wp_error($intent)) {
            $error_code = $intent->get_error_code();
            $error_message = $intent->get_error_message();

            if (function_exists('securehold_log')) {
                securehold_log('Hold creation failed', array(
                    'error' => $error_message,
                    'error_code' => $error_code,
                    'order_id' => $order_id,
                    'group_key' => $group_key,
                    'hold_id' => $hold_id_for_stripe,
                    'customer_id' => $customer_id,
                    'payment_method_id' => $payment_method_id,
                ), 'error');
            }

            // ── Mark deposit as FAILED with actionable note ──
            // Do NOT delete the deposit row — keep it visible in the admin UI.
            // THIS group's row, never an arbitrary one of the order: Hold B
            // failing must never touch Hold A's row, whatever A's own status.
            if (class_exists('SecureHold_DB')) {
                $existing_deposit = SecureHold_DB::get_hold_for_group($order_id, $group_key);

                if ($error_code === 'pm_single_use') {
                    $failed_note = 'Hold creation failed: Payment method is single-use and cannot be reused for an off-session hold. ' .
                        'SecureHold WP automatically configures reusability via checkout engine filters, but this payment method type may have additional constraints. ' .
                        'Run the SecureHold checkout diagnostic in Tools > Diagnostics for details.';
                } elseif ( $error_code === 'stripe_context_mismatch_confirmed' || $error_code === 'account_mismatch' ) {
                    // Confirmed by the Stripe context diagnosis, so the strong
                    // wording is earned. 'account_mismatch' is the pre-3.4.4 code,
                    // still handled for holds that failed before the upgrade.
                    $failed_note = __( 'Hold creation failed: SecureHold WP and the WooCommerce Stripe Gateway are using incompatible Stripe contexts. The payment does not exist in the Stripe account or environment SecureHold WP is configured with. Copy the API keys from the Stripe environment where this payment appears.', 'securehold-security-deposit-holds' );
                } elseif ( $error_code === 'stripe_context_mismatch_suspected' || $error_code === 'stripe_object_not_accessible' ) {
                    // Not established. The object is unreachable, which has more
                    // than one ordinary cause, so the wording stays careful.
                    $failed_note = __( 'Hold creation failed: this Stripe object could not be accessed with the current SecureHold WP credentials. The object may belong to another Stripe environment, or the stored payment reference may no longer be valid. Run the Stripe context check in SecureHold WP > Health Check for a verdict.', 'securehold-security-deposit-holds' );
                } elseif ( $error_code === 'legacy_payment_method' || $error_code === 'invalid_payment_reference' ) {
                    $failed_note = __( 'Hold creation failed: the payment reference stored on this order is not a reusable Stripe payment method. Orders taken through older versions of the WooCommerce Stripe Gateway can carry a legacy source or card reference, which cannot be used for an off-session security deposit. This does not indicate a problem with your Stripe configuration.', 'securehold-security-deposit-holds' );
                } else {
                    $failed_note = sprintf(
                        /* translators: %s = error message */
                        __('Hold creation failed: %s', 'securehold-security-deposit-holds'),
                        $error_message
                    );
                }

                if ($existing_deposit) {
                    // Update existing scheduled/pending_manual/other entry to failed
                    SecureHold_DB::update_hold($existing_deposit->id, array(
                        'status' => 'failed',
                        'amount' => $amount,
                        'notes'  => $failed_note,
                    ));
                } else {
                    // Insert a new failed entry so it's visible in Deposits list
                    SecureHold_DB::insert_deposit(array(
                        'order_id'          => $order_id,
                        'group_key'         => $group_key,
                        'customer_id'       => $customer_id ?: 'N/A',
                        'intent_id'         => 'failed_' . $error_code . '_' . $order_id . '_' . time(),
                        'payment_method_id' => $payment_method_id ?: 'N/A',
                        'amount'            => $amount,
                        'captured_amount'   => 0,
                        'currency'          => $currency,
                        'status'            => 'failed',
                        'notes'             => $failed_note,
                        'created_at'        => current_time('mysql'),
                    ));
                }

                // Update order meta
                $order->update_meta_data('_securehold_deposit_status', 'failed');
                self::record_hold_failure( $order, 'stripe_error', 'Stripe refused the hold PaymentIntent' );
                $order->delete_meta_data('_securehold_deposit_next_run');
                $order->save();

                $order->add_order_note(
                    'SecureHold WP: ' . $failed_note . "\n\n" .
                    __('Technical detail: ', 'securehold-security-deposit-holds') . $error_message
                );
            } else {
                $order->add_order_note('SecureHold WP Error: ' . $error_message);
            }

            // Fire deposit-failed email notification. Hold-level id included
            // for consistency with the other events even though this email
            // has no per-hold anti-duplicate guard today — Hold B failing
            // must be traceable back to Hold B specifically, not "the order".
            self::fire_email( 'securehold_deposit_failed', $order_id,
                (object) array( 'id' => $hold_id_for_stripe, 'amount' => $amount, 'currency' => $currency ) );

            // Notify admin of the failure.
            self::fire_email( 'securehold_admin_hold_failed', $order_id,
                (object) array( 'id' => $hold_id_for_stripe, 'amount' => $amount, 'currency' => $currency ) );

            return $intent;
        }

        if (function_exists('securehold_log')) {
            securehold_log('Hold authorized', array('intent_id' => $intent->id, 'order_id' => $order_id), 'info');
        }

        // Resolve the actual PM used (may differ from $payment_method_id if cloned)
        $actual_pm = $payment_method_id;
        if (!empty($intent->payment_method)) {
            $intent_pm = is_object($intent->payment_method) ? $intent->payment_method->id : $intent->payment_method;
            if ($intent_pm !== $payment_method_id) {
                $actual_pm = $intent_pm;
                if (function_exists('securehold_log')) {
                    securehold_log('Hold used different PM than originally stored', array(
                        'original_pm' => $payment_method_id,
                        'actual_pm' => $actual_pm,
                        'order_id' => $order_id,
                    ), 'warning');
                }
                // Update order meta with the actual PM used
                $order->update_meta_data('_stripe_payment_method', $actual_pm);
                $order->save();
            }
        }

        // One reading of the clock for the whole operation. Two calls a few
        // milliseconds apart would have the insert and the update branches
        // disagree about the same authorization.
        $authorized_at = current_time('mysql');

        $hold_data = array(
            'order_id' => $order_id,
            'group_key' => $group_key,
            'customer_id' => $customer_id,
            'intent_id' => $intent->id,
            'payment_method_id' => $actual_pm,
            'amount' => $amount,
            'captured_amount' => 0,
            'currency' => $currency,
            'status' => 'authorized',
            // The database layer will not date an authorization on its own; the
            // caller that watched Stripe approve it is the one that knows.
            'authorized_at' => $authorized_at,
            // Diagnostic-only (Booking Integrations, e.g. provider/booking_id) —
            // only present when a config override (booking policy) provided it.
            // The update-existing-placeholder branch below never touches this
            // column, so a placeholder's own metadata (set at its creation) survives.
            'metadata' => isset( $config['metadata'] ) ? $config['metadata'] : null,
            'created_at' => $authorized_at
        );

        // Row id of the hold this run just authorized, so the authorized-email
        // context can be tied to this specific hold rather than the order in
        // general (Securehold_Email_Manager::hold_key() / already_sent()).
        $authorized_hold_id = null;

        if (class_exists('SecureHold_DB')) {
            // Check if a scheduled/pending placeholder exists for THIS group —
            // update it instead of duplicating. Never a bare get_deposit($order_id):
            // on a commande with more than one group, that could pick up a
            // different hold's placeholder and corrupt it.
            $existing_deposit = SecureHold_DB::get_hold_for_group($order_id, $group_key);
            if ($existing_deposit && in_array($existing_deposit->status, array('scheduled', 'pending', 'pending_manual', 'failed'))) {
                $placeholder_update = array(
                    'customer_id'       => $customer_id,
                    'intent_id'         => $intent->id,
                    'payment_method_id' => $actual_pm,
                    'amount'            => $amount,
                    'captured_amount'   => 0,
                    'currency'          => $currency,
                    'status'            => 'authorized',
                    'authorized_at'     => $authorized_at,
                    'notes'             => '',
                );
                // Same deadline the insert branch writes. Without it a Scheduled hold
                // carried no expiry until the Stripe webhook arrived, and the auto-release
                // cron (expires_at IS NOT NULL) ignored it meanwhile. The webhook transition
                // only writes it when empty, so there is no double write. Guarded: this runs
                // AFTER Stripe created the PaymentIntent, so it must never be able to fatal
                // before the row records that PaymentIntent.
                if ( method_exists( 'SecureHold_DB', 'authorization_expiry' ) ) {
                    $placeholder_update['expires_at'] = SecureHold_DB::authorization_expiry();
                }
                SecureHold_DB::update_hold($existing_deposit->id, $placeholder_update);
                $authorized_hold_id = $existing_deposit->id;
            } else {
                SecureHold_DB::insert_deposit($hold_data);
                // insert_deposit() reports success/failure, not the new row's id
                // (other callers rely on that boolean contract) — a fresh read by
                // intent_id gets the id this specific attempt just created,
                // without guessing which row a bare get_deposit($order_id) would
                // return if another one already existed.
                $inserted = SecureHold_DB::get_deposit_by_intent($intent->id);
                $authorized_hold_id = $inserted ? $inserted->id : null;
            }

            // Update order meta
            $order->update_meta_data('_securehold_deposit_status', 'authorized');
            $order->delete_meta_data('_securehold_deposit_next_run');
            $order->save();
        }

        $formatted_amount = wc_price($amount, array('currency' => $currency));
        $order->add_order_note(sprintf(
            'SecureHold WP: Security deposit of %s authorized. Payment Intent: %s',
            wp_strip_all_tags($formatted_amount),
            $intent->id
        ));

        // Store hold amount so Securehold_Emails::replace_variables() can resolve {hold_amount}.
        $order->update_meta_data( '_securehold_hold_amount', $amount );

        // The deposit exists now, so any earlier failure on this order is
        // history. Under Blocks the first attempt always fails and the retry
        // succeeds moments later, so leaving the marker would report a problem
        // on every single order.
        $order->delete_meta_data( '_securehold_hold_failed' );

        // Clear only THIS group's retry count — a sibling group still
        // mid-retry on the same order must keep its own counter untouched.
        $retries = $order->get_meta( '_securehold_missing_data_retries', true );
        if ( is_array( $retries ) ) {
            $dedup_key = $group_key !== null ? (string) $group_key : '';
            if ( isset( $retries[ $dedup_key ] ) ) {
                unset( $retries[ $dedup_key ] );
                $order->update_meta_data( '_securehold_missing_data_retries', $retries );
            }
        }
        $order->save();

        // Fire deposit-authorized email notification.
        self::fire_email( 'securehold_deposit_authorized', $order_id,
            (object) array( 'id' => $authorized_hold_id, 'amount' => $amount, 'currency' => $currency, 'intent_id' => $intent->id ) );

        // Notify admin of the new hold.
        self::fire_email( 'securehold_admin_hold_created', $order_id,
            (object) array( 'id' => $authorized_hold_id, 'amount' => $amount, 'currency' => $currency, 'intent_id' => $intent->id ) );

        return true;
    }

    public static function fire_email( $email_id, $order_id, $hold = null ) {
        if ( class_exists( 'Securehold_Email_Manager' ) ) {
            Securehold_Email_Manager::fire_email( $email_id, $order_id, $hold );
        }
    }
}