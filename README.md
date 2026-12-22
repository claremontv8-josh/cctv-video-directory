# CCTV Video Directory

A WordPress plugin for searching and browsing Claremont Community Television’s video catalog and linking to related School Board Meeting Navigator pages.

This standalone repository contains Kevin Tyson’s original plugin, extended by Kevin Tyson and Joshua Nelson. The plugin is licensed under **GNU GPL version 2 or, at your option, any later version**; see [LICENSE](LICENSE).

## Install

The plugin requires WordPress 6.2 or newer and PHP 7.4 or newer. For WordPress upload and packaging instructions, see [readme.txt](readme.txt).

## Embed

Use <code>[cctv_directory]</code> for the full video directory.

For a compact homepage embed, use <code>[cctv_directory mode="home"]</code>. In Divi, add a **Shortcode** module; in the WordPress block editor, add a **Shortcode** block. This mode starts with one responsive row (6 videos on desktop, 3 on tablet, 1 on phone). **List more rows** expands the results, search and filters update results in place, and video links open in a new tab.

## Catalog updates

The plugin ships with a catalog snapshot so it can display videos immediately. After that it keeps itself current on two schedules (site time zone, Settings → General):

- **Nightly, 12:05 AM:** checks the newest end of each CCTV collection and any new School Board Meeting Navigator pages, and adds new videos to the directory. The request count depends on the number of collections and new uploads.
- **Weekly, Sunday 2:00 AM:** a full rebuild that re-reads every collection and meeting page, picking up renamed or removed videos. It works through several hundred pages in batches.

If a gallery request fails validation or a required source cannot be reached, the directory is left unchanged and the update tries again 30 minutes later (up to 3 times). A refresh that stops responding for 2 hours is cleared automatically so it can't block later updates. The previous directory stays available until an update finishes.

### Don't depend on site visitors

WordPress only runs scheduled tasks when someone visits the site. For the nightly update to run on time, add a server cron job. In Bluehost: **Advanced → Cron Jobs**, every 5 or 15 minutes, with:

```
wget -q -O - "https://claremontv.org/wp-cron.php?doing_wp_cron" >/dev/null 2>&1
```

**Settings → CCTV Directory** shows the last successful update, the next nightly and weekly runs, and whether the scheduler has run in the last hour. Its **Check for new videos now** and **Full rebuild now** buttons run an update on demand.

Visitors' browsers may keep a saved catalog copy and show an update notice when a newer catalog is available.

## Data sources

Version 1.3.1 reads public galleries from the [Cablecast public site API](https://reflect-claremont.cablecast.tv/cablecastapi/swagger/docs/v1) in batches of 100 shows. It uses the public station domain without credentials or LAN access. The plugin retrieves program metadata from CCTV and meeting-page links from the Claremont School Board Meeting Navigator. It does not copy or host the video recordings.

## Authors

Kevin Tyson created the original plugin. Kevin Tyson and Joshua Nelson contributed the subsequent functionality and interface changes.

