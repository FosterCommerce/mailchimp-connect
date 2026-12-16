# Getting started

Mailchimp Connect syncs Craft Commerce products, customers, orders, and carts to a Mailchimp store, so Mailchimp can send abandoned cart and order emails and credit revenue to campaigns.

This walks you from `composer require` to your order history in a Mailchimp store. By the end, you know what the plugin sends on its own and which Mailchimp emails to enable.

## 1. Requirements

- Craft CMS `^5.6.0`
- Craft Commerce 5.7 or later, for the store sync
- PHP `^8.3`
- A Mailchimp account with an audience

## 2. Install

```sh
composer require fostercommerce/mailchimp-connect
./craft plugin/install mailchimp-connect
```

## 3. Add your Mailchimp details

Create an [API key](https://mailchimp.com/help/about-api-keys/) and [find your audience ID](https://mailchimp.com/help/find-audience-id/) in Mailchimp. Add both to your `.env` file, plus a store ID you choose. The plugin creates the Mailchimp store under that ID. Use a separate audience and store ID in each non-production environment, so staging customers, signups, and orders stay out of your live audience, its contact count, and its reports.

```sh
MAILCHIMP_API_KEY="your-key-us17"
MAILCHIMP_AUDIENCE_ID="a1b2c3d4e5"
MAILCHIMP_STORE_ID="my-store-production"
```

Go to **Settings -> Plugins -> Mailchimp Connect**, enter `$MAILCHIMP_API_KEY`, `$MAILCHIMP_AUDIENCE_ID`, and `$MAILCHIMP_STORE_ID`, and save the settings.

![The API Key, Audience ID, and Store ID settings, set to environment variables](../resources/img/settings-connection.png)

Set **Commerce Store** before you set up the store, because the Mailchimp store takes its name, domain, and currency from it. Set the status, tag, and image settings before the backfill, because the backfill sends each order and product with them. For every setting, see [configuration](./reference/configuration.md).

## 4. Set up the store

Check **Audience ID** first. Mailchimp links the store to that audience and can't move it to another one later.

Go to **Utilities -> Mailchimp Connect** and click **Set up store**. Do this right after you save the settings. The plugin queues a sync for each product, cart, and order change from that save on, and those jobs fail until the store exists.

The plugin names the Mailchimp store after the Commerce store's site, with that site's domain and the Commerce store's currency. To send a changed site name, domain, or currency later, click **Update store details**.

The utility then shows the Mailchimp store's details and a **Backfill** section.

![The Mailchimp Store section after setup](../resources/img/utility-store.png)

## 5. Send your catalog and history

The **Backfill** section has a row each for products, orders, customers, and carts, with Mailchimp's count. Products and orders also show Craft's count.

![The Backfill counts and the Products and Orders forms](../resources/img/utility-backfill-orders.png)

1. Click **Sync all products** to send your catalog.
2. Under **Orders**, choose who to **Include**. **All customers** sends every order. **Audience contacts (except unsubscribed)** sends only orders from customers already in the audience, so the backfill doesn't add contacts. To send only recent orders, enter a date in **Placed On or After**.
3. Click **Sync orders**.
4. To send users who have no orders, choose who to **Include** under **Customers**, then click **Sync customers**. The customer backfill skips admins.

Each button queues a job, so the queue has to run before Mailchimp's counts change.

**Sync orders** pauses Mailchimp automations until the last order is sent. See [backfills](./user-guide/store-sync.md#backfills).

## 6. Enable Mailchimp's emails

Enable the emails you want in Mailchimp:

- To send abandoned cart emails, create an [abandoned cart email](https://mailchimp.com/help/create-an-abandoned-cart-email/) in Mailchimp. Abandoned cart emails need a Mailchimp plan that includes them. See [Mailchimp's plans](https://mailchimp.com/pricing/).
  To open your cart page from the email's cart link, set Commerce's [`loadCartRedirectUrl`](https://craftcms.com/docs/commerce/5.x/configure.html#loadcartredirecturl) to your cart page's path, such as `'loadCartRedirectUrl' => 'cart'` in `config/commerce.php`. Otherwise the link opens the homepage.
- To send order confirmations, invoices, shipping, refund, and cancellation emails, see [order emails](./user-guide/order-emails.md).
- To credit orders to campaigns, keep **Track Campaigns** enabled and enable e-commerce link tracking in each campaign. See [campaign tracking](./user-guide/campaign-tracking.md).

## Where to go next

- [Store sync](./user-guide/store-sync.md), what the plugin sends and when
- [Order emails](./user-guide/order-emails.md), enabling the order emails you want
- [Campaign tracking](./user-guide/campaign-tracking.md), crediting orders to a campaign
- [Troubleshooting](./user-guide/troubleshooting.md), when a record is missing from Mailchimp
