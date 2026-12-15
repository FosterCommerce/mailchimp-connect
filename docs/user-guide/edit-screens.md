# Edit screens

Order and user edit screens show rows from Mailchimp in their sidebar. Orders have a **Sync with Mailchimp** button, and users and products have a **Sync with Mailchimp** item in their action menu.

## Rows

| Row | Shown on | Shows |
|---|---|---|
| Mailchimp contact | Orders and users | The email's audience status, such as Subscribed, Transactional, or Not in the audience, linked to the contact in Mailchimp |
| Sent to Mailchimp | Completed orders | Whether Mailchimp has the order |
| Mailchimp campaign | Orders | The campaign saved from the customer's Mailchimp email link, linked to its report |

If Mailchimp doesn't respond, the contact and **Sent to Mailchimp** rows say "Couldn't load from Mailchimp" and the campaign row shows the campaign ID. The plugin stops loading them for five minutes.

![An order's Mailchimp rows and its Sync with Mailchimp button](../../resources/img/order-mailchimp-rows.png)

## Sync with Mailchimp

**Sync with Mailchimp** sends the record to Mailchimp right away. A message shows whether Mailchimp accepted it. If it says "Not synced", the Craft log has Mailchimp's reason. If it says "Another Mailchimp sync is running", try again in a minute.

| Record | Where |
|---|---|
| Order | Button in the sidebar, on completed orders from the store the plugin syncs |
| User | Action menu, for users with an email address |
| Product | Action menu, for products in the store the plugin syncs |

![Sync with Mailchimp in a product's action menu](../../resources/img/product-sync-menu.png)

**Sync with Mailchimp** shows when the API key, audience ID, and store ID are set, and only to people who can edit the record. On a product with unsaved changes, it sends the saved product.
