# Changelog

## [0.6.0] - 2026-12-23

### Added

- Promote a product: affiliates search any product or pick from the store's
  best sellers, see what they earn on it, and copy or share a ready-made
  referral link to that product page. Products with commission turned off,
  out of stock, hidden or unpublished are left out.
- Affiliates see when each waiting commission lands in their wallet (or is
  ready to pay out), with a countdown, and the next amount and date under
  "On the way".
- The store admin is emailed when an affiliate adds or changes payout details,
  and the affiliate's own alert now explains what to do if it was not them.
- Payout modes. **Store credit wallet** (the default) moves every commission into
  the customer's store credit as soon as it is available, and affiliates see only
  a wallet balance. **Bank withdrawals** shows affiliates a "Request payout" form
  that the store pays by manual bank transfer.
- Affiliate balances admin panel: staff record bank payments from the wallet or
  cash owed, move money between the wallet and cash owed, and view encrypted
  payout details. Affiliates never see it.
- Commission, withdrawal and balance lists in the admin show formatted
  currency amounts instead of raw values such as "USD 10.00000000".

### Changed

- The affiliate area says "Payout details" instead of "Bank profile", and uses
  plain status names ("Being confirmed", "Added to wallet").
- Affiliate setup is a single "Turn on the affiliate program" switch; the
  separate "Setup is complete" step is gone. The program is on from install
  with working defaults, so no save is needed. Sites that saved it as off stay
  off, and unreadable settings fall back to off.
- Customers join the affiliate program with one click by default. Admin approval
  and application questions are optional and off for new installs. Rejected
  customers still return to review when they ask again.
- Standard affiliate terms and default withdrawal minimums are filled in, so
  settings save without legal drafting or minimum fields.
- The settings page uses plain-language labels and moves tracking, release,
  currency, privacy, appearance, and email options under Advanced settings.
- Bank details encrypt with WordPress core's sodium_compat when the PHP Sodium
  extension is not loaded, so bank withdrawals no longer need a server change.

### Fixed

- Admin tables (balances, commissions, withdrawals) now name every value,
  including on narrow screens, and commission states read in plain words.
- The commission settings show only the box for the chosen type, and
  other-currency amounts sit under the setting they belong to.
- Payout details use clear field names; the bank-copy retention setting says
  it never deletes an affiliate's saved details.
- Stylesheets now refresh after reinstalling the same release.
- A pending applicant who joins after approval is turned off now receives a
  referral code and approval timestamp.
- The Affiliate area join, bank-profile, and withdrawal forms never submitted,
  and its styles never loaded, because the endpoint was not registered with
  WooCommerce's endpoint list.
- A commission created and released in the same reconciliation (an order that
  is already completed with no waiting period left) failed with a negative
  pending balance because the updated account was discarded.

## [0.5.0] - 2026-12-13

### Added

- A native affiliate program with applications, approval, signed referral
  attribution, aggregate click reporting, referred customers, and an accessible
  WooCommerce My Account area.
- Global and product-level percentage or currency-specific fixed commissions,
  immutable checkout snapshots, manual or delayed release, first-purchase or
  repeat-purchase policies, and refund reconciliation.
- Exact, currency-scoped affiliate accounts and an append-only ledger with
  partial withdrawal reservations and optimistic lifecycle versioning.
- Manual bank-transfer withdrawals using authenticated encrypted bank profiles
  and immutable request snapshots; PromoGuard does not connect a payment gateway.
- Atomic same-currency conversion of approved affiliate earnings to PromoGuard
  store credit.
- Capability-separated administration, lifecycle emails, WordPress privacy
  export/erasure support, click retention, and bank-snapshot retention.

### Security

- Bank-detail viewing, bank-request approval, and bank settlement are restricted
  to administrator-only capabilities. Shop Managers can approve store-credit
  conversions without access to bank data.
- Referral cookies are signed, self-referrals are rejected, financial mutations
  are transactional and idempotent, and bank instructions require PHP Sodium.

## [0.4.0] - 2026-09-24

