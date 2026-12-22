<?php
/**
 * Plugin Name: CCTV Video Directory
 * Description: Searchable Claremont CCTV library with meeting navigator links, local caching, a nightly update for new videos and a weekly full rebuild. Shortcode: [cctv_directory]
 * Version: 1.3.1
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Kevin Tyson, Joshua Nelson
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) { exit; }

const CCTV_DIR_SOURCE = 'https://reflect-claremont.cablecast.tv';
const CCTV_DIR_NAV = 'https://csbmn.claremontv.org/';

// When the scheduled updates run, in the site's time zone (Settings > General).
const CCTV_DIR_NIGHTLY_AT = '00:05';          // every night: new videos and new meeting pages
const CCTV_DIR_WEEKLY_AT = 'sunday 02:00';    // once a week: full rebuild (renamed/removed videos)

const CCTV_DIR_NIGHTLY_MAX_PAGES = 6;   // per collection end; plenty for a day's uploads
const CCTV_DIR_NIGHTLY_MAX_NAV = 60;    // new meeting pages read per night (the rest the next night)
const CCTV_DIR_BATCH_SECONDS = 25;      // work per scheduled run before handing off
const CCTV_DIR_STALE_SECONDS = 7200;    // a refresh untouched this long is treated as abandoned

/* ------------------------------------------------------------------ catalog */

function cctv_dir_seed() { static $seed; if (!$seed) { $seed = json_decode(file_get_contents(__DIR__ . '/assets/catalog.json'), true); } return $seed; }
function cctv_dir_catalog() { $c = get_option('cctv_dir_catalog'); return is_array($c) && !empty($c['rows']) ? $c : cctv_dir_seed(); }

// Meeting-navigator pages already read: url => show id (0 when a page has no single recording).
function cctv_dir_nav_map() {
	$map = get_option('cctv_dir_nav_map');
	if (is_array($map)) { return $map; }
	$map = array(); // first run: learn the pages already linked in the catalog
	foreach (cctv_dir_catalog()['rows'] as $row) { foreach (($row[5] ?? array()) as $url) { $map[$url] = (int) $row[0]; } }
	return $map;
}

function cctv_dir_status($message, $running, $extra = array()) {
	$prev = get_option('cctv_dir_status', array());
	update_option('cctv_dir_status', array_merge(is_array($prev) ? $prev : array(), array('message' => $message, 'running' => $running, 'at' => time()), $extra), false);
}

/* ------------------------------------------------------------------ sources */

function cctv_dir_http($url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (!in_array($host, array('reflect-claremont.cablecast.tv', 'csbmn.claremontv.org'), true)) { throw new Exception('Unexpected source host.'); }
	$r = wp_safe_remote_get($url, array('timeout' => 15, 'redirection' => 2, 'limit_response_size' => 3000000));
	if (is_wp_error($r)) { throw new Exception("Request failed ($url): " . $r->get_error_message()); }
	$code = wp_remote_retrieve_response_code($r);
	if ($code !== 200) {
		$detail = wp_remote_retrieve_header($r, 'x-amzn-waf-action') === 'challenge' ? ' (AWS challenge)' : '';
		throw new Exception("HTTP $code$detail from $url");
	}
	return wp_remote_retrieve_body($r);
}

const CCTV_DIR_PAGE_SIZE = 100;

function cctv_dir_source($path) {
	$url = CCTV_DIR_SOURCE . '/cablecastapi/publicsitedata' . $path;
	$data = json_decode(cctv_dir_http($url), true);
	if (!is_array($data)) { throw new Exception("Invalid Cablecast JSON from $url"); }
	return $data;
}

function cctv_dir_gallery_page($id, $site, $page) {
	$size = CCTV_DIR_PAGE_SIZE;
	$offset = ($page - 1) * $size;
	$gallery = cctv_dir_source("/galleries/$id?site=$site&offset=$offset&page_size=$size");
	$meta = $gallery['meta'] ?? array();
	$count = $meta['count'] ?? null;
	if (($gallery['cablecastGalleryId'] ?? null) !== $id || ($meta['offset'] ?? null) !== $offset ||
		($meta['pageSize'] ?? null) !== $size || !is_int($count) || $count < 0 ||
		!is_array($gallery['shows'] ?? null) || count($gallery['shows']) !== min($size, $count - $offset)) {
		throw new Exception("Incomplete or unexpected Cablecast gallery $id at offset $offset");
	}
	foreach ($gallery['shows'] as $show) {
		if (empty($show['showId']) || !isset($show['title']) || !array_key_exists('vodUrl', $show)) {
			throw new Exception("Invalid show in Cablecast gallery $id at offset $offset");
		}
	}
	return $gallery;
}

