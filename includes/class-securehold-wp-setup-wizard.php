<?php

namespace SecureHoldWP\Vendor;

/**
 * Setup Wizard - Guides users through initial configuration
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
class Securehold_Setup_Wizard
{
    public function __construct()
    {
        add_action('admin_menu', array($this, 'add_wizard_page'));
        add_action('admin_init', array($this, 'handle_wizard_actions'));
        add_action('admin_notices', array($this, 'show_wizard_notice'));
        add_action('wp_ajax_securehold_test_config', array($this, 'test_stripe_configuration'));
    }
    /**
     * Add wizard page
     */
    public function add_wizard_page()
    {
        add_submenu_page(
            null,
            // Hidden from menu
            __('SecureHold WP Setup Wizard', 'securehold-security-deposit-holds'),
            __('Setup Wizard', 'securehold-security-deposit-holds'),
            'manage_woocommerce',
            'securehold-setup-wizard',
            array($this, 'render_wizard')
        );
    }
    /**
     * Show notice to complete setup
     */
    public function show_wizard_notice()
    {
        $setup_completed = get_option('securehold_setup_completed', \false);
        if (!$setup_completed && current_user_can('manage_woocommerce')) {
            $screen = \get_current_screen();
            if ($screen && $screen->id !== 'admin_page_securehold-setup-wizard') {
                ?>
                <div class="notice notice-info is-dismissible">
                    <p>
                        <strong><?php 
                esc_html_e('SecureHold WP Setup Required', 'securehold-security-deposit-holds');
                ?></strong><br>
                        <?php 
                esc_html_e('Complete the setup wizard to start using security deposits.', 'securehold-security-deposit-holds');
                ?>
                        <a href="<?php 
                echo esc_url(admin_url('admin.php?page=securehold-setup-wizard'));
                ?>" class="button button-primary" style="margin-left:10px;">
                            <?php 
                esc_html_e('Start Setup', 'securehold-security-deposit-holds');
                ?>
                        </a>
                    </p>
                </div>
                <?php 
            }
        }
    }
    /**
     * Handle wizard actions
     */
    public function handle_wizard_actions()
    {
        if (!isset($_POST['securehold_wizard_action'])) {
            return;
        }
        check_admin_referer('securehold_wizard_nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'securehold-security-deposit-holds'), 403);
        }
        $action = sanitize_key(wp_unslash($_POST['securehold_wizard_action']));
        switch ($action) {
            case 'install_plugin':
                $this->handle_plugin_installation();
                break;
            case 'install_stripe':
                $this->install_stripe_sdk();
                break;
            case 'save_stripe_keys':
                $this->save_stripe_keys();
                break;
            case 'auto_configure_webhook':
                $this->auto_configure_webhook();
                break;
            case 'save_webhook':
                $this->save_webhook_secret();
                break;
            case 'complete_setup':
                update_option('securehold_setup_completed', \true);
                update_option('securehold_setup_wizard_completed', \true);
                wp_safe_redirect(admin_url('admin.php?page=securehold&setup=completed'));
                exit;
                break;
        }
    }
    /**
     * Handle plugin installation
     */
    private function handle_plugin_installation()
    {
        require_once \SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-plugin-installer.php';
        $plugin_slug = sanitize_text_field(wp_unslash($_POST['plugin_slug']));
        $result = \Securehold_Plugin_Installer::install_and_activate($plugin_slug);
        if (is_wp_error($result)) {
            add_settings_error('securehold_wizard', 'install_failed', $result->get_error_message(), 'error');
        } else {
            add_settings_error('securehold_wizard', 'install_success', $result['message'], 'success');
            // Refresh page to update status
            wp_safe_redirect(admin_url('admin.php?page=securehold-setup-wizard&step=2'));
            exit;
        }
    }
    /**
     * Install Stripe SDK
     */
    private function install_stripe_sdk()
    {
        require_once \SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-stripe-installer.php';
        $result = \Securehold_Stripe_Installer::install();
        if (is_wp_error($result)) {
            add_settings_error('securehold_wizard', 'install_failed', $result->get_error_message(), 'error');
        } else {
            add_settings_error('securehold_wizard', 'install_success', __('Stripe SDK installed successfully!', 'securehold-security-deposit-holds'), 'success');
        }
    }
    /**
     * Save Stripe API keys
     */
    private function save_stripe_keys()
    {
        $post = wp_unslash($_POST);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_wizard_actions()
        $mode = isset($post['stripe_mode']) && sanitize_text_field($post['stripe_mode']) === 'live' ? 'live' : 'test';
        $submitted = array('securehold_stripe_test_publishable_key' => isset($post['test_publishable_key']) ? \trim(sanitize_text_field($post['test_publishable_key'])) : '', 'securehold_stripe_test_secret_key' => isset($post['test_secret_key']) ? \trim(sanitize_text_field($post['test_secret_key'])) : '', 'securehold_stripe_live_publishable_key' => isset($post['live_publishable_key']) ? \trim(sanitize_text_field($post['live_publishable_key'])) : '', 'securehold_stripe_live_secret_key' => isset($post['live_secret_key']) ? \trim(sanitize_text_field($post['live_secret_key'])) : '');
        $test_prefixes = \securehold_stripe_key_prefixes('test');
        $live_prefixes = \securehold_stripe_key_prefixes('live');
        $rules = array('securehold_stripe_test_publishable_key' => array(__('Test Publishable Key', 'securehold-security-deposit-holds'), $test_prefixes['publishable'], 'test'), 'securehold_stripe_test_secret_key' => array(__('Test Secret Key', 'securehold-security-deposit-holds'), $test_prefixes['secret'], 'test'), 'securehold_stripe_live_publishable_key' => array(__('Live Publishable Key', 'securehold-security-deposit-holds'), $live_prefixes['publishable'], 'live'), 'securehold_stripe_live_secret_key' => array(__('Live Secret Key', 'securehold-security-deposit-holds'), $live_prefixes['secret'], 'live'));
        // ── Format check ──
        // An empty field keeps whatever is stored, so the form never has to echo a
        // secret back into the page just to survive a re-save.
        $errors = array();
        $to_save = array();
        foreach ($rules as $option => $rule) {
            list($label, $prefixes, $key_mode) = $rule;
            $value = $submitted[$option];
            if ($value === '') {
                if ($key_mode === $mode && !get_option($option, '')) {
                    /* translators: %s is a field label such as "Test Secret Key" */
                    $errors[] = \sprintf(__('%s is required for the selected mode.', 'securehold-security-deposit-holds'), $label);
                }
                continue;
            }
            if (!\securehold_validate_stripe_key($value, $prefixes)) {
                // The rejected value is never echoed back — only the expected shape.
                $errors[] = \sprintf(
                    /* translators: 1: field label, 2: comma-separated valid key prefixes */
                    __('%1$s: value rejected — must start with %2$s.', 'securehold-security-deposit-holds'),
                    $label,
                    \implode(' ' . __('or', 'securehold-security-deposit-holds') . ' ', $prefixes)
                );
                continue;
            }
            $to_save[$option] = $value;
        }
        if (!empty($errors)) {
            self::set_wizard_notice('error', __('Stripe keys were not saved.', 'securehold-security-deposit-holds'), $errors);
            wp_safe_redirect(admin_url('admin.php?page=securehold-setup-wizard&step=5'));
            exit;
        }
        // ── Persist ──
        update_option('securehold_stripe_mode', $mode);
        foreach ($to_save as $option => $value) {
            update_option($option, $value);
        }
        // SecureHold stores its own Stripe credentials independently.
        // The WooCommerce Stripe gateway (woocommerce_stripe_settings) is configured separately
        // by the merchant in WooCommerce > Settings > Payments. SecureHold does not overwrite it
        // to prevent credential divergence after key rotation and to avoid breaking the WC Stripe
        // checkout gateway if merchants use it alongside SecureHold.
        // ── Verify against Stripe, and against what WooCommerce actually uses ──
        // Saving proves nothing on its own: this step used to report success for
        // any string a merchant pasted, including a key belonging to a different
        // Stripe account or test environment.
        $notice = self::diagnose_saved_credentials();
        self::set_wizard_notice($notice['type'], $notice['message'], $notice['details']);
        // Rejected credentials keep the merchant on this step — there is nothing
        // useful to configure further until they are fixed. Every other verdict,
        // including "cannot verify yet", is informational and lets setup proceed.
        $next_step = $notice['blocking'] ? 5 : 6;
        wp_safe_redirect(admin_url('admin.php?page=securehold-setup-wizard&step=' . $next_step));
        exit;
    }
    /**
     * Run the Stripe context diagnosis and phrase it for the wizard.
     *
     * @since 3.4.4
     *
     * @return array type, message, details, blocking.
     */
    private static function diagnose_saved_credentials()
    {
        if (!\class_exists('SecureHoldWP\Vendor\Securehold_Stripe_Context') && \defined('SECUREHOLD_PLUGIN_DIR')) {
            require_once \SECUREHOLD_PLUGIN_DIR . 'includes/stripe/class-securehold-wp-stripe-context.php';
        }
        if (!\class_exists('SecureHoldWP\Vendor\Securehold_Stripe_Context')) {
            return array('type' => 'warning', 'message' => __('Stripe keys saved. SecureHold could not run its verification on this site.', 'securehold-security-deposit-holds'), 'details' => array(), 'blocking' => \false);
        }
        // The credentials just changed; never report a verdict computed for the
        // old ones. The webhook diagnosis is keyed to the credentials too, and a
        // rotation is exactly when its previous answer becomes misleading.
        Securehold_Stripe_Context::flush();
        if (!\class_exists('SecureHoldWP\Vendor\Securehold_Webhook_Configurator') && \defined('SECUREHOLD_PLUGIN_DIR')) {
            require_once \SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-webhook-configurator.php';
        }
        if (\class_exists('SecureHoldWP\Vendor\Securehold_Webhook_Configurator')) {
            Securehold_Webhook_Configurator::flush_status();
        }
        $context = Securehold_Stripe_Context::get(\true);
        switch ($context['status']) {
            case Securehold_Stripe_Context::STATUS_INVALID_CREDENTIALS:
                return array('type' => 'error', 'message' => __('Stripe authentication failed: the secret key you entered was rejected by Stripe. Check that you copied the whole key, from the Stripe environment you intend to use.', 'securehold-security-deposit-holds'), 'details' => array(), 'blocking' => \true);
            case Securehold_Stripe_Context::STATUS_MODE_MISMATCH:
                return array('type' => 'error', 'message' => \sprintf(
                    /* translators: 1: SecureHold mode, 2: WooCommerce Stripe mode */
                    __('Stripe keys saved, but SecureHold is in %1$s mode while the WooCommerce Stripe Gateway is in %2$s mode. Security deposits cannot be created until both use the same mode.', 'securehold-security-deposit-holds'),
                    \ucfirst((string) $context['mode']['securehold']),
                    \ucfirst((string) $context['mode']['woocommerce'])
                ), 'details' => array(), 'blocking' => \false);
            case Securehold_Stripe_Context::STATUS_ACCOUNT_MISMATCH:
                return array('type' => 'error', 'message' => __('Your SecureHold Stripe credentials are valid, but they do not match the Stripe context used by WooCommerce Stripe.', 'securehold-security-deposit-holds'), 'details' => array(\sprintf(
                    /* translators: 1: SecureHold Stripe account id, 2: WooCommerce Stripe account id */
                    __('SecureHold is connected to %1$s while WooCommerce is connected to %2$s. Security deposits will fail, because the payment does not exist in SecureHold\'s account.', 'securehold-security-deposit-holds'),
                    $context['accounts']['securehold'],
                    $context['accounts']['woocommerce']
                )), 'blocking' => \false);
            case Securehold_Stripe_Context::STATUS_CONTEXT_INCOMPATIBLE:
                return array('type' => 'error', 'message' => __('Your SecureHold Stripe credentials are valid, but they do not appear to match the Stripe context used by WooCommerce Stripe.', 'securehold-security-deposit-holds'), 'details' => array(\sprintf(
                    /* translators: %s is a WooCommerce order number */
                    __('The payment on order #%s is not visible with these keys. This usually means they come from a different Stripe test environment or sandbox than the one WooCommerce is connected to.', 'securehold-security-deposit-holds'),
                    $context['probe']['order_id']
                ), __('Open the Stripe environment where that payment appears, and copy the API keys from there.', 'securehold-security-deposit-holds')), 'blocking' => \false);
            case Securehold_Stripe_Context::STATUS_COMPATIBLE:
                return array('type' => 'success', 'message' => \sprintf(
                    /* translators: %s is a WooCommerce order number */
                    __('Stripe credentials are valid and match the Stripe context used by WooCommerce Stripe (verified against order #%s).', 'securehold-security-deposit-holds'),
                    $context['probe']['order_id']
                ), 'details' => array(), 'blocking' => \false);
            default:
                // Valid credentials, verdict pending. Deliberately not dressed up as
                // a clean bill of health, and deliberately not an error either.
                $message = \in_array('no_stripe_orders', $context['notes'], \true) ? __('Stripe credentials are valid. SecureHold could not yet verify compatibility with WooCommerce Stripe because no recent WooCommerce Stripe payment is available. No problem has been detected — this check will complete on its own after the first Stripe payment.', 'securehold-security-deposit-holds') : __('Stripe credentials are valid. SecureHold could not complete the compatibility check with WooCommerce Stripe right now. No problem has been detected — you can re-run the check from SecureHold → Health Check.', 'securehold-security-deposit-holds');
                return array('type' => 'warning', 'message' => $message, 'details' => array(), 'blocking' => \false);
        }
    }
    /**
     * Stash a notice that survives the post-redirect-get cycle.
     *
     * add_settings_error() cannot: this handler redirects, which discarded the
     * message the wizard used to raise here. Mirrors the transient pattern the
     * settings page already uses.
     *
     * @since 3.4.4
     *
     * @param string $type    success|warning|error.
     * @param string $message Main sentence.
     * @param array  $details Optional supporting lines.
     * @return void
     */
    private static function set_wizard_notice($type, $message, $details = array())
    {
        set_transient('securehold_wizard_stripe_notice_' . get_current_user_id(), array('type' => (string) $type, 'message' => (string) $message, 'details' => \array_values((array) $details)), 120);
    }
    /**
     * Auto-configure webhook
     */
    private function auto_configure_webhook()
    {
        require_once \SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-webhook-configurator.php';
        $configurator = new Securehold_Webhook_Configurator();
        $result = $configurator->auto_configure();
        if (is_wp_error($result)) {
            add_settings_error('securehold_wizard', 'webhook_failed', $result->get_error_message(), 'error');
            return;
        }
        // Ambiguous or failed configuration: never persist anything.
        if (empty($result['success'])) {
            if (!empty($result['repair_required']) && !empty($result['duplicate_endpoint_ids']) && \is_array($result['duplicate_endpoint_ids'])) {
                $message = \sprintf(
                    /* translators: %s: comma-separated Stripe webhook endpoint IDs */
                    __('Several SecureHold webhook endpoints already exist in Stripe for this site (%s). Nothing was changed. Delete the extra ones in the Stripe Dashboard, or paste the signing secret (whsec_) of the one you want to keep in the Webhook Secret field, then try again.', 'securehold-security-deposit-holds'),
                    \implode(', ', \array_map('sanitize_text_field', $result['duplicate_endpoint_ids']))
                );
            } else {
                $message = __('The webhook could not be configured automatically. Nothing was changed. You can paste the signing secret (whsec_) from the Stripe Dashboard in the Webhook Secret field.', 'securehold-security-deposit-holds');
            }
            add_settings_error('securehold_wizard', 'webhook_repair_required', $message, 'error');
            return;
        }
        // Always store the Stripe webhook endpoint ID if provided
        if (!empty($result['endpoint_id'])) {
            update_option('securehold_webhook_endpoint_id', sanitize_text_field($result['endpoint_id']));
        }
        // Stripe only returns the signing secret when creating a brand new endpoint.
        // If we reused/updated an existing endpoint, secret may be empty: keep the existing stored secret.
        if (!empty($result['secret'])) {
            update_option('securehold_webhook_secret', sanitize_text_field($result['secret']));
        } else {
            $existing_secret = get_option('securehold_webhook_secret', '');
            if (empty($existing_secret)) {
                add_settings_error('securehold_wizard', 'webhook_secret_missing', __('A webhook endpoint already exists in Stripe for this URL, but Stripe does not return the signing secret again. Please copy the signing secret (whsec_) from Stripe and paste it in the Webhook Secret field.', 'securehold-security-deposit-holds'), 'error');
                return;
            }
        }
        if (!empty($result['cleanup_warning'])) {
            add_settings_error('securehold_wizard', 'webhook_cleanup_warning', __('The new webhook is active, but an old SecureHold endpoint could not be removed from Stripe. You can delete it manually in the Stripe Dashboard.', 'securehold-security-deposit-holds'), 'warning');
        }
        // Success messaging (optional: differentiate reused vs created)
        if (!empty($result['reused'])) {
            add_settings_error('securehold_wizard', 'webhook_updated', __('Webhook endpoint updated successfully.', 'securehold-security-deposit-holds'), 'success');
        } else {
            add_settings_error('securehold_wizard', 'webhook_success', __('Webhook configured automatically!', 'securehold-security-deposit-holds'), 'success');
        }
    }
    private function save_webhook_secret()
    {
        $secret = isset($_POST['webhook_secret']) ? sanitize_text_field(wp_unslash($_POST['webhook_secret'])) : '';
        if (empty($secret)) {
            add_settings_error('securehold_wizard', 'webhook_empty', __('Webhook secret is required.', 'securehold-security-deposit-holds'), 'error');
            return;
        }
        if (\strpos($secret, 'whsec_') !== 0) {
            add_settings_error('securehold_wizard', 'webhook_invalid', __('Invalid webhook secret format. It should start with whsec_.', 'securehold-security-deposit-holds'), 'error');
            return;
        }
        update_option('securehold_webhook_secret', $secret);
        add_settings_error('securehold_wizard', 'webhook_saved', __('Webhook secret saved successfully.', 'securehold-security-deposit-holds'), 'success');
    }
    /**
     * Render wizard interface
     */
    public function render_wizard()
    {
        $current_step = isset($_GET['step']) ? \intval($_GET['step']) : 1;
        // Enqueue step-bar centering script for all steps (mobile only — JS guards < 783px)
        wp_enqueue_script('securehold-wizard-step-center', \SECUREHOLD_PLUGIN_URL . 'assets/js/wizard-step-center.js', array(), \SECUREHOLD_VERSION, \true);
        // Enqueue test assets on complete step
        if ($current_step === 7) {
            // Suppress the Welcome modal once the user reaches the final wizard step.
            // Uses the modal-specific dismissal flag only — full setup completion is still
            // gated on the "Complete Setup" form submission at the bottom of step 7.
            if (!get_option('securehold_setup_modal_dismissed')) {
                update_option('securehold_setup_modal_dismissed', \true);
            }
            wp_enqueue_style('securehold-wizard-test', \SECUREHOLD_PLUGIN_URL . 'assets/css/wizard-test.css', array(), \SECUREHOLD_VERSION);
            wp_enqueue_script('securehold-wizard-test', \SECUREHOLD_PLUGIN_URL . 'assets/js/wizard-test.js', array('jquery'), \SECUREHOLD_VERSION, \true);
            wp_localize_script('securehold-wizard-test', 'secureholdWizardTest', array('nonce' => wp_create_nonce('securehold_test_config'), 'testingText' => __('Testing...', 'securehold-security-deposit-holds'), 'successText' => __('✅ Test Passed!', 'securehold-security-deposit-holds'), 'errorText' => __('❌ Test Failed', 'securehold-security-deposit-holds'), 'errorLabel' => __('Error', 'securehold-security-deposit-holds'), 'ajaxErrorText' => __('Unable to run test. Please check your configuration.', 'securehold-security-deposit-holds')));
        }
        require_once \SECUREHOLD_PLUGIN_DIR . 'admin/views/setup-wizard.php';
    }
    /**
     * Get wizard steps
     */
    public static function get_steps()
    {
        return array(1 => array('title' => __('Welcome', 'securehold-security-deposit-holds'), 'desc' => __('Get started with SecureHold WP', 'securehold-security-deposit-holds')), 2 => array('title' => __('Dependencies', 'securehold-security-deposit-holds'), 'desc' => __('Install required plugins', 'securehold-security-deposit-holds')), 3 => array('title' => __('WooCommerce', 'securehold-security-deposit-holds'), 'desc' => __('Configure account settings', 'securehold-security-deposit-holds')), 4 => array('title' => __('Stripe SDK', 'securehold-security-deposit-holds'), 'desc' => __('Automatic installation', 'securehold-security-deposit-holds')), 5 => array('title' => __('API Keys', 'securehold-security-deposit-holds'), 'desc' => __('Connect your Stripe account', 'securehold-security-deposit-holds')), 6 => array('title' => __('Webhook', 'securehold-security-deposit-holds'), 'desc' => __('Automatic configuration', 'securehold-security-deposit-holds')), 7 => array('title' => __('Complete', 'securehold-security-deposit-holds'), 'desc' => __('You\'re all set!', 'securehold-security-deposit-holds')));
    }
    /**
     * Complete SecureHold flow test (AJAX manager) - SECURE & FULL FLOW
     */
    public function test_stripe_configuration()
    {
        check_ajax_referer('securehold_test_config', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json(array('success' => \false, 'steps' => array(array('name' => 'Permissions', 'status' => 'error', 'message' => 'You do not have permission to run this test.'))));
        }
        // Load error handler
        require_once \SECUREHOLD_PLUGIN_DIR . 'includes/class-securehold-wp-error-handler.php';
        $results = array('success' => \true, 'steps' => array());
        // Step 0: Pre-validation
        $validation_errors = Securehold_Error_Handler::validate_configuration();
        if (!empty($validation_errors)) {
            $results['success'] = \false;
            $results['steps'] = $validation_errors;
            wp_send_json($results);
            return;
        }
        $test_order_id = null;
        $test_customer_id = null;
        $test_payment_intent_id = null;
        $test_hold_id = null;
        // Every resource this run creates is recorded here the moment it exists, and
        // mirrored to a short-lived option so an interrupted run (timeout, fatal) can
        // be recovered by the next run. The single `finally` below consumes it.
        $cleanup = array('run_id' => \function_exists('wp_generate_uuid4') ? \wp_generate_uuid4() : \uniqid('run', \true), 'started' => \time(), 'product_id' => 0, 'order_id' => 0, 'payment_intent_id' => '', 'customer_id' => '');
        $test_completed = \false;
        $cleanup_steps = array();
        try {
            // Step 1: Check dependencies
            if (!\class_exists('WooCommerce') && !\defined('WC_VERSION')) {
                throw new \Exception('WooCommerce not active');
            }
            if (!\class_exists('SecureHoldWP\Vendor\Stripe\Stripe')) {
                throw new \Exception('Stripe SDK not loaded');
            }
            $results['steps'][] = array('name' => 'Dependencies', 'status' => 'success', 'message' => 'WooCommerce and Stripe SDK loaded');
            // Step 2: Load Stripe credentials
            $mode = get_option('securehold_stripe_mode', 'test');
            $secret_key = $mode === 'test' ? get_option('securehold_stripe_test_secret_key') : get_option('securehold_stripe_live_secret_key');
            if (empty($secret_key)) {
                throw new \Exception('❌ Stripe API keys are not configured. Please go to SecureHold WP → Settings and enter your ' . \ucfirst($mode) . ' Secret Key.');
            }
            \SecureHoldWP\Vendor\Stripe\Stripe::setApiKey($secret_key);
            // Recover leftovers of earlier interrupted runs before creating anything new.
            // Done after the API key is set so recorded Stripe resources can be released.
            $this->purge_stale_test_artifacts($cleanup['run_id']);
            $this->persist_cleanup_state($cleanup);
            $results['steps'][] = array('name' => 'Stripe API', 'status' => 'success', 'message' => 'Connected to Stripe (' . $mode . ' mode)');
            // Step 3: Create Stripe customer
            $stripe_customer = \SecureHoldWP\Vendor\Stripe\Customer::create(array('email' => 'test-' . \time() . '@securehold-test.com', 'name' => 'SecureHold WP Test User', 'description' => 'SecureHold WP Setup Test', 'metadata' => array('test' => 'true', 'source' => 'setup_wizard')));
            $test_customer_id = $stripe_customer->id;
            $cleanup['customer_id'] = $stripe_customer->id;
            $this->persist_cleanup_state($cleanup);
            $results['steps'][] = array('name' => 'Stripe Customer', 'status' => 'success', 'message' => 'Created: ' . $stripe_customer->id);
            // Step 4: Use Stripe TEST Payment Method (CORRECTIF SÉCURITÉ)
            // Au lieu d'utiliser un numéro de carte brute, on utilise le token de test officiel
            $payment_method_id = 'pm_card_visa';
            // On attache ce moyen de paiement au client pour simuler un "Client enregistré"
            $payment_method = \SecureHoldWP\Vendor\Stripe\PaymentMethod::retrieve($payment_method_id);
            $payment_method->attach(['customer' => $stripe_customer->id]);
            $results['steps'][] = array('name' => 'Payment Method', 'status' => 'success', 'message' => 'Test Card Attached (Secure Token)');
            // Step 5: Create WooCommerce test order
            $order = wc_create_order();
            // Record the order immediately, then tag it so a recovery run can prove it is ours.
            $test_order_id = $order->get_id();
            $cleanup['order_id'] = $test_order_id;
            $order->update_meta_data('_securehold_wizard_run', $cleanup['run_id']);
            $order->save();
            $this->persist_cleanup_state($cleanup);
            $product = $this->get_or_create_test_product($cleanup['run_id']);
            $cleanup['product_id'] = $product->get_id();
            $this->persist_cleanup_state($cleanup);
            $order->add_product($product, 1);
            $order->set_billing_email('test-' . \time() . '@securehold-test.com');
            $order->set_billing_first_name('SecureHold');
            $order->set_billing_last_name('Test');
            $order->calculate_totals();
            $test_order_id = $order->get_id();
            $results['steps'][] = array('name' => 'WooCommerce Order', 'status' => 'success', 'message' => 'Order #' . $test_order_id . ' created ($' . $order->get_total() . ')');
            // Step 6: Create Security Deposit (Hold) - CORRECTIF
            // On crée une intention avec capture_method = manual pour simuler une caution
            $payment_intent = \SecureHoldWP\Vendor\Stripe\PaymentIntent::create(array(
                'amount' => \intval($order->get_total() * 100),
                'currency' => \strtolower($order->get_currency()),
                'customer' => $stripe_customer->id,
                'payment_method' => $payment_method_id,
                // Utilisation du token ID
                'confirm' => \true,
                'off_session' => \true,
                // Simule une transaction automatique
                'capture_method' => 'manual',
                // <--- C'EST LA CLÉ : Crée une caution, pas un débit
                'description' => 'Order #' . $test_order_id . ' - SecureHold WP Test',
                'metadata' => array('order_id' => $test_order_id, 'securehold_test' => 'true'),
            ));
            $test_payment_intent_id = $payment_intent->id;
            $cleanup['payment_intent_id'] = $payment_intent->id;
            $this->persist_cleanup_state($cleanup);
            // VERIFICATION 1 : L'empreinte est-elle créée (statut requires_capture) ?
            if ($payment_intent->status === 'requires_capture') {
                $results['steps'][] = array('name' => 'Create Hold', 'status' => 'success', 'message' => '✅ Funds successfully held (Authorized only)');
                // Mettre à jour la commande comme si l'empreinte était faite
                $order->update_meta_data('_stripe_customer_id', $stripe_customer->id);
                $order->update_meta_data('_stripe_source_id', $payment_method->id);
                $order->update_meta_data('_stripe_intent_id', $payment_intent->id);
                $order->update_meta_data('_stripe_charge_captured', 'no');
                // Important : non capturé
                $order->update_meta_data('_stripe_payment_method_id', $payment_method->id);
                $order->save();
                // Step 7: Test Capture (Transform Hold into Charge)
                // Cela prouve que vous pouvez récupérer l'argent si besoin
                $payment_intent->capture();
                // On rafraîchit l'objet pour avoir le nouveau statut
                $payment_intent = \SecureHoldWP\Vendor\Stripe\PaymentIntent::retrieve($test_payment_intent_id);
                if ($payment_intent->status === 'succeeded') {
                    $results['steps'][] = array('name' => 'Test Capture', 'status' => 'success', 'message' => '✅ Hold successfully captured (Money charged)');
                    // Mise à jour finale de la commande
                    $order->payment_complete($payment_intent->id);
                    $order->update_meta_data('_stripe_charge_captured', 'yes');
                    $order->save();
                } else {
                    throw new \Exception('Capture failed. Status: ' . $payment_intent->status);
                }
            } else {
                // Si le statut est 'succeeded' direct, c'est que c'était un débit immédiat, pas une caution
                throw new \Exception('Hold failed. Status was "' . $payment_intent->status . '" instead of "requires_capture". Check Stripe settings.');
            }
            // Step 8: Verify order metadata
            $metadata_check = array('_stripe_customer_id' => $order->get_meta('_stripe_customer_id'), '_stripe_intent_id' => $order->get_meta('_stripe_intent_id'), '_stripe_payment_method_id' => $order->get_meta('_stripe_payment_method_id'));
            $metadata_complete = !empty($metadata_check['_stripe_customer_id']) && !empty($metadata_check['_stripe_intent_id']) && !empty($metadata_check['_stripe_payment_method_id']);
            if ($metadata_complete) {
                $results['steps'][] = array('name' => 'Order Metadata', 'status' => 'success', 'message' => '✅ All required Stripe metadata present');
            } else {
                throw new \Exception('Missing required Stripe metadata on order');
            }
            // Step 9: Check if SecureHold database works
            global $wpdb;
            $hold_table = $wpdb->prefix . 'securehold_holds';
            if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $wpdb->esc_like($hold_table))) === $hold_table) {
                $results['steps'][] = array('name' => 'SecureHold WP Database', 'status' => 'success', 'message' => 'Database table ready for deposits');
            } else {
                $results['steps'][] = array('name' => 'SecureHold WP Database', 'status' => 'warning', 'message' => 'Database table not found. Activate SecureHold WP to create it.');
            }
            // Step 10: Test webhook configuration
            $webhook_secret = get_option('securehold_webhook_secret');
            if (!empty($webhook_secret)) {
                $results['steps'][] = array('name' => 'Webhook', 'status' => 'success', 'message' => 'Webhook configured and ready');
            } else {
                $results['steps'][] = array('name' => 'Webhook', 'status' => 'warning', 'message' => 'Webhook not configured (recommended for production)');
            }
            // Steps 11-13 (payment, customer, order, product cleanup) run in the
            // `finally` block below so they also run after any failure.
            $test_completed = \true;
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\AuthenticationException $e) {
            // Invalid API key
            $results['success'] = \false;
            $error_info = Securehold_Error_Handler::get_stripe_error_message($e);
            $results['steps'][] = $error_info;
            Securehold_Error_Handler::log_error('Test Configuration - Authentication', $e->getMessage(), array('api_key_prefix' => \substr(get_option('securehold_stripe_test_secret_key'), 0, 15)));
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\PermissionException $e) {
            // Insufficient permissions
            $results['success'] = \false;
            $error_info = Securehold_Error_Handler::get_stripe_error_message($e);
            $results['steps'][] = $error_info;
            Securehold_Error_Handler::log_error('Test Configuration - Permission', $e->getMessage());
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\RateLimitException $e) {
            // Rate limit exceeded
            $results['success'] = \false;
            $error_info = Securehold_Error_Handler::get_stripe_error_message($e);
            $results['steps'][] = $error_info;
            Securehold_Error_Handler::log_error('Test Configuration - Rate Limit', $e->getMessage());
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\InvalidRequestException $e) {
            // Invalid parameters
            $results['success'] = \false;
            $error_info = Securehold_Error_Handler::get_stripe_error_message($e);
            $results['steps'][] = $error_info;
            Securehold_Error_Handler::log_error('Test Configuration - Invalid Request', $e->getMessage(), array('test_customer_id' => $test_customer_id, 'test_order_id' => $test_order_id));
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\CardException $e) {
            // Card declined or invalid
            $results['success'] = \false;
            $error_info = Securehold_Error_Handler::get_stripe_error_message($e);
            $results['steps'][] = $error_info;
            Securehold_Error_Handler::log_error('Test Configuration - Card Error', $e->getMessage(), array('decline_code' => \method_exists($e, 'getDeclineCode') ? $e->getDeclineCode() : 'unknown'));
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\ApiConnectionException $e) {
            // Network connection error
            $results['success'] = \false;
            $error_info = Securehold_Error_Handler::get_stripe_error_message($e);
            $results['steps'][] = $error_info;
            Securehold_Error_Handler::log_error('Test Configuration - Connection', $e->getMessage());
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\ApiErrorException $e) {
            // Stripe API error
            $results['success'] = \false;
            $error_info = Securehold_Error_Handler::get_stripe_error_message($e);
            $results['steps'][] = $error_info;
            Securehold_Error_Handler::log_error('Test Configuration - API Error', $e->getMessage());
        } catch (\Exception $e) {
            // Generic exception
            $results['success'] = \false;
            $error_info = Securehold_Error_Handler::get_stripe_error_message($e);
            $results['steps'][] = $error_info;
            Securehold_Error_Handler::log_error('Test Configuration - Generic', $e->getMessage(), array('exception_class' => \get_class($e)));
        } catch (\Throwable $e) {
            // PHP 7+ fatal-style errors (Error, TypeError, ParseError, etc.) are not
            // caught by catch(Exception). Without this block they escape to a PHP error
            // page, producing non-JSON output that triggers the JS generic fallback.
            $results['success'] = \false;
            $results['steps'][] = array('name' => 'Internal Error', 'status' => 'error', 'message' => esc_html($e->getMessage()));
            Securehold_Error_Handler::log_error('Test Configuration - Fatal', $e->getMessage(), array('exception_class' => \get_class($e)));
        } finally {
            try {
                $cleanup_steps = $this->cleanup_test_resources($cleanup);
            } catch (\Throwable $cleanup_error) {
                $cleanup_steps = array(array('name' => 'Cleanup', 'status' => 'warning', 'message' => 'Cleanup could not complete: ' . esc_html($cleanup_error->getMessage())));
            }
        }
        $cleanup_ok = \true;
        foreach ($cleanup_steps as $cleanup_step) {
            $results['steps'][] = $cleanup_step;
            if (isset($cleanup_step['status']) && 'success' !== $cleanup_step['status']) {
                $cleanup_ok = \false;
            }
        }
        if ($test_completed) {
            $results['steps'][] = $cleanup_ok ? array('name' => 'Test Complete', 'status' => 'success', 'message' => '🎉 All tests passed! SecureHold WP is ready for production.') : array('name' => 'Test Complete', 'status' => 'warning', 'message' => 'The checks passed, but some test data could not be removed automatically (see cleanup steps above). It will be retried on the next run.');
        }
        wp_send_json($results);
    }
    /** Option holding the in-flight run's resources, so an interrupted run is recoverable. */
    const TEST_RUN_OPTION = 'securehold_wizard_test_run';
    /** Marker meta set on every product created by the configuration test. */
    const TEST_PRODUCT_META = '_securehold_test_product';
    /** Per-run token written on the test product and order. */
    const TEST_RUN_META = '_securehold_wizard_run';
    const TEST_SKU_PREFIX = 'securehold-wizard-test-';
    /** Name used by the pre-3.5.2 get-or-create product. */
    const LEGACY_TEST_PRODUCT_NAME = 'SecureHold WP Test Product';
    /** A recorded run older than this (seconds) is considered interrupted. */
    const TEST_RUN_STALE_AFTER = 600;
    /**
     * Mirror the cleanup state to a short-lived option (autoload off).
     */
    private function persist_cleanup_state(array $cleanup)
    {
        update_option(self::TEST_RUN_OPTION, $cleanup, \false);
    }
    /**
     * Release every resource recorded in $cleanup. Each resource has its own
     * try/catch so one failure never blocks the others. Never throws.
     *
     * @return array[] Result steps (status success|warning).
     */
    private function cleanup_test_resources(array $cleanup)
    {
        $steps = array();
        $run_id = isset($cleanup['run_id']) ? (string) $cleanup['run_id'] : '';
        $failed = \false;
        $fail = function ($name, $what, \Throwable $e) use (&$steps, &$failed) {
            $failed = \true;
            $steps[] = array('name' => $name, 'status' => 'warning', 'message' => $what . ' could not be removed: ' . esc_html($e->getMessage()));
        };
        // 1. PaymentIntent: cancel the authorization, or refund if it was captured.
        if (!empty($cleanup['payment_intent_id'])) {
            try {
                $intent = \SecureHoldWP\Vendor\Stripe\PaymentIntent::retrieve($cleanup['payment_intent_id']);
                if ('requires_capture' === $intent->status) {
                    $intent->cancel();
                    $steps[] = array('name' => 'Cleanup (Payment)', 'status' => 'success', 'message' => 'Test authorization cancelled');
                } elseif ('succeeded' === $intent->status) {
                    \SecureHoldWP\Vendor\Stripe\Refund::create(array('payment_intent' => $cleanup['payment_intent_id']));
                    $steps[] = array('name' => 'Cleanup (Payment)', 'status' => 'success', 'message' => 'Test payment fully refunded');
                } else {
                    $steps[] = array('name' => 'Cleanup (Payment)', 'status' => 'success', 'message' => 'Nothing to release (status: ' . esc_html((string) $intent->status) . ')');
                }
            } catch (\Throwable $e) {
                $fail('Cleanup (Payment)', 'Test payment', $e);
            }
        }
        // 2. Stripe customer.
        if (!empty($cleanup['customer_id'])) {
            try {
                \SecureHoldWP\Vendor\Stripe\Customer::retrieve($cleanup['customer_id'])->delete();
                $steps[] = array('name' => 'Cleanup (Customer)', 'status' => 'success', 'message' => 'Test customer deleted');
            } catch (\Throwable $e) {
                $fail('Cleanup (Customer)', 'Test customer', $e);
            }
        }
        // 3. WooCommerce order: CRUD delete (HPOS-safe), only if it carries this run's token.
        if (!empty($cleanup['order_id'])) {
            try {
                $order = wc_get_order($cleanup['order_id']);
                if (!$order) {
                    $steps[] = array('name' => 'Cleanup (Order)', 'status' => 'success', 'message' => 'Test order already removed');
                } elseif ('' === $run_id || (string) $order->get_meta(self::TEST_RUN_META) !== $run_id) {
                    throw new \Exception('order is not marked as belonging to this test run, left untouched');
                } else {
                    $order->delete(\true);
                    $steps[] = array('name' => 'Cleanup (Order)', 'status' => 'success', 'message' => 'Test order deleted');
                }
            } catch (\Throwable $e) {
                $fail('Cleanup (Order)', 'Test order', $e);
            }
        }
        // 4. Test product: force delete (never trash), marker and run token re-checked first.
        if (!empty($cleanup['product_id'])) {
            try {
                $product = wc_get_product($cleanup['product_id']);
                if (!$product) {
                    $steps[] = array('name' => 'Cleanup (Product)', 'status' => 'success', 'message' => 'Test product already removed');
                } elseif ('yes' !== (string) $product->get_meta(self::TEST_PRODUCT_META) || '' === $run_id || (string) $product->get_meta(self::TEST_RUN_META) !== $run_id) {
                    throw new \Exception('product is not marked as belonging to this test run, left untouched');
                } else {
                    $product->delete(\true);
                    $steps[] = array('name' => 'Cleanup (Product)', 'status' => 'success', 'message' => 'Test product deleted');
                }
            } catch (\Throwable $e) {
                $fail('Cleanup (Product)', 'Test product', $e);
            }
        }
        // 5. Forget the recorded run only when everything was released; otherwise the
        //    next run retries it.
        if (!$failed) {
            delete_option(self::TEST_RUN_OPTION);
        }
        return $steps;
    }
    /**
     * Recover leftovers of earlier runs: an interrupted run recorded in the option,
     * then marked test products. Failures are swallowed (best effort).
     *
     * @param string $active_run_id Run about to start; its products are never purged.
     */
    private function purge_stale_test_artifacts($active_run_id)
    {
        $protected_run = '';
        try {
            $recorded = get_option(self::TEST_RUN_OPTION, array());
            if (\is_array($recorded) && !empty($recorded['run_id']) && $recorded['run_id'] !== $active_run_id) {
                $age = \time() - (int) (isset($recorded['started']) ? $recorded['started'] : 0);
                if ($age >= self::TEST_RUN_STALE_AFTER) {
                    // cleanup_test_resources() clears the record itself, and only when
                    // every resource was released.
                    $this->cleanup_test_resources($recorded);
                } else {
                    // Probably still running in another admin session: hands off.
                    $protected_run = (string) $recorded['run_id'];
                }
            }
        } catch (\Throwable $e) {
            // best effort
        }
        try {
            $products = wc_get_products(array('status' => array('publish', 'draft', 'pending', 'private', 'future', 'trash'), 'limit' => -1, 'return' => 'objects', 'meta_query' => array(array('key' => self::TEST_PRODUCT_META, 'value' => 'yes'))));
        } catch (\Throwable $e) {
            return;
        }
        foreach ((array) $products as $product) {
            try {
                $decision = $this->classify_test_product($product, $protected_run);
                if (0 !== \strpos($decision, 'purge')) {
                    continue;
                }
                // Re-fetch and double-check the marker immediately before deleting.
                $fresh = wc_get_product($product->get_id());
                if ($fresh && 'yes' === (string) $fresh->get_meta(self::TEST_PRODUCT_META)) {
                    $fresh->delete(\true);
                }
            } catch (\Throwable $e) {
                // best effort
            }
        }
    }
    /**
     * Decide what to do with a marked product. Returns one of:
     *   purge_wizard_sku, purge_legacy       -> safe to force delete
     *   keep_unmarked, keep_active_run, keep_foreign, keep_in_use -> leave alone
     */
    private function classify_test_product($product, $protected_run = '')
    {
        if ('yes' !== (string) $product->get_meta(self::TEST_PRODUCT_META)) {
            return 'keep_unmarked';
        }
        if ('' !== $protected_run && (string) $product->get_meta(self::TEST_RUN_META) === $protected_run) {
            return 'keep_active_run';
        }
        if (0 === \strpos((string) $product->get_sku(), self::TEST_SKU_PREFIX)) {
            return 'purge_wizard_sku';
        }
        // Legacy product (pre-fix runs): exact name, marker, and never sold or ordered outside wizard orders.
        if (self::LEGACY_TEST_PRODUCT_NAME === $product->get_name() && '' === (string) $product->get_sku() && !$this->product_used_outside_wizard_orders($product->get_id())) {
            return 'purge_legacy';
        }
        return self::LEGACY_TEST_PRODUCT_NAME === $product->get_name() ? 'keep_in_use' : 'keep_foreign';
    }
    /**
     * True when any order outside the wizard's own test orders contains the product.
     * Fails closed: if the lookup cannot be trusted, the product counts as in use.
     */
    private function product_used_outside_wizard_orders($product_id)
    {
        global $wpdb;
        if (!isset($wpdb) || !\is_object($wpdb)) {
            return \true;
        }
        $order_ids = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT oi.order_id FROM {$wpdb->prefix}woocommerce_order_items oi\n             INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta im ON im.order_item_id = oi.order_item_id\n             WHERE im.meta_key = '_product_id' AND im.meta_value = %d", $product_id));
        if (!\is_array($order_ids)) {
            return \true;
        }
        foreach ($order_ids as $order_id) {
            $order = wc_get_order($order_id);
            if (!$order) {
                continue;
                // orphaned item rows of a deleted order
            }
            $is_wizard = '' !== (string) $order->get_meta(self::TEST_RUN_META) || '@securehold-test.com' === \substr((string) $order->get_billing_email(), -20);
            if (!$is_wizard) {
                return \true;
            }
        }
        return \false;
    }
    /**
     * Create a fresh test product for this run. Marker, token and unique SKU are
     * set before the first save() so the product is never persisted unmarked.
     *
     * @return WC_Product_Simple
     */
    private function get_or_create_test_product($run_id = '')
    {
        if ('' === $run_id) {
            $run_id = \function_exists('wp_generate_uuid4') ? \wp_generate_uuid4() : \uniqid('run', \true);
        }
        $product = new \WC_Product_Simple();
        $product->set_name(self::LEGACY_TEST_PRODUCT_NAME);
        $product->set_sku(self::TEST_SKU_PREFIX . $run_id);
        $product->set_regular_price(100);
        $product->set_virtual(\true);
        $product->set_catalog_visibility('hidden');
        $product->set_status('private');
        $product->update_meta_data(self::TEST_PRODUCT_META, 'yes');
        $product->update_meta_data(self::TEST_RUN_META, $run_id);
        $product->save();
        return $product;
    }
}
\class_alias('SecureHoldWP\Vendor\Securehold_Setup_Wizard', 'Securehold_Setup_Wizard', \false);
