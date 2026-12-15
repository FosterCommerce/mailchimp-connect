# Order emails

Mailchimp sends up to five order emails, each triggered by a status the plugin sends. Mailchimp's order notification settings enable or disable each one. The plugin has no setting for them.

| Mailchimp email | Sent when the order is |
|---|---|
| Order confirmation | Pending |
| Order invoice | Paid |
| Shipping confirmation | Shipped |
| Refund confirmation | Refunded |
| Cancellation confirmation | Canceled |

For which Commerce orders get each status, see [order statuses](./store-sync.md#order-statuses).

## Choose your emails

Decide which emails Mailchimp sends and which Commerce sends. When both send the same email, the customer gets two.

- To send an email from Mailchimp, design and enable it in Mailchimp's order notifications, then disable the matching Commerce email in **Commerce -> Settings -> Emails**. See Mailchimp's help on [testing order notifications](https://mailchimp.com/help/test-or-troubleshoot-order-notifications/).
- To keep an email in Commerce, leave Mailchimp's version disabled.

## New paid orders

The plugin sends a new paid order as pending, then as paid, so Mailchimp sends both the order confirmation and the invoice. A new order is one placed within **New Order Window** (24 hours by default) that isn't in Mailchimp. Disable whichever of the two emails you don't want.

## Old orders

Order backfills pause the store's automations, so Mailchimp doesn't send emails for backfilled orders.

Editing an order's reference also pauses automations for a moment, so Mailchimp doesn't send the moved order's email again. Mailchimp doesn't send an email due for another order in that moment.

Run the order backfill before editing old orders. An old order the backfill hasn't sent reaches Mailchimp on its first edit, and Mailchimp can send its email then.

Mailchimp still sends the email for a status change on an old order. For example, refunding a year-old order sends the refund confirmation.
