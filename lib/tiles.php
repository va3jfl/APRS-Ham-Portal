<?php
/**
 * lib/tiles.php -- map tile providers and the on-disk cache.
 *
 * The gateway has internet; the clients on the captive portal do not. So the
 * gateway fetches map tiles on their behalf and caches them to disk. Every
 * operator gets a real map with terrain and roads without ever leaving the
 * local network, and each tile is only ever fetched from upstream once.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/util.php';

define('TILE_CACHE_DIR', DATA_DIR . '/tilecache');

/**
 * Free tile providers. 'yx' flips the last two path segments for services
 * that order them that way.
 */
function tile_providers()
{
    return array(
        'osm' => array(
            'name'  => 'OpenStreetMap',
            'url'   => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            'attr'  => '(c) OpenStreetMap contributors',
            'max'   => 19,
            'note'  => 'Roads, towns and trails. The sensible default.',
        ),
        'topo' => array(
            'name'  => 'OpenTopoMap',
            'url'   => 'https://a.tile.opentopomap.org/{z}/{x}/{y}.png',
            'attr'  => '(c) OpenStreetMap contributors, SRTM | style: OpenTopoMap (CC-BY-SA)',
            'max'   => 17,
            'note'  => 'Contour lines and relief shading. The most useful one for working out why a microwave path does or does not close.',
        ),
        'carto' => array(
            'name'  => 'Carto Positron',
            'url'   => 'https://basemaps.cartocdn.com/light_all/{z}/{x}/{y}.png',
            'attr'  => '(c) OpenStreetMap contributors (c) CARTO',
            'max'   => 19,
            'note'  => 'Very pale and low-contrast, so station markers and range rings stay readable on top.',
        ),
        'esri_imagery' => array(
            'name'  => 'Esri World Imagery',
            'url'   => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
            'attr'  => 'Source: Esri, Maxar, Earthstar Geographics',
            'max'   => 18,
            'note'  => 'Satellite photography. Good for spotting the treeline and buildings in the path.',
            'jpeg'  => true,
        ),
        'esri_topo' => array(
            'name'  => 'Esri World Topographic',
            'url'   => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Topo_Map/MapServer/tile/{z}/{y}/{x}',
            'attr'  => 'Source: Esri, HERE, Garmin, USGS, NGA',
            'max'   => 19,
            'note'  => 'Topographic with place names.',
            'jpeg'  => true,
        ),
        'custom' => array(
            'name'  => 'Custom URL template',
            'url'   => '',
            'attr'  => '',
            'max'   => 19,
            'note'  => 'Any {z}/{x}/{y} template. Use this for a provider that needs your own API key.',
        ),
    );
}

function tile_provider($key = null)
{
    $all = tile_providers();
    $key = $key ? $key : cfg('tile_provider', 'osm');
    $p   = isset($all[$key]) ? $all[$key] : $all['osm'];
    $p['key'] = isset($all[$key]) ? $key : 'osm';

    if ($p['key'] === 'custom') {
        $p['url']  = (string)cfg('tile_url', '');
        $p['attr'] = (string)cfg('tile_attribution', '');
    }
    $max = (int)cfg('tile_max_zoom', 0);
    if ($max > 0) { $p['max'] = min($p['max'], $max); }
    return $p;
}

/** Build the upstream URL for one tile. */
function tile_upstream_url($z, $x, $y, $p = null)
{
    $p = $p ? $p : tile_provider();
    $u = (string)$p['url'];
    if ($u === '') { return ''; }
    return str_replace(array('{z}', '{x}', '{y}'), array((int)$z, (int)$x, (int)$y), $u);
}

/** Where a tile lives on disk. */
function tile_cache_path($z, $x, $y, $key = null)
{
    $key = $key ? $key : tile_provider()['key'];
    $key = preg_replace('/[^a-z0-9_]/', '', strtolower($key));
    return TILE_CACHE_DIR . '/' . $key . '/' . (int)$z . '/' . (int)$x . '/' . (int)$y . '.tile';
}

/* ------------------------------------------------------------------ */
/* Coverage bounds                                                     */
/* ------------------------------------------------------------------ */

/** Web Mercator: lat/lon -> tile x/y at zoom z. */
function tile_xy($lat, $lon, $z)
{
    $n = pow(2, $z);
    $x = (int)floor((($lon + 180) / 360) * $n);
    $lr = deg2rad(max(-85.05, min(85.05, $lat)));
    $y = (int)floor((1 - log(tan($lr) + 1 / cos($lr)) / M_PI) / 2 * $n);
    return array($x, $y);
}

/**
 * Is this tile inside the area we are willing to serve?
 *
 * Without this the portal would be an open tile proxy for the whole planet,
 * which is both a bandwidth problem and an abuse of a free service. We only
 * serve tiles within tile_radius_km of the station.
 */
function tile_in_bounds($z, $x, $y)
{
    $z = (int)$z;
    $n = pow(2, $z);
    if ($z < 0 || $z > 19) { return false; }
    if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) { return false; }

    $radiusKm = (float)cfg('tile_radius_km', 150);
    if ($radiusKm <= 0) { return true; }                 // 0 = no limit

    $lat = (float)cfg('lat');
    $lon = (float)cfg('lon');

    // Degrees of latitude/longitude covered by the radius.
    $dLat = $radiusKm / 111.32;
    $cosl = cos(deg2rad($lat));
    $dLon = ($cosl > 0.01) ? ($radiusKm / (111.32 * $cosl)) : 180.0;

    list($x0, $y0) = tile_xy($lat + $dLat, $lon - $dLon, $z);   // NW corner
    list($x1, $y1) = tile_xy($lat - $dLat, $lon + $dLon, $z);   // SE corner

    // Pad the box so zooming OUT still fills the screen. One tile covers far
    // more ground at low zoom, so a fixed radius in kilometres collapses to a
    // couple of tiles and the map fills with holes. Scale the padding by zoom:
    // ~1 tile at z10 and above, doubling for every level below, which by z4
    // covers the whole world -- harmless, since there are only 256 tiles there.
    $pad = ($z >= 10) ? 1 : (int)min(pow(2, $z), pow(2, 10 - $z));
    $x0 -= $pad; $y0 -= $pad; $x1 += $pad; $y1 += $pad;
    return ($x >= $x0 && $x <= $x1 && $y >= $y0 && $y <= $y1);
}

