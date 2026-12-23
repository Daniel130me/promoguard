# Affiliate program

PromoGuard includes a first-party affiliate program. It does not depend on
Refmora at runtime, import Refmora records, call a payment gateway, or transmit
affiliate data to an external service.

## Setup

The program is on as soon as the plugin is installed, with working defaults. No
save is needed. To change the commission or turn the program off, open
**PromoGuard > Affiliates** and click **Save**. The defaults are:

- Any logged-in customer can join with one click from **My Account > Affiliate
  area**. Approval is off unless you turn on *I want to approve each new
  affiliate myself* under **Advanced settings**. A customer the store has
  rejected always goes back to review, even when approval is off.
- Standard affiliate terms are included. Edit them if you want; clearing the box
  restores the standard text.
- Store credit and manual bank transfer are both on. Minimums default to 1 (store
  credit) and 50 (bank) in the store currency when left blank.
- Bank details are encrypted with XChaCha20-Poly1305. The native PHP Sodium
  extension is used when present; otherwise WordPress core's bundled
  sodium_compat library provides the same algorithm, so no server change is
  needed.

Tracking, release timing, qualifying order statuses, extra currencies, privacy
retention, appearance, and emails live under **Advanced settings** and are
optional.

Fixed commissions and withdrawal minimums are currency-specific. PromoGuard
never converts currencies or invents an exchange rate. Product-level affiliate
rules are available in the WooCommerce product data panel and are snapshotted
onto the order at checkout.

## Promoting products

The affiliate area has a **Promote a product** section. It lists the store's
best sellers (up to 12) and has a search box for any other product. Each product
shows what the affiliate earns, using the product's own commission setting when
it has one, plus a copy button and WhatsApp, Facebook and Telegram share links.
The link opens the product page with the affiliate's code, so it is tracked like
the main referral link. Products with commission turned off, out of stock,
hidden from the catalogue, or not published are not offered.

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

## How affiliates get paid

The settings page offers two payout modes. Switching is safe at any time.

### Store credit wallet (default)

- When a commission becomes available, PromoGuard moves it straight into the
  customer's PromoGuard store credit in the same currency, in one database
  transaction. The affiliate sees a "Your wallet" balance and "On the way"
  (pending) earnings. There is no withdraw button or request form.
- Saving settings in wallet mode also moves any earnings already waiting as
  cash into wallets.
- Affiliates can still save "Payout details" (encrypted bank details). The form
  makes no mention of cashing out.
- Staff use **Affiliate balances** on the Affiliates admin page to:
  - record a bank payment taken from the wallet or from cash owed (a bank
    reference is required);
  - move wallet credit to cash owed;
  - move cash owed back into the wallet;
  - view the affiliate's decrypted payout details.

  Credit held by an order checkout is never removed. Affiliates never see this
  panel or these moves.
- A refund after earnings reached the wallet does not take credit back; it
  becomes a negative balance that future commissions repay.

### Bank withdrawals

Affiliates see a "Request payout" form once their payout details are saved, and
can request any amount from the minimum up to their available balance. Only one
unfinished request is allowed per affiliate and currency. The amount moves from
available to reserved immediately, preventing concurrent or repeated requests.
An authorized administrator approves the request, sends the transfer outside
PromoGuard, then records the bank reference. PromoGuard never sends money.

### Permissions

Shop Managers can review affiliates and commissions, reject requests, and move
money between the wallet and cash owed. Viewing encrypted payout details,
approving bank requests, and recording bank payments require the
administrator-only bank capabilities.

## Privacy and retention

Reusable bank details and per-withdrawal snapshots use authenticated XChaCha20-
Poly1305 encryption derived from the installation identity and WordPress secure
authentication salt. Bank withdrawals use native Sodium or WordPress core's sodium_compat fallback. Closed encrypted bank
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
