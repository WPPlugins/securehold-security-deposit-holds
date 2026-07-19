<?php
/**
 * SecureHold Metabox
 * Order metabox for managing security deposits
 * Version: 3.9.8 - Fixed DB method calls + intent_id column name
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Metabox {

    public function add_order_metabox() {
        add_meta_box(
            'securehold_order_metabox',
            __('SecureHold WP Security Deposit', 'securehold-security-deposit-holds'),
            array($this, 'render_metabox'),
            'shop_order',
            'side',
            'high'
        );
    }

    public function render_metabox($post) {
        $order_id = $post->ID;
        $order = wc_get_order($order_id);

        if (!$order) return;

        $payment_method = $order->get_payment_method();
        if (strpos($payment_method, 'stripe') === false) {
            echo '<p>' . esc_html__('This order does not use Stripe payment.', 'securehold-security-deposit-holds') . '</p>';
            return;
        }

        $hold = null;
        if (class_exists('SecureHold_DB')) {
            $hold = SecureHold_DB::get_deposit($order_id);
        }
        $empreinte_done = get_post_meta($order_id, 'empreinte_effectuee', true);

        // ── PM Reusability warning data ──
        $pi_diagnosis = get_post_meta($order_id, '_securehold_pi_diagnosis_result', true);
        $pm_reusable = get_post_meta($order_id, '_securehold_pm_reusable', true);
        $sfu = get_post_meta($order_id, '_securehold_pi_setup_future_usage', true);
        $hold_failure_reason = get_post_meta($order_id, '_securehold_hold_failure_reason', true);
        $hold_failure_message = get_post_meta($order_id, '_securehold_hold_failure_message', true);

        ?>
        <div class="securehold-metabox">

            <?php
            // ── Warning: PM not reusable (from checkout diagnosis) ──
            if ($pm_reusable === 'no' && $pi_diagnosis !== 'reusable') :
            ?>
                <div style="background:#fef3cd; border-left:4px solid #ffc107; padding:8px 10px; margin-bottom:10px; border-radius:3px; font-size:12px; line-height:1.5;">
                    <strong style="color:#856404;">⚠️ <?php esc_html_e('Payment Method Warning', 'securehold-security-deposit-holds'); ?></strong><br>
                    <?php esc_html_e('The checkout payment did not enable future usage for this payment method. This card may be single-use and cannot be used for an off-session security deposit.', 'securehold-security-deposit-holds'); ?>
                    <?php if ($sfu && $sfu !== '(not set)') : ?>
                        <br><small>setup_future_usage: <?php echo esc_html($sfu); ?></small>
                    <?php else : ?>
                        <br><small>setup_future_usage: <strong><?php esc_html_e('not set', 'securehold-security-deposit-holds'); ?></strong></small>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php
            // ── Warning: Hold creation failed due to single-use PM ──
            if ($hold_failure_reason === 'pm_single_use' && !empty($hold_failure_message)) :
            ?>
                <div style="background:#f8d7da; border-left:4px solid #dc3545; padding:8px 10px; margin-bottom:10px; border-radius:3px; font-size:12px; line-height:1.5;">
                    <strong style="color:#721c24;">❌ <?php esc_html_e('Hold Creation Failed', 'securehold-security-deposit-holds'); ?></strong><br>
                    <?php esc_html_e('The security deposit could not be created because the payment method is single-use.', 'securehold-security-deposit-holds'); ?>
                    <br><small><?php esc_html_e('Fix: Enable "Saved cards" in WooCommerce > Settings > Payments > Stripe, or configure setup_future_usage=off_session.', 'securehold-security-deposit-holds'); ?></small>
                </div>
            <?php endif; ?>

            <?php if ($hold) : ?>
                <p><strong><?php esc_html_e('Status:', 'securehold-security-deposit-holds'); ?></strong>
                    <span class="securehold-status-<?php echo esc_attr($hold->status); ?>">
                        <?php echo esc_html(
                            class_exists('Securehold_Admin')
                                ? Securehold_Admin::get_status_label($hold->status, $order_id, isset($hold->notes) ? $hold->notes : '')
                                : ucfirst($hold->status)
                        ); ?>
                    </span>
                </p>
                <p><strong><?php esc_html_e('Amount:', 'securehold-security-deposit-holds'); ?></strong>
                    <?php echo esc_html(function_exists('securehold_format_currency') ? securehold_format_currency($hold->amount, $hold->currency) : wc_price($hold->amount, array('currency' => $hold->currency))); ?>
                </p>
                <p><strong><?php esc_html_e('Intent ID:', 'securehold-security-deposit-holds'); ?></strong>
                    <code><?php echo esc_html($hold->intent_id); ?></code>
                </p>

                <?php
                // Show failure notes for failed deposits
                if ($hold->status === 'failed' && !empty($hold->notes)) :
                ?>
                    <div style="background:#f8d7da; border-left:3px solid #dc3545; padding:6px 8px; margin:8px 0; border-radius:2px; font-size:11px; color:#721c24;">
                        <?php echo esc_html($hold->notes); ?>
                    </div>
                <?php endif; ?>

                <?php
                // After any capture (full or partial), Stripe releases the remaining auth.
                $mb_captured = isset($hold->captured_amount) ? floatval($hold->captured_amount) : 0;
                $mb_has_been_captured = ( $hold->status === 'captured' || $mb_captured > 0 || ! empty( $hold->captured_at ) );
                ?>
                <?php if ( $hold->status === 'authorized' && ! $mb_has_been_captured ) : ?>
                    <hr>
                    <p>
                        <button type="submit" class="button button-primary" name="securehold_capture" value="full">
                            <?php esc_html_e('Capture Full Amount', 'securehold-security-deposit-holds'); ?>
                        </button>
                    </p>
                    <p>
                        <label><?php esc_html_e('Partial capture:', 'securehold-security-deposit-holds'); ?></label><br>
                        <input type="number" name="securehold_capture_amount" step="0.01" min="0" max="<?php echo esc_attr($hold->amount); ?>" style="width:100px;">
                        <button type="submit" class="button" name="securehold_capture" value="partial">
                            <?php esc_html_e('Capture', 'securehold-security-deposit-holds'); ?>
                        </button>
                    </p>
                    <hr>
                    <p>
                        <button type="submit" class="button" name="securehold_release" value="1" data-confirm="<?php echo esc_attr( __( 'Are you sure you want to release this hold?', 'securehold-security-deposit-holds' ) ); ?>">
                            <?php esc_html_e('Release Hold', 'securehold-security-deposit-holds'); ?>
                        </button>
                    </p>
                <?php elseif ( $hold->status === 'authorized' ) : ?>
                    <hr>
                    <p>
                        <button type="submit" class="button" name="securehold_release" value="1" data-confirm="<?php echo esc_attr( __( 'Are you sure you want to release this hold?', 'securehold-security-deposit-holds' ) ); ?>">
                            <?php esc_html_e('Release Hold', 'securehold-security-deposit-holds'); ?>
                        </button>
                    </p>
                <?php endif; ?>

                <?php if (!empty($hold->created_at)) : ?>
                    <hr>
                    <p><strong><?php esc_html_e('Created:', 'securehold-security-deposit-holds'); ?></strong><br>
                        <small><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($hold->created_at))); ?></small>
                    </p>
                <?php endif; ?>

                <?php if (!empty($hold->expires_at)) : ?>
                    <p><strong><?php esc_html_e('Expires:', 'securehold-security-deposit-holds'); ?></strong><br>
                        <small><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($hold->expires_at))); ?></small>
                    </p>
                <?php endif; ?>

                <?php if (!empty($hold->released_at)) : ?>
                    <p><strong><?php esc_html_e('Released:', 'securehold-security-deposit-holds'); ?></strong><br>
                        <small><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($hold->released_at))); ?></small>
                    </p>
                <?php endif; ?>

            <?php
                // Show "Retry" button for failed deposits (especially single-use PM failures)
                if ($hold->status === 'failed' || $hold->status === 'pending_manual') :
            ?>
                <hr>
                <p>
                    <button type="submit" class="button button-primary" name="securehold_create_now" value="1">
                        <?php echo ($hold->status === 'failed')
                            ? esc_html__('Retry Create Hold', 'securehold-security-deposit-holds')
                            : esc_html__('Create Hold Now', 'securehold-security-deposit-holds'); ?>
                    </button>
                </p>
            <?php endif; ?>

            <?php elseif ($empreinte_done === 'oui') : ?>
                <p><em><?php esc_html_e('Hold is being processed...', 'securehold-security-deposit-holds'); ?></em></p>

            <?php else : ?>
                <p><?php esc_html_e('No security deposit created yet.', 'securehold-security-deposit-holds'); ?></p>
                <p>
                    <button type="submit" class="button button-primary" name="securehold_create_now" value="1">
                        <?php esc_html_e('Create Hold Now', 'securehold-security-deposit-holds'); ?>
                    </button>
                </p>
            <?php endif; ?>

            <?php wp_nonce_field('securehold_metabox_action', 'securehold_metabox_nonce'); ?>
        </div>
        <?php
    }

    public function handle_metabox_actions($order_id) {
        if (!isset($_POST['securehold_metabox_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['securehold_metabox_nonce'])), 'securehold_metabox_action')) {
            return;
        }

        if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if (isset($_POST['securehold_create_now'])) {
            if (class_exists('Securehold_Scheduler')) {
                // If there's a failed or pending_manual deposit, remove it so scheduler
                // can create a fresh attempt (scheduler checks for existing deposits).
                if (class_exists('SecureHold_DB')) {
                    $existing = SecureHold_DB::get_deposit($order_id);
                    if ($existing && in_array($existing->status, array('failed', 'pending_manual'))) {
                        global $wpdb;
                        $table = $wpdb->prefix . 'securehold_holds';
                        $wpdb->delete($table, array('id' => $existing->id), array('%d'));

                        if (function_exists('securehold_log')) {
                            securehold_log('Metabox: Removed ' . $existing->status . ' deposit for retry', array(
                                'order_id' => $order_id,
                                'old_deposit_id' => $existing->id,
                                'old_status' => $existing->status,
                            ));
                        }
                    }
                }

                $scheduler = new Securehold_Scheduler();
                $scheduler->create_hold_for_order($order_id, true);
            }
        }

        if (isset($_POST['securehold_capture'])) {
            $hold = class_exists('SecureHold_DB') ? SecureHold_DB::get_deposit($order_id) : null;
            // Server-side guard: block second capture (Stripe releases remaining auth after any capture)
            $mb_cap = $hold ? floatval($hold->captured_amount) : 0;
            $mb_already = ( $hold && ( $hold->status === 'captured' || $mb_cap > 0 || ! empty( $hold->captured_at ) ) );
            if ($hold && $hold->status === 'authorized' && ! $mb_already) {
                $capture_type = sanitize_text_field( wp_unslash( $_POST['securehold_capture'] ) );

                if ($capture_type === 'partial' && isset($_POST['securehold_capture_amount'])) {
                    $amount_cents = (int) round( (float) wp_unslash( $_POST['securehold_capture_amount'] ) * 100 );
                } else {
                    $amount_cents = (int) round($hold->amount * 100);
                }

                $result = SecureHold_Stripe::capture_payment_intent($hold->intent_id, $amount_cents);

                if (!is_wp_error($result)) {
                    $captured_amount = ($capture_type === 'partial' && isset($_POST['securehold_capture_amount']))
                        ? (float) wp_unslash( $_POST['securehold_capture_amount'] )
                        : $hold->amount;

                    SecureHold_DB::update_deposit($order_id, array(
                        'status' => 'captured',
                        'captured_amount' => $captured_amount,
                        'captured_at' => current_time('mysql')
                    ));

                    $order = wc_get_order($order_id);
                    if ($order) {
                        $formatted = wp_strip_all_tags(wc_price($captured_amount, array('currency' => $hold->currency)));
                        $order->add_order_note(sprintf(
                            /* translators: %1$s is the formatted currency amount, %2$s is the capture type */
                            __('SecureHold WP: Deposit of %1$s captured (%2$s) via admin.', 'securehold-security-deposit-holds'),
                            $formatted,
                            $capture_type
                        ));
                    }

                    // Fire captured email notifications via centralized manager.
                    if ( class_exists( 'Securehold_Email_Manager' ) ) {
                        $capture_ctx = (object) array(
                            'amount'          => floatval( $hold->amount ),
                            'captured_amount' => $captured_amount,
                            'currency'        => ! empty( $hold->currency ) ? $hold->currency : '',
                        );
                        Securehold_Email_Manager::fire_email( 'securehold_deposit_captured', $order_id, $capture_ctx );
                        Securehold_Email_Manager::fire_email( 'securehold_admin_hold_captured', $order_id, $capture_ctx );
                    }
                } else {
                    $order = wc_get_order($order_id);
                    if ($order) {
                        $order->add_order_note( 'SecureHold WP Error: ' . esc_html( $result->get_error_message() ) );
                    }
                }
            }
        }

        if (isset($_POST['securehold_release'])) {
            $hold = class_exists('SecureHold_DB') ? SecureHold_DB::get_deposit($order_id) : null;
            if ($hold && $hold->status === 'authorized') {
                // Cancel on Stripe
                $result = SecureHold_Stripe::cancel_payment_intent($hold->intent_id);

                if (!is_wp_error($result)) {
                    // Update local DB
                    SecureHold_DB::update_hold($hold->id, array(
                        'status' => 'released',
                        'released_at' => current_time('mysql'),
                        'notes' => __('Manually released by admin.', 'securehold-security-deposit-holds')
                    ));

                    // Send release emails (customer + admin) via centralized manager.
                    $release_ctx = (object) array(
                        'amount'   => floatval( $hold->amount ),
                        'currency' => ! empty( $hold->currency ) ? $hold->currency : '',
                    );
                    if ( class_exists( 'Securehold_Email_Manager' ) ) {
                        Securehold_Email_Manager::fire_email( 'securehold_deposit_released', $order_id, $release_ctx );
                        Securehold_Email_Manager::fire_email( 'securehold_admin_hold_released', $order_id, $release_ctx );
                    }

                    // Admin feedback
                    $order = wc_get_order($order_id);
                    if ($order) {
                        $formatted = wp_strip_all_tags(wc_price($hold->amount, array('currency' => $hold->currency)));
                        $order->add_order_note(sprintf(
                            /* translators: %s is the formatted currency amount */
                            __('SecureHold WP: Security deposit of %s released manually via admin.', 'securehold-security-deposit-holds'),
                            $formatted
                        ));
                    }
                } else {
                    $order = wc_get_order($order_id);
                    if ($order) {
                        $order->add_order_note( 'SecureHold WP Release Error: ' . esc_html( $result->get_error_message() ) );
                    }
                }
            }
        }
    }
}