function cctv_dir_primary_ids($html) {
	$region = $html; if (preg_match('/<header\b[^>]*>(.*?)<\/header>/is', $html, $m)) { $region = $m[1]; }
	if (preg_match('/<dt>\s*Recording\s*<\/dt>\s*<dd>(.*?)<\/dd>/is', $region, $r) && preg_match('~https://reflect-claremont\.cablecast\.tv/internetchannel/show/(\d+)~', $r[1], $m)) { return array((int) $m[1]); }
	preg_match_all('~https://reflect-claremont\.cablecast\.tv/internetchannel/show/(\d+)~', $region, $m);
	return array_values(array_unique(array_map('intval', $m[1])));
}

function cctv_dir_nav_pages() {
	$html = cctv_dir_http(CCTV_DIR_NAV);
	preg_match_all('/href=["\']([^"\']+)["\']/i', $html, $m);
	$pages = array();
	foreach ($m[1] as $href) {
		$href = explode('#', html_entity_decode($href, ENT_QUOTES, 'UTF-8'))[0];
		if (strpos($href, '://') !== false || strpos($href, '//') === 0 || strpos($href, '..') !== false || strpos($href, 'DataQualityReport') !== false || !preg_match('/\.html$/i', $href)) { continue; }
		$pages[CCTV_DIR_NAV . ltrim($href, '/')] = true;
	}
	if (!$pages) { throw new Exception('The meeting navigator returned no pages.'); }
	return array_keys($pages);
}

// Add one gallery page's shows to $rows (show id => row). Returns how many shows were not in $known.
function cctv_dir_take_shows(array &$rows, array $shows, array $group, array $known) {
	$new = 0;
	foreach ($shows as $s) {
		if (empty($s['vodUrl'])) { continue; }
		$sid = (int) $s['showId'];
		$row = $rows[$sid] ?? ($known[$sid] ?? array($sid, '', null, array(), array(), array()));
		if (!isset($known[$sid]) && !isset($rows[$sid])) { $new++; }
		$row[1] = (string) $s['title'];
		$row[2] = empty($s['thumbnailUrl']) ? null : basename($s['thumbnailUrl']);
		$row[3] = array_values(array_unique(array_merge($row[3], array($group['id']))));
		$row[4] = array_values(array_unique(array_merge($row[4], array($group['channel']))));
		$row[5] = $row[5] ?? array();
		$rows[$sid] = $row;
	}
	return $new;
}

/* ------------------------------------------------------------------ jobs */
// One refresh at a time, stored in the cctv_dir_job option and advanced one source page per step.
// type "nightly": newest pages of each collection + new meeting pages, merged into the catalog.
// type "full":    every page of every collection + every meeting page, replacing the catalog.

function cctv_dir_clear_stale() {
	$job = get_option('cctv_dir_job');
	if ($job && (int) ($job['touched'] ?? $job['started'] ?? 0) < time() - CCTV_DIR_STALE_SECONDS) {
		delete_option('cctv_dir_job');
		delete_option('cctv_dir_lock');
		cctv_dir_status('Cleared an unfinished ' . ($job['type'] ?? '') . ' refresh that stopped responding. The directory was not changed.', false);
		return true;
	}
	return false;
}

