<?php
/**
 * SecureHold Core — Main plugin orchestrator
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Securehold_Core {

    protected $loader;
    protected $plugin_name;
    protected $version;

    public function __construct() {
        $this->version = SECUREHOLD_VERSION;
        $this->plugin_name = 'securehold-stripe-deposits';
        
        $this->load_dependencies();
        $this->define_admin_hooks();
        $this->define_public_hooks();
    }
    
    private function load_dependencies() {
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-securehold-wp-loader.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/helpers.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/database/class-securehold-wp-db.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-securehold-wp-hold-state.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/stripe/class-securehold-wp-stripe.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/woocommerce/class-securehold-wp-woo.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/cron/class-securehold-wp-scheduler.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-securehold-wp-admin.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'admin/class-securehold-wp-admin-notices.php';
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-securehold-wp-telemetry.php';

        $this->loader = new Securehold_Loader();
    }
    
    private function define_admin_hooks() {
        $plugin_admin = new Securehold_Admin();
        $this->loader->add_action('admin_menu', $plugin_admin, 'add_plugin_admin_menu');
        $this->loader->add_action('admin_enqueue_scripts', $plugin_admin, 'enqueue_admin_assets');
        $this->loader->add_action('wp_ajax_securehold_test_config', $plugin_admin, 'ajax_test_config');
        $this->loader->add_action('admin_post_securehold_reset_wizard', $plugin_admin, 'handle_reset_wizard');
        $this->loader->add_action('admin_post_securehold_export_support_bundle', $plugin_admin, 'handle_export_support_bundle');

        // Configuration warnings. The class was loaded but never instantiated,
        // so this notice had never been able to display on any install.
        $plugin_notices = new Securehold_Admin_Notices();
        $this->loader->add_action('admin_notices', $plugin_notices, 'show_configuration_warnings');
        $this->loader->add_action('admin_notices', $plugin_notices, 'show_failed_hold_warning');
        $this->loader->add_action('admin_post_securehold_dismiss_hold_failure', $plugin_notices, 'handle_dismiss_hold_failure');

        // Opt-in usage telemetry — self-registers its own hooks (notice,
        // AJAX, cron), same pattern as PRO's Securehold_License_Manager.
        new Securehold_Wp_Telemetry();
    }
    
    private function define_public_hooks() {
        // Instantiate SecureHold_Woo so its constructor calls define_public_hooks(),
        // which registers add_filter('woocommerce_email_classes', ...) and other WC hooks.
        // Without this, the WC email classes never appear in WC > Settings > Emails.
        new SecureHold_Woo();

        $scheduler = new Securehold_Scheduler();

        // Ensure auto-release cron is correctly scheduled/unscheduled based on settings
        Securehold_Scheduler::schedule_auto_release_cron();
        
        // 1. Déclencheurs de paiement standard
        $this->loader->add_action('woocommerce_payment_complete', $scheduler, 'create_hold_for_order');
        
        // 2. Déclencheurs de statut (Processing/Completed)
        $this->loader->add_action('woocommerce_order_status_processing', $scheduler, 'create_hold_for_order');
        $this->loader->add_action('woocommerce_order_status_completed', $scheduler, 'create_hold_for_order');
        
        // 3. Déclencheur générique de changement de statut (Pour la stratégie "By Status")
        // Note: create_hold_for_order accepte $order_id en 1er argument, ce qui correspond au hook WC
        $this->loader->add_action('woocommerce_order_status_changed', $scheduler, 'create_hold_for_order', 10, 1);

        // Orders closed in WooCommerce (cancelled / refunded): cancel the holds that do not
        // exist yet and their cron events. Failed is deliberately not hooked (recoverable).
        $this->loader->add_action('woocommerce_order_status_cancelled', $scheduler, 'cancel_pending_holds_for_closed_order');
        $this->loader->add_action('woocommerce_order_status_refunded', $scheduler, 'cancel_pending_holds_for_closed_order');

        // Permanent deletion: cancel the holds that can no longer be created. Trashing is
        // deliberately not hooked: a trashed order is vetoed live and can be restored.
        $this->loader->add_action('woocommerce_before_delete_order', $scheduler, 'cancel_pending_holds_for_deleted_order');

        // 4. Fast-path retry for 'missing_stripe_data': fires the moment WooCommerce
        // Stripe finishes persisting the payment method/charge data, instead of
        // waiting for the 30s WP-Cron fallback below to tick. Purely additive —
        // that scheduled fallback stays registered and unchanged.
        $this->loader->add_action('wc_gateway_stripe_process_response', $scheduler, 'maybe_fast_retry_missing_stripe_data', 10, 2);

        // A deposit needs a reusable Stripe payment method even when WooCommerce
        // has nothing to charge: ask WooCommerce to show its gateway on free carts
        // where a deposit applies (the Stripe gateway then saves the card with a
        // SetupIntent, no charge).
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-securehold-wp-payment-method-requirement.php';
        Securehold_Payment_Method_Requirement::register();

        // A failed / cancelled order never keeps an executable deposit (priority 1, before the creation hooks).
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-securehold-wp-order-state-guard.php';
        Securehold_Payable_Order_Guard::register();

        // Request-scoped bypass of Stripe Checkout Sessions for the SecureHold free-cart checkout.
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-securehold-wp-checkout-sessions-bypass.php';
        Securehold_Checkout_Sessions_Bypass::register();

        // Deposit Failure Gate — reacts to hold failures after the Scheduler runs.
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/class-securehold-wp-deposit-gate.php';
        new Securehold_Deposit_Gate();

        // Webhooks Stripe
        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/stripe/class-securehold-wp-webhook.php';
        $webhook = new Securehold_Webhook();
        $this->loader->add_action('rest_api_init', $webhook, 'register_routes');
    }
    
    public function run() {
        $this->loader->run();
    }
    
    public function get_loader() {
        return $this->loader;
    }
}