# PromoGuard for WooCommerce

PromoGuard groups native WooCommerce coupons into campaigns and applies shared
customer eligibility rules across every coupon in a campaign.

Version `0.6.0` adds affiliate payout modes: a store-credit wallet that fills
automatically from earnings, or bank withdrawals that the store pays manually.
Setup is a single switch with one-click joining. No payment gateway is
connected.
Test every update on staging before installing it on a production store.

## Development requirements

- PHP 8.1 or newer (tested through PHP 8.4; PHP 8.3 recommended)
- Composer 2
- Node.js 20-24 and npm 10+
- Docker for the isolated `wp-env` environment

## Setup

```sh
composer install
npm install
npm run build
npm run env:start
```

Run PHP checks with `composer check` and JavaScript checks with `npm run check`.
See [docs/TESTING.md](docs/TESTING.md) before running integration tests.
See [docs/ADMINISTRATION.md](docs/ADMINISTRATION.md) for roles, reports,
settings, and historical-indexing operations.
See [docs/ANALYTICS.md](docs/ANALYTICS.md) for metric definitions, filters,
currency handling, caching, and campaign breakdowns.
See [docs/PRIVACY.md](docs/PRIVACY.md) for stored data, WordPress privacy tools,
retention, authorization boundaries, and security verification.
See [docs/AFFILIATES.md](docs/AFFILIATES.md) for affiliate setup, attribution,
commissions, withdrawals, permissions, refund behavior, and retention.
See [docs/RELEASE.md](docs/RELEASE.md) for reproducible packaging and artifact
acceptance.

## Release build and source disclosure

The generated administration assets in `assets/build` are reproducible from
the readable JavaScript and CSS sources in `assets/src`:

```sh
npm ci
npm run build
```

Build a production ZIP with `npm run package`. The packaging script applies
`.distignore`, creates an authoritative Composer autoloader without development
packages, verifies required and forbidden files, and writes the archive to
`dist/`.
