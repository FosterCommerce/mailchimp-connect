# Newsletter signups

With [Foster Checkout](https://plugins.craftcms.com/foster-checkout) 2.0 or later, the plugin adds a customer who checks the newsletter checkbox at checkout to the audience in **Audience ID**.

## Double opt-in

The plugin follows the audience's double opt-in setting in Mailchimp.

| Audience setting | New signup |
|---|---|
| Double opt-in on | Pending. Mailchimp emails the customer to confirm. |
| Double opt-in off | Subscribed |

To change it, edit the audience's settings in Mailchimp. See Mailchimp's [double opt-in](https://mailchimp.com/help/about-double-opt-in/) help.

With double opt-in on, the plugin sets a contact who unsubscribed to pending, and Mailchimp sends the confirmation email. With double opt-in off, the plugin subscribes new and transactional contacts and skips the rest, such as unsubscribed ones, with a warning in the log. A subscribed contact doesn't change.

## Signup forms

The plugin doesn't add signup forms. To collect signups elsewhere on your site, use Mailchimp's [embedded forms](https://mailchimp.com/help/add-a-signup-form-to-your-website/).
