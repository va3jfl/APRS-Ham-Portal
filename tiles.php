<?php
/**
 * tiles.php -- serves map tiles to clients that have no internet of their own.
 *
 *   tiles.php?z=11&x=573&y=709
 *
 * The gateway fetches from the configured provider once, caches to disk, and
 * serves every subsequent request locally. Requests outside the station's
 * coverage radius are refused so this cannot be used as an open world-wide
 * tile proxy.
 */

define('PORTAL_ROOT', __DIR__);
require_once __DIR__ . '/lib/tiles.php';

$z = isset($_GET['z']) ? (int)$_GET['z'] : -1;
$x = isset($_GET['x']) ? (int)$_GET['x'] : -1;
$y = isset($_GET['y']) ? (int)$_GET['y'] : -1;

/** 1x1 transparent PNG -- a quiet hole rather than a broken-image icon. */
function tile_blank($status, $reason)
{
    http_response_code($status);
    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=600');
    header('X-Tile-Reason: ' . preg_replace('/[^\x20-\x7e]/', '', $reason));
    echo base64_decode('iVBORw0KGgoAAAANSUhEUgABAAEAAQAAAAA1AAAAAXNSR0IArs4c6QAAAA1JREFUGFdjYGBg+A8AAQQBAHAgZQsAAAAASUVORK5CYII=');
    exit;
}

if (empty(cfg('tile_enabled', true))) { tile_blank(404, 'tile proxy disabled'); }
if ($z < 0 || $x < 0 || $y < 0)       { tile_blank(400, 'bad parameters'); }

$p = tile_provider();
if ($z > (int)$p['max'])              { tile_blank(404, 'beyond max zoom'); }
if (!tile_in_bounds($z, $x, $y))      { tile_blank(404, 'outside the coverage area'); }

$res = tile_get($z, $x, $y);
if (!$res['ok']) {
    tile_blank(502, isset($res['error']) ? $res['error'] : 'fetch failed');
}

$etag = '"' . md5($res['body']) . '"';
if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304);
    header('ETag: ' . $etag);
    header('Cache-Control: public, max-age=604800');
    exit;
}

header('Content-Type: ' . $res['mime']);
header('Content-Length: ' . strlen($res['body']));
header('ETag: ' . $etag);
// A week in the browser cache: these tiles do not change, and every hit we
// avoid is one the radio link does not have to carry.
header('Cache-Control: public, max-age=604800');
header('X-Tile-Source: ' . $res['source']);
echo $res['body'];
