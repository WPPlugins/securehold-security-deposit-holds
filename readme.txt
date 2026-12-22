=== SecureHold Security Deposit Holds with Stripe for WooCommerce ===
Contributors: secureholdwp
Tags: stripe, woocommerce, security deposit, pre-authorization, rental
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 3.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Place a Stripe security deposit hold on WooCommerce orders for rentals and bookings. Capture or release, no upfront charge.

== Description ==

Protect your rentals and bookings with a Stripe security deposit hold on WooCommerce. Reserve the card at checkout, then decide later whether to capture or release. No upfront charge required.

Perfect for:

* rental deposits (equipment, vehicles, accommodations)
* booking deposits for events and reservations
* damage deposits for services and short-term use

### A hold is not a charge

* SecureHold only reserves funds temporarily on the customer's card. The deposit stays fully refundable until you capture it.
* Nothing transfers to you unless you explicitly capture the hold.
* Authorization windows are time-limited and vary by card network and payment method. Capture or release as soon as your workflow allows.

### Not a partial payment plugin

SecureHold never charges anything at checkout. If you're looking for a plugin that collects a partial payment upfront, a deposit-on-order plugin, this isn't it. SecureHold only places holds.

### How it works

1. Customer places an order in WooCommerce
2. SecureHold places a Stripe hold, not a charge
3. From the order screen, you capture (take some or all of the money, up to the authorized amount) or release (no charge) the hold

### Built for production

* HPOS (High-Performance Order Storage) ready
* Signed and verified Stripe webhooks
* Stripe PHP SDK loaded in an isolated namespace, reducing the risk of PHP class conflicts with other plugins
* Guided Setup Wizard and one-click Health Check
* Card numbers never touch your server. Tokenization happens through Stripe.js via the required WooCommerce Stripe Gateway plugin.

### FREE Features

**Configuration**

* Global deposit amount, fixed or percentage
* Manual or immediate hold creation
* Priority Chain and Highest Deposit Wins conflict resolution
* Per-order and per-item aggregated deposit calculation

**Checkout**

* Configurable checkout deposit notice: text, style, and position

**Day-to-day management**

* Capture the full amount or part of it (up to what was authorized), or release the hold
* Deposits list and detail view with a detailed status timeline and the configuration applied to each hold
* WooCommerce order integration (metabox actions)
* Customer-facing "My Deposits" page in My Account

**Integrations**

* Settings > Integrations shows what SecureHold works with and the status of each integration
* Optional Booking and Rental Manager (MagePeople) bridge: reuse a rent item's fixed security deposit amount (opt-in, fixed amounts only)
* Booking Activities: available with SecureHold PRO (Hold Structure set to Multiple Hold Groups, one deposit per booking)

**Automation**

* Automatic release after a configurable number of days (1–7)

**Emails**

* Customer and admin email notifications

**Diagnostics**

* Setup Wizard and Health Check tools
* Sanitized diagnostic bundle export for support requests

### PRO Features

Upgrade to PRO to unlock:

* Per-product and per-category deposit rules
* WooCommerce Native Multi-Hold: set Hold Structure to Multiple Hold Groups to place one independent hold per eligible order item, each captured or released on its own. Optional and off by default. Without PRO, SecureHold keeps a single hold per order (Per Item Aggregated adds the items into that one hold)
* Live rule simulator: preview which rule applies before checkout
* Delayed, Scheduled, and By-Status timing strategies
* Full email branding (logo, colors, footer text)
* Extended log pagination and diagnostic tools (Stripe Inspector, database integrity check)
* Priority email support

### Documentation and Support

* Documentation: https://secureholdwp.com/docs/
* Support: https://secureholdwp.com/support/
* Free vs Pro comparison: https://secureholdwp.com/pricing/
* Refund Policy: https://secureholdwp.com/refund-policy/

### Requirements

* WordPress 6.0+
* WooCommerce
* WooCommerce Stripe Gateway plugin (required)
* A Stripe account (test or live mode)

