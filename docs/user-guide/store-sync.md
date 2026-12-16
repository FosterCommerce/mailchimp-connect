# Store sync

What the plugin sends to the Mailchimp store, and when. Automatic sends run as queue jobs, so checkout doesn't wait for Mailchimp.

## What syncs

| Craft | Mailchimp | Sent when |
|---|---|---|
| Product and its variants | Product | A product or variant is saved, deleted, or restored, or its stock changes |
| Completed order | Order | An order is completed, paid, refunded, saved, deleted, or restored, or its status changes |
| Order's customer | Customer | Each time the order is sent |
| Cart with an email address and at least one line item | Cart | A minute after the cart changes, with **Sync Carts** enabled |
| User | Customer | **Sync customers** runs, or someone chooses **Sync with Mailchimp** on the user |

The plugin sends a product or variant that isn't live to Mailchimp as hidden instead of deleting it, so past orders keep their products. Deleting a product in Craft deletes it in Mailchimp. When an order completes, the plugin deletes the customer's carts from Mailchimp, so abandoned cart emails stop.

The plugin sends one Commerce store, chosen in **Commerce Store**. Orders and carts from other stores don't sync.

Each order's ID in Mailchimp is its Commerce reference, or its short number when it has no reference. The plugin sends `/` in a reference as the division slash `∕`. When you edit a completed order's reference, the plugin moves the Mailchimp order to the new reference. For the move's effect on order emails, see [old orders](./order-emails.md#old-orders).

## Order statuses

Mailchimp tracks an order's payment and shipping status, which trigger its [order emails](./order-emails.md).

| Commerce order | Mailchimp status |
|---|---|
| Status is in **Canceled Order Statuses** | Canceled, with zero totals |
| Fully refunded | Refunded |
| Partly refunded | Partially refunded, with no Mailchimp email |
| Paid | Paid |
| Partly paid | Partially paid |
| Unpaid | Pending |

The plugin also sends an order with a status in **Shipped Order Statuses** as shipped.

When a coupon code applies a discount, the plugin sends the code to Mailchimp as a promo, with the discount amount. The plugin doesn't send promos for automatic discounts, free-shipping coupons, canceled orders, or carts.

## Customers

The plugin sends each order's customer to the Mailchimp store. Mailchimp adds each one to the audience as a transactional contact, which can't receive marketing campaigns. To receive campaigns, the contact has to subscribe, for example through the [checkout signup](./newsletter-signups.md). Syncing an order doesn't change the status of a contact already in the audience.

Each contact counts toward your Mailchimp plan's contact limit, transactional ones included.

With **Tag Customers by User Group**, the plugin tags each customer's contact with the names of the selected user groups they belong to. The plugin updates the tags each time it sends an order, and when **Sync customers** or **Sync customer tags** runs. The next update removes the tag from a customer who left the group.

## Backfills

Backfills send existing records, such as orders placed before you installed the plugin. Run them from **Utilities -> Mailchimp Connect** or with the [console commands](../reference/console-commands.md). To use the utility, a user who isn't an admin needs the **Mailchimp Connect** permission under **Utilities**. The **Orders** and **Customers** forms take these choices:

| Field | Form | Options |
|---|---|---|
| **Include** | **Orders** and **Customers** | **All customers**, or **Audience contacts (except unsubscribed)**. The second skips customers who are unsubscribed, cleaned, archived, or missing from the audience. Skipping missing customers keeps them out of your contact count. |
| **Placed On or After** | **Orders** | A date, or blank for every order |

The choices apply to that run only. Live syncs and **Sync with Mailchimp** ignore them.

- **Sync orders** pauses the store's Mailchimp automations until the last order is sent, so old orders don't trigger emails. Orders and carts placed while it runs don't trigger emails either. Only one order backfill runs at a time.
- **Sync customers** skips admin accounts.

If an order backfill stops before it finishes, automations stay paused. Click **Resume automations** in the utility.

## Rejected records

When Mailchimp rejects a record, the plugin logs a warning with Mailchimp's reason and moves on. For example, Mailchimp rejects email addresses it flags as fake.

When Mailchimp can't be reached, rate-limits a request, or has an outage, the job fails and Craft retries it, up to five attempts. Other errors, such as an invalid API key, fail the job without a retry.
