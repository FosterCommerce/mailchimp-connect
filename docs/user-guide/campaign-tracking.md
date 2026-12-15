# Campaign tracking

When a customer clicks a link in a Mailchimp email and then buys, Mailchimp credits the order to that campaign in its reports. With **Track Campaigns** enabled, which is the default, the plugin records the click and sends the campaign with the order.

## How the plugin records the click

1. Mailchimp adds the campaign ID (`mc_cid`) to a campaign's links when you enable e-commerce link tracking in the campaign.
2. A script on each site page saves the campaign ID and the landing page in the `mailchimp_connect_campaign` and `mailchimp_connect_landing` cookies, for 30 days.
3. Saving a cart copies the campaign onto the cart.
4. The plugin sends the campaign with the order.

The script runs in the browser, so it records the click on pages served from a static cache.

To leave the script and cookies off your pages, disable **Track Campaigns**. Orders then sync without a campaign.

## Which campaign gets the order

The last campaign link the customer clicked before saving the cart gets the order. The plugin clears the cookies when the customer completes checkout.

The plugin sends the campaign only when it belongs to the audience in **Audience ID**, because Mailchimp rejects an order credited to another audience's campaign. The order still syncs without it.

The order edit screen shows the campaign in its **Mailchimp campaign** row. See [edit screens](./edit-screens.md).

## Mailchimp's site script

Campaign tracking doesn't use Mailchimp's site script, and the plugin doesn't load it. To show Mailchimp pop-up signup forms, add Mailchimp's site script to your layout template. See Mailchimp's [connected sites](https://mailchimp.com/help/about-connected-sites/) help.
