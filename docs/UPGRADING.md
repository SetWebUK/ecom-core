# Versioning and upgrading

## Where the package lives

`pine/commerce` is a standalone, public repository (**`SetWebUK/ecom-core`**, repo A in [PLAYBOOK.md](PLAYBOOK.md)
part 1, MIT licence): its own `composer.json`, tests (`composer test`, Orchestra Testbench on in-memory SQLite),
`README.md`, `CHANGELOG.md`, `LICENSE`, `VERSION`. The platform is developed in a clone of that repository; clients
install tagged releases with composer.

Clients install it in one of two modes (`composer.json`):

| Mode | Repository | Constraint | Use |
|---|---|---|---|
| VCS | `{"type": "vcs", "url": "https://github.com/SetWebUK/ecom-core.git", "no-api": true}` (or the SSH URL `git@github.com:SetWebUK/ecom-core.git`) | `^1.2` | every committed client (staging + live); `composer.lock` pins the release |
| path | `{"type": "path", "url": "../ecom-core", "options": {"symlink": true}}` | `*@dev` | local development of the package together with a client – never committed |

New clients: `commerce:new-client … --repo=<git url>` (VCS) or `--path=<dir>` (path). Switching an existing client
from a path repository: PLAYBOOK part 1.7. Repository access on servers: PLAYBOOK part 1.6 (none needed for the public
HTTPS URL). The package's `extra.branch-alias` maps `dev-main` to `1.4.x-dev`, so a staging site can track unreleased
work with `"pine/commerce": "1.4.x-dev"`.

## Releasing

Versions come from git tags `vX.Y.Z` (no `version` key in composer.json). Per release: move the `[Unreleased]`
notes in `CHANGELOG.md` under the new number, set the same number in `VERSION` and `Pine\Commerce\Commerce::VERSION`
(`tests/PackageRepositoryTest.php` checks all three agree), `composer test`, commit `Release vX.Y.Z`, tag, push.
Hotfixes branch from the released tag and are merged back to `main`. Step by step: PLAYBOOK part 3.

## Upgrading a client

```bash
composer update pine/commerce            # only this package – never a blanket `composer update` on a live site
php artisan migrate --force              # package migrations are additive only
php artisan commerce:publish             # admin assets (copies) → public/vendor/commerce/admin
php artisan commerce:theme:publish       # theme assets (copies)
php artisan optimize:clear && php artisan optimize
php artisan commerce:doctor
```

(The client skeleton wraps the last four as `composer deploy`.) Take a database backup first, upgrade staging
before live, and re-run the client's tests (`composer test`) and a URL parity check
(`php artisan commerce:verify-urls <saved sitemap>`).

Read the release notes for:

- **config keys** added to the package defaults – a client file that overrides that top-level key must copy the new
  sub-key (the merge is shallow), otherwise the feature gets `null`;
- **theme contract** changes (new optional views, new `supports` keys) – run `php artisan commerce:theme:check`;
- **admin view overrides** in `resources/views/vendor/commerce/…` – diff them against the new package views.

### Upgrading from 1.10 to 1.11

