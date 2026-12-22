<?php
// Run with php tests/gallery.php. No WordPress installation or network required.
if (PHP_SAPI !== 'cli') { exit; }
define('ABSPATH', __DIR__);
function add_action() {}
function add_shortcode() {}
function register_activation_hook() {}
function register_deactivation_hook() {}
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function wp_safe_remote_get($url) {
	if ($url !== 'https://reflect-claremont.cablecast.tv/cablecastapi/publicsitedata/galleries/28?site=1&offset=100&page_size=100') {
		throw new Error("Unexpected request: $url");
	}
	return $GLOBALS['response'];
}
function is_wp_error() { return false; }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function wp_remote_retrieve_header() { return 'challenge'; }
function wp_remote_retrieve_body($r) { return $r['body']; }
require dirname(__DIR__) . '/cctv-video-directory.php';

function expect_failure($reason) {
	try { cctv_dir_gallery_page(28, 1, 2); }
	catch (Exception $e) {
		if (strpos($e->getMessage(), $reason) !== false) { return; }
		throw $e;
	}
	throw new Error("Expected failure: $reason");
}

$gallery = array(
	'cablecastGalleryId' => 28,
	'meta' => array('offset' => 100, 'pageSize' => 100, 'count' => 101),
	'shows' => array(array('showId' => 7, 'title' => 'Meeting', 'vodUrl' => 'video.m3u8')),
);
$response = array('code' => 200, 'body' => json_encode($gallery));
if (cctv_dir_gallery_page(28, 1, 2) !== $gallery) { throw new Error('Last page mismatch'); }
$gallery['meta']['offset'] = 0;
$response['body'] = json_encode($gallery);
expect_failure('offset 100');
$gallery['meta']['offset'] = 100;
$gallery['shows'] = array();
$response['body'] = json_encode($gallery);
expect_failure('Incomplete');
$response['body'] = '<html></html>';
expect_failure('Invalid Cablecast JSON');
$response['code'] = 202;
expect_failure('HTTP 202 (AWS challenge)');
echo "Gallery checks passed.\n";