== Installation ==

### Automatic installation

1. Go to Plugins -> Add New
2. Search for "SecureHold"
3. Click Install and Activate

### Manual installation

1. Upload the plugin files to `/wp-content/plugins/securehold-security-deposit-holds`
2. Activate the plugin through the Plugins screen

### After activation

Run the Setup Wizard to connect your Stripe account, configure the webhook, and verify your environment.

== Frequently Asked Questions ==

= Does this charge my customers? =

No. SecureHold places a Stripe hold (pre-authorization). Funds only transfer if you explicitly capture the hold. The hold itself can temporarily reduce your customer's available balance or spending limit, even though nothing is charged to you.

= What is a security deposit hold? =

A security deposit hold, sometimes called a card hold, card authorization, or Stripe authorization, temporarily reserves funds on your customer's card. No money moves unless you capture it.

= Can I capture only part of the deposit? =

Yes, in Free. From the order screen, enter any amount up to the authorized total. You can't capture more than what was originally authorized.

= Can I capture or release a hold more than once? =

No. Stripe closes the authorization after any capture, whether full or partial, and automatically releases any remaining amount. Releasing a hold is also final. Each hold supports one capture or one release, not both and not repeated.

= Is this a partial payment or deposit-on-order plugin? =

No. SecureHold never charges anything at checkout, it only places a hold. If you're looking for a plugin that collects a partial payment upfront, this isn't it.

= Is my customers' card data stored on my server? =

No. Card tokenization happens through Stripe.js via the required WooCommerce Stripe Gateway plugin. SecureHold stores only Stripe identifiers (PaymentIntent ID, Customer ID) locally, never raw card numbers.

= Do I need the WooCommerce Stripe Gateway plugin? =

Yes, it's required. SecureHold builds on top of it to add holds. It doesn't replace your existing checkout payment flow.

= Does this work with WooCommerce Bookings or other booking plugins? =

SecureHold works at the order level, so it fits most WooCommerce order flows, including bookings. We haven't tested every third-party booking plugin individually (a bridge for Booking and Rental Manager by MagePeople is included; Booking Activities is supported with SecureHold PRO), so test your specific setup in Stripe test mode first.

= Is it compatible with High-Performance Order Storage (HPOS)? =

Yes, SecureHold officially declares HPOS compatibility.

= Does this work with guest checkout? =

Yes. SecureHold is designed to support guest checkout, including saving a payment method for later capture.

= Can I test this before going live? =

Yes. Use Stripe test mode to validate the full flow before switching to live keys.

= Can I customize the email templates? =

Email content and timing come standard in Free. Full visual branding (your logo, colors, and footer text) is available in Pro.

= Can I change the deposit amount after it's been authorized? =

The authorized amount is set when the hold is created, based on your deposit rule. You can capture any amount up to that total, including less than the full amount, but you can't increase it afterward. To use a different amount, release the hold and create a new one.

= What happens if I refund an order that has a deposit hold? =

If you haven't captured the hold yet, release it instead of refunding. No charge was ever made. Once you capture a deposit, it becomes a normal WooCommerce payment, refundable through WooCommerce's standard refund process.

= What's the difference between Free and Pro? =

Free covers a single global rule (with a choice of conflict resolution strategy and aggregation mode), manual and immediate timing, capture and release (including partial capture), auto-release, and the customer deposits page. Pro adds per-product and per-category rules, a live rule simulator, Delayed/Scheduled/By-Status timing, email branding, and additional diagnostic tools.

= What happens if I deactivate the plugin? =

Nothing is deleted. Your deposit records and settings stay exactly as they were, though the automatic release schedule pauses until you reactivate.

= What happens if I delete (uninstall) the plugin? =

Deleting the plugin permanently removes local deposit records, logs, and settings. Your Stripe account isn't affected, and any hold still open on Stripe stays there. Capture or release urgent holds before deleting the plugin. SecureHold can't manage them from WordPress once local data is gone.

= Is there a refund policy for Pro? =

