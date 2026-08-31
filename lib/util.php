<?php
/**
 * lib/util.php -- small helpers: escaping, client identity, geo maths.
 */

require_once __DIR__ . '/config.php';

/** HTML escape. */
function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Cryptographically random hex token. */
function random_token($bytes = 20)
{
    if (function_exists('random_bytes')) {
        return bin2hex(random_bytes($bytes));
    }
    if (function_exists('openssl_random_pseudo_bytes')) {
        return bin2hex(openssl_random_pseudo_bytes($bytes));
    }
    return bin2hex(pack('H*', md5(uniqid((string)mt_rand(), true) . microtime(true))));
}

/** The client's IP as seen by the gateway. */
function client_ip()
{
    $keys = array('HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR');
    foreach ($keys as $k) {
        if (!empty($_SERVER[$k])) {
            $v = trim(explode(',', $_SERVER[$k])[0]);
            if (filter_var($v, FILTER_VALIDATE_IP)) {
                return $v;
            }
        }
    }
    return '0.0.0.0';
}

/**
 * Best-effort MAC lookup from the kernel ARP table.
 * Useful on the gateway itself; returns '' if it cannot be determined.
 */
function client_mac($ip = null)
{
    $ip = $ip ? $ip : client_ip();
    if ($ip === '0.0.0.0') { return ''; }

    // Linux: /proc/net/arp
    if (is_readable('/proc/net/arp')) {
        $lines = @file('/proc/net/arp', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $f = preg_split('/\s+/', trim($line));
                if (count($f) >= 4 && $f[0] === $ip && $f[3] !== '00:00:00:00:00:00') {
                    return strtolower($f[3]);
                }
            }
        }
    }
    // BSD / anything with `arp`
    $cmd = (stripos(PHP_OS, 'WIN') === 0) ? 'arp -a ' . escapeshellarg($ip)
                                          : 'arp -n ' . escapeshellarg($ip) . ' 2>/dev/null';
    $out = function_exists('shell_exec') ? @shell_exec($cmd) : '';
    if ($out && preg_match('/([0-9a-f]{2}([:-])(?:[0-9a-f]{2}\2){4}[0-9a-f]{2})/i', $out, $m)) {
        return strtolower(str_replace('-', ':', $m[1]));
    }
    return '';
}

/** Normalise and validate an amateur callsign, SSID allowed (e.g. VE3ABC-9). */
function normalize_call($call)
{
    $call = strtoupper(trim((string)$call));
    $call = preg_replace('/[^A-Z0-9\-\/]/', '', $call);
    return $call;
}

function is_valid_call($call)
{
    $call = normalize_call($call);
    // base 3-6 chars with at least one digit, optional -SSID 0..15 or -A..Z text ssid
    if (!preg_match('/^([A-Z0-9]{3,6})(?:-([A-Z0-9]{1,2}))?$/', $call, $m)) {
        return false;
    }
    if (!preg_match('/[0-9]/', $m[1])) { return false; }
    if (!preg_match('/[A-Z]/', $m[1])) { return false; }
    return true;
}

/**
 * Normalise a message target. Same as normalize_call(), except the open
 * channel "*ALL" is preserved -- normalize_call() would strip the asterisk
 * and turn it into a callsign lookup for "ALL", which nobody is.
 */
function normalize_target($t)
{
    $t = strtoupper(trim((string)$t));
    if ($t === '' || $t === '*ALL' || $t === 'ALL' || $t === '*') { return '*ALL'; }
    return normalize_call($t);
}

/** Strip the SSID: VE3ABC-9 -> VE3ABC */
function call_base($call)
{
    $call = normalize_call($call);
    $p = strpos($call, '-');
    return $p === false ? $call : substr($call, 0, $p);
}

/* ------------------------------------------------------------------ */
/* Geo                                                                 */
/* ------------------------------------------------------------------ */

/** Maidenhead grid locator, 6 characters. */
function maidenhead($lat, $lon, $len = 6)
{
    $lat = (float)$lat + 90.0;
    $lon = (float)$lon + 180.0;
    $A = 'ABCDEFGHIJKLMNOPQRSTUVWX';

    $f1 = (int)floor($lon / 20);
    $f2 = (int)floor($lat / 10);
    $s1 = (int)floor(fmod($lon, 20) / 2);
    $s2 = (int)floor(fmod($lat, 10) / 1);
    $t1 = (int)floor(fmod($lon, 2) * 12);
    $t2 = (int)floor(fmod($lat, 1) * 24);

    $g = substr($A, $f1, 1) . substr($A, $f2, 1) . $s1 . $s2;
    if ($len >= 6) {
        $g .= strtolower(substr($A, $t1, 1) . substr($A, $t2, 1));
    }
    return $g;
}

