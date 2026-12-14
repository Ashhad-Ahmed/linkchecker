<div align="center">

# LinkPulse – Broken Link Checker for WordPress

**Find broken links and redirects in your posts and pages, and fix them from one screen without opening the editor.**

![WordPress](https://img.shields.io/badge/WordPress-6.2%2B-21759b?logo=wordpress&logoColor=white)
![Tested up to](https://img.shields.io/badge/tested%20up%20to-7.2-21759b)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white)
![License](https://img.shields.io/badge/license-GPLv2%2B-blue)
![Version](https://img.shields.io/badge/version-1.0.0-success)

</div>

![LinkPulse dashboard](.github/screenshot-dashboard.png)

## Overview

Broken links hurt user experience and make a site look unmaintained. LinkPulse scans the links inside your published content, checks every unique URL, and groups the results so you can see what needs attention at a glance. Problem links can be fixed directly from the dashboard: change the URL, update a redirect to its final destination, or remove the link while keeping its text.

The plugin is built to stay light on shared hosting. Scans run in small, time-boxed batches, each unique URL is requested only once, and work continues in the background through WP-Cron if the page is closed.

## Features

### Detection

| Status | Meaning |
| --- | --- |
| **Broken** | 404 Not Found, 410 Gone, 400, 5xx server errors, unknown domain, connection refused |
| **Needs attention** | 401/403 (site blocks automated checks), 429 rate limit, 503, timeouts, SSL problems |
| **Redirect** | Link works but goes through a 3xx redirect first; the final URL is shown |
| **Working** | 2xx response |

LinkPulse first sends a lightweight `HEAD` request and falls back to `GET` for servers that do not handle `HEAD` correctly. Redirects are followed to the end, so a redirect that lands on a 404 is reported as broken rather than as a redirect.

### Fixing links without the editor

![Inline URL editing](.github/screenshot-edit.png)

| Action | What it does |
| --- | --- |
| **Edit URL** | Replaces the URL in every link that uses it in that post |
| **Update to final URL** | One click for redirects: points the link straight to its destination |
| **Unlink** | Removes the `<a>` tag and keeps the link text |
| **Recheck** | Checks one link again immediately |
| **Hide** | Hides a link you know is fine (restore it any time) |

Every change is saved through `wp_update_post()`, so WordPress creates a revision and the change can be undone from the editor. Block markup is preserved.

### Performance and automation

- Scans are split into batches with a time budget, so large sites do not hit PHP timeouts.
- Each unique URL is checked once, even if it appears in hundreds of posts.
- A lock prevents two batches from running at the same time.
- Scans continue in the background via WP-Cron if the browser tab is closed.
- Links in a newly published or updated post are checked about a minute after saving.
- Optional daily or weekly automatic scans with an email report when problems are found.

### Other

- Internal and external links, including relative URLs (`/about`, `contact`).
- Skip list for domains that block automated requests (subdomains included).
- Choose which public post types to scan.
- Filter by status, search by URL or link text, sort, and paginate.
- Export any view to CSV (UTF-8, protected against spreadsheet formula injection).
- Broken-link count shown as a badge in the admin menu.

## Requirements

- WordPress 6.2 or later
- PHP 7.4 or later

## Installation

**From a release ZIP**

1. Download the plugin ZIP.
2. In WordPress, go to **Plugins → Add New → Upload Plugin** and upload the ZIP.
3. Activate **LinkPulse – Broken Link Checker**.
4. Open **Tools → LinkPulse** and click **Run your first scan**.

**From source**

```bash
cd wp-content/plugins
git clone https://github.com/Ashhad-Ahmed/linkchecker.git linkpulse
```

Then activate the plugin from the Plugins screen.

## Settings

Found under **Tools → LinkPulse → Settings**.

| Setting | Default | Description |
| --- | --- | --- |
| Content to scan | Posts, Pages | Public post types whose published items are scanned |
| Automatic scans | Weekly | Off, daily or weekly background scans |
| Request timeout | 10 seconds | How long to wait for a site to respond (3–30) |
| Skip these domains | — | One domain per line; subdomains are skipped too |
| Email report | Off | Send a summary after automatic scans that find problems |

## How it works

```
Collect phase                        Check phase
─────────────                        ───────────
Published posts  ──►  Extract <a href>  ──►  Unique URLs  ──►  HEAD / GET  ──►  Status saved
(25 per batch)        links into table       (deduplicated)    (time-boxed)     on every row
```

1. **Collect.** Published posts of the selected types are read in batches. Links are extracted from `post_content` and stored in a custom table (`{prefix}linkpulse_links`). Rows for links that no longer exist are removed.
2. **Check.** Unique URLs are requested in batches until the time budget for that request is used. The result is written to every row that uses the URL.
3. **Stay current.** Saving a post re-syncs its links and schedules a check of new ones. Deleting or unpublishing a post removes its rows.

## Project structure

```
linkpulse/
├── linkpulse.php                     Plugin bootstrap and constants
├── uninstall.php                     Removes the table, options and cron events
├── readme.txt                        WordPress.org readme
├── includes/
│   ├── class-linkpulse-installer.php Table creation, activation, deactivation
│   ├── class-linkpulse-settings.php  Defaults, reading and sanitizing settings
│   ├── class-linkpulse-links.php     Data layer for the links table
│   ├── class-linkpulse-extractor.php Finds and normalizes links in HTML
│   ├── class-linkpulse-checker.php   HTTP checks and status classification
│   ├── class-linkpulse-scanner.php   Batch state machine, cron jobs, post hooks
│   └── class-linkpulse-fixer.php     Edit URL and unlink inside post content
├── admin/
│   ├── class-linkpulse-admin.php     Menu, settings, AJAX actions, CSV export
│   ├── class-linkpulse-list-table.php Results table (extends WP_List_Table)
│   └── views/page.php                Admin page template
└── assets/
    ├── css/admin.css
    └── js/admin.js                   Scan progress and row actions (no jQuery)
```

## Security

- Every AJAX action checks a nonce and the `manage_options` capability; editing a link also requires `edit_post` on that post.
- All input is sanitized and all output is escaped with WordPress functions.
- Database queries use `$wpdb->prepare()`.
- External links are checked with `wp_safe_remote_request()`, which refuses private and local network addresses.

## For developers

Filter the HTTP arguments used for external links:

```php
add_filter( 'linkpulse_request_args', function ( $args, $url ) {
	$args['timeout'] = 15;
	return $args;
}, 10, 2 );
```

## Privacy

To check a link, LinkPulse sends a request from your server to the address in that link. The request includes a user agent containing your site's address. No data is sent to the plugin author or any third-party service, and no information about visitors is collected.

## Uninstalling

Deactivating the plugin stops scheduled scans and keeps your results. Deleting it from the Plugins screen removes its database table, settings and scheduled events.

## Roadmap

- Bulk actions (recheck, hide, unlink)
- Links in custom fields and page builder data
- Image and embed source checking
- WP-CLI commands

## Contributing

Issues and pull requests are welcome. Please follow the [WordPress Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/).

## License

Released under the [GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html).

## Author

**Ashhad Ahmed Siddiqi**: [LinkedIn](https://www.linkedin.com/in/ashhad-ahmed-siddiqi) · [GitHub](https://github.com/Ashhad-Ahmed)