Yes. Pro and Agency plans can be refunded within 14 days of purchase under certain conditions. See our refund policy for full terms. It doesn't apply to the Free plan, which costs nothing.

= What happens if an authorization expires before I act? =

Authorization windows are time-limited and vary by card network and payment method. Stripe cancels an uncaptured authorization once its window closes. Free's auto-release feature can release a hold automatically after a configurable number of days (1–7) as a safety net.

== Screenshots ==

1. Deposits list
2. Deposit details
3. Order metabox
4. Settings - connection
5. Settings - deposit rules
6. Settings - deposit automation
7. Checkout notice
8. Setup wizard
9. Health check

== External Services ==

This plugin connects to the Stripe API to create and manage payment authorization holds (pre-authorizations) on behalf of the store owner.

**Stripe API**

* Service: Stripe payment processing
* Endpoint: https://api.stripe.com
* Data transmitted: payment method data is collected and processed by Stripe.js and Stripe's servers. This plugin stores the following Stripe object IDs locally in the WordPress database for authorization hold management: PaymentIntent ID, Customer ID, and PaymentMethod ID. Order amount, currency, and order ID are also transmitted to Stripe as PaymentIntent parameters.
* Stripe Terms of Service: https://stripe.com/tos
* Stripe Privacy Policy: https://stripe.com/privacy

**SecureHold Usage Telemetry (opt-in)**

