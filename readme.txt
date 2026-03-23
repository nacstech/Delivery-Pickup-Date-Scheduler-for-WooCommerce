=== NACSTech Delivery and Pickup Date Time Scheduler for WooCommerce ===
Contributors: nacstech
Requires at least: 5.8
Tested up to: 6.9
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.27
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds delivery and pickup scheduling, time slots, holidays, analytics, exports, reminders, and calendar sync for WooCommerce.

== Description ==

NACSTech Delivery and Pickup Date Time Scheduler for WooCommerce lets store owners collect delivery or pickup dates, time slots, and instructions directly on the WooCommerce cart and checkout pages.

You can configure separate delivery and pickup rules, holidays, time slots, cut-off times, reminder notifications, exports, analytics, and calendar sync from the WooCommerce admin area.

== External services ==

This plugin can connect to external services in the following cases:

1. Help request email to NACSTech

The Help tab can send a support email to NACSTech when a store admin submits the help form.

What the service is used for:
To send a support request from the plugin settings page to NACSTech support.

What data is sent and when:
The support email is sent only when the admin manually submits the Help form. It sends the subject, sender email address, message, site name, site URL, WordPress version, and WooCommerce version to `info@nacstech.in` using your site's WordPress mail configuration.

Service provider:
NACSTech

Terms of service:
https://www.nacstech.in/terms-and-conditions/

Privacy policy:
https://www.nacstech.in/privacy-policy/

2. Deactivation feedback email to NACSTech

When the plugin is deactivated, the plugins screen can show an optional feedback form. If the admin chooses "Submit & Deactivate", the plugin sends a feedback email to NACSTech.

What the service is used for:
To collect optional product feedback and troubleshooting context when a site admin deactivates the plugin.

What data is sent and when:
The email is sent only when the admin manually chooses "Submit & Deactivate" in the deactivation feedback form. It sends the selected reason, optional details entered by the admin, site name, site URL, admin email, WordPress version, and WooCommerce version to `info@nacstech.in` using your site's WordPress mail configuration.

Service provider:
NACSTech

Terms of service:
https://www.nacstech.in/terms-and-conditions/

Privacy policy:
https://www.nacstech.in/privacy-policy/

3. Optional SMS gateway chosen by the store owner

The Notifications > SMS Gateway tab lets the store owner connect any third-party SMS provider that supports GET or POST API requests.

What the service is used for:
To send manual or automatic SMS notifications related to delivery or pickup scheduling.

What data is sent and when:
SMS data is sent only when the store owner enables SMS notifications and configures an SMS gateway URL. Depending on the gateway template configured by the store owner, the plugin may send the customer's phone number, the SMS message content, order-related schedule details included in that message, and any additional gateway fields required by the selected SMS provider.

Service provider:
Any SMS gateway selected and configured by the store owner.

Terms of service and privacy policy:
This plugin does not include, bundle, or enable any SMS provider by default. The plugin only sends SMS-related data if the store owner manually configures a third-party SMS gateway endpoint.

Because the SMS service is chosen entirely by the store owner, the applicable terms of service and privacy policy are those of the selected SMS provider. The store owner is responsible for reviewing and accepting that provider's terms and privacy policy before enabling SMS notifications.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install it from the WordPress admin.
2. Activate the plugin.
3. Go to `WooCommerce -> Delivery & Pickup`.
4. Configure delivery, pickup, time slots, holidays, and notification settings as needed.

== Frequently Asked Questions ==

= Are all included features available after activation? =

No. All features included in this plugin are available without any separate activation.

= Can I show scheduling fields on cart and checkout? =

Yes. Delivery and pickup settings both include display controls for Checkout, Cart, or both pages.

= Does the plugin work with delivery and pickup together? =

Yes. You can enable only delivery, only pickup, or both.

== Changelog ==

= 1.0.27 =
* Consolidated the recent approval-focused updates into one release.
* Reworked request readers and hardened admin, checkout, reschedule, AJAX, and dashboard filter handling.
* Improved deactivation feedback disclosure, neutral wording, and consent messaging.
* Added external service disclosure details for support email, deactivation feedback, and optional SMS gateway usage.
* Removed leftover pro/license compatibility files and aligned public release metadata.
* Replaced the remaining reviewer-sensitive request helper patterns with explicit nonce-validated field reads and removed the cart POST loop.
* Removed leftover internal pro/trial wording so the public plugin build stays fully neutral and directory-safe.