1.11 adds the visual page builder. One additive migration (`pages.design`, `design_html`, `design_css`), no config
keys. Run `composer update pine/commerce`, `php artisan migrate`, `php artisan commerce:publish` (new admin JS/CSS and
the GrapesJS files), `php artisan commerce:theme:publish` (the default theme's new `css/page-design.css`), then
`php artisan optimize:clear && php artisan optimize`. Admin › Updates does all of this. Nothing changes on the
storefront until someone designs a page. Themes that don't extend the default theme show designed pages through
their `pages.full-width` / `pages.default` view until they add `pages.designed` (see ARCHITECTURE.md, theme contract).
Sites overriding the admin page form should diff it. See CHANGELOG `[1.11.0]`.

A second migration, `2026_10_30_000100_clear_copied_variant_skus`, clears variant SKUs that equal their product's SKU
(copies left by the WooCommerce REST importer, which stopped the admin saving those products). It changes data and
can't be undone; nothing a customer sees changes.

"Debit or credit card" through PayPal now takes the card on the checkout (PayPal's card fields), so `commerce:theme:publish`
matters: until the new `js/checkout.js` is published the method keeps opening PayPal's page. Themes with their own
`checkout.js` or `checkout.partials.payment-methods` keep that PayPal-page fallback until they render
`checkout.partials.paypal-card-fields` and handle `wallets.card` (see CHANGELOG `[1.11.0]`, theme contract). Nothing to
change in PayPal: the fields use the same keys, and PayPal hides them on accounts it hasn't approved for advanced card
payments (the PayPal page is used there).

### Upgrading from 1.9 to 1.10

1.10 is additive: no migrations, no config keys. Run `composer update pine/commerce`, then `php artisan commerce:publish`
(admin JS changed), then `php artisan optimize:clear && php artisan optimize`. Admin › Updates does all of this. Pages
imported with WPBakery/Impreza shortcodes then open in the editor without that code; nothing changes on the storefront
until someone edits and saves such a page, and then only the stored HTML gets tidier. Sites overriding the page or post
admin forms, or `components/admin/rich-editor`, should diff them. See CHANGELOG `[1.10.0]`.

### Upgrading from 1.9.0 to 1.9.1

No code changes on the site. Add `"no-api": true` to the pine/commerce repository in `composer.json` (by hand, then
commit): composer reads the tags with git instead of the GitHub API, whose 60 calls an hour per server IP run out on
shared servers and make Admin › Updates fail. See CHANGELOG `[1.9.1]`.

### Upgrading from 1.8 to 1.9

1.9 is additive: no migrations; two optional config keys (`commerce.admin.brand.color` / `accent`, default null). Run
`composer update pine/commerce`, then `php artisan commerce:publish` (admin CSS/JS changed), then
`php artisan optimize:clear && php artisan optimize`. Admin › Updates does all of this. The back office then takes the
shop's theme colours and store logo; set `commerce.admin.brand.color` (or `false`) if they don't suit it. Sites
overriding the sidebar, top bar or admin layouts should diff them. See CHANGELOG `[1.9.0]`.

### Upgrading from 1.7 to 1.8

1.8 is additive: no migrations, no config keys. Run `composer update pine/commerce`, then `php artisan commerce:publish`
(admin CSS changed), then `php artisan optimize:clear && php artisan optimize`. Admin › Updates does all of this. The
home page gains a "To do" card; administrators see go-live problems in it (payments off or in test mode, no delivery,
emails not sent), so expect it on staging sites that use PayPal sandbox or `MAIL_MAILER=log`. Sites overriding the
dashboard, order or variant admin views should diff them. See CHANGELOG `[1.8.0]`.

### Upgrading from 1.6 to 1.7

1.7 is additive. One migration (`coupons.show_in_price`, default false). Run `composer update pine/commerce`, then
`php artisan migrate --force`, then `php artisan optimize:clear && php artisan optimize`. Admin › Updates does all of this.
Nothing changes in the shop until an automatic discount has "Show the reduced price in the shop" ticked. Themes that
print `ProductPresenter::offers()` should check the new `in_price` key, and so should client presenters overriding
`sale()`/`price()`. See CHANGELOG `[1.7.0]`.

### Upgrading from 1.5 to 1.6

1.6 is additive: everything new is off or unchanged until switched on, except bug fixes. Four migrations, all adding
nullable columns / a new table: variant sale dates (`product_variations.sale_starts_at/ends_at`), automatic discounts
(`coupons.auto_apply/label/buy_quantity/show_countdown`), product labels (`products.labels`), loyalty points
(`loyalty_points`, `carts.loyalty_points`). Full list: CHANGELOG `[1.6.0]`.

- `composer update pine/commerce`, `php artisan migrate --force` (Admin › Updates does both), then
  `php artisan commerce:publish && php artisan commerce:theme:publish && php artisan optimize:clear && php artisan optimize`
  – the default theme's scripts changed (order attribution cookie, loyalty points at checkout).
- Behaviour changes to know about: a variant's sale price now respects sale dates (re-run the WooCommerce import's
  products step to bring in per-variation dates); Ready to send has no hard-coded "DPD" any more (set
  `shipping.default_carrier` to keep a default); every order now records its real origin (before: always Direct).
- New config keys with defaults: `shipping.default_carrier` (null), `catalog.labels` (no automatic labels),
  `catalog.search` ('broad'), `features.loyalty` (false), `loyalty.*`, `payments.gateways.paypal_card`,
  `payments.gateways.paypal_googlepay`, `payments.gateways.paypal_applepay`. A client config
  with its own `shipping`, `catalog` or `payments` block copies the new keys in to use them (blocks merge shallowly).
- Google Pay / Apple Pay through PayPal: switch them on in Admin › Settings › Payments once the PayPal app has them under
  Features. For Apple Pay, register each domain with PayPal; the file Apple checks is served at
  `/.well-known/apple-developer-merchantid-domain-association` (keep that path reachable: no redirect or firewall rule).
  Child themes overriding `checkout/show`, `checkout/pay` or `checkout/partials/payment-methods` copy the wallet parts.

### Upgrading from 1.4 to 1.5

1.5 is additive. One migration (`2026_10_03_000100_add_import_sources_and_woo_api_imports`): a nullable, indexed
`import_source` column on the tables the importers key on a WordPress id, and the new `woo_api_imports` table. Existing
rows keep `import_source = null` (= the database importer), so nothing changes for imported shops.

- `composer update pine/commerce`, `php artisan migrate --force` (Admin › Updates does both), then
  `php artisan optimize:clear && php artisan optimize`.
- New config block `commerce.woo_api` and feature switch `features.woo_api_import` (default on). A client whose
  `config/commerce.php` overrides the whole `features` block gets the package default for the new key (merged per key).
- The database importer now also writes `order_tax_lines` for imported orders, and records the source site in the
  setting `import.wordpress.site_url` after a real run.

### Upgrading from 1.1 to 1.2

1.2 is additive: no migrations, no renames. Full list: CHANGELOG `[1.2.0]`.

- `composer update pine/commerce`, then `php artisan commerce:publish`, `php artisan commerce:theme:publish`,
  `php artisan optimize:clear && php artisan optimize` (no `migrate` needed, running it is harmless).
- A client whose `config/commerce.php` has its own `invoices.attach` block: add `'customer_invoice' => false|true`
  (missing = off). It decides whether the admin "Order details / invoice" email carries the invoice PDF; the owner can
  change it in Settings › Invoices.
- Client scheduled jobs in `routes/console.php` keep working; moving them to `Commerce::scheduledTask()` gives them the
  web fallback and a row in `commerce:schedule:status` (EXTENDING.md "Scheduled tasks").
- Product CSV exports now fill `tax_class` (`parent` = same as the product) and `shipping_class` on variant rows;
  scripts that read the export should expect them.

### Upgrading from 1.0 to 1.1

1.1 is additive (five new migrations, no renames). Full list: CHANGELOG `[1.1.0]`; step-by-step checklist: PLAYBOOK
§3.3 "Upgrading a client from 1.0.x to 1.1".

- `composer update pine/commerce` now also installs `dompdf/dompdf` ^3.1 (PDF invoices). `ext-zip` is optional.
- The package defaults switch the new features **on** (prices including VAT, UK rates and zone on install, image
  sizes + WebP, invoice numbers and PDFs on emails, customer invoice download, scheduler web fallback). To keep 1.0
  behaviour, copy the `tax`, `shipping.install_zones`, `images`, `invoices` and `scheduler` blocks from the reference
  client's `config/commerce.php` (the merge is shallow – a client file that overrides one of these top-level keys
  must list every sub-key it needs; `images` falls back per sub-key).
