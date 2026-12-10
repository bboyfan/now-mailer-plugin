=== NOW Mailer – Email Marketing, Newsletter & CRM ===
Contributors: bboyfan
Tags: email marketing, newsletter, crm, marketing automation, contacts
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send newsletters, manage contacts, and automate follow-up from your WordPress site. WooCommerce order sync and cart reminders are optional.

== Description ==

NOW Mailer brings newsletters, contact management, and email automation into your WordPress dashboard. Your contacts and activity stay in your site's database, and email goes through the mail provider you configure.

= What you can do =

* **Manage contacts.** Organize contacts with lists, tags, segments, and custom fields. Import contacts from a CSV file and keep notes and subscription history.
* **Send newsletters.** Write email in the block editor or use your own HTML. Preview and send a test before scheduling. Reuse templates and set up recurring newsletters.
* **Automate follow-up.** Send a series of emails over time or start a workflow when an event occurs. Create subscription forms, use double opt-in, and provide unsubscribe links.
* **Connect WooCommerce.** Sync orders with contacts and send optional abandoned-cart reminders. Customers can use a time-limited link to restore a cart. Order sync supports high-performance order storage (HPOS).
* **Connect other tools.** Configure webhooks to exchange data, use Amazon SES delivery notifications, or give an AI tool read-only or write access through MCP.

The admin interface is in Traditional Chinese. WooCommerce 8.0 or later is required for order and cart features. The other features work independently of WooCommerce.

= Privacy =

NOW Mailer stores contacts, subscriptions, order links, email activity, cart details, and form entries in your WordPress database. The plugin provides a personal data exporter. Deactivating or deleting the plugin keeps its data.

Real sending, order sync, automatic WooCommerce subscriptions, cart capture, email tracking, and MCP start off. When enabled, cart capture can record a shopper's email address and cart before checkout is complete. Use your site's privacy notice and consent settings for the data you choose to collect.

The developer receives no contact or usage data. The external services below are configured by the site administrator.

= External Services =

**WordPress mail provider**

When you enable sending, mail is sent through the provider configured for your site. The provider receives the sender, recipient and reply-to addresses, subject, email body, and delivery headers. The provider's terms and privacy policy apply. You supply the mail provider account.

**Amazon SES and Amazon SNS (optional)**

