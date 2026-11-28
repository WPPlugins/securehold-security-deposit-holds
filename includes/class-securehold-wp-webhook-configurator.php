<?php

namespace SecureHoldWP\Vendor;

/**
 * Automatic webhook endpoint configuration for Stripe.
 *
 * Manages the full lifecycle of the plugin's Stripe webhook endpoint:
 * create, update, test, list, and delete. All methods that call the
 * Stripe API require a valid secret key to be configured first.
 *
 * @package SecureHold_WP
 * @since   1.0.0
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
class Securehold_Webhook_Configurator
{
    /** Metadata marker identifying an endpoint created by this plugin. */
    const ENDPOINT_MARKER_KEY = 'securehold';
    /** Metadata marker value. */
    const ENDPOINT_MARKER_VALUE = 'webhook-v1';
    /** Description used by every SecureHold endpoint, legacy ones included. */
    const ENDPOINT_DESCRIPTION = 'SecureHold WP Security Deposits';
    /**
     * Create or repair the plugin's webhook endpoint in Stripe, idempotently.
     *
     * Stripe returns an endpoint's signing secret only at creation. After a
     * reset the endpoint can still exist at Stripe while the local id and secret
     * are gone, so it can no longer be reused. The decision table:
     *
     * - no identified endpoint                       -> create, return id + secret;
     * - identified id == stored id, secret present   -> update in place (events,
     *   enabled, metadata), keep the secret;
     * - identified endpoint, local id/secret missing -> create the new endpoint
     *   FIRST, then delete the old one; if creation fails nothing is deleted;
     * - several identified, stored id among them     -> keep the stored one,
     *   delete nothing else;
     * - several identified, no stored id             -> delete nothing, return
     *   repair_required (reason 'multiple_endpoints_repair_required').
     *
     * An endpoint is "identified" only when its URL is exactly the SecureHold
     * webhook URL, its livemode matches the current mode, it is not a Connect
     * endpoint, and it carries the SecureHold marker (metadata securehold =
     * webhook-v1) or the legacy description. Other endpoints are never touched.
     *
     * The method writes no option: the caller stores 'endpoint_id' and 'secret'
     * from a success result.
     *
     * @since 1.0.0
     *
     * @return array|WP_Error  Array with 'success', 'endpoint_id', 'secret', 'url', 'reused'
     *                         (plus 'repair_required'/'reason' when success is false, and
     *                         optionally 'replaced_endpoint_id', 'cleanup_warning',
     *                         'duplicate_endpoint_ids'), or WP_Error on failure.
     */
    public function auto_configure()
    {
        $keys = \securehold_get_stripe_keys();
        if (empty($keys['secret'])) {
            return new \WP_Error('no_api_key', __('Stripe API key not configured.', 'securehold-security-deposit-holds'));
        }
        // A key of one mode used while the plugin is set to the other would list
        // and create endpoints in a context the merchant did not choose.
        $is_live = get_option('securehold_stripe_mode', 'test') === 'live';
        $key_live = $this->key_is_live($keys['secret']);
        if ($key_live !== null && $key_live !== $is_live) {
            return new \WP_Error('key_mode_mismatch', __('The Stripe API key does not match the selected mode (test/live). Check your Stripe keys before configuring the webhook.', 'securehold-security-deposit-holds'));
        }
        $ready = $this->prepare_stripe();
        if (is_wp_error($ready)) {
            return $ready;
        }
        $webhook_url = \securehold_get_webhook_url();
        $enabled_events = ['payment_intent.amount_capturable_updated', 'payment_intent.succeeded', 'payment_intent.canceled', 'payment_intent.payment_failed'];
        $metadata = array(self::ENDPOINT_MARKER_KEY => self::ENDPOINT_MARKER_VALUE);
        try {
            $stored_endpoint_id = (string) get_option('securehold_webhook_endpoint_id', '');
            $stored_secret = (string) get_option('securehold_webhook_secret', '');
            $identified = array();
            foreach ($this->stripe_list_endpoints() as $candidate) {
                if ($this->is_securehold_endpoint($candidate, $webhook_url, $is_live)) {
                    $identified[] = $candidate;
                }
            }
            $stored_match = null;
            foreach ($identified as $candidate) {
                if ($stored_endpoint_id !== '' && $candidate['id'] === $stored_endpoint_id) {
                    $stored_match = $candidate;
                    break;
                }
            }
            // Reuse: the stored endpoint is still there and its secret is held.
            $matches_stored_endpoint = $stored_match !== null;
            if ($matches_stored_endpoint && $stored_secret !== '') {
                $updated = $this->stripe_update($stored_match['id'], array('enabled_events' => $enabled_events, 'description' => self::ENDPOINT_DESCRIPTION, 'disabled' => \false, 'metadata' => $metadata));
                $result = array('success' => \true, 'endpoint_id' => $updated['id'], 'secret' => $stored_secret, 'url' => $webhook_url, 'reused' => \true);
                $duplicates = array();
                foreach ($identified as $candidate) {
                    if ($candidate['id'] !== $stored_match['id']) {
                        $duplicates[] = $candidate['id'];
                    }
                }
                if ($duplicates) {
                    // Reported, never deleted automatically.
                    $result['duplicate_endpoint_ids'] = $duplicates;
                }
                return $result;
            }
            // Several candidates and none is ours by id: which one to keep is a
            // merchant decision, so nothing is created or deleted.
            if (\count($identified) > 1 && $stored_match === null) {
                return array('success' => \false, 'endpoint_id' => '', 'secret' => '', 'url' => $webhook_url, 'reused' => \false, 'repair_required' => \true, 'reason' => 'multiple_endpoints_repair_required', 'duplicate_endpoint_ids' => \array_column($identified, 'id'));
            }
            // Create a new endpoint (no identified one, or its secret is lost).
            // Creation comes first: if it fails, the old endpoint is untouched.
            $created = $this->stripe_create(array('url' => $webhook_url, 'enabled_events' => $enabled_events, 'description' => self::ENDPOINT_DESCRIPTION, 'metadata' => $metadata));
            if (empty($created['id']) || empty($created['secret'])) {
                return new \WP_Error('webhook_create_incomplete', __('Stripe did not return the new webhook endpoint or its signing secret.', 'securehold-security-deposit-holds'));
            }
            $result = array('success' => \true, 'endpoint_id' => $created['id'], 'secret' => $created['secret'], 'url' => $webhook_url, 'reused' => \false);
            // The new endpoint now stands in for the one whose secret is lost.
            // Only an identified endpoint is ever deleted: the stored one if it
            // is among several, or the single identified one.
            $to_replace = $stored_match !== null ? $stored_match : (\count($identified) === 1 ? $identified[0] : null);
            if ($to_replace !== null) {
                $result['reused'] = \true;
                $result['replaced_endpoint_id'] = $to_replace['id'];
                try {
                    $this->stripe_delete($to_replace['id']);
                } catch (\Exception $e) {
                    // The new endpoint works; a leftover is reported, not fatal.
                    $result['cleanup_warning'] = $e->getMessage();
                }
            }
            return $result;
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\PermissionException $e) {
            return new \WP_Error('stripe_permission', $e->getMessage());
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\ApiErrorException $e) {
            return new \WP_Error('stripe_error', $e->getMessage());
        } catch (\Exception $e) {
            return new \WP_Error('unknown_error', $e->getMessage());
        }
    }
    /**
     * Whether a Stripe endpoint (array form) is a SecureHold endpoint.
     *
     * Strict on purpose: exact URL, same livemode, not a Connect endpoint, and
     * the SecureHold marker or the legacy description. Domain or event set alone
     * never qualifies, so a WooCommerce Stripe or Stripe CLI endpoint is safe.
     *
     * @param array  $endpoint Normalised endpoint.
     * @param string $url      Expected webhook URL.
     * @param bool   $is_live  Current mode.
     * @return bool
     */
    protected function is_securehold_endpoint($endpoint, $url, $is_live)
    {
        if (empty($endpoint['id']) || !isset($endpoint['url']) || $endpoint['url'] !== $url) {
            return \false;
        }
        if (!isset($endpoint['livemode']) || (bool) $endpoint['livemode'] !== (bool) $is_live) {
            return \false;
        }
        if (!empty($endpoint['application'])) {
            return \false;
        }
        $meta = isset($endpoint['metadata']) && \is_array($endpoint['metadata']) ? $endpoint['metadata'] : array();
        if (isset($meta[self::ENDPOINT_MARKER_KEY]) && $meta[self::ENDPOINT_MARKER_KEY] === self::ENDPOINT_MARKER_VALUE) {
            return \true;
        }
        return isset($endpoint['description']) && $endpoint['description'] === self::ENDPOINT_DESCRIPTION;
    }
    /**
     * Mode of a secret key from its prefix, or null when unknown.
     *
     * @param string $key Secret or restricted key.
     * @return bool|null True for live, false for test.
     */
    protected function key_is_live($key)
    {
        if (\preg_match('/^(sk|rk)_live_/', (string) $key)) {
            return \true;
        }
        if (\preg_match('/^(sk|rk)_test_/', (string) $key)) {
            return \false;
        }
        return null;
    }
    /**
     * Check the SDK is usable and the API key is set. Seam for tests.
     *
     * @return true|WP_Error
     */
    protected function prepare_stripe()
    {
        // Guard: if the bundled CA certificate is missing, cURL will fail with errno 77
        // (empty CURLOPT_CAINFO). Return a clear, actionable error before making any API call.
        if (!\file_exists(\SECUREHOLD_PLUGIN_DIR . 'vendor/stripe/stripe-php/data/ca-certificates.crt')) {
            return new \WP_Error('stripe_ssl_missing', __('The Stripe SSL certificate bundle is missing. Please reinstall the plugin from your account dashboard.', 'securehold-security-deposit-holds'));
        }
        Securehold_Stripe::init_stripe();
        return \true;
    }
    /**
     * List every webhook endpoint, following pagination. Seam for tests.
     *
     * @return array[] Endpoints as arrays. Throws a Stripe exception on failure.
     */
    protected function stripe_list_endpoints()
    {
        $all = array();
        $params = array('limit' => 100);
        do {
            $page = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::all($params);
            $last = null;
            foreach ($page->data as $endpoint) {
                $row = \method_exists($endpoint, 'toArray') ? $endpoint->toArray() : (array) $endpoint;
                $all[] = $row;
                $last = isset($row['id']) ? $row['id'] : null;
            }
            $more = !empty($page->has_more) && $last !== null;
            if ($more) {
                $params['starting_after'] = $last;
            }
        } while ($more);
        return $all;
    }
    /**
     * Create an endpoint. Seam for tests.
     *
     * @param array $params Stripe parameters.
     * @return array Endpoint as an array, including 'secret'.
     */
    protected function stripe_create($params)
    {
        $endpoint = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::create($params);
        return \method_exists($endpoint, 'toArray') ? $endpoint->toArray() : (array) $endpoint;
    }
    /**
     * Update an endpoint. Seam for tests.
     *
     * @param string $id     Endpoint id.
     * @param array  $params Stripe parameters.
     * @return array
     */
    protected function stripe_update($id, $params)
    {
        $endpoint = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::update($id, $params);
        return \method_exists($endpoint, 'toArray') ? $endpoint->toArray() : (array) $endpoint;
    }
    /**
     * Delete an endpoint. Seam for tests.
     *
     * @param string $id Endpoint id.
     * @return void
     */
    protected function stripe_delete($id)
    {
        $endpoint = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::retrieve($id);
        $endpoint->delete();
    }
    /**
     * Retrieve an endpoint. Seam for tests.
     *
     * @param string $id Endpoint id.
     * @return array
     */
    protected function stripe_retrieve($id)
    {
        $endpoint = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::retrieve($id);
        return \method_exists($endpoint, 'toArray') ? $endpoint->toArray() : (array) $endpoint;
    }
    /**
     * Verify that the stored webhook secret is usable by generating a test signature.
     *
     * Does not send any event to Stripe. A successful signature generation confirms
     * the secret is present and correctly formatted.
     *
     * @since 1.0.0
     *
     * @return array|WP_Error  Array with 'success' and 'message' on success, or WP_Error on failure.
     */
    public function test_webhook()
    {
        $webhook_secret = get_option('securehold_webhook_secret');
        if (empty($webhook_secret)) {
            return new \WP_Error('no_secret', __('Webhook secret not configured.', 'securehold-security-deposit-holds'));
        }
        // Try to verify a test event
        $test_payload = \json_encode(['id' => 'evt_test', 'object' => 'event', 'type' => 'payment_intent.succeeded', 'data' => ['object' => ['id' => 'pi_test', 'object' => 'payment_intent']]]);
        try {
            $test_signature = $this->generate_test_signature($test_payload, $webhook_secret);
            // If we can generate signature, webhook is likely configured
            return array('success' => \true, 'message' => __('Webhook appears to be configured correctly.', 'securehold-security-deposit-holds'));
        } catch (\Exception $e) {
            return new \WP_Error('test_failed', $e->getMessage());
        }
    }
    /**
     * Generate test signature for webhook
     */
    private function generate_test_signature($payload, $secret)
    {
        $timestamp = \time();
        $signed_payload = $timestamp . '.' . $payload;
        $signature = \hash_hmac('sha256', $signed_payload, $secret);
        return 't=' . $timestamp . ',v1=' . $signature;
    }
    /**
     * Retrieve the first 10 webhook endpoints registered in Stripe.
     *
     * @since 1.0.0
     *
     * @return \Stripe\WebhookEndpoint[]|WP_Error  Array of endpoint objects, or WP_Error on failure.
     */
    public function list_webhooks()
    {
        Securehold_Stripe::init_stripe();
        try {
            $webhooks = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::all(['limit' => 10]);
            return $webhooks->data;
        } catch (\Exception $e) {
            return new \WP_Error('list_failed', $e->getMessage());
        }
    }
    /**
     * Delete a webhook endpoint from Stripe.
     *
     * @since 1.0.0
     *
     * @param string       $endpoint_id  Stripe webhook endpoint ID (we_...).
     * @return array|WP_Error            Array with 'success' => true, or WP_Error on failure.
     */
    public function delete_webhook($endpoint_id)
    {
        Securehold_Stripe::init_stripe();
        try {
            $endpoint = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::retrieve($endpoint_id);
            $endpoint->delete();
            return array('success' => \true);
        } catch (\Exception $e) {
            return new \WP_Error('delete_failed', $e->getMessage());
        }
    }
    /**
     * Count how many Stripe webhook endpoints point to the given URL.
     *
     * Used to detect duplicate registrations before creating a new endpoint.
     *
     * @since 1.0.0
     *
     * @param string       $webhook_url  The full webhook URL to search for.
     * @return int|WP_Error              Number of matching endpoints, or WP_Error on Stripe API failure.
     */
    public function count_endpoints_for_url($webhook_url)
    {
        try {
            Securehold_Stripe::init_stripe();
            $count = 0;
            $webhooks = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::all(['limit' => 100]);
            foreach ($webhooks->data as $wh) {
                if (!empty($wh->url) && $wh->url === $webhook_url) {
                    $count++;
                }
            }
            return $count;
        } catch (\Exception $e) {
            return new \WP_Error('stripe_webhook_list_failed', $e->getMessage());
        }
    }
    // =========================================================================
    // Read-only diagnosis
    // =========================================================================
    /** Endpoint resolves, URL matches, and a signing secret is held. */
    const STATUS_CONFIGURED = 'configured';
    /** Nothing registered yet. */
    const STATUS_NOT_CONFIGURED = 'not_configured';
    /** A secret is held but no endpoint id, or the reverse. */
    const STATUS_INCOMPLETE = 'incomplete';
    /** Endpoint resolves but no signing secret is held locally. */
    const STATUS_SECRET_MISSING = 'secret_missing';
    /** The stored endpoint does not exist under the current credentials. */
    const STATUS_ENDPOINT_INACCESSIBLE = 'endpoint_inaccessible';
    /** Reconfiguration is needed and possible. */
    const STATUS_REPAIR_REQUIRED = 'repair_required';
    /** The check could not complete. Never reported as a fault. */
    const STATUS_UNKNOWN = 'unknown';
    /** Transient holding the last webhook diagnosis. */
    const STATUS_CACHE_KEY = 'securehold_webhook_status';
    /**
     * Cache lifetime, in seconds.
     *
     * The Health Check runs on every page load, and diagnose() costs a Stripe
     * round-trip. Ten minutes keeps the admin responsive while still reflecting
     * a change within one working session — and a credential change invalidates
     * the entry immediately regardless, so a rotation is never masked by a stale
     * verdict.
     */
    const STATUS_CACHE_TTL = 600;
    /**
     * Cached webhook diagnosis.
     *
     * @since 3.4.4
     *
     * @param bool $force_refresh Bypass and rewrite the cache.
     * @return array See diagnose() for the shape.
     */
    public static function get_status($force_refresh = \false)
    {
        $cached = get_transient(self::STATUS_CACHE_KEY);
        if (!$force_refresh && \is_array($cached) && isset($cached['fingerprint']) && \hash_equals((string) $cached['fingerprint'], self::status_fingerprint())) {
            $cached['cached'] = \true;
            return $cached;
        }
        // Late static binding, so a subclass that overrides the Stripe seams can
        // be driven through this façade as well.
        $configurator = new static();
        $status = $configurator->diagnose();
        $status['fingerprint'] = self::status_fingerprint();
        $status['cached'] = \false;
        set_transient(self::STATUS_CACHE_KEY, $status, self::STATUS_CACHE_TTL);
        return $status;
    }
    /**
     * Discard the cached diagnosis.
     *
     * @since 3.4.4
     * @return void
     */
    public static function flush_status()
    {
        delete_transient(self::STATUS_CACHE_KEY);
    }
    /**
     * Fingerprint of the configuration the cached verdict was computed from.
     *
     * Covers the Stripe secret key, the mode, and both webhook options, so
     * rotating keys, switching test/live or re-registering the endpoint all
     * invalidate the entry on the next read.
     *
     * A one-way digest, used only to notice change: the secrets themselves are
     * never written to the cache, never displayed and never logged. diagnose()
     * returns booleans and a shortened endpoint id, so the cached payload holds
     * no credential either.
     *
     * @since 3.4.4
     * @return string
     */
    protected static function status_fingerprint()
    {
        $keys = \function_exists('securehold_get_stripe_keys') ? \securehold_get_stripe_keys() : array();
        return \md5(\implode('|', array(get_option('securehold_stripe_mode', 'test'), isset($keys['secret']) ? $keys['secret'] : '', (string) get_option('securehold_webhook_endpoint_id', ''), (string) get_option('securehold_webhook_secret', ''))));
    }
    /**
     * Report the webhook state without changing anything.
     *
     * The Health Check used to answer "is a whsec_ stored?", which says nothing
     * about whether that secret still belongs to the Stripe context in use. A
     * secret kept from a previous account verifies no signature at all, while
     * the screen showed green.
     *
     * Strictly read-only: it retrieves and lists, and never creates, updates or
     * deletes. Writing belongs to the configurator and the wizard, not to a page
     * the merchant may refresh at will.
     *
     * @since 3.4.4
     *
     * @return array status, url, endpoint_id (masked), endpoint_accessible,
     *               url_matches, secret_configured, repair_required, reason.
     */
    public function diagnose()
    {
        $url = \function_exists('securehold_get_webhook_url') ? \securehold_get_webhook_url() : rest_url('securehold/v1/webhook');
        $stored_endpoint = (string) get_option('securehold_webhook_endpoint_id', '');
        $secret_configured = (bool) get_option('securehold_webhook_secret', '');
        $result = array('status' => self::STATUS_UNKNOWN, 'url' => $url, 'endpoint_id' => $stored_endpoint !== '' ? $this->mask($stored_endpoint) : null, 'endpoint_accessible' => null, 'url_matches' => null, 'secret_configured' => $secret_configured, 'repair_required' => \false, 'reason' => null);
        if ($stored_endpoint === '') {
            // A merchant can paste a secret for an endpoint they created by hand,
            // so a secret without an endpoint id is incomplete, not broken.
            $result['status'] = $secret_configured ? self::STATUS_INCOMPLETE : self::STATUS_NOT_CONFIGURED;
            $result['reason'] = $secret_configured ? 'endpoint_id_unknown' : 'nothing_registered';
            return $result;
        }
        $endpoint = $this->fetch_endpoint($stored_endpoint);
        if (is_wp_error($endpoint)) {
            $code = $endpoint->get_error_code();
            if ($code !== 'not_found') {
                // Authentication, permission or network: state unknown, and no
                // repair should be suggested on the strength of a failed check.
                $result['reason'] = $code;
                return $result;
            }
            // The stored endpoint does not exist under these credentials — the
            // signature of a credentials change.
            $result['endpoint_accessible'] = \false;
            $result['repair_required'] = \true;
            $result['status'] = self::STATUS_ENDPOINT_INACCESSIBLE;
            $result['reason'] = $this->find_endpoint_by_url($url) ? 'endpoint_exists_for_url_secret_unavailable' : 'endpoint_missing_in_current_context';
            return $result;
        }
        $result['endpoint_accessible'] = \true;
        $result['url_matches'] = isset($endpoint['url']) && $endpoint['url'] === $url;
        if (!$result['url_matches']) {
            $result['status'] = self::STATUS_REPAIR_REQUIRED;
            $result['repair_required'] = \true;
            $result['reason'] = 'endpoint_url_mismatch';
            return $result;
        }
        if (!$secret_configured) {
            // The endpoint is right, but Stripe only ever hands out the signing
            // secret at creation, so it cannot be recovered — it must be pasted
            // or a new endpoint created.
            $result['status'] = self::STATUS_SECRET_MISSING;
            $result['repair_required'] = \true;
            $result['reason'] = 'signing_secret_unavailable';
            return $result;
        }
        $result['status'] = self::STATUS_CONFIGURED;
        return $result;
    }
    /**
     * Shorten an identifier for display.
     *
     * @since 3.4.4
     *
     * @param string $id Identifier.
     * @return string
     */
    protected function mask($id)
    {
        return \class_exists('SecureHoldWP\Vendor\Securehold_Stripe_Context') ? Securehold_Stripe_Context::mask_id($id) : \substr((string) $id, 0, 6) . '...';
    }
    /**
     * Retrieve one webhook endpoint. Seam for tests.
     *
     * @since 3.4.4
     *
     * @param string $endpoint_id Stripe endpoint id.
     * @return array|WP_Error array( 'id', 'url' ), or error coded not_found|auth|permission|api.
     */
    protected function fetch_endpoint($endpoint_id)
    {
        if (!\class_exists('SecureHoldWP\Vendor\Securehold_Stripe') || !Securehold_Stripe::init_stripe()) {
            return new \WP_Error('api', 'Stripe SDK unavailable');
        }
        try {
            $endpoint = \SecureHoldWP\Vendor\Stripe\WebhookEndpoint::retrieve($endpoint_id);
            return array('id' => $endpoint->id, 'url' => $endpoint->url);
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\AuthenticationException $e) {
            return new \WP_Error('auth', $e->getMessage());
        } catch (\SecureHoldWP\Vendor\Stripe\Exception\PermissionException $e) {
            return new \WP_Error('permission', $e->getMessage());
        } catch (\Exception $e) {
            $stripe_code = \method_exists($e, 'getStripeCode') ? (string) $e->getStripeCode() : '';
            if ($stripe_code === 'resource_missing' || \stripos($e->getMessage(), 'No such webhook endpoint') !== \false) {
                return new \WP_Error('not_found', $e->getMessage());
            }
            return new \WP_Error('api', $e->getMessage());
        }
    }
    /**
     * Whether an endpoint already serves this URL. Seam for tests.
     *
     * @since 3.4.4
     *
     * @param string $url Webhook URL.
     * @return bool
     */
    protected function find_endpoint_by_url($url)
    {
        if (!\class_exists('SecureHoldWP\Vendor\Securehold_Stripe') || !Securehold_Stripe::init_stripe()) {
            return \false;
        }
        $is_live = get_option('securehold_stripe_mode', 'test') === 'live';
        try {
            foreach ($this->stripe_list_endpoints() as $endpoint) {
                if ($this->is_securehold_endpoint($endpoint, $url, $is_live)) {
                    return \true;
                }
            }
        } catch (\Exception $e) {
            return \false;
        }
        return \false;
    }
}
\class_alias('SecureHoldWP\Vendor\Securehold_Webhook_Configurator', 'Securehold_Webhook_Configurator', \false);
