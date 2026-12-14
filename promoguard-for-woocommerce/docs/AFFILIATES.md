# Affiliate program

PromoGuard 0.5.0 includes a first-party affiliate program. It does not depend on
Refmora at runtime, import Refmora records, call a payment gateway, or transmit
affiliate data to an external service.

## Setup

Open **PromoGuard > Affiliates**. Configure terms, attribution, cookie duration,
commission rules, qualifying order statuses, release behavior, and at least one
withdrawal method. Add a positive minimum for each enabled method in the store
currency. The program remains unavailable until **Setup is complete** and
**Enable affiliate program** are both selected.

Fixed commissions and withdrawal minimums are currency-specific. PromoGuard
never converts currencies or invents an exchange rate. Product-level affiliate
rules are available in the WooCommerce product data panel and are snapshotted
onto the order at checkout.

## Attribution and commissions

Referral links use a configurable, signed first-party cookie. Self-referrals are
rejected by WordPress user, session user, and billing email. Clicks are stored as
daily and lifetime aggregates. Repeated affiliate/link/requester pairs are
suppressed server-side for 30 minutes, signed browser suppression remains a
secondary control, and each affiliate/link pair has an atomic per-minute write
budget. The checkout snapshot preserves the affiliate, program generation,
product rules, currency, qualifying statuses, and release rules.

One commission is created per order. Ledger movements use exact decimal strings
and unique references. Refunds reduce pending or available earnings. If earnings
were already converted to store credit or marked as paid by bank, a later refund
can make available affiliate earnings negative; future commissions recover that
amount instead of rewriting settled history.

## Withdrawals

Affiliates may request part of their available balance. Only one unfinished
request is allowed per affiliate and currency. The amount moves from available
to reserved immediately, preventing concurrent or repeated withdrawals.

- **Bank transfer**: the affiliate saves an encrypted bank profile. An authorized
  administrator approves the request, sends the transfer outside PromoGuard,
  then records the bank reference. PromoGuard does not send money.
- **Store credit**: approval atomically moves the reserved affiliate balance into
  the same customer's PromoGuard store-credit account in the same currency.
  Conversion is final; later commission refunds become negative future affiliate
  earnings rather than removing already-issued store credit.

Shop Managers can review affiliates and commissions, reject withdrawals, and
approve store-credit conversions. Viewing encrypted bank details, approving bank
requests, and recording a completed bank transfer require the administrator-only
bank capabilities.

## Privacy and retention

Reusable bank details and per-withdrawal snapshots use authenticated XChaCha20-
Poly1305 encryption derived from the installation identity and WordPress secure
authentication salt. Bank withdrawals require PHP Sodium. Closed encrypted bank
snapshots are purged after the configured period; daily click detail is also
bounded, while lifetime aggregates and accounting events remain.

The WordPress personal-data exporter includes affiliate profile and balance
information. Erasure removes direct user links, reusable bank details, referral
codes, and customer attribution. It retains a non-reversible, purpose-specific
purchase-eligibility token so erasure cannot reset a first-purchase-only rule,
along with anonymous financial records needed for accounting, fraud prevention,
and refund reconciliation. Expired keyed click-abuse guards are deleted daily.

## Operational cautions

- Back up the database before upgrading and test the workflow on staging.
- Changing WordPress salts makes existing encrypted bank details unreadable.
  Reject affected open requests and ask affiliates to submit a new profile.
- Never enter banking passwords, PINs, card numbers, or online-banking
  credentials in a bank profile.
- Changing commission settings affects new checkout snapshots only.
- On multisite, activate PromoGuard separately for each site. Network-wide
  activation is intentionally rejected because tables, settings, and financial
  records are site-specific.