- Run `php artisan commerce:images:generate --missing` once, and add the cron line
  `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1` (`commerce:schedule:status` checks it).
- Abandoned-cart reminders stay off until the owner switches them on (Settings › Abandoned carts).
- Themes not based on `default` must add `checkout/verify-email`; everything else in the theme contract is optional
  (THEMES.md "1.1 contract changes at a glance").

#### Tax and shipping zones

- The migration is additive and keeps totals: an old `tax.rate` becomes one equivalent rate row (+ "prices exclude
  tax"), existing delivery options move into one zone. Nothing to do for the shop to behave as before.
- New package config key `tax` (defaults for **new** stores: prices including VAT). A client that wants the pre-1.1
  behaviour for settings nobody has saved yet adds `'tax' => ['prices_include_tax' => false, 'display_shop' => 'excl',
  'display_cart' => 'excl', …]` to its `config/commerce.php`. A client that overrides the
  top-level `shipping` key should add `'install_zones' => false|true` next to its `carriers`.
- Importer: `commerce-import.shipping.zones` (default true) – set it to false to keep the pre-1.1 flat shipping import.
- Settings › Checkout no longer has the "VAT rate" field: rates are on Settings › Tax.
- Themes: `Cart::totals()` keeps its keys (amounts without tax) and adds `*_display`, `tax_lines`, `display_incl`; a
  theme that wants VAT-inclusive display or per-rate VAT lines uses them (see the default theme's
  `checkout/partials/summary.blade.php`, `cart/side-cart.blade.php`, `checkout/partials/order-summary.blade.php`,
  `emails/partials/order-details.blade.php`) and posts the address fields to `/checkout/update` so zones and tax follow
  the customer. Themes that do neither keep working.
- Details: [TAX-AND-SHIPPING.md](TAX-AND-SHIPPING.md).

## What counts as a breaking change (SemVer)

The public API of `pine/commerce` is:

| Surface | Reference |
|---|---|
| Theme contract: view names, the data each view receives, `supports` keys, theme.json keys | ARCHITECTURE.md §7–§8 |
| Config keys and their meaning (`commerce.*`, `commerce-import.*`), environment variables | §10 |
| Extension API (`Pine\Commerce\Commerce::*`, `ThemeDefinition` hooks, events and their payloads) | §11 |
| Importer interfaces (`Pine\Commerce\Import\Contracts\*`) and command options | §12 |
| Route names and URLs, cookie/header names, admin asset URLs | §4.4, §1 |
| Database schema (table + column names) | – |

- **Patch** (1.0.x): bug fixes, no API change.
- **Minor** (1.x.0): additions only – new config keys with defaults that keep current behaviour, new optional
  theme views, new events, new commands/options, new **additive** migrations.
- **Major** (x.0.0): anything that removes or renames an item above. Table/column renames are not done at all
  (clients hold live data); a schema change is always a new column/table plus a data migration.

Bump `VERSION` and `Pine\Commerce\Commerce::VERSION` with every tag (shown by `commerce:doctor` and Admin › Settings ›
System), and list in `CHANGELOG.md`, per release, config keys added, contract changes and required client actions.

## Rules for package changes

1. Every existing client's storefront stays byte-identical unless the client opts in: clients with a like-for-like
   theme run their regression check (ARCHITECTURE.md §14, PLAYBOOK 3.4) against each release.
2. Client-specific values go to config (with a neutral package default and the old value in the client's config),
   the client theme or client adapters – never hard-coded in the package. The package names no client.
3. New behaviour ships behind a config key or feature switch whose default preserves current behaviour.
4. Tests for package code live in the package's `tests/` (`Pine\Commerce\Tests\TestCase`) and set their own config;
   they run standalone (`composer test`). Database tests use in-memory SQLite (`InstallsNeutralStore`) or the
   `scratch` connection (`zz_` prefix, tables dropped in `tearDown()`).
