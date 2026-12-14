# Store-credit refunds and WP-CLI

This guide is for a store owner who is new to WP-CLI. It explains how PromoGuard restores store credit after a WooCommerce refund and how to inspect or safely correct an account.

## Example: the customer spent £17 from £20

Before the order, the customer had **£20**. PromoGuard consumed **£17**, leaving **£3**.

When an eligible WooCommerce refund covers at least £17 of product value and product tax, PromoGuard is designed to restore £17. The balance should return to £20, provided the customer has not used or received other credit in the meantime.

Shipping and fees are not eligible for store-credit restoration. A smaller partial refund restores only the eligible refunded amount. Because live sites can have custom refund plugins, failed hooks, or manual database changes, always verify the result after refunding.

## The normal refund method

1. Take a current database backup.
2. In WordPress, go to **WooCommerce > Orders** and open the order.
3. Check the order notes for a note such as `PromoGuard consumed £17...`.
4. Select **Refund** in the order.
5. Enter the product quantities or product amounts being refunded. Do not only change the order status.
6. Choose the gateway refund button when the payment should be sent back through the gateway, or choose the manual refund button when the money is being returned outside WooCommerce.
7. After the refund, check for an order note such as `PromoGuard restored £17...`.
8. Open the customer's **My Account > Store credit** page. The ledger should contain a `refund_restore` entry and the updated balance.

## Where to find WP-CLI

WP-CLI is normally used in a terminal supplied by your web host. Look for one of these:

- **cPanel:** Advanced > Terminal
- **Plesk:** Websites & Domains > SSH Terminal
- **Managed WordPress hosting:** SSH, Console, or Terminal in the hosting dashboard

If there is no terminal option, ask the host: “Please enable SSH or WP-CLI access for my WordPress site.”

After opening the terminal, check that WP-CLI exists:

```bash
wp --info
```

Find the WordPress folder:

```bash
pwd
ls
cd public_html
wp option get home
```

The final command should print the live website address. If it does not, do not run the remaining commands until you are in the correct WordPress directory.

## Check PromoGuard and find IDs

Check whether the plugin is active:

```bash
wp plugin get promoguard-for-woocommerce --field=status
```

Find a customer ID from the customer's email address:

```bash
wp user get customer@example.com --field=ID
```

In the examples below, replace `123` with that customer ID and replace `456` with the WooCommerce order ID.

## Read the customer's balance

```bash
wp eval '$repo = \PromoGuard\Credit\CreditRepository::from_wordpress(); echo $repo->balance(123, "GBP") . PHP_EOL;'
```

## Inspect the order's store-credit reservation

```bash
wp eval '$r = \PromoGuard\Credit\CreditRedemptionRepository::from_wordpress()->reservation(456); echo $r ? wp_json_encode(["status"=>$r->status,"consumed"=>$r->consumed_amount,"restored"=>$r->restored_amount,"currency"=>$r->currency], JSON_PRETTY_PRINT) : "No PromoGuard reservation found"; echo PHP_EOL;'
```

For the £17 example, a completed restoration should show `consumed` as 17 and `restored` as 17.

## Find the WooCommerce refund ID

```bash
wp eval '$order = wc_get_order(456); foreach ($order->get_refunds() as $refund) { echo "Refund ID: " . $refund->get_id() . " Amount: " . $refund->get_amount() . PHP_EOL; }'
```

## Retry PromoGuard's refund handler

Only use this after WooCommerce has created a real refund and you have identified its refund ID. Replace `789` with that refund ID.

```bash
wp eval '\PromoGuard\Credit\StoreCreditRefundLifecycle::from_wordpress()->handle_refund(456, 789); echo "PromoGuard refund handler completed." . PHP_EOL;'
```

The handler is designed to be idempotent: retrying the same WooCommerce refund must not restore it twice. Check the order notes and the balance again after running it.

## Safe manual credit correction

Do not edit PromoGuard database rows directly. The current balance, append-only ledger, and order reservation records must agree. A direct edit can make refunds and reports incorrect.

When a manual correction is required, add a new ledger entry with a unique support reference:

```bash
wp eval '$result = \PromoGuard\Credit\CreditRepository::from_wordpress()->grant(123, "17.00", "GBP", "manual_adjustment", "admin_adjustment", "manual:user:123:ticket:ABC-123", "Manual store-credit adjustment for ticket ABC-123"); echo wp_json_encode(["created" => $result->created, "balance" => $result->balance, "transaction_id" => $result->transaction_id]);'
```

Change `ABC-123` to a real, unique support or accounting reference. Reusing the same reference intentionally prevents the credit from being added twice.

## What to send a developer or host when it does not restore

Send them:

- the WooCommerce order ID;
- the WooCommerce refund ID;
- the customer WordPress user ID;
- the order notes mentioning PromoGuard;
- the balance command output;
- the reservation command output; and
- the exact time the refund was created.

Do not send passwords, private keys, database credentials, or payment details.
