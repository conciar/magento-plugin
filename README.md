![Conciar for Magento](.github/banner.jpg)

# Conciar for Magento

Connects a Magento shop to [Conciar](https://conciar.com): products, stock, orders, customers, shipping, coupons and gift cards.

**[Download the newest version](https://github.com/conciar/magento-plugin/releases/latest/download/ConciarMagento.zip)**

For Magento Open Source and Adobe Commerce 2.4.7, 2.4.8 and 2.4.9, on your own server or Adobe's cloud infrastructure. Adobe Commerce as a Cloud Service (SaaS) doesn't take modules.

Everything else about Conciar is on **[docs.conciar.com](https://docs.conciar.com)**.

## Installing

Whoever looks after your shop can do this in a few minutes. In Magento's folder, with Composer:

    composer config repositories.conciar vcs https://github.com/conciar/magento-plugin
    composer require conciar/magento-plugin

Without Composer, unzip the download in `app/code/Conciar/Connect`. Then, either way:

    bin/magento module:enable Conciar_Connect
    bin/magento setup:upgrade
    bin/magento setup:di:compile
    bin/magento setup:static-content:deploy

Now open Stores → Configuration → Conciar, choose your website at the top left, and press Connect. You sign in to Conciar and pick your business; there are no keys to copy. You need to be an admin or manager there.

Magento's cron has to run, as for any Magento shop. RabbitMQ isn't needed.

## What it does

| | |
| --- | --- |
| Products | From Conciar to the shop or the other way, whichever you choose. With variants, prices, VAT, pictures, brand, categories, descriptions, EAN and weight. Products that are already in both are matched by SKU |
| Stock | One count for the shop and the till, checked live when someone orders. Corrections you make in Magento go to Conciar |
| Orders | An order goes to Conciar once it is paid, with the customer, addresses, discounts, shipping costs and VAT. Edits, cancellations and refunds follow |
| Shipping | Ship in Conciar and the shipment appears in Magento, with carrier and tracking code. Works for part of an order too |
| Coupons and gift cards | Customers type Conciar codes in Magento's own discount code field, next to your own cart price rules |

If Conciar can't be reached, the shop keeps selling. What still has to be sent waits and is tried again. The Conciar page shows what is waiting and what went wrong, with a button to retry.

## Good to know

- An order counts as paid when it has an invoice. Most payment methods make one by themselves. For a bank transfer or cash on delivery, that is when you create the invoice.
- Each website in Magento has its own connection, so two websites can belong to two businesses. Those need separate stock in Magento. Websites of the same business can share it.
- A store view gets the texts in its own language if Conciar has them. Prices are in the website's base currency.
- Conciar needs at least one shipping method, or you can't ship the orders there.
- Conciar codes work in the shop's checkout and through REST and GraphQL, but not in orders you create yourself in the admin.
- Adobe Commerce's own gift cards keep working and stay separate from Conciar's.
- The checkout is the standard one (Luma). Hyvä shops get everything except a dedicated Conciar display in the cart and checkout.

## Disconnecting and removing

Disconnecting stops the exchange but remembers which product is which, so connecting again makes no duplicates.

To remove the module and everything it stored, if you installed it with Composer:

    bin/magento module:uninstall --remove-data Conciar_Connect

If you unzipped it yourself:

    bin/magento module:disable Conciar_Connect
    bin/magento setup:upgrade
    rm -r app/code/Conciar/Connect
    bin/magento setup:di:compile

Do it in this order. If you delete the files first, the module's tables stay behind. Your products and orders stay either way, and an order keeps the amount that was paid with a gift card.

This also means that disabling the module and running `setup:upgrade` erases the connection. To pause Conciar for a while, disconnect instead.

## Code

| Folder | What it does |
| --- | --- |
| `Model/Account.php`, `Model/Api.php` | Signing in (OAuth 2, authorization code with PKCE), encrypted tokens, API calls |
| `Model/Catalogue` | Products: `Importer` from Conciar, `Exporter` to it |
| `Model/Stock` | Stock, manual corrections, the live check |
| `Model/Order` | Which orders Conciar has, sending them, and shipments coming back |
| `Model/Voucher`, `Model/Total` | Coupons and gift cards, and their lines in the totals |
| `Model/Sync.php`, `Cron` | Background work |
| `Plugin`, `Observer` | Where the module hooks into Magento. It replaces no core classes |

## Stock

Conciar counts. Magento's salable quantity is set to

    available in Conciar − held by orders Conciar doesn't have yet + corrections it doesn't have yet

Orders are sent as a whole each time they change, so sending one twice does no harm. This works with
Magento's inventory modules (MSI) and without them.

## Coupons and gift cards

Right before an order is stored, the module takes the coupons and the money in Conciar, and gives them
back when the order fails or is cancelled. If a code is worth something else than the customer last saw,
or Conciar can't be reached, the order stops and the customer sees the new total first.

## Background work

Changes go out every minute, and everything is compared every five minutes. All products are gone through
every hour, in short runs. To do it now:

    bin/magento conciar:sync
    bin/magento conciar:sync --website=2 --no-products

The cron groups are `conciar` and `conciar_products`. Problems are on the Conciar page and in Magento's
own log.

## Development

Link this folder as `app/code/Conciar/Connect` and put the API to use in `app/etc/env.php`:

    'conciar' => ['api_url' => 'http://localhost:8095'],

The API accepts `http://` shops only on localhost, `*.localhost` and `*.test`.

## Branches

- `develop`: new work. Branch from it and open the pull request against it.
- `main`: what is released. It takes `develop`, or a `hotfix/...` branch made from `main` for something
  that can't wait. Merge a hotfix into `develop` as well.

Merge `develop` into `main` with a merge commit, not a squash: the next version number is worked out
from the separate commit messages.

## Tests and releases

    scripts/build.sh v0.0.0
    DB_HOST=127.0.0.1 DB_USER=root DB_PASSWORD=root SEARCH_HOST=127.0.0.1 tests/smoke.sh 2.4.9

The second installs the zip in a fresh Magento, with Composer and in `app/code`, uses it against a
pretended Conciar and removes it again. It needs PHP, Composer, MySQL and OpenSearch, and empties the
database `conciar_smoke`. Magento comes from a public mirror, so no Marketplace keys are needed.

Every push to `main` that passes becomes the next version, with a tag and a release: `feat:` raises the
minor version, `feat!:` the major, anything else the patch. Add `[skip release]` to the commit message
to leave it for the next one. `scripts/build.sh` fills in the version number.

## License

MIT, see `LICENSE`.
