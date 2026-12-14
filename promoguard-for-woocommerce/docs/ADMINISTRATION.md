# Administration

## Spend reward

**Settings → Spend reward** creates an immutable rule version in the WooCommerce store currency. A change reason is required whenever the enabled state, threshold, reward, qualification mode, or cycle changes. Saving unrelated settings preserves the active version.

**Customers** shows qualifying spend, remaining spend, earned and reversed rewards, the active rule version, and pending recovery. Authorized staff can recover available credit or waive an outstanding recovery; both actions are append-only and permanently audited.

**Reports → Spend rewards** provides qualifying net spend, issued and reversed rewards, net reward liability, progressing and qualified customers, and pending recovery totals by currency. The Audit trail includes rule changes, order contribution recalculations, reward ledger entries, reversals, recoveries, and waivers.

PromoGuard provides one WordPress-native workspace under **PromoGuard**. The
available sections follow explicit role capabilities, and every data-heavy view
loads only when opened.

## Roles and sections

| Section | Capability | Administrator | Shop Manager |
|---|---|---:|---:|
| Reports | `view_promoguard_reports` | Yes | Yes |
| Campaigns | `manage_promoguard` | Yes | Yes |
| Customers (read) | `view_promoguard_reports` | Yes | Yes |
| Customer promotion changes | `manage_promoguard_customer_promotions` | Yes | Yes |
| Settings | `manage_promoguard_settings` | Yes | Yes |
| Tools | `run_promoguard_tools` | Yes | Yes |

Custom staff roles need `manage_promoguard` to enter the workspace. Report,
customer-write, settings, and tool access are controlled independently inside
it. Customers and vendors receive none of these capabilities. REST routes
enforce the same capability boundaries as the visible controls.

## Reports and audit history

Reports are organized into Overview, Store credit, Coupon campaigns, Customer
activity, and Audit trail. The audit trail combines credit changes, coupon use
and restoration, staff actions, and denial decisions chronologically. Legacy
Dashboard, Usage history, and Decisions URL hashes open Reports automatically.
Internal campaign IDs are shown only as secondary references. Private
identifier hashes and diagnostic payloads are not returned.

## Customer promotion management

Open **Customers** and search by customer name, email, login, or WordPress user
ID. The list loads one bounded customer page and aggregates balances and usage
with grouped queries rather than querying once per customer.

The customer profile includes:

- available store credit by currency;
- campaign and coupon usage linked to WooCommerce orders;
- the append-only store-credit ledger; and
- the append-only staff action log.

Authorized staff can add credit, withdraw only the currently available amount,
and suspend or resume store-credit and PromoGuard campaign-coupon redemption.
Every change requires a reason. Credit changes also require a unique reference
such as a support ticket number; repeating the same reference is safe and will
not change the balance twice.

Ledger and staff-action rows are never edited or deleted. A correction is made
with a new reversing grant or withdrawal so the history remains explainable.
Reserved credit cannot be withdrawn because it may still belong to an unpaid
order.

WooCommerce coupons are not owned by PromoGuard or by a customer. The customer
profile reports coupons that customer used. Attach or detach coupon definitions
under **Campaigns**, and edit or delete the native coupon under **Marketing >
Coupons**. Customer-level campaign suspension prevents that customer from
redeeming any PromoGuard campaign coupon without mutating WooCommerce coupon
records.

## Settings

**Delete PromoGuard data when the plugin is uninstalled** is explicit consent
for uninstall cleanup. It is off by default. Deactivating the plugin never
removes campaign, customer, usage, or decision data.

Storage engine health is read-only. PromoGuard requires InnoDB for lock-safe
customer state and usage transitions; repair an unsupported database before
using protected promotions.

## Signup bonus and store credit

Signup bonuses are standalone store-credit campaigns. They do not create,
assign, validate, or mutate WooCommerce coupons and do not share the coupon
campaign API.

Administrators and Shop Managers can configure both audiences under **Settings → Signup bonus**:

- Customers default to `10` units of the current WooCommerce store currency on
  registration. The customer campaign can be disabled and its amount changed.
- Dokan vendors default to `10` units only after Dokan enables the vendor. The
  vendor campaign can instead award on registration or be disabled.
- A zero amount records no transaction. Existing awards are not recalculated
  when rules change.

Each award uses a source-scoped idempotency reference, so repeated WooCommerce
or Dokan hooks cannot grant the same audience/event bonus twice. Balances are
currency scoped; every successful grant appends an immutable ledger row.
## Historical indexing

Historical indexing reconstructs PromoGuard usage from existing WooCommerce
orders. It runs in bounded Action Scheduler batches and supports HPOS and legacy
order storage through WooCommerce CRUD APIs.

- Leave **Order IDs** blank to scan all eligible historical orders.
- Enter up to 100 unique, comma-separated positive order IDs for a targeted job.
- Choose a batch size from 1 to 100; the default is 50.
- **Pause** is available for queued or running jobs.
- **Resume** is available for paused jobs.
- **Retry failures** is available for a failed job or a completed job with
  retryable order errors.
- **Restart job** resets progress for a paused, completed, or failed job.

Starting a full scan and restarting a job require confirmation. The current job
view exposes bounded counters and safe error summaries. Refreshing status is a
single read; mutations use their returned job snapshot and do not perform a
redundant follow-up request.

## Accessibility and responsive behavior

Workspace navigation uses visible current-page state and preserves deep links in
the URL hash. Loading and mutation feedback is announced through polite status
regions, controls expose visible keyboard focus, motion respects the reduced
motion preference, and history tables become labelled record cards on narrow
screens.