- Added immutable, currency-scoped spend-reward rule versions with cumulative or single-order qualification and one-time or repeating cycles.
- Added Action Scheduler order evaluation, exact qualifying-spend accounting, idempotent awards, refund reversals, and reservation-safe pending recovery.
- Added customer recovery/waiver controls, customer and My Account progress, spend-reward reports, audit events, and privacy handling.
- Preserved signup bonuses, coupon campaigns, redemption, refund restoration, and existing customer controls as independent systems.
- Fixed the historical-indexing status view so an empty successful WordPress REST response is displayed as an idle state instead of a JSON parsing error.

All notable changes to PromoGuard for WooCommerce are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project uses semantic versioning once a public release line begins.

## [0.3.0] - 2026-09-09

### Added

- Business reporting for store-credit issuance, use, refunds, withdrawals,
  outstanding liability, reservations, coupon cost, assisted orders, revenue,
  customers reached, and promotion cost rate.
- Previous-period comparisons, daily movement, customer performance, a unified
  cursor-based audit trail, and CSV export of loaded audit rows.
- Read-only reporting endpoints with bounded UTC filters, resilient retries,
  and support request IDs for unexpected failures.

### Changed

- Replaced Dashboard, Analytics, Usage history, and Decisions navigation with a
  single Reports workspace organized into five clearly explained sections.
- Preserved legacy report URL hashes by redirecting them to Reports.
- Added report indexes through additive migration 1.5.0 and shared cache
  invalidation for coupon and store-credit mutations.
- Added an early PHP-version guard so replacing an active copy on an older
  server shows an upgrade notice instead of triggering Composer's fatal check.

### Security

- Reporting remains read-only and protected by `view_promoguard_reports`.
- Campaign and customer capabilities, immutable ledgers, and existing grant,
  withdraw, suspension, refund, and lifecycle rules remain unchanged.

## [0.2.0] - 2026-08-27

### Added

- A customer promotion workspace showing currency-separated store-credit
  balances, campaign/coupon usage, ledger entries, and staff action history.
- Audited, idempotent store-credit grants and withdrawals that preserve the
  append-only ledger and never withdraw reserved funds.
- Customer-level suspension controls for store-credit redemption and
  PromoGuard campaign coupon redemption.
- A dedicated customer-promotion capability for administrators, Shop Managers,
  and explicitly authorized custom staff roles.
- WordPress personal-data export and erasure handling for the new staff-action
  records and customer promotion controls.

### Changed

- Reorganized analytics into Summary, Campaign performance, and Denials
  sections with clearer explanations and named campaign selectors.
- Replaced raw campaign-ID inputs in usage and decision reports with bounded,
  name-sorted campaign options; internal IDs remain secondary references.
- Newer WordPress and WooCommerce versions no longer deactivate PromoGuard;
  minimum supported versions remain enforced.

### Security

- Customer write operations require `manage_promoguard_customer_promotions`.
- Customer targets are limited to configured customer roles, write reasons are
  required, amounts are exact decimals, and every adjustment is idempotent.
- Database migration 1.4.0 is additive and preserves existing campaign,
  customer, usage, order, and store-credit records.

## [0.1.0-dev] - 2026-07-25

### Added

- Campaign-level eligibility across assigned native WooCommerce coupons.
- User-first and hashed-email customer identity with safe guest merging.
- Atomic checkout reservations, order lifecycle transitions, expiration,
  refunds, and reconciliation.
- HPOS-compatible historical indexing with Action Scheduler and WP-CLI controls.
- Accessible campaign administration, operational reports, and currency-safe
  analytics.
- WordPress personal-data export and erasure with anonymous accounting
  retention.
- Daily bounded retention for eligibility decisions older than 365 days.
- Standalone, administrator-configurable signup bonuses backed by currency-scoped store-credit balances and an append-only ledger.
- Customer registration awards by default; Dokan vendor awards wait for vendor approval by default.

### Security

- Capability-separated REST settings, reports, campaign operations, and tools.
- Prepared and bounded persistence queries with fixed public error messages.
- Negative runtime coverage for authorization, markup sanitization, key/hash
  redaction, and injection-style filters.