function cctv_dir_start($type = 'nightly', $tries = 0) {
	cctv_dir_clear_stale();
	$current = get_option('cctv_dir_job');
	if ($current) {
		// A running full rebuild already covers tonight's new videos; a full rebuild replaces a nightly one.
		if ($type === 'full' && ($current['type'] ?? '') === 'nightly') { delete_option('cctv_dir_job'); }
		else { return false; }
	}
	$job = array('page_size' => CCTV_DIR_PAGE_SIZE, 'type' => $type === 'full' ? 'full' : 'nightly', 'phase' => 'discover', 'site' => 1, 'groups' => array(), 'queue' => array(), 'rows' => array(),
		'received' => array(), 'pages' => array(), 'ends' => array(), 'fetched' => array(), 'nav' => array(), 'new' => 0, 'done' => 0, 'tries' => (int) $tries, 'started' => time(), 'touched' => time());
	if (!add_option('cctv_dir_job', $job, '', 'no')) { return false; }
	cctv_dir_status($job['type'] === 'full' ? 'Full rebuild started…' : 'Checking CCTV for new videos…', true);
	return true;
}

function cctv_dir_step() {
	$job = get_option('cctv_dir_job');
	if (!$job) { return; }
	if (($job['page_size'] ?? null) !== CCTV_DIR_PAGE_SIZE) { delete_option('cctv_dir_job'); cctv_dir_start($job['type'] ?? 'full'); return; } // Restart legacy pagination after upgrade.
	$known = array();
	if ($job['type'] === 'nightly' || $job['phase'] === 'publish') { foreach (cctv_dir_catalog()['rows'] as $r) { $known[(int) $r[0]] = $r; } }

	if ($job['phase'] === 'discover') {
		$site = $job['site'];
		$data = cctv_dir_source('?site=' . $site);
		$groups = $data['galleries'] ?? null;
		if (($data['siteId'] ?? null) !== $site || !is_array($groups) || !count($groups)) { throw new Exception('CCTV returned no collections.'); }
		foreach ($groups as $g) {
			if (empty($g['cablecastGalleryId']) || !isset($g['title'])) { throw new Exception("Invalid gallery on site $site"); }
			$id = (int) $g['cablecastGalleryId'];
			$job['groups'][$id] = array('id' => $id, 'title' => $g['title'], 'site' => $site, 'channel' => $site === 1 ? 8 : 10);
			$job['queue'][] = array($id, 1, 'first');
		}
		if ($site === 1) { $job['site'] = 2; } else { $job['phase'] = 'galleries'; }

	} elseif ($job['phase'] === 'galleries') {
		list($id, $page, $dir) = array_shift($job['queue']);
		$g = $job['groups'][$id];
		$gallery = cctv_dir_gallery_page($id, $g['site'], $page);
		$count = (int) $gallery['meta']['count'];
		$pages = max(1, (int) ceil($count / (int) $gallery['meta']['pageSize']));
		$job['groups'][$id]['sourceCount'] = $count; // latest count; new uploads during a run are fine
		$new = cctv_dir_take_shows($job['rows'], $gallery['shows'], $g, $job['type'] === 'nightly' ? $known : array());
		$job['new'] += $job['type'] === 'nightly' ? $new : 0;

		if ($job['type'] === 'full') {
			$job['received'][$id] = ($job['received'][$id] ?? 0) + count($gallery['shows']);
			if ($page === 1) { $job['pages'][$id] = $pages; for ($p = 2; $p <= $pages; $p++) { $job['queue'][] = array($id, $p, 'all'); } }
			elseif ($pages > ($job['pages'][$id] ?? 0)) { for ($p = $job['pages'][$id] + 1; $p <= $pages; $p++) { $job['queue'][] = array($id, $p, 'all'); } $job['pages'][$id] = $pages; }
		} else {
			// Nightly: new videos sit at one end of each collection. Read page 1 and the last page,
			// then keep going inward from whichever end still turns up new videos.
			$job['fetched'][$id][$page] = true;
			$steps = ($job['ends'][$id][$dir] ?? 0) + 1;
			$job['ends'][$id][$dir] = $steps;
			$queued = function ($p) use (&$job, $id) { foreach ($job['queue'] as $t) { if ($t[0] === $id && $t[1] === $p) { return true; } } return !empty($job['fetched'][$id][$p]); };
			if ($page === 1 && $dir === 'first' && $pages > 1 && !$queued($pages)) { array_unshift($job['queue'], array($id, $pages, 'last')); }
			if ($new > 0 && $steps < CCTV_DIR_NIGHTLY_MAX_PAGES) {
				$next = $dir === 'last' ? $page - 1 : $page + 1;
				if ($next >= 1 && $next <= $pages && !$queued($next)) { array_unshift($job['queue'], array($id, $next, $dir)); }
			}
		}
		if (!$job['queue']) { $job['phase'] = 'navigator-index'; }

	} elseif ($job['phase'] === 'navigator-index') {
		$pages = cctv_dir_nav_pages();
		if ($job['type'] === 'full') { $job['queue'] = $pages; }
		else { $seen = cctv_dir_nav_map(); $job['queue'] = array_slice(array_values(array_filter($pages, function ($u) use ($seen) { return !isset($seen[$u]); })), 0, CCTV_DIR_NIGHTLY_MAX_NAV); }
		$job['phase'] = $job['queue'] ? 'navigator' : 'publish';

	} elseif ($job['phase'] === 'navigator') {
		$url = array_shift($job['queue']);
		try { $ids = cctv_dir_primary_ids(cctv_dir_http($url)); $job['nav'][$url] = count($ids) === 1 ? $ids[0] : 0; }
		catch (Exception $e) { /* one unreachable meeting page is skipped; it is tried again next run */ }
		if (!$job['queue']) { $job['phase'] = 'publish'; }

	} elseif ($job['phase'] === 'publish') {
		cctv_dir_publish($job, $known);
		return;
	}
	$job['done']++;
	$job['touched'] = time();
	update_option('cctv_dir_job', $job, false);
	cctv_dir_status(($job['type'] === 'full' ? 'Full rebuild' : 'Nightly update') . ': ' . $job['done'] . ' source pages processed. The current directory stays available.', true);
}