When you connect an SNS topic, the site receives SES delivery, bounce, and complaint notifications with message IDs, recipient addresses, and timestamps. The site confirms the SNS subscription and fetches its public signing certificate from Amazon. [AWS Terms](https://aws.amazon.com/service-terms/) and [AWS Privacy](https://aws.amazon.com/privacy/) apply.

**Webhooks (optional)**

Outbound webhooks send signed event data to the destination you set. Depending on the event, this may include the site address, timestamp, and contact, order, cart, email or list details. Inbound webhooks accept updates authorized with an API key, which may include contact details, list or tag references, or inputs to a registered handler. The connected service's terms and privacy policy apply.

**MCP for AI tools (optional)**

When you enable MCP, an AI tool you connect can request CRM data, including contact profiles, list memberships, campaigns, automations, and sequences. Write access also allows supported changes and sends. The dedicated endpoint uses WordPress Application Passwords. An existing WordPress MCP connection uses its existing authentication. The AI provider's terms and privacy policy apply.

**Smart links (optional)**

A smart link can update a known contact's lists or tags and redirect the visitor to the destination you set. The destination site's terms and privacy policy apply.

= Source code =

[Public source code and build instructions](https://github.com/bboyfan/now-mailer-plugin).

== Installation ==

1. In your WordPress dashboard, open Plugins → Add New Plugin and search for NOW Mailer.
2. Install and activate it, then open NOW Mailer from the dashboard menu.
3. Add or import contacts and make a newsletter draft. Set up your site's mail provider before enabling real sending.

== Frequently Asked Questions ==

= Does it work without WooCommerce? =

Yes. Contacts, newsletters, forms, and automations work with a WordPress site. Connect WooCommerce for order sync and abandoned-cart reminders.

= Does activating it send email or import orders? =

Activation prepares the plugin for use. Real sending and order sync are off until you enable them.

= Which mail provider do I need? =

Use the mail provider already configured for your site. In the sending settings, choose the local test mode to record emails without sending them.

= Can I move contacts from an existing list? =

Yes. Import a CSV from Contacts. Site administrators can use the documented WP-CLI commands to migrate FluentCRM data or backfill older WooCommerce orders.

= How do I connect an AI tool? =

In the NOW Mailer menu, open the MCP settings for AI tools. MCP requires a site with the WordPress Abilities API and MCP Adapter 0.5.0 or later. After enabling it, use your existing WordPress MCP connection or the dedicated URL shown in settings. Access starts in read-only mode.

= What do the sending and open figures mean? =

A message marked as sent has been accepted by your mail provider. Open counts are estimates because email apps may preload tracking images. Amazon SES delivery notifications can add delivery, bounce, and complaint details.

== Changelog ==

= 1.3.1 =
* Personalize subject and preheader Smartcodes in the HTML title and hidden preview text.

= 1.3.0 =
* Add campaign recipient management with safe failed retries and batch tag actions.
* Share advanced filters across campaigns, segments, sequences and automations, including order status conditions.
* Add shared Smartcodes and automation actions for email, HTTP, coupon and contact workflows.
* Attribute last-click campaign, sequence and automation revenue to email sources with cart-recovery precedence.
* Include attributed-only campaigns and automations in reports without changing send or run date semantics.
* Exclude unsubscribe, preference-center, consent and cart-recovery links from marketing click attribution.
* Preserve sent-time open/click classification and sequence source identifiers through retention.
* Keep legacy single-site tracking links recording interactions without granting new revenue attribution; Multisite tokens remain site-isolated.
* Use the shared filter-options lookup and process recipient actions one bounded batch per request.
* Tested with WordPress 7.2.

= 1.2.2 =
* Clarify the plugin directory description and settings, delivery, and AI connection instructions.

= 1.2.1 =
* Fix a fatal error in WP Admin caused by the MCP settings screen registration.

= 1.2 =
* Add opt-in MCP for AI Agents with a dedicated endpoint at `/wp-json/nowmailer/mcp`, the `nowmailer/*` ability namespace, read-only and write modes, application-password authentication, and 26 CRM tools.
* Keep MCP off by default and require the separate MCP Adapter plugin; no adapter is bundled in this plugin.
* Add a settings screen with adapter status, endpoint, tool count, mode controls, and client snippets.

= 1.1 =
* Rename the plugin to NOW Mailer – Email Marketing, Newsletter & CRM (slug: `now-mailer`).
* Enqueue all admin CSS and JavaScript through WordPress asset APIs instead of inline script and style tags.
* Redesign the overview dashboard with switchable trend charts, email performance summary, and full active automation run totals aligned with reports.
* Prepare the public release package: public README, complete GPLv2 license, and explicit external services disclosure.
* Use the neutral customer list name "Customers" for new installs. Reuse an existing customer list on upgrade without rename or duplicate.
* Ship runtime files only in the plugin ZIP. The build fails when a required browser asset is missing.
* Keep WooCommerce auto-subscribe and mail tracking off by default. Keep saved settings on upgrade and stop recording from previously sent links when tracking is off.
* Apply the linked CRM record's current permissions to its block editor working copy.

= 1.0.0-rc.3 =
* Add a read-only contact summary panel to the WooCommerce order screen for both HPOS and the legacy order table.

= 1.0.0-rc.2 =
* Track SES delivery receipts per send attempt and add delivery diagnostics.
* Add WooCommerce email handoff checks and read-only reconciliation. Update checkout consent and preference list defaults.
* Add WordPress personal data export and explicit, batch-based email retention.

= 1.0.0-rc.1 =
* First release candidate.

== Upgrade Notice ==

= 1.3.1 =
Fixes personalized subject and preview text in rendered email HTML. Existing data and links are kept.

= 1.3.0 =
Adds recipient management, shared filters and Smartcodes, and attributed revenue. Existing data and links are kept.

= 1.2.2 =
Clearer setup instructions and admin wording. Existing settings and data are kept.

= 1.2.1 =
Fixes a WP Admin fatal error introduced in 1.2. Existing settings and data are kept.

= 1.2 =
MCP is opt-in and off by default. Install the separate MCP Adapter plugin before enabling it. Existing settings and data are kept.

= 1.1 =
Back up the database before you upgrade. Existing customer lists and saved settings are kept.