/** Great-circle distance in kilometres. */
function geo_distance_km($lat1, $lon1, $lat2, $lon2)
{
    $R = 6371.0088;
    $p1 = deg2rad((float)$lat1); $p2 = deg2rad((float)$lat2);
    $dp = deg2rad((float)$lat2 - (float)$lat1);
    $dl = deg2rad((float)$lon2 - (float)$lon1);
    $a = sin($dp / 2) * sin($dp / 2) + cos($p1) * cos($p2) * sin($dl / 2) * sin($dl / 2);
    return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/** Initial bearing in degrees true, 0..360. */
function geo_bearing($lat1, $lon1, $lat2, $lon2)
{
    $p1 = deg2rad((float)$lat1); $p2 = deg2rad((float)$lat2);
    $dl = deg2rad((float)$lon2 - (float)$lon1);
    $y = sin($dl) * cos($p2);
    $x = cos($p1) * sin($p2) - sin($p1) * cos($p2) * cos($dl);
    return fmod(rad2deg(atan2($y, $x)) + 360.0, 360.0);
}

/** Compass point for a bearing. */
function geo_compass($deg)
{
    $pts = array('N','NNE','NE','ENE','E','ESE','SE','SSE','S','SSW','SW','WSW','W','WNW','NW','NNW');
    return $pts[(int)round(fmod($deg, 360) / 22.5) % 16];
}

/**
 * Parse a coordinate the user typed. Accepts:
 *   49.06            decimal
 *   49^03.60N        APRS style
 *   49 03.60 N       degrees + decimal minutes
 *   49 3 36 N        degrees minutes seconds
 *   N49 03.60
 * Returns float degrees (signed) or null.
 */
function parse_coord($text, $isLat = true)
{
    $t = strtoupper(trim((string)$text));
    if ($t === '') { return null; }

    $hemi = 0;
    if (preg_match('/[NSEW]/', $t, $m)) {
        $c = $m[0];
        $hemi = ($c === 'S' || $c === 'W') ? -1 : 1;
        $t = str_replace(array('N','S','E','W'), ' ', $t);
    }
    $t = str_replace(array('^', "\xC2\xB0", "'", '"', ',', 'DEG'), ' ', $t);
    $t = preg_replace('/\s+/', ' ', trim($t));
    if ($t === '') { return null; }

    $parts = explode(' ', $t);
    $nums  = array();
    foreach ($parts as $p) {
        if ($p === '' ) { continue; }
        if (!is_numeric($p)) { return null; }
        $nums[] = (float)$p;
    }
    if (!count($nums)) { return null; }

    $neg = ($nums[0] < 0);
    $nums[0] = abs($nums[0]);

    if (count($nums) === 1)      { $val = $nums[0]; }
    elseif (count($nums) === 2)  { $val = $nums[0] + $nums[1] / 60.0; }
    else                         { $val = $nums[0] + $nums[1] / 60.0 + $nums[2] / 3600.0; }

    if ($hemi !== 0)      { $val *= $hemi; }
    elseif ($neg)         { $val = -$val; }

    $limit = $isLat ? 90.0 : 180.0;
    if ($val < -$limit || $val > $limit) { return null; }
    return $val;
}

/** Human "49^03.60N" style for display. */
function format_dm($deg, $isLat = true)
{
    $hemi = $isLat ? ($deg >= 0 ? 'N' : 'S') : ($deg >= 0 ? 'E' : 'W');
    $a    = abs((float)$deg);
    $d    = (int)floor($a);
    $m    = ($a - $d) * 60.0;
    return sprintf($isLat ? '%02d&deg;%05.2f&prime;%s' : '%03d&deg;%05.2f&prime;%s', $d, $m, $hemi);
}

/** "90 seconds" / "2 minutes" -- for interval copy that must not lie. */
function format_every($secs)
{
    $secs = max(1, (int)$secs);
    if ($secs < 120) { return $secs . ' seconds'; }
    $m = $secs / 60.0;
    $r = (abs($m - round($m)) < 0.01) ? (string)(int)round($m) : (string)round($m, 1);
    return $r . ' minutes';
}

function human_size($bytes)
{
    $u = array('B', 'KB', 'MB', 'GB');
    $i = 0; $b = (float)$bytes;
    while ($b >= 1024 && $i < 3) { $b /= 1024; $i++; }
    return round($b, $i ? 1 : 0) . ' ' . $u[$i];
}

function human_ago($ts)
{
    $d = time() - (int)$ts;
    if ($d < 10)   { return 'just now'; }
    if ($d < 60)   { return $d . 's ago'; }
    if ($d < 3600) { return (int)($d / 60) . 'm ago'; }
    if ($d < 86400){ return (int)($d / 3600) . 'h ago'; }
    return (int)($d / 86400) . 'd ago';
}

/** Send a JSON response and stop. */
function json_out($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