function cctv_dir_publish($job, $known) {
	$old = cctv_dir_catalog();
	$nav = $job['type'] === 'full' ? $job['nav'] : array_merge(cctv_dir_nav_map(), $job['nav']);

	if ($job['type'] === 'full') {
		$rows = $job['rows'];
		$expected = array_sum(array_map(function ($g) { return (int) ($g['sourceCount'] ?? 0); }, $job['groups']));
		$coverage = $expected ? array_sum($job['received']) / $expected : 0;
		if (count($rows) < count($old['rows']) * 0.8) { throw new Exception('CCTV returned far fewer videos than expected. The previous directory was kept.'); }
		// If some pages shifted while new videos were being added, keep earlier videos instead of dropping them.
		if ($coverage < 0.98) { foreach ($old['rows'] as $r) { if (!isset($rows[(int) $r[0]])) { $rows[(int) $r[0]] = $r; } } }
		foreach ($rows as &$r) { $r[5] = array(); } unset($r);
		$categories = array_values($job['groups']);
	} else {
		$rows = $known;
		foreach ($job['rows'] as $sid => $r) { $rows[$sid] = $r; }
		$categories = array();
		foreach ($old['categories'] as $c) { $categories[(int) $c['id']] = $c; }
		foreach ($job['groups'] as $id => $g) { $categories[$id] = array_merge($categories[$id] ?? array(), $g); }
		$categories = array_values($categories);
	}

	foreach ($nav as $url => $sid) {
		if ($sid && isset($rows[$sid]) && !in_array($url, $rows[$sid][5] ?? array(), true)) { $rows[$sid][5][] = $url; }
	}
	$rows = array_values($rows);
	usort($rows, function ($a, $b) { return $b[0] <=> $a[0]; });
	$version = substr(hash('sha256', wp_json_encode($rows)), 0, 16);
	$changed = $version !== ($old['version'] ?? '');
	$catalog = array('updated' => $changed ? gmdate('c') : $old['updated'], 'categories' => $categories, 'rows' => $rows, 'version' => $version);
	if ($changed && !update_option('cctv_dir_catalog', $catalog, false)) { throw new Exception('Could not save the refreshed directory.'); }
	update_option('cctv_dir_nav_map', $nav, false);
	delete_option('cctv_dir_job');

	if ($job['type'] === 'full') { $msg = 'Full rebuild finished: ' . number_format(count($rows)) . ' videos.'; }
	elseif ($job['new']) { $msg = 'Nightly update added ' . $job['new'] . ' new video' . ($job['new'] === 1 ? '' : 's') . ' (' . number_format(count($rows)) . ' total).'; }
	else { $msg = 'Nightly update: no new videos (' . number_format(count($rows)) . ' total).'; }
	cctv_dir_status($msg, false, array('last_ok' => time(), 'last_type' => $job['type']));
}

