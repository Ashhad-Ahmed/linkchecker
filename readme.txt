=== LinkPulse - Broken Link Checker ===
Contributors: yourwordpressorgusername
Tags: broken links, link checker, 404, redirects, seo
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find broken links and redirects in your posts and pages, and fix them from one screen without opening the editor.

== Description ==

Broken links frustrate visitors and make a site look abandoned. LinkPulse finds them for you and lets you fix them in a few clicks.

LinkPulse reads the links in your published content, checks each one, and sorts them into clear groups:

* **Broken** - page not found (404), gone (410), domain does not exist, or server error.
* **Needs attention** - the site blocked the check, timed out, or is temporarily down. Open it to confirm.
* **Redirects** - the link works but sends visitors somewhere else first.
* **Working** - all good.

= Fix links without opening the editor =

* **Edit URL** - type the correct address and LinkPulse updates the post.
* **Update to final URL** - for redirects, replace the old address with the one it redirects to in one click.
* **Unlink** - remove the link and keep the text.
* **Recheck** - check one link again right now.
* **Hide** - hide a link you know is fine.

Every change is saved as a normal post update, so WordPress keeps a revision and you can undo it from the editor.

= Built to stay light =

* Scans run in small batches, so large sites do not time out and your server is not flooded with requests.
* Each unique URL is checked once, even if it appears in many posts.
* Scans continue in the background with WP-Cron if you close the page.
* New or edited posts are checked about a minute after you save them.
* Daily or weekly automatic scans, with an optional email report when problems are found.

= Other features =

* Checks links to your own site and to other sites.
* Skip list for domains that block automatic checks.
* Choose which post types to scan.
* Export any view to CSV.
* Works with the block editor and the classic editor.

== Installation ==

1. Upload the `linkpulse` folder to `/wp-content/plugins/`, or install it from Plugins > Add New.
2. Activate the plugin.
3. Go to Tools > LinkPulse and click "Run your first scan".

== Frequently Asked Questions ==

= Will scanning slow down my site? =

No. LinkPulse checks a few links at a time and pauses between batches. Visitors are not affected.

= Why is a working link marked "Needs attention"? =

Some sites (often social networks) block automatic requests and answer with "access denied". LinkPulse does not call these broken because the page may work fine in a browser. Open the link to confirm, then hide it or add the domain to the skip list in Settings.

= Which links are checked? =

Links (`<a href>`) inside the content of published items of the post types you choose. Email, phone and `#anchor` links are skipped.

= Can I undo a change? =

Yes. Every fix is saved as a post update, so you can restore the previous revision from the editor.

= What happens to my data if I delete the plugin? =

Deleting the plugin from the Plugins screen removes its table, settings and scheduled tasks. Deactivating it keeps your results.

== Privacy ==

To check a link, LinkPulse sends a request (HEAD, or GET if needed) from your server to the address in that link. The request includes a user agent with your site's address so site owners can see where it came from. No data is sent to the plugin author or any other service, and nothing about your visitors is collected.

== Screenshots ==

1. Summary cards and the links table with status, source post and quick actions.
2. Editing a broken link inline.
3. Settings.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
