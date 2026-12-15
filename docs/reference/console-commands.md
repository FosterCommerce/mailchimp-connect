# Console commands

Each sync command queues a job. Run the queue to send it.

| Command | Does |
|---|---|
| `./craft mailchimp-connect/store/setup` | Creates the Mailchimp store, or updates its name, domain, and currency. |
| `./craft mailchimp-connect/store/resume-automations` | Resumes the store's automations after an order backfill or order move stopped before finishing. |
| `./craft mailchimp-connect/sync/products` | Sends every product. |
| `./craft mailchimp-connect/sync/orders` | Sends completed orders, and pauses automations until it finishes. Add `--since=2026-01-01` to skip earlier orders, and `--scope=audienceContacts` to send only customers who are subscribed, pending, or transactional contacts. |
| `./craft mailchimp-connect/sync/customers` | Sends every user except admins as a customer, with user group tags. Takes `--scope` as well. |
| `./craft mailchimp-connect/sync/tags` | Updates the user group tags on each user's contact. |

`--scope` defaults to `all`. For what each backfill sends, see [backfills](../user-guide/store-sync.md#backfills).

## Exit codes

| Code | Meaning |
|---|---|
| `0` | Success. |
| `1` | The store sync isn't configured, or a sync command ran before `store/setup`. |
| `64` | `--since` isn't a `YYYY-MM-DD` date, or `--scope` isn't `all` or `audienceContacts`. |
| `65` | The Mailchimp store uses an audience other than **Audience ID**, so `store/setup` didn't update the store. |
| `69` | An order backfill or order move paused Mailchimp automations. If a backfill stopped, run `./craft mailchimp-connect/store/resume-automations` first. |
| `75` | An order move is sending, so `sync/orders` or `store/resume-automations` didn't run. Run the command again in a minute. |
