# Troubleshooting

## A record is missing from Mailchimp

A record is missing when:

- The order is from a Commerce store other than **Commerce Store**.
- Mailchimp flagged the customer's email address as fake, such as one at `example.com`.
- The cart has no email address, or **Sync Carts** is disabled.
- A backfill skipped the order because of its **Include** or **Placed On or After** choice.
- **Set up store** hadn't run when the record changed.

To find and fix it:

1. Check that Craft's queue is running, and check it for failed jobs. Every sync is a queue job.
2. Open the record and choose **Sync with Mailchimp**, from the sidebar on an order or the action menu on a user or product. The message says whether Mailchimp accepted it.
3. If it says "Not synced", search the Craft log for `mailchimp-connect`. Each warning names the record and Mailchimp's reason.

## Settings won't save: the store uses another audience

The Mailchimp store under **Store ID** belongs to another audience. To use the new audience, enter a new **Store ID**, then set up the store.

## Every sync fails

Mailchimp API keys created on or after June 22, 2026 expire a year after they're created. Create a new key in Mailchimp and update `MAILCHIMP_API_KEY`.

## Mailchimp's count doesn't match Craft's

If Mailchimp has fewer products or orders, click **Sync all products** or **Sync orders** in **Utilities -> Mailchimp Connect**. For orders, set **Include** to **All customers** and leave **Placed On or After** blank. Orders Mailchimp rejected stay missing; the Craft log names each one.

Mailchimp counts more products when orders have custom line items or products deleted from Craft.

## Mailchimp doesn't match an order's edited reference

The sync job that moves the order failed. Open the order and choose **Sync with Mailchimp**.

## Automations are paused

The utility shows a warning while an order backfill runs, and for a moment while an order moves to an edited reference. If the warning stays after the queue is empty, the backfill or move stopped before it finished. Click **Resume automations** in **Utilities -> Mailchimp Connect**. If a backfill stopped, run **Sync orders** again.

## Customers get two order emails

Both Commerce and Mailchimp are sending the same email. See [choose your emails](./order-emails.md#choose-your-emails).

## A customer got a confirmation and an invoice

Mailchimp sends both for a new paid order. Disable the one you don't want in Mailchimp. See [new paid orders](./order-emails.md#new-paid-orders).
