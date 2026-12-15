# Configuration

Set these in **Settings -> Plugins -> Mailchimp Connect**, or in `config/mailchimp-connect.php`. A setting in the config file overrides the control panel. Settings that pick a store, status, group, or field take its UID, which is in the item's [project config](https://craftcms.com/docs/5.x/system/project-config.html) file. Every setting after **Audience ID** shows only when Commerce is installed and enabled.

```php
<?php

return [
	'apiKey' => '$MAILCHIMP_API_KEY',
	'audienceId' => '$MAILCHIMP_AUDIENCE_ID',
	'storeId' => '$MAILCHIMP_STORE_ID',
];
```

| Setting | Label | Default | Controls |
|---|---|---|---|
| `apiKey` | API Key | `''` | The Mailchimp API key, including the data center at the end, such as `-us17`. Accepts an environment variable. |
| `audienceId` | Audience ID | `''` | The audience for checkout signups and the Mailchimp store. Accepts an environment variable. After you set up the store, saving the settings refuses another audience. To change the audience, see [troubleshooting](../user-guide/troubleshooting.md#settings-wont-save-the-store-uses-another-audience). |
| `storeId` | Store ID | `''` | An ID you choose for the Mailchimp store, using letters, numbers, `-`, and `_`. The plugin creates the store under this ID. Use a different ID per environment. Blank disables the store sync. Accepts an environment variable. |
| `commerceStoreUid` | Commerce Store | `null` | UID of the Commerce store to sync. `null` uses the primary store. |
| `syncCarts` | Sync Carts | `true` | Whether carts with an email address sync, for abandoned cart emails. |
| `trackCampaigns` | Track Campaigns | `true` | Whether orders sent to Mailchimp include the campaign from the Mailchimp email link the customer clicked. See [campaign tracking](../user-guide/campaign-tracking.md). |
| `shippedOrderStatusUids` | Shipped Order Statuses | `[]` | The plugin sends orders with these status UIDs as shipped. Choose statuses from **Commerce Store**. |
| `cancelledOrderStatusUids` | Canceled Order Statuses | `[]` | The plugin sends orders with these status UIDs as canceled, with zero totals. Choose statuses from **Commerce Store**. |
| `newOrderWindowHours` | New Order Window | `24` | Hours after placement that the plugin sends a paid order as pending first. See [new paid orders](../user-guide/order-emails.md#new-paid-orders). |
| `customerTagUserGroupUids` | Tag Customers by User Group | `[]` | UIDs of user groups. The plugin tags each customer's contact with the names of the groups they belong to. |
| `productImageFieldUid` | Product Image Field | `null` | UID of an assets field on variants or products. A variant without an image uses its product's image. |
