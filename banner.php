<?php
declare(strict_types=1);
/**
 * Personal profile banner picker.
 *
 * The GitHub profile README embeds this URL as an image. GitHub's image proxy
 * fetches it server-side, so each request picks one of the banners and the
 * response is explicitly uncached; otherwise the proxy would freeze the first
 * result. The files live in assets/banners/.
 */

$banners = array(
    __DIR__ . '/assets/banners/banner_v2_lucide.webp',
    __DIR__ . '/assets/banners/endpoint_azure_banner.webp',
);

$available = array();
foreach ($banners as $banner) {
    if (is_file($banner) && is_readable($banner) && filesize($banner) > 0) {
        $available[] = $banner;
    }
}

if ($available === array()) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    echo "No banner available.\n";
    exit;
}

$choice = $available[random_int(0, count($available) - 1)];
$bytes = filesize($choice);

header('Content-Type: image/webp');
header('Content-Length: ' . (string) $bytes);
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
    readfile($choice);
}
