<?php
/**
 * HamPortal -- captive portal welcome system for amateur WiFi networks
 * lib/config.php  --  configuration defaults, load, save
 *
 * All state lives in flat JSON files under DATA_DIR. No database.
 */

if (!defined('PORTAL_ROOT')) {
    define('PORTAL_ROOT', dirname(__DIR__));
}
if (!defined('DATA_DIR')) {
    // Move this outside your webroot if you can; ship .htaccess denies it otherwise.
    define('DATA_DIR', PORTAL_ROOT . '/data');
}

define('CONFIG_FILE',   DATA_DIR . '/config.json');
define('SESSION_FILE',  DATA_DIR . '/sessions.json');
define('MESSAGE_FILE',  DATA_DIR . '/messages.json');
define('BEACON_FILE',   DATA_DIR . '/beacon_state.json');
define('LOG_FILE',      DATA_DIR . '/aprs.log');
define('UPLOAD_DIR',    DATA_DIR . '/uploads');

/**
 * Factory defaults. Everything here is editable in the admin UI.
 * Nothing station-specific lives here -- see the placeholders below.
 */
/**
 * Factory defaults. Everything here is editable in the admin UI.
 *
 * NOTHING STATION-SPECIFIC IS BAKED IN. Text fields use placeholders that are
 * expanded live from what the sysop entered:
 *
 *   {CALL}     the sysop's callsign, e.g. VA3JFL
 *   {STATION}  the station name on the air, by default {CALL}-W
 *   {BAND}     the band label without its parenthetical, e.g. "900 MHz"
 *   {QTH}      the town / location, if given
 *
 * Change the callsign and every field still holding a placeholder follows it
 * instantly. Overtype a field with plain text and it stays exactly as typed.
 */
