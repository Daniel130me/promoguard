=== PromoGuard for WooCommerce ===
Contributors: promoguard
Tags: woocommerce, coupons, promotions, campaigns
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Campaign-level eligibility, lifecycle controls, and reporting for native WooCommerce coupons.

== Description ==

PromoGuard groups related native WooCommerce coupons into campaigns and applies
shared customer eligibility rules across them.

Features include:

* Campaign-wide lifetime customer limits across multiple coupons.
* Classic Checkout and Checkout Block validation.
* Atomic reservation, order-status, failure, cancellation, and refund handling.
* HPOS-compatible historical indexing, reconciliation, and analytics.
* Accessible campaign administration and operational reports.
* Customer-level store-credit balances, campaign/coupon usage, access controls,
  and append-only staff auditing.
* Named campaign filters and task-focused analytics sections.
* Clear reports for coupon cost, store-credit movement and liability, assisted
  revenue, customer activity, and a unified audit trail.
* WordPress personal-data export, identifier erasure, and bounded retention.
* Affiliate applications, signed referral attribution, commissions, and referred-customer history.
* Partial withdrawals by administrator-recorded bank transfer or atomic store-credit conversion.

PromoGuard keeps coupons and orders owned by WooCommerce. It does not transmit
customer data to an external service and does not collect telemetry.

PromoGuard is designed for production stores. As with any plugin that manages
financial balances and order lifecycle data, test configuration changes on a
staging site and maintain current database backups.

== Installation ==

1. In WordPress, open Plugins > Add New Plugin > Upload Plugin.
2. Choose the complete PromoGuard ZIP and select Install Now.
3. Activate PromoGuard for WooCommerce. WordPress will require WooCommerce to be
   installed and active.
4. Open WooCommerce > PromoGuard and create a Draft campaign.
5. Assign existing native coupons, configure the campaign rules, and activate it.

PHP 8.1 or newer, WordPress 6.9 or newer, and WooCommerce 10.8 or newer are
supported by the current compatibility policy. PHP has been tested through 8.4,
WordPress through 7.2, and WooCommerce through 10.9.4. Back up the site before
installation or upgrade.

== Frequently Asked Questions ==

= Does PromoGuard replace WooCommerce coupons? =

No. Coupons and orders remain native WooCommerce records. PromoGuard stores the
campaign assignments and the shared customer usage ledger.

= Does PromoGuard send customer data elsewhere? =

No. PromoGuard has no telemetry or external customer-data service.

= What happens when personal data is erased? =

PromoGuard removes hashed identifiers and the WordPress user link. Anonymous
usage and aggregate facts remain where needed for accounting and lifetime-rule
enforcement. Eligibility decisions are retained for 365 days.

== Privacy ==

PromoGuard registers with the WordPress personal-data exporter and eraser and
adds suggested Privacy Policy Guide text. It stores keyed hashes rather than raw
email addresses in its own tables.

== Source ==

Readable administration sources are included in `assets/src`. Generated assets
in `assets/build` can be reproduced with:

`npm ci`
`npm run build`

== Changelog ==

= 0.6.0 =
* Added product links: affiliates search any product or pick from best sellers, see their commission, and copy or share a link to that product.
* Added payout modes: a store-credit wallet (default) that fills automatically from earnings, or bank withdrawals that affiliates request and the store pays manually.
* Added a staff-only Affiliate balances panel to record bank payments and move money between the wallet and cash owed.
* Simplified setup: the affiliate program works right after install, with one-click joining, prefilled terms and minimums, and advanced options tucked away.
* Bank details now encrypt with WordPress core's built-in fallback when the PHP Sodium extension is missing.
* Fixed affiliate area forms and styles not loading, and a commission release failure on already-completed orders.

= 0.5.0 =
* Added a native affiliate program with applications, signed tracking, exact commissions, refunds, and My Account reporting.
* Added manual bank-transfer withdrawals with encrypted bank details and no payment gateway connection.
* Added atomic store-credit conversion, separated bank permissions, lifecycle emails, and privacy retention.

= 0.4.0 =
* Added versioned spend-to-earn store-credit rules with cumulative and single-order qualification.
* Added idempotent background order evaluation, refund reversal, pending recovery, and audited recover/waive controls.
* Added customer progress, administration reporting, audit events, privacy support, and My Account progress.

= 0.3.0 =
* Added clear currency-separated reporting for promotion cost, store-credit movement and liability, assisted revenue, customers, and audit activity.
* Consolidated confusing report navigation into Overview, Store credit, Coupon campaigns, Customer activity, and Audit trail.
* Kept campaign rules and customer grant, withdraw, suspension, and refund controls unchanged.
* Added additive database indexes and resilient report loading with retry guidance.
* Added a safe PHP-version notice for servers below the required PHP 8.1.

= 0.2.0 =
* Added a customer promotion workspace for balances, usage, ledger history, and staff actions.
* Added audited store-credit grants and withdrawals plus customer redemption suspension controls.
* Reorganized analytics into Summary, Campaign performance, and Denials, with named campaign filters.
* Removed upper-version shutdowns for newer WordPress and WooCommerce releases while retaining minimum requirements.

= 0.1.0-dev =
* Added campaign-wide eligibility across native coupons.
* Added checkout reservations, lifecycle, refunds, and reconciliation.
* Added historical indexing, administration reports, and analytics.
* Added WordPress privacy tools, bounded retention, and security hardening.
