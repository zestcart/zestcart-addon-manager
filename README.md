<p align="center"><a href="https://zestcart.io/product/add-on-manager/?utm_source=github&utm_medium=logo&utm_campaign=zestcart-addon-manager"><img src="https://zestcart.io/wp-content/uploads/2026/11/zestcart-addon-manager-300x300.png" width="96" height="96" alt="ZestCart Add-on Manager"></a></p>

<h1 align="center">ZestCart Add-on Manager</h1>

<p align="center"><b>Install and update ZestCart add-ons and themes from zestcart.io in one click, with your licence key.</b></p>

<p align="center"><img src="https://img.shields.io/badge/version-1.1.0-ffcc00" alt="Version 1.1.0"> <img src="https://img.shields.io/badge/PHP-8.1%2B-777bb4" alt="PHP 8.1+"> <img src="https://img.shields.io/badge/WordPress-6.7%2B-21759b" alt="WordPress 6.7+"> <img src="https://img.shields.io/badge/licence-GPL--2.0--or--later-blue" alt="GPL-2.0-or-later"> <img src="https://img.shields.io/badge/price-free-2ea44f" alt="Free"></p>

<p align="center"><a href="https://zestcart.io/product/add-on-manager/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=zestcart-addon-manager">Product page</a> · <a href="https://zestcart.io/docs/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=zestcart-addon-manager">Docs</a> · <a href="https://zestcart.io/add-ons/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=zestcart-addon-manager">All add-ons</a> · <a href="https://zestcart.io/support/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=zestcart-addon-manager">Support</a></p>

> A free add-on for **[ZestCart](https://zestcart.io/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager)**, the free e-commerce plugin for WordPress with 0% transaction fees. Needs the [ZestCart plugin](https://github.com/zestcart/zestcart) (0.1.1 or newer) to be installed and active.

The Add-on Manager turns ZestCart → Plugins and ZestCart → Themes into the full zestcart.io catalog. Install and update add-ons and themes in one click with your licence key, and every package is checked before it’s installed.

## What you get

- **The whole catalog in your store.** Browse every ZestCart add-on and theme by category, with free and Pro clearly marked.
- **One-click installs and updates.** No zip files to download and upload. Updates also appear in WordPress’s own Updates screen and work with auto-updates.
- **Connect your account.** Approve the site on zestcart.io once, and every key you own with a free site slot is added automatically. New purchases are picked up by a daily check.
- **Several keys, one store.** Keep one key per add-on you bought, or a single Pro key for everything. Each install uses the key that unlocks it.
- **Checked before installing.** Every package’s size, SHA-256 checksum and Ed25519 signature must match before WordPress touches it.
- **Private by design.** Only masked keys ever reach the browser.

## Screenshots

![ZestCart → Plugins with the Add-on Manager: the catalog, your licence, and one-click install and activate.](https://zestcart.io/wp-content/themes/zestcart-io/assets/product-shots/addon-plugins.webp?v=6b138537)

*ZestCart → Plugins with the Add-on Manager: the catalog, your licence, and one-click install and activate.*

## Why it’s a separate download

WordPress.org doesn’t let plugins listed there install code from other servers, so ZestCart itself never downloads anything. Without this add-on, the Plugins and Themes pages explain how to get add-ons. With it, they become the full catalog.

## Good to know

- Free. Download it once from zestcart.io, and it keeps itself and everything else up to date.
- Disconnecting your account keeps the keys you’ve already added.

[Read the guide in the docs →](https://zestcart.io/docs/add-ons/installing-add-ons/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager)

## Install

1. Install and activate the [ZestCart](https://github.com/zestcart/zestcart) plugin.
2. Download **zestcart-addon-manager.zip** from the [latest release](../../releases/latest) or from the [product page](https://zestcart.io/product/add-on-manager/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager).
3. In WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Install Now**, then **Activate**.

Or install it in one click from **ZestCart → Add-ons** inside your store.

**Requires:** WordPress 6.7+, PHP 8.1+, ZestCart 0.1.1+.

## Setup and technical details

Free add-on, downloaded from zestcart.io (not WordPress.org). It fills ZestCart → Plugins and
ZestCart → Themes with the zestcart.io catalog and installs and updates our add-ons and themes in
one click, with the store's zestcart.io licence key.

### Why it's separate

WordPress.org doesn't allow plugins listed there to install or update plugins, themes or add-ons
from other servers (guideline 8). So ZestCart itself never downloads code: without this add-on its
Plugins and Themes pages explain how to get add-ons; with it, they're the full catalog.

### What it does

- **Catalog**: from `https://zestcart.io/wp-json/zestcart-licensing/v1` (or `ZESTCART_CATALOG_URL`),
  cached 12 hours.
- **Licences**: as many keys as the store has (one per add-on bought, or Pro for everything). Each is
  activated for this site's address; only masked keys reach the browser. Installs and updates use the
  key that unlocks the item, preferring one made for it.
- **Connect your account**: sends the admin to zestcart.io to approve the site (see the Software licensing
  README), then adds the account's working keys that have a free site slot (or are already used here).
  *Find new keys*, *Check for new* and the daily check pick up keys bought since. Disconnect keeps the keys.
- **Installs and updates**: every zip's size, SHA-256 and Ed25519 signature
  (`zestcart-package:v1:{type}:{slug}:{version}:{sha256}`) must match before WordPress installs it.
  WordPress's own Updates screen and auto-updates go through the same check.
- **Daily check** (`zestcart_market_check`): refreshes the catalog, adds new keys from the connected
  account, re-checks every key. Stopped when
  the manager is turned off.

Keys are kept in `zestcart_market_licences` and the connection in `zestcart_market_connection`. A key
stored the old way (`zestcart_market_licence`, one key, used before 1.1) is moved into the list. REST paths
stay under `/wp-json/zestcart/v1/market/…`: `PUT /market/licence { key }` adds a key,
`DELETE /market/licence/{id}` removes one, `POST /market/connect`, `POST /market/sync` and
`DELETE /market/connection` handle the account.

### Signing key

`src/Market.php` keeps the local zestcart-io.test key. zestcart.io's deploy builds the published zip
with the live key (`deploy.sh`), so the manager only accepts packages zestcart.io signed.

### Translations

French, Spanish, Russian and Arabic, from `languages/translations.json` (reused from ZestCart's):
`python3 ../zestcart/bin/addon-i18n.py .`

## Changelog

### 1.1.0

- Maintenance release.

### 1.0.0

- First release: one-click installs and updates moved here from ZestCart.

## Support

Questions or a bug? Open an [issue](../../issues) or ask on [zestcart.io/support](https://zestcart.io/support/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager). Guides for every feature are in the [ZestCart docs](https://zestcart.io/docs/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager).

## More from ZestCart

- [ZestCart](https://github.com/zestcart/zestcart): the free e-commerce plugin for WordPress
- [Free and paid add-ons](https://zestcart.io/add-ons/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager): payments, shipping, marketing, bookings, subscriptions and more
- [Themes](https://zestcart.io/themes/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager): store themes built for ZestCart
- [ZestCart One](https://zestcart.io/one/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager): a complete store and website on your own hosting, no WordPress needed

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE). © ZestCart, [zestcart.io](https://zestcart.io/?utm_source=github&utm_medium=readme&utm_campaign=zestcart-addon-manager).