/* ------------------------------------------------------------------ */
/* Fetch                                                               */
/* ------------------------------------------------------------------ */

/**
 * Return the bytes for a tile, fetching and caching it if necessary.
 * Returns array(ok, body, mime, source) where source is 'cache'|'upstream'.
 */
function tile_get($z, $x, $y)
{
    $p    = tile_provider();
    $path = tile_cache_path($z, $x, $y, $p['key']);
    $mime = !empty($p['jpeg']) ? 'image/jpeg' : 'image/png';

    $days = (int)cfg('tile_cache_days', 90);
    if (is_file($path) && filesize($path) > 0) {
        if ($days <= 0 || (time() - filemtime($path)) < $days * 86400) {
            return array('ok' => true, 'body' => file_get_contents($path),
                         'mime' => $mime, 'source' => 'cache');
        }
    }

    $url = tile_upstream_url($z, $x, $y, $p);
    if ($url === '') {
        return array('ok' => false, 'body' => '', 'mime' => $mime, 'source' => 'none',
                     'error' => 'no tile URL configured');
    }

    // A descriptive User-Agent is required by the OSM tile usage policy and is
    // good manners everywhere else.
    $ua = 'HamPortal/1.0 (amateur radio captive portal; caching proxy for '
        . (int)cfg('tile_radius_km', 150) . 'km around '
        . normalize_call((string)cfg('object_name')) . ')';

    $body = null; $code = 0;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_HTTPHEADER     => array('Accept: image/png,image/jpeg,image/*;q=0.8'),
        ));
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ct   = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        if ($ct !== '' && strpos($ct, 'image/') === 0) { $mime = explode(';', $ct)[0]; }
        curl_close($ch);
    } else {
        $ctx = stream_context_create(array('http' => array(
            'method'  => 'GET',
            'header'  => "User-Agent: $ua\r\nAccept: image/png,image/jpeg,image/*;q=0.8\r\n",
            'timeout' => 12,
        )));
        $body = @file_get_contents($url, false, $ctx);
        $code = $body === false ? 0 : 200;
        if (isset($http_response_header)) {
            foreach ($http_response_header as $hline) {
                if (stripos($hline, 'content-type:') === 0) {
                    $v = trim(substr($hline, 13));
                    if (strpos($v, 'image/') === 0) { $mime = explode(';', $v)[0]; }
                }
            }
        }
    }

    if ($body === false || $body === null || $body === '' || $code !== 200) {
        // Serve a stale cached copy rather than a hole in the map.
        if (is_file($path) && filesize($path) > 0) {
            return array('ok' => true, 'body' => file_get_contents($path),
                         'mime' => $mime, 'source' => 'stale');
        }
        return array('ok' => false, 'body' => '', 'mime' => $mime, 'source' => 'upstream',
                     'error' => 'upstream returned ' . $code);
    }

    // Sanity-check the magic bytes so we never cache an HTML error page.
    $isPng  = (substr($body, 0, 8) === "\x89PNG\r\n\x1a\n");
    $isJpeg = (substr($body, 0, 2) === "\xFF\xD8");
    if (!$isPng && !$isJpeg) {
        return array('ok' => false, 'body' => '', 'mime' => $mime, 'source' => 'upstream',
                     'error' => 'upstream did not return an image');
    }

    $dir = dirname($path);
    if (!is_dir($dir)) { @mkdir($dir, 0770, true); }
    $tmp = $path . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $body) !== false) {
        @rename($tmp, $path);
        @chmod($path, 0660);
    }

    return array('ok' => true, 'body' => $body, 'mime' => $isJpeg ? 'image/jpeg' : 'image/png',
                 'source' => 'upstream');
}

/* ------------------------------------------------------------------ */
/* Cache housekeeping                                                  */
/* ------------------------------------------------------------------ */

function tile_cache_stats()
{
    $count = 0; $bytes = 0;
    if (is_dir(TILE_CACHE_DIR)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(TILE_CACHE_DIR, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && substr($f->getFilename(), -5) === '.tile') {
                $count++; $bytes += $f->getSize();
            }
        }
    }
    return array('count' => $count, 'bytes' => $bytes, 'human' => human_size($bytes));
}

/** Delete the cache. $key limits it to one provider. */
function tile_cache_purge($key = null)
{
    $root = TILE_CACHE_DIR . ($key ? '/' . preg_replace('/[^a-z0-9_]/', '', strtolower($key)) : '');
    if (!is_dir($root)) { return 0; }
    $n = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        if ($f->isFile()) { if (@unlink($f->getPathname())) { $n++; } }
        elseif ($f->isDir()) { @rmdir($f->getPathname()); }
    }
    return $n;
}

/**
 * The tile URL template the browser should use.
 * Returns null when maps should fall back to the drawn grid.
 */
function tile_client_url($base = '')
{
    if (empty(cfg('tile_enabled', true))) {
        // A pre-seeded static directory still works if one exists.
        return is_dir(PORTAL_ROOT . '/assets/tiles') ? $base . 'assets/tiles/{z}/{x}/{y}.png' : null;
    }
    return $base . 'tiles.php?z={z}&x={x}&y={y}';
}
