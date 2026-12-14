=== Commission Radar – Affiliate Link Checker ===
Contributors: adithyamandody
Tags: affiliate, links, broken links, amazon, link checker
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds broken, out-of-stock and dead affiliate links in your posts and lets you fix or remove them with one click.

== Description ==

Affiliate links stop earning quietly. A product sells out, a store moves its pages, a cloaked link points nowhere, and nobody tells you. Commission Radar finds those links in your published posts and helps you fix them safely.

**What it finds**

* Broken links: pages that are gone (404/410) and domains that no longer exist.
* Amazon products that are unavailable or no longer listed, checked with your own Amazon Creators API keys.
* With the free cloud checks (optional): products sold out or discontinued at any store that publishes product data (WooCommerce, Shopify and most others), pages that say "not found" but load normally, parked domains, and product pages that now redirect to the homepage.

**Built to avoid false alarms**

* A link is reported only after it fails two separate checks.
* Sites that block automated checks are shown as "Could not check", never as broken.
* With the cloud checks, a store that refuses every visitor from the checker's location is not reported as broken.

**It never clicks your affiliate links**

Opening an affiliate tracking link would add a fake click to your statistics. When a network link contains the store address, the store page is checked directly, without your affiliate code. Network short links are marked as needing the network's own connection instead.

**Fix safely**

* Preview every change before it is saved: replace a URL, or remove the link and keep its text.
* Undo any fix from the Recent fixes list; the old link comes back exactly as it was.
* Ignore links you do not want to see again.

**Free and private by default**

The plugin works with no account. Nothing is contacted until you choose to: basic checking from your own server starts when you press "Start checking links", Amazon checks start when you add your keys, and the cloud service is used only after you opt in. Every external service is described below.

== External services ==

This plugin can connect to three kinds of external services. None is contacted until you take the relevant action.

= 1. Amazon Creators API (optional) =

Used to check whether your Amazon product links are still available.

What is sent: the ASINs (product IDs) from your posts and the marketplace of each link, together with your own Amazon Creators API credentials and your own tracking IDs (Associate tags), to Amazon's regional token and API endpoints. If an Amazon short link (such as amzn.to) is found, this site requests it once to read where it redirects. No post content is sent.

When: on the hourly background check, and only after you save your Creators API credentials in Settings. Your credentials are stored in the WordPress database (in a non-autoloaded option, in plain text, like other API keys stored by WordPress plugins) and are never shown again in the settings form.

Amazon Associates Program Operating Agreement: https://affiliate-program.amazon.com/help/operating/agreement
Amazon Privacy Notice: https://www.amazon.com/gp/help/customer/display.html?nodeId=GX7NJQ4ZB8MHFRNJ

= 2. Commission Radar cloud service (optional) =

Used for scheduled checking of non-Amazon links from our servers and for email digests. The cloud does deeper checks than the plugin's own basic checker: products that are out of stock or discontinued at the store (read from the product page's own structured data), pages that say "not found" but load normally, parked domains, redirects to the homepage, bot checks, and what it has learned about each store from all connected sites. It never opens affiliate tracking links (which would add fake clicks to your statistics): when a network link contains the store address it checks that page directly, without your affiliate code, and network short links are marked as needing the network's own connection.

What is sent: this site's URL and its admin address (used for links in emails), the email address you enter (to register the site and send digests), the addresses (URLs) of non-Amazon links found in published posts, post IDs and titles of the posts that contain links, and the product IDs (ASINs) and stores (marketplaces) of your Amazon links, their status, and the IDs of the posts that contain them. Only if you also tick "Share fixes" (a separate choice, off unless you turn it on), it sends the links you fix in the plugin: the old and the new address (or that the link was removed), the reason the old one failed, and when the fix was made or undone. Credentials, product details and post content are never sent.

What is kept: the result of each check and the shared fix records are used, combined with those of other sites, to improve checks and suggestions for everyone. They are kept without your site, email or post details: when you disconnect, your site's data is deleted and these records stay, no longer linked to your site. Check results are deleted after 400 days.

When: only after you open Settings, read the opt-in screen, agree and connect, and then on each hourly sync. If you disconnect or uninstall the plugin, the plugin asks the service to delete the site; this works only if the service is reachable at that moment, and otherwise the request is not retried after uninstall.

Terms of service: https://api.affiliatelinkcheck.com/terms
Privacy policy: https://api.affiliatelinkcheck.com/privacy

= 3. The websites you link to (direct checks from your own server, optional) =

What is sent: a request to each external link found in your published posts, and to the robots.txt file of each linked site, from your own server. Requests use a user agent that contains your site URL (CommissionRadar/0.1 (+your site URL)), so the owners of those sites can see who is checking. Amazon links are not requested this way. No third party is involved: the requests go straight from your server to the linked sites.

When: only after you click "Start checking links" on the Link Checker screen (or tick the option in Settings). Untick the option in Settings to stop. If you connect to the cloud service instead, local checking does not run.

== Frequently Asked Questions ==

= Does the plugin request my links before I say so? =

No. Local checking starts only after you press "Start checking links" (or enable it in Settings, or run `wp alcheck check-local --force`). The cloud service is used only after you opt in.

= Will checking my links add clicks to my affiliate statistics? =

No. Affiliate network tracking links are never opened. When the link contains the store address, the store page is checked directly without your affiliate code.

= What is the difference between local checks and the cloud? =

Local checks run from your own server and look at the page's status code: missing pages, removed pages and domains that no longer exist. The free cloud service checks daily from our servers and also catches sold-out and discontinued products, pages that say "not found" but load normally, parked domains and redirects to the homepage, and emails you a short list when something breaks.

= Why do some links say "Could not check"? =

Some stores block every automated visitor, and some network short links can only be followed by clicking them. Rather than guess, the plugin tells you it could not check them. Open them yourself if you are unsure.

= How are Amazon links checked? =

Through the Amazon Creators API with your own credentials and tracking IDs, from your own site. Amazon only allows this API for accounts with recent qualifying sales; until then Amazon links are listed but not checked.

= Are all kinds of links updated when I fix one? =

No. Gutenberg blocks that store a link inside their block settings rather than in the post HTML (for example the File block) are not updated by fixes. Edit those blocks by hand.

== Screenshots ==

1. Every affiliate link in your posts, problems first, with a plain-language reason and the post it appears in.
2. Preview a fix before it is saved: the old and the new link side by side.
3. Undo any fix from Recent fixes.
4. Settings: email alerts from the free cloud service, Amazon checks with your own keys, and checking from your own server.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/` or install it from the Plugins screen.
2. Activate it.
3. Open Link Checker in the admin menu.

== Changelog ==

= 0.1.0 =
* Initial release.
