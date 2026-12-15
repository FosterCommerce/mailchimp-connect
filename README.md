![Mailchimp Connect](resources/img/header.png)

# Mailchimp Connect

Mailchimp Connect syncs Craft Commerce products, customers, orders, and carts to a Mailchimp store, so Mailchimp can send abandoned cart and order emails and credit revenue to campaigns.

## Overview

- Recover abandoned carts with Mailchimp's abandoned cart emails: carts with an email address sync to Mailchimp a minute after each change.
- See which email campaigns earned revenue: Mailchimp's reports credit each order to the campaign link the customer clicked.
- Send Mailchimp's order confirmation, invoice, shipping, refund, and cancellation emails from your Commerce orders (shipping and cancellation use the order statuses you choose).
- Segment and target customers by what they bought, with every product, customer, and order in a Mailchimp store.
- Tag customers in your audience by user group (a Wholesale group becomes a Wholesale tag).
- Add customers who check the newsletter checkbox at checkout to your audience, with Foster Checkout.
- Check and fix one record from its edit screen: orders and users show their Mailchimp status, and orders, users, and products have **Sync with Mailchimp**.

## How it works

The plugin connects one Commerce store to one Mailchimp audience through an API key, an audience ID, and a store ID. After you set up the Mailchimp store from the plugin's utility, the plugin sends each product, cart, and order change to Mailchimp through Craft's queue, so a slow Mailchimp doesn't delay checkout. An order backfill sends your order history. It pauses the store's Mailchimp automations until it finishes, so customers don't get emails for old orders.

## Requirements

- Craft CMS `^5.6.0`
- Craft Commerce 5.7 or later, for the store sync
- PHP `^8.3`

## Install

```sh
composer require fostercommerce/mailchimp-connect
./craft plugin/install mailchimp-connect
```

## Documentation

- [Getting started](https://www.fostercommerce.com/craft-cms-plugins/mailchimp-connect/docs/getting-started), from install to your order history in Mailchimp
- [Store sync](https://www.fostercommerce.com/craft-cms-plugins/mailchimp-connect/docs/user-guide/store-sync), what the plugin sends to Mailchimp and when
- [Order emails](https://www.fostercommerce.com/craft-cms-plugins/mailchimp-connect/docs/user-guide/order-emails), managing Mailchimp's five order emails
- [Campaign tracking](https://www.fostercommerce.com/craft-cms-plugins/mailchimp-connect/docs/user-guide/campaign-tracking), crediting orders to the campaign the customer came from
- [Configuration](https://www.fostercommerce.com/craft-cms-plugins/mailchimp-connect/docs/reference/configuration), every setting and its default

## License

Proprietary

---

<a href="https://www.fostercommerce.com" target="_blank"><img src="./resources/img/foster-commerce.svg" alt="Foster Commerce" width="160" height="40"></a>