This plugin can optionally send minimal pseudonymous usage data to secureholdwp.com (SecureHold's own servers). This is off by default and strictly opt-in: nothing is sent unless you enable "Share usage data" in Connection settings, and you can turn it off at any time, which stops all future check-ins immediately.

* Service: SecureHold usage telemetry
* Endpoint: https://secureholdwp.com
* Data transmitted, once a day while enabled: a randomly generated site identifier that is not derived from your domain or any personal data; the SecureHold, WordPress, and WooCommerce version numbers; the dates SecureHold was first activated and usage sharing was enabled, when available; whether a compatible Stripe configuration appears to be present (yes/no only); and whether a deposit hold has ever been created on your site (yes/no only).
* Data never transmitted: your domain or site URL, your email address, any WooCommerce order or customer data, any Stripe account/key/payment data, any SecureHold PRO license data, or any cookie/session data.
* Privacy Policy: https://secureholdwp.com/privacy-policy/
* Terms of Use: https://secureholdwp.com/terms/

**Deactivation feedback (optional)**

When the plugin is deactivated, an optional feedback form appears in the WordPress admin. If the form is submitted, the following data is sent by email to support@secureholdwp.com: site URL, plugin version, deactivation reason, and any additional details provided. Submission is entirely optional. Clicking "Skip and Deactivate" deactivates the plugin without sending any data.

== Changelog ==

= 3.7.1 =

Fixes the recovery of a security deposit when a failed order is paid again. Pairs with SecureHold PRO 1.2.0 (unchanged).

* Fixed (since 3.6.0): when a payment failed and the customer then paid the order from its "Pay" link, the scheduled or pending security deposit was not created again. It is now re-created once, with the configuration already applied to the order.
* Changed: the deposit is re-created only when the payment gateway confirms a new payment (a completed payment, or a new transaction recorded by a gateway that only authorizes). Moving a failed order to Processing, Completed or On hold by hand no longer re-creates it. An order note says so.
* The deposit stays cancelled when the order was cancelled, when the order (or, for a per-line Hold Group, that line) is fully refunded, when a booking integration reports the booking as cancelled, or when the group already has another hold.
* Moving an order to the trash and restoring it leaves its security deposit unchanged.
* Fixed: after such a recovery, the order kept reporting the deposit as cancelled in exports and diagnostics.
* Fixed: a PHP warning in the log entry written when an expired hold lock is taken over.
* Fixed (Multiple Hold Groups): switching the Hold Structure between "Single Hold per Order" and "Multiple Hold Groups" could place a second authorization on the customer's card for an order that already had its deposit (a later status change, scheduled trigger or retry created the deposit of the other structure). An order now keeps the structure of its first deposit. Applies to every grouping source, including WooCommerce order items with SecureHold PRO 1.2.0.
* Fixed (Booking Activities): a deposit retry scheduled before a booking was cancelled no longer creates a deposit for that booking.
* Orders affected before this update are not repaired automatically. A read-only diagnostic tool is available from SecureHold support to help identify potentially affected orders.

= 3.7.0 =

Corrects how security deposits are calculated and announced at checkout, and updates Settings > Integrations. Pairs with SecureHold PRO 1.2.0 (unchanged).

**Deposit corrections**

* Fixed (Booking Activities, mixed orders): products without a booking received no deposit although the checkout notice included them. They now get one additional hold on the order, calculated with your usual rules (Aggregation Mode, product, category and global amounts). Your customer sees it as a separate card authorization.
* Fixed (Booking Activities): for a cart without any booking, the checkout notice added up every line even when your Aggregation Mode creates a single hold.
* Fixed (Booking Activities): a product excluded from deposits no longer receives a booking hold.
* Fixed (percentage deposits, all setups): the checkout notice showed the percentage figure as an amount ("20%" displayed as 20.00). It now shows that share of the cart total. Authorized amounts are calculated as before: each hold takes the percentage of the order total.
* Orders that already have a hold are not changed. Products without a booking in mixed orders placed before 3.7.0 stay without a deposit.

**Settings screens**

* Improved: Booking Activities shows its setup status (not detected, PRO required, setup incomplete, settings configured) with a checklist read from your current settings, its logo and links to the documentation. "Settings configured" does not mean a deposit will be created: your rules, amounts and booking conditions still apply.
* Improved: Grouping Source shows the state of Booking Activities (Not detected, Locked (PRO), Needs Multiple Hold Groups, Available, Selected but not active, Active).
* Improved: the Booking and Rental Manager (MagePeople) card explains which amount applies under each resolution policy and links to the setup guide.
* Fixed: the MagePeople card showed "Bridge active" even when Booking and Rental Manager was not detected.
* Improved: the Scheduled strategy panel now says that no deposit is authorized when no date is found.

**Known limits**

* With a date-based trigger, a product without a date is not authorized: the order gets a note and the deposit is listed as failed.
* Checkout Blocks: the notice is calculated when the page loads. With a percentage deposit it does not follow a coupon applied afterwards.
* In a mixed order, refunding only a product without a booking does not change its hold: release it manually.

= 3.6.0 =

Pairs with SecureHold PRO 1.2.0. Includes everything in 3.5.4.

* Added: Booking Activities integration. With SecureHold PRO, Hold Structure set to Multiple Hold Groups and Booking Activities as the grouping source, each booking (or booking group) gets its own Hold Group. Settings > Integrations now shows Booking Activities as Available instead of Coming soon. Without Booking Activities, or without PRO's Multiple Hold Groups, nothing changes.
* Added: cancelling one Booking Activities booking releases only that booking's own deposit. A deposit that is already captured only gets an order note. Re-activating a booking never creates a new deposit by itself; the Recreate Hold button on the deposit does, on request.
* Added: quantity handling (Settings > Deposit Rules): multiply the deposit by the ordered quantity (default) or apply it once per order item. The checkout preview, the amount and the PaymentIntent use the same figure. Authorized holds are never modified.
* Added: refunds. A fully refunded order, or a fully refunded order line in Multi-Hold, no longer gets a new automatic deposit, and its pending deposit is released or cancelled once. Deleting a refund does not recreate it.
* Added: optional setting "Card collection for free orders" (Deposit Rules, off by default). When on and a deposit above zero applies, the checkout of a free order (free product, 100% coupon) shows the Stripe gateway only, which saves a card without charging it, and SecureHold then creates the deposit. Off: checkout untouched, and a free order without a reusable card is flagged "required but not secured" once and gets no deposit.
* Added: with WooCommerce Stripe Gateway Optimized Checkout, a free cart that carries a deposit now completes: SecureHold bypasses Optimized Checkout for that one request only. The setting stored in WooCommerce is never changed.
* Added: when uninstalling with "Delete all SecureHold data", every Authorized deposit gets a WooCommerce order note with its PaymentIntent, because an uninstall cannot release anything at Stripe. The Danger Zone setting now says so and shows how many deposits are Authorized.
* Fixed: uninstalling with "Delete all SecureHold data" left every pending Scheduled, Delayed and By Status event in WP-Cron, because the cleanup only matched events without arguments. After a reinstall such an event could create a deposit for an old order. Events of this plugin are now removed whatever their arguments. Events already left by an earlier uninstall must be removed separately.
* Fixed: the configuration test (Setup Wizard and Tools) removes its temporary product, order and deposit on every exit path and ends with a result or a message after 90 seconds. FREE's and PRO's Tools scripts no longer fight over the same button.
* Fixed: the webhook set-up reuses and updates the SecureHold endpoint it created instead of adding a second one. Two cases are not covered (see the Booking Activities guide): a second SecureHold endpoint at the same URL is kept without a clear warning, and an endpoint created by another tool at the same URL is never touched, so two endpoints can coexist.
* Fixed: a free order with a saved card no longer shows "No PaymentIntent ID found".
* Improved: Deposit Details shows times in UTC and site time and an Overdue state for a Scheduled deposit past its date; Booking Activities times are read in the Booking Activities timezone and a mismatch with the WordPress timezone is flagged on Settings > Integrations.
* Note: the administrator's Create hold button still works on a failed, cancelled or refunded order (a deliberate decision, as in 3.5.4). It never works on an order in the trash or a checkout draft, and no automatic route creates a deposit for a non-payable order.
* Note: a deposit already Authorized on an order that is later cancelled is not released automatically (release it from the deposit page). A failed order keeps its Scheduled deposit, which comes back into play if the order is paid again (as in 3.5.4).

= 3.5.4 =

* Added: if a WooCommerce order is cancelled or refunded, SecureHold cancels any Scheduled, Delayed or By Status deposit still waiting for it and no longer creates one automatically. A failed order is blocked only while it stays failed. A deposit that is already authorized is not released automatically.
* Added: the developer filter securehold_block_automatic_hold lets an integration stop automatic deposit creation for an order. The admin Create hold button is not affected.
* Added: an order in the WooCommerce trash no longer gets a deposit created automatically. Restoring the order brings the pending deposit back into play.
* Added: a deposit can no longer be captured when its order was deleted or is in the trash. Release stays available. Deleting an order permanently cancels its pending deposits and scheduled events, and never releases an authorized deposit.
* Added: the Create hold and Retry buttons on the Deposits screen are not offered, and refuse, for an order that was deleted or is in the trash. The manual override for cancelled, refunded and failed orders is unchanged.
* Added: when WordPress refuses to schedule the WP-Cron event of a Scheduled deposit, SecureHold logs it as a warning and notes it on the order instead of reporting the deposit as scheduled.
* Fixed: the Create hold button on the WooCommerce order screen no longer says the deposit was created when nothing was created, for example on a cancelled, refunded or failed order.
* Fixed: the Create hold request now refuses a deposit that does not belong to the order it names. It could previously delete, or mark as failed, the deposit of a different order.
* Fixed: SecureHold no longer asks Stripe to keep the card reusable on a PaymentIntent update. The WooCommerce Stripe Gateway syncs order details to the PaymentIntent from a background job a few minutes after checkout, and Stripe refused that request when the PaymentIntent was created by Checkout, so the job failed on every such order. Reusable-card setup at checkout is unchanged. Capture and cancel requests are never touched, and a confirmation is only touched when it carries a payment method.
* Fixed: a Scheduled deposit now gets its auto-release deadline when it is authorized, and the automatic-release notes no longer blame Stripe for the deadline.
* Fixed: after an automatic release, the order still showed its deposit as authorized. The order status now follows the hold, like after a manual release or a Stripe notification.
* Fixed: an automatic release can no longer repeat its order note and emails, or rewrite the release time, when it runs twice or at the same moment as a Stripe notification or an admin action. Each hold is released once, and only one of the simultaneous requests acts.
* Fixed: a hold is marked released only when Stripe confirms that the authorization is canceled. Any other answer leaves the hold as it was and adds an order note.

= 3.5.1 =

* Added: the optional SecureHold Stripe App on Settings > Integrations. SecureHold works without it.
* Added: an optional Stripe App suggestion on the final step of the setup wizard.
* Added: a direct link to install SecureHold Security Deposits from the Stripe App Marketplace.

= 3.5.0 =

* Added: WooCommerce Native Multi-Hold. With SecureHold PRO active, an order can now produce one independent security deposit hold per eligible order item (Hold Structure: Multiple Hold Groups, Grouping source: WooCommerce Native) instead of a single hold per order. Existing single-hold orders and installs are unaffected unless this is explicitly enabled.
* Added: group-aware scheduling, retry, and admin actions throughout the hold-creation engine, so each Hold Group on a Multi-Hold order is created, retried, captured, and released independently of the others.
* Added: a fast retry for the "missing Stripe data" failure. SecureHold now also retries immediately once WooCommerce Stripe finishes persisting the payment method/charge data (via its own wc_gateway_stripe_process_response hook), instead of only waiting for the existing 30 second scheduled fallback.
* Added: the Deposit Details page now shows the Applied Configuration that was actually in effect when each individual hold was created, even on a Multi-Hold order where different Hold Groups used different rules.
* Improved: Settings > Integrations now shows what SecureHold can build Hold Groups from (WooCommerce Native, MagePeople, Booking Activities) and their current status in one place, in the main settings column.
* Changed: the "Use MagePeople security deposit amounts" option moved from Deposit Rules > Third-Party Compatibility onto its own MagePeople card on Settings > Integrations. Same setting, same behavior, no migration needed.
* Note: Booking Activities is listed on Settings > Integrations as Coming Soon. Its grouping code is not loaded or active in this release, and it introduces no new behavior.
* Improved: uninstall now requires an explicit opt-in ("Danger Zone" in Connection settings) and only runs on the plugin's own canonical install folder, so a duplicate or misnamed copy of the plugin can never delete a working install's data by mistake. Data removal itself now targets an exact, enumerated list of SecureHold's own meta keys instead of a broader pattern match.
* Improved: Multi-Hold settings (Hold Structure, Grouping source) are preserved, not silently reset, if SecureHold PRO is temporarily deactivated and reactivated later.
* Added: the "SecureHold: deposits that were never placed" admin notice now has a Dismiss action per order. Dismissing hides that specific failure from the notice without deleting any log, order note, or hold record; a genuinely new, later failure on the same order is never hidden by an old dismissal.
* Various admin UI refinements to Settings and the Deposit Details page.

= 3.4.11 =

* Fix: MagePeople fixed security deposits are now correctly used for each rental item in Per Item Aggregated mode.

= 3.4.10 =

* Fix: MagePeople bridge now works correctly in FREE when PRO Rule Engine is not enabled.
* Fix: Settings now return to the same tab after saving.

= 3.4.9 =

* Added: contextual, clearly-labeled previews of SecureHold PRO features in the FREE admin interface (Deposit Rules, Notifications, Tools, the deposit simulator, and Logs), informational only, so FREE users can see what PRO adds without any PRO logic, settings, or interactive controls in FREE itself.
* Added: optional integration with Booking and Rental Manager - MagePeople to reuse a Rent Item's fixed security deposit amount for SecureHold's own hold, and to prevent MagePeople from also adding that deposit to the WooCommerce payable total when enabled. Opt-in and disabled by default (Settings > Deposit Rules > Third-Party Compatibility). Fixed amounts only in this version; percentage-type MagePeople deposits are not supported and are safely ignored, falling back to your existing Category or Global deposit rules.

= 3.4.8 =

* Added: optional, privacy-conscious usage telemetry to help us understand real-world SecureHold usage and improve the plugin. Off by default; enable it from Connection settings ("Share usage data") if you'd like to help; you can turn it off again at any time. See External Services above for exactly what is and isn't sent.
* Improvement: Support Bundle redaction now also covers WordPress and WooCommerce session cookies, as a second line of defense on top of the existing API key and token protections.

= 3.4.7 =

* Improvement: the Export Support Bundle tool (Tools > System) now includes a License section when SecureHold PRO is installed: status, plan, last check time, and details of the last activation or check attempt (HTTP status, connection errors), so a licensing issue can be diagnosed from the bundle alone.

= 3.4.6 =

* Fix: Improved the alignment of the manual hold action button in the WooCommerce order metabox.

= 3.4.5 =

* Fix: the date a deposit was authorized is now recorded. It was left empty on deposits created directly, so the Deposit Details timeline skipped its authorization entry and exports showed no date.
* Fix: a deposit authorized by a Stripe webhook is given its expiry date again. Without it, automatic release had no deadline to work from.
* Fix: the Capture and Release buttons in the order screen metabox work again on sites still using the classic WooCommerce order storage. The buttons were shown but nothing happened when clicked; sites on High-Performance Order Storage were not affected.
* Fix: several checks used by the diagnostics and by Health Check reported nothing at all, and now report again.

= 3.4.4 =

* Fix: security deposits are now created reliably on the Cart & Checkout Blocks checkout. A deposit could previously be skipped when the order reached its trigger status before Stripe had finished setting up the payment.
* Improvement: better compatibility with recent WooCommerce Stripe versions, including the Optimized Checkout and Adaptive Pricing checkout flows.
* Fix: a deposit's status is now kept in one place and mirrored to the order. A captured or released deposit can no longer still read as authorized on the order screen.
* Fix: capture and release are protected against simultaneous requests. Two clicks at the same moment can no longer both reach Stripe; only one operation runs, the other is refused straight away.
* Fix: Stripe webhooks are now idempotent. A webhook arriving after a capture or a release no longer rewrites the deposit, duplicates the order note or sends the customer a second email.
* Fix: the capture date recorded on a deposit is now the moment of the capture, not the moment the hold was authorized.
* Improvement: clearer diagnostics. Health Check and the support bundle report deposits whose creation failed, and an admin notice points to them.
* Fix: HPOS compatibility corrections on the order screen, plus a proper database migration path and bounded log maintenance so the log table no longer grows without limit.
* Fix: failed captures and releases are now logged as errors instead of routine messages, and a refused webhook signature is logged as a warning.
* Various compatibility and robustness fixes.

= 3.4.3 =

* Fix: product and category deposit rules created by the Rule Engine no longer stay active after the Rule Engine becomes unavailable: deposit calculation now correctly falls back to the global rule in that case.
* Fix: existing product and category rules are preserved and automatically resume being applied once the Rule Engine is available again; no rule data is lost.
* Removed: the legacy per-product "Security Deposit" tab on the WooCommerce product edit screen, which had no effect on the deposit amount actually applied at checkout.
* Fix: the Capture button on the WooCommerce order edit screen (classic and HPOS) now correctly opens the capture dialog; it previously had no effect.
* Improvement: the capture dialog markup is now shared between the order screen and the Deposits admin page instead of being duplicated.
* Fix: deposit amounts shown in the order timeline no longer display raw HTML markup.
* Add: the deposit notice now also displays on the WooCommerce Cart & Checkout Blocks checkout, not only the classic checkout.
* Removed: an unused legacy order metabox class and its companion script, superseded by the current metabox implementation.

= 3.4.2 =

* Maintenance release. Improved compatibility with WordPress 6.8 and WooCommerce 9.x.

= 1.0.0 =

* Initial release

== Upgrade Notice ==

= 1.0.0 =
Initial version of SecureHold WP