// Advance the current refresh for up to $seconds. Errors end the refresh and leave the directory as it was.
function cctv_dir_run($seconds = CCTV_DIR_BATCH_SECONDS) {
	cctv_dir_clear_stale();
	$lock = (int) get_option('cctv_dir_lock');
	if ($lock && $lock < time() - 180) { delete_option('cctv_dir_lock'); }
	if (!add_option('cctv_dir_lock', time(), '', 'no')) { return; }
	if (function_exists('set_time_limit')) { @set_time_limit($seconds + 60); }
	$until = microtime(true) + $seconds;
	try {
		while (get_option('cctv_dir_job') && microtime(true) < $until) { cctv_dir_step(); wp_cache_delete('cctv_dir_job', 'options'); }
	} catch (Exception $e) {
		$job = get_option('cctv_dir_job');
		delete_option('cctv_dir_job');
		$type = $job['type'] ?? 'nightly';
		$tries = (int) ($job['tries'] ?? 0);
		$retry = $tries < 3 && !wp_next_scheduled('cctv_dir_retry', array($type, $tries + 1));
		if ($retry) { wp_schedule_single_event(time() + 1800, 'cctv_dir_retry', array($type, $tries + 1)); }
		$why = rtrim($e->getMessage(), '. ') . '.';
		cctv_dir_status(($type === 'full' ? 'Full rebuild' : 'Nightly update') . ' stopped: ' . $why . ($retry ? ' It will try again in 30 minutes.' : ''), false);
	} finally {
		delete_option('cctv_dir_lock');
		if (get_option('cctv_dir_job') && !wp_next_scheduled('cctv_dir_step')) { wp_schedule_single_event(time() + 10, 'cctv_dir_step'); }
	}
}

/* ------------------------------------------------------------------ schedule */

function cctv_dir_next_time($when) {
	$tz = wp_timezone();
	$now = new DateTimeImmutable('now', $tz);
	$t = new DateTimeImmutable((strpos($when, ' ') === false ? 'today ' : 'this ') . $when, $tz);
	if ($t <= $now) { $t = new DateTimeImmutable((strpos($when, ' ') === false ? 'tomorrow ' : 'next ') . $when, $tz); }
	return $t->getTimestamp();
}

// Keeps both scheduled updates on the calendar (also repairs them after a plugin update without re-activation).
function cctv_dir_schedule() {
	wp_clear_scheduled_hook('cctv_dir_daily'); // 1.2.x schedule
	if (!wp_next_scheduled('cctv_dir_nightly')) { wp_schedule_single_event(cctv_dir_next_time(CCTV_DIR_NIGHTLY_AT), 'cctv_dir_nightly'); }
	if (!wp_next_scheduled('cctv_dir_weekly')) { wp_schedule_single_event(cctv_dir_next_time(CCTV_DIR_WEEKLY_AT), 'cctv_dir_weekly'); }
}
add_action('init', function () { if (get_option('cctv_dir_sched_v') !== '1.3.1' || (defined('DOING_CRON') && DOING_CRON)) { cctv_dir_schedule(); update_option('cctv_dir_sched_v', '1.3.1', true); } });

function cctv_dir_nightly() { cctv_dir_start('nightly'); cctv_dir_run(); wp_schedule_single_event(cctv_dir_next_time(CCTV_DIR_NIGHTLY_AT), 'cctv_dir_nightly'); }
function cctv_dir_weekly() { cctv_dir_start('full'); cctv_dir_run(); wp_schedule_single_event(cctv_dir_next_time(CCTV_DIR_WEEKLY_AT), 'cctv_dir_weekly'); }
add_action('cctv_dir_nightly', 'cctv_dir_nightly');
add_action('cctv_dir_weekly', 'cctv_dir_weekly');
add_action('cctv_dir_step', 'cctv_dir_run');
add_action('cctv_dir_retry', function ($type, $tries) { cctv_dir_start($type, $tries); cctv_dir_run(); }, 10, 2);

// Remember when WordPress's scheduler last ran, so the settings page can show whether the server cron is working.
add_action('wp_loaded', function () { if (defined('DOING_CRON') && DOING_CRON) { update_option('cctv_dir_cron_seen', time(), false); } });