function portal_defaults()
{
    return array(
        // ---------- Station identity ----------
        'station_call'    => '',            // the sysop's licensed callsign -- set on first run
        'object_name'     => '{CALL}-W',    // what appears on the APRS map
        'station_qth'     => '',            // town / location, free text
        'lat'             => null,          // decimal degrees, + = North  -- set on first run
        'lon'             => null,          // decimal degrees, + = East
        'sym_table'       => '\\',          // '/' primary, '\' alternate, or an overlay char
        'sym_code'        => '8',           // '\8' = 802.11 / network node  (the WiFi symbol)
        'comment'         => '{CALL} {BAND} WiFi Gateway',
        'beacon_every'    => 60,            // seconds between station beacons
        'beacon_mode'     => 'position',    // 'position': the station logs in and beacons as itself (default)
                                            // 'object'  : {CALL} logs in and emits {STATION} as an object (Direwolf PBEACON style)
        'altitude_m'      => null,          // optional, metres; null = omit

        // ---------- APRS-IS ----------
        'aprs_passcode'   => '',            // the sysop's passcode. Required to transmit.
        'aprs_host'       => 'rotate.aprs2.net',
        'aprs_port'       => 14580,
        'aprs_filter'     => 'm/50',        // server-side filter; harmless for a TX-only gate
        'aprs_enabled'    => false,         // master switch. Off until a passcode is entered.
        'aprs_timeout'    => 8,             // socket timeout, seconds

        // ---------- Gating logged-in operators ----------
        'gate_users'      => true,          // put opted-in operators on the map via this station
        'user_tocall'     => 'APRS',        // generic, always-safe destination
        'user_every'      => 120,           // seconds between reports per operator; moves are reported on the next cycle regardless
        'user_sym_table'  => '/',
        'user_sym_code'   => '-',           // '/-' = house / home station
        'user_comment'    => 'via {STATION} {BAND} WiFi portal',
        'show_wifi_hop'   => true,          // insert {STATION}* as a used digi so the hop is drawn
        'require_passcode'=> false,         // true = only passcode-verified operators get gated

        // ---------- Portal presentation ----------
        'site_title'      => '{CALL} Open WiFi',
        'site_subtitle'   => '{BAND} Amateur Radio Data Network · {QTH}',
        'sysop_name'      => '',
        'sysop_call'      => '{CALL}',
        'network_ssid'    => '{STATION}',
        'network_band'    => '900 MHz (33 cm)',
        'welcome_note'    => 'Welcome to the open amateur data network. No password, no charge, no logging of your traffic. Sign in with your callsign so other operators know you are on the air.',

        // ---------- Portal behaviour ----------
        'session_ttl'     => 14400,         // seconds a login stays valid (4 h)
        'idle_timeout'    => 300,           // seconds without a heartbeat before shown offline
        'max_upload_mb'   => 25,
        'allow_files'     => true,
        'allow_chat'      => true,
        'require_location'=> false,         // true = must set coordinates before entering

        // ---------- Admin ----------
        // Default password is "changeme" -- CHANGE IT on first login.
        'admin_hash'      => '$2y$10$mYZm7ceMgrEKhyDa/kDJhuLVt.S3IrFZoxw914uy.LrLZkupvTFuq',
        'admin_hint'      => 'Default password is: changeme',

        // ---------- Map tiles ----------
        // The gateway has internet; the clients on the captive portal do not.
        // So the gateway fetches tiles once, caches them to disk, and serves
        // them locally. Operators get a real map without leaving the network.
        'tile_enabled'     => true,
        'tile_provider'    => 'topo',     // osm | topo | carto | esri_imagery | esri_topo | custom
        'tile_url'         => '',         // only used when tile_provider = custom
        'tile_attribution' => '',         // only used when tile_provider = custom
        'tile_max_zoom'    => 16,         // cap; providers may allow more
        'tile_radius_km'   => 150,        // refuse tiles further out than this (0 = no limit)
        'tile_cache_days'  => 90,         // re-fetch a cached tile after this long (0 = never)

        // ---------- Local services offered to operators ----------
        // Rendered as launch cards on the portal. Fully editable in the
        // admin UI -- adding a tool later never means editing code.
        'tools' => array(
            array(
                'id'           => 'speedtest',
                'name'         => 'Network Speed Test',
                'url'          => '/speedtest/',
                'icon'         => 'gauge',
                'blurb'        => 'Measure your real throughput and latency to the gateway. This runs entirely on the local network, so it is testing the {BAND} link itself, not your internet connection.',
                'enabled'      => true,
                'newtab'       => true,
                'members_only' => false,
                'pass_station' => false,
                'featured'     => true,
                'badge'        => 'Local',
            ),
            array(
                'id'           => 'filedrop',
                'name'         => 'File Drop',
                'url'          => '/drop/',
                'icon'         => 'folder',
                'blurb'        => 'Send big files straight from your browser to another operator\'s browser. Nothing is uploaded to this gateway first and there is no size cap beyond what your browser can hold.',
                'enabled'      => false,
                'newtab'       => true,
                'members_only' => true,
                'pass_station' => false,
                'featured'     => false,
                'badge'        => 'Peer to peer',
            ),
            array(
                'id'           => 'studio',
                'name'         => 'Ham Radio Studio',
                'url'          => '/hamradiostudio/',
                'icon'         => 'radio',
                'blurb'        => 'Work another operator here in CW, RTTY, PSK31, Hellschreiber, Olivia or SSTV with no transmitter at all — the audio rides the {BAND} link between your two browsers. Channel simulator and virtual-rig propagation included.',
                'enabled'      => true,
                'newtab'       => true,
                'members_only' => true,
                'pass_station' => true,
                'featured'     => true,
                'badge'        => 'Operators only',
            ),
        ),
        'tools_removed'   => array(),

        // ---------- Beacon driver ----------
        // Random key that the Beacon page presents so passers-by cannot spam
        // the beacon endpoint. Generated automatically on first run.
        'beacon_key'      => '',
        'beacon_open'     => false,   // true = allow beacon.php with no key (not recommended)
    );
}

