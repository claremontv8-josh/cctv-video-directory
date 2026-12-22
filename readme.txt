=== CCTV Video Directory ===
Contributors: kevintyson
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPLv2 or later

Search Claremont CCTV videos with program/channel filters, sorting, optional regular expressions, and corresponding school board meeting pages. Co-authored by Kevin Tyson and Joshua Nelson.

== Installation ==
1. In WordPress, go to Plugins > Add New Plugin > Upload Plugin.
2. Select cctv-video-directory-1.3.1.zip, install it, and activate it.
3. Edit or create a public page and add the shortcode for the layout you want (see below).
4. Publish the page. A full-width page template is recommended.

== Compact homepage embed ==

In Divi, add a **Shortcode** module where the directory should appear and paste:

[cctv_directory mode="home"]

In the WordPress block editor, use a **Shortcode** block and paste the same shortcode. This compact mode fits within the page: it starts with one responsive row (6 videos on desktop, 3 on tablet, 1 on phone), then “List more rows” reveals additional videos. Search and filter results appear beneath the controls, and selecting a video opens CCTV in a new tab.

== Full directory page ==

For the full directory layout, use a Shortcode module or block containing:

[cctv_directory]

No API keys, sign-in for visitors, build tools, or separate database setup are needed. This requires a WordPress installation that permits custom plugins.

== Updating the directory ==
The plugin includes 4,252 videos, including the October 7, 2026 school board meeting, so it works immediately.

WordPress stores the complete directory on your server and keeps it current on two schedules, in the site's time zone:

* Every night at 12:05 AM it checks the newest end of each CCTV collection and any new School Board Meeting Navigator pages, and adds new videos. This takes about 25 page requests.
* Every Sunday at 2:00 AM it rebuilds the whole directory, picking up renamed or removed videos.

If a gallery fails validation or a required source cannot be reached, the directory is unchanged and the update retries in 30 minutes (up to 3 times). An update that stops responding for 2 hours is cleared automatically.

WordPress runs scheduled tasks only when the site gets visits, so add a server cron job that requests wp-cron.php every 5 to 15 minutes. In Bluehost: Advanced > Cron Jobs, with the command shown on Settings > CCTV Directory. That page also shows the last successful update, the next scheduled runs, and whether the scheduler has run recently, and has Check for new videos now and Full rebuild now buttons.

Visitors search locally without waiting for a server search. Browser storage is automatic and optional; the app continues if storage is unavailable. When a changed list is available, an update notice lets visitors apply it. The visitor Update video list button reloads the latest list already published by WordPress; it does not contact CCTV.

== External services ==
Server refreshes read public metadata from https://reflect-claremont.cablecast.tv and meeting pages from https://csbmn.claremontv.org/. Thumbnails are loaded from CCTV. Watch and meeting links open the corresponding external pages. Videos are hosted by CCTV, not copied to WordPress. No search terms are sent to these services by the directory.

== Display and compatibility ==
The responsive directory is embedded in a same-origin frame to isolate it from theme styles. Use a full-width page for the best desktop layout; narrow pages, tablets and phones use the responsive layout. WordPress security plugins must allow public access to the plugin's admin-ajax.php view, manifest and catalog actions. Administrator refresh actions require administrator permission and a WordPress nonce.

== Removal ==
Deactivating stops the nightly and weekly updates. Saved catalog data remains in WordPress options to preserve the directory when reactivating.

== Changelog ==

= 1.3.1 =
* Read galleries through the public Cablecast API in batches of 100. Validate pagination and report HTTP failures in Settings.

= 1.3.0 =
* Nightly update at 12:05 AM reads only the newest pages of each collection plus new meeting pages, so new videos appear the next morning.
* Weekly full rebuild (Sunday 2:00 AM) replaces the daily full crawl.
* Updates no longer stop when CCTV adds videos mid-update; work is done in batches instead of one page per visit.
* Abandoned updates are cleared automatically; failed updates retry after 30 minutes.
* Settings page shows last update, next runs and scheduler health, with Check for new videos now and Full rebuild now buttons, and the Bluehost cron command.