function cctv_dir_activate() { delete_option('cctv_dir_sched_v'); cctv_dir_schedule(); }
function cctv_dir_deactivate() {
	foreach (array('cctv_dir_daily', 'cctv_dir_nightly', 'cctv_dir_weekly', 'cctv_dir_step') as $hook) { wp_clear_scheduled_hook($hook); }
	wp_unschedule_hook('cctv_dir_retry');
	delete_option('cctv_dir_job'); delete_option('cctv_dir_lock'); delete_option('cctv_dir_sched_v');
}
register_activation_hook(__FILE__, 'cctv_dir_activate');
register_deactivation_hook(__FILE__, 'cctv_dir_deactivate');

/* ------------------------------------------------------------------ public endpoints (unchanged) */

function cctv_dir_manifest() { nocache_headers(); $c = cctv_dir_catalog(); wp_send_json(array('version' => $c['version'], 'updated' => $c['updated'], 'count' => count($c['rows']), 'file' => 'catalog.' . $c['version'] . '.json')); }
function cctv_dir_download() { nocache_headers(); $c = cctv_dir_catalog(); $v = isset($_GET['version']) ? sanitize_text_field(wp_unslash($_GET['version'])) : ''; if ($v !== $c['version']) { wp_send_json(array('error' => 'Catalog changed. Please try again.'), 409); } wp_send_json($c); }
function cctv_dir_view() {
	$compact = isset($_GET['compact']) && wp_unslash($_GET['compact']) === '1'; nocache_headers(); header('Content-Type: text/html; charset=' . get_bloginfo('charset'));
	$html = file_get_contents(__DIR__ . '/assets/index.html'); $c = cctv_dir_catalog(); if ($compact) { $html = str_replace('<body>', '<body class="homepage-mode">', $html); }
	$html = preg_replace_callback('~<script id="catalog-data" type="application/json">.*?</script>~s', function () use ($c) { return '<script id="catalog-data" type="application/json">' . wp_json_encode($c, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>'; }, $html);
	$config = array('manifest' => admin_url('admin-ajax.php?action=cctv_directory_manifest'), 'catalog' => admin_url('admin-ajax.php?action=cctv_directory_catalog'), 'view' => admin_url('admin-ajax.php?action=cctv_directory_view'));
	$html = str_replace('</head>', '<script>window.CCTV_WP=' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script></head>', $html);
	$html = str_replace('href="./"', 'href="' . esc_url($config['view']) . '"', $html); echo $html; exit;
}
foreach (array('view', 'manifest', 'catalog') as $route) { $fn = $route === 'catalog' ? 'cctv_dir_download' : 'cctv_dir_' . $route; add_action('wp_ajax_cctv_directory_' . $route, $fn); add_action('wp_ajax_nopriv_cctv_directory_' . $route, $fn); }
add_shortcode('cctv_directory', function ($attrs = array()) { $attrs = shortcode_atts(array('mode' => 'full'), $attrs, 'cctv_directory'); $compact = sanitize_key($attrs['mode']) === 'home'; wp_enqueue_script('cctv-directory-frame', plugins_url('assets/frame.js', __FILE__), array(), '1.1.0', true); $src = admin_url('admin-ajax.php?action=cctv_directory_view'); if ($compact) { $src = add_query_arg('compact', '1', $src); } return '<iframe class="cctv-directory-frame' . ($compact ? ' cctv-directory-home' : '') . '" title="CCTV Video Library" src="' . esc_url($src) . '" style="width:100%;min-height:' . ($compact ? '280px' : '600px') . ';border:0;display:block" loading="eager"></iframe>'; });

/* ------------------------------------------------------------------ settings page */

add_action('admin_menu', function () { add_options_page('CCTV Directory', 'CCTV Directory', 'manage_options', 'cctv-directory', 'cctv_dir_settings'); });

function cctv_dir_when($ts) { return $ts ? wp_date(get_option('date_format') . ' ' . get_option('time_format'), $ts) : 'not scheduled'; }

function cctv_dir_settings() {
	if (!current_user_can('manage_options')) { return; }
	cctv_dir_schedule();
	wp_enqueue_script('cctv-directory-admin', plugins_url('assets/admin.js', __FILE__), array(), '1.3.1', true);
	wp_localize_script('cctv-directory-admin', 'CCTV_ADMIN', array('url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('cctv_directory_admin')));
	$c = cctv_dir_catalog(); $s = get_option('cctv_dir_status', array()); $seen = (int) get_option('cctv_dir_cron_seen');
	$cron_ok = $seen && $seen > time() - 3600;
	$cmd = 'wget -q -O - "' . site_url('wp-cron.php?doing_wp_cron') . '" >/dev/null 2>&1';
	echo '<div class="wrap"><h1>CCTV Video Directory</h1>';
	echo '<p>Add a Shortcode block to any page and enter <code>[cctv_directory]</code> (or <code>[cctv_directory mode="home"]</code> for the compact homepage view).</p>';
	echo '<table class="form-table" role="presentation"><tbody>';
	echo '<tr><th scope="row">Videos in the directory</th><td>' . esc_html(number_format(count($c['rows']))) . ' (list last changed ' . esc_html(cctv_dir_when(strtotime($c['updated']))) . ')</td></tr>';
	echo '<tr><th scope="row">Last successful update</th><td>' . esc_html(!empty($s['last_ok']) ? cctv_dir_when($s['last_ok']) . ' (' . ($s['last_type'] === 'full' ? 'full rebuild' : 'nightly') . ')' : 'none yet') . '</td></tr>';
	echo '<tr><th scope="row">Next nightly update</th><td>' . esc_html(cctv_dir_when(wp_next_scheduled('cctv_dir_nightly'))) . ' <span class="description">new videos and new meeting pages</span></td></tr>';
	echo '<tr><th scope="row">Next full rebuild</th><td>' . esc_html(cctv_dir_when(wp_next_scheduled('cctv_dir_weekly'))) . ' <span class="description">re-reads everything, picks up renamed or removed videos</span></td></tr>';
	echo '<tr><th scope="row">Scheduler</th><td>' . ($cron_ok ? '<span style="color:#008a20">&#10003; Running</span> (last ran ' . esc_html(human_time_diff($seen)) . ' ago)' : '<span style="color:#b32d2e">&#9888; ' . ($seen ? 'Last ran ' . esc_html(human_time_diff($seen)) . ' ago' : 'No scheduler run seen yet') . '</span>') . '</td></tr>';
	echo '</tbody></table>';
	echo '<p><strong>Status:</strong> <span id="cctv-admin-status" role="status">' . esc_html($s['message'] ?? 'Ready.') . '</span></p>';
	echo '<p><button class="button button-primary" id="cctv-refresh" data-type="nightly">Check for new videos now</button> <button class="button" id="cctv-full" data-type="full">Full rebuild now</button></p>';
	echo '<p class="description">Updates use the public Cablecast API. A full rebuild checks every gallery and meeting page. Leaving this page open helps updates finish faster. If you leave, processing continues in the background. The current directory stays available either way.</p>';
	echo '<h2>Run updates without depending on site visitors</h2>';
	echo '<p>WordPress normally runs scheduled tasks only when someone visits the site. Add a cron job on the server so the nightly update runs on time every night. In Bluehost: <em>Advanced &rarr; Cron Jobs</em>, choose <em>Once Per Five Minutes</em> (or every 15 minutes), and use this command:</p>';
	echo '<p><input type="text" class="large-text code" readonly onclick="this.select()" value="' . esc_attr($cmd) . '"></p>';
	echo '<p class="description">Optional, once the server cron is working: add <code>define(\'DISABLE_WP_CRON\', true);</code> to wp-config.php so visits no longer trigger scheduled tasks.</p>';
	echo '</div>';
}

add_action('wp_ajax_cctv_directory_admin', function () {
	check_ajax_referer('cctv_directory_admin', 'nonce');
	if (!current_user_can('manage_options')) { wp_send_json_error('Administrator access required.', 403); }
	if (isset($_POST['start'])) { cctv_dir_start(sanitize_key(wp_unslash($_POST['start'])) === 'full' ? 'full' : 'nightly'); }
	cctv_dir_run(8);
	wp_send_json_success(get_option('cctv_dir_status', array('running' => false, 'message' => 'Ready.')));
});