/** Merged defaults + config.json, placeholders NOT expanded. Use for saving. */
function config_raw()
{
    global $PORTAL_CFG_RAW;
    if (isset($PORTAL_CFG_RAW) && is_array($PORTAL_CFG_RAW)) {
        return $PORTAL_CFG_RAW;
    }
    $cfg = array();
    if (is_file(CONFIG_FILE)) {
        $raw = @file_get_contents(CONFIG_FILE);
        $dec = json_decode((string)$raw, true);
        if (is_array($dec)) { $cfg = $dec; }
    }
    $PORTAL_CFG_RAW = array_merge(portal_defaults(), $cfg);
    return $PORTAL_CFG_RAW;
}

/** The base callsign without SSID, from a raw config. */
function config_call($raw)
{
    $c = strtoupper(trim((string)$raw['station_call']));
    $c = preg_replace('/[^A-Z0-9\-\/]/', '', $c);
    $p = strpos($c, '-');
    return $p === false ? $c : substr($c, 0, $p);
}

/**
 * Expand {CALL} {STATION} {BAND} {QTH} in every string of a raw config.
 * This is the "everything follows the callsign" behaviour.
 */
function config_expand($raw)
{
    $call = config_call($raw);
    $band = trim(preg_replace('/\s*\(.*?\)\s*/', ' ', (string)$raw['network_band']));
    $qth  = trim((string)$raw['station_qth']);

    $first = array('{CALL}' => $call, '{BAND}' => $band, '{QTH}' => $qth);
    $station = strtoupper(trim(strtr((string)$raw['object_name'], $first)));
    if ($station === '' || $station === '-W') { $station = $call !== '' ? $call . '-W' : ''; }
    $map = $first + array('{STATION}' => $station);

    $walk = function ($v) use (&$walk, $map) {
        if (is_array($v)) {
            foreach ($v as $k => $x) { $v[$k] = $walk($x); }
            return $v;
        }
        if (!is_string($v) || strpos($v, '{') === false) { return $v; }
        $v = strtr($v, $map);
        // tidy separators left behind by an empty placeholder
        $v = preg_replace('/(\s*·\s*){2,}/u', ' · ', $v);
        $v = preg_replace('/^\s*·\s*|\s*·\s*$/u', '', $v);
        return trim($v);
    };
    $cfg = $walk($raw);
    $cfg['object_name'] = $station;
    return $cfg;
}

/** Expanded config -- what every page and the APRS code should use. */
function config_load()
{
    global $PORTAL_CFG_CACHE;
    if (isset($PORTAL_CFG_CACHE) && is_array($PORTAL_CFG_CACHE)) {
        return $PORTAL_CFG_CACHE;
    }
    $PORTAL_CFG_CACHE = config_expand(config_raw());
    return $PORTAL_CFG_CACHE;
}

/** Convenience accessor (expanded). */
function cfg($key, $fallback = null)
{
    $c = config_load();
    return array_key_exists($key, $c) ? $c[$key] : $fallback;
}

/** Has the sysop entered a callsign and a position yet? */
function config_is_setup()
{
    $r = config_raw();
    return config_call($r) !== '' && $r['lat'] !== null && $r['lon'] !== null
        && $r['lat'] !== '' && $r['lon'] !== '';
}

/**
 * Persist a RAW config atomically (placeholders intact) and refresh caches.
 * Always start from config_raw() when modifying, never from config_load(),
 * or expanded text gets frozen and stops following the callsign.
 */
function config_save($raw)
{
    if (!is_dir(DATA_DIR)) {
        @mkdir(DATA_DIR, 0770, true);
    }
    $json = json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $tmp  = CONFIG_FILE . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0660);
    if (!@rename($tmp, CONFIG_FILE)) {
        @unlink($tmp);
        return false;
    }
    global $PORTAL_CFG_RAW, $PORTAL_CFG_CACHE;
    $PORTAL_CFG_RAW   = array_merge(portal_defaults(), $raw);
    $PORTAL_CFG_CACHE = config_expand($PORTAL_CFG_RAW);
    return true;
}
