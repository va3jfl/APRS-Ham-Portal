<?php
/**
 * beacon.php -- the heartbeat that keeps the station on the APRS map.
 *
 * NO CRON. NO DAEMON. This is a plain web request. Something has to poke it
 * on a schedule, and the intended driver is kiosk.php: a browser tab left
 * open on the gateway machine that calls this every few seconds. Each call
 * checks whether a beacon is actually due and only opens a socket to
 * APRS-IS when it is, so calling it often is harmless and cheap.
 *
 *   GET beacon.php?key=<beacon_key>          normal poll
 *   GET beacon.php?key=<beacon_key>&force=1  transmit now regardless
 *
 * Any portal hit can also drive it opportunistically -- see the note at the
 * bottom of the README.
 */

if (!defined('PORTAL_ROOT')) {
    define('PORTAL_ROOT', __DIR__);
    require_once __DIR__ . '/lib/aprs.php';
    require_once __DIR__ . '/lib/auth.php';
}
require_once __DIR__ . '/lib/health.php';

$cfg = config_load();
if (!config_is_setup()) { json_out(array('ok' => false, 'error' => 'station not set up yet'), 503); }

/* --- make sure a key exists so this endpoint is not wide open --- */
if (trim((string)$cfg['beacon_key']) === '') {
    $raw = config_raw();
    $raw['beacon_key'] = random_token(12);
    config_save($raw);
    $cfg = config_load();
}

$key    = isset($_GET['key']) ? (string)$_GET['key'] : '';
$authed = admin_is_authed()
       || !empty($cfg['beacon_open'])
       || hash_equals((string)$cfg['beacon_key'], $key);

if (!$authed) {
    json_out(array('ok' => false, 'error' => 'beacon key required'), 403);
}
kiosk_poll_touch();     // a Beacon page is open and checking in

/* Belt and braces against a runaway tab: never open more than one socket
   every 10 seconds no matter how often this is called. */
$guard = DATA_DIR . '/.beacon_guard';
$now   = time();
$last  = is_file($guard) ? (int)@file_get_contents($guard) : 0;
$force = !empty($_GET['force']);

if (!$force && ($now - $last) < 10) {
    $st = beacon_state();
    json_out(array(
        'ok' => true, 'throttled' => true,
        'last_beacon' => (int)$st['last_beacon'],
        'next_in' => max(0, (int)$cfg['beacon_every'] - ($now - (int)$st['last_beacon'])),
        'count' => (int)$st['count'], 'errors' => (int)$st['errors'],
        'last_result' => $st['last_result'],
    ));
}
@file_put_contents($guard, (string)$now, LOCK_EX);

/* --- run a cycle --- */
$out = aprs_beacon_cycle($force);
$st  = beacon_state();
$live = sessions_live();

$gated = 0;
foreach ($live as $s) { if (!empty($s['aprs_opt'])) { $gated++; } }

json_out(array(
    'ok'          => true,
    'enabled'     => !empty($cfg['aprs_enabled']),
    'transmitted' => !empty($out['transmitted']),
    'station_sent'=> !empty($out['station']),
    'users_sent'  => isset($out['users']) ? $out['users'] : array(),
    'skipped'     => isset($out['skipped']) ? $out['skipped'] : '',
    'error'       => (isset($out['result']) && $out['result'] && !$out['result']['ok'])
                      ? $out['result']['error'] : '',
    'server'      => (isset($out['result']) && $out['result']) ? $out['result']['server'] : '',
    'packet'      => $st['last_packet'],
    'last_beacon' => (int)$st['last_beacon'],
    'last_ago'    => (int)$st['last_beacon'] ? human_ago($st['last_beacon']) : 'never',
    'next_in'     => (int)$out['next_in'],
    'every'       => (int)$cfg['beacon_every'],
    'count'       => (int)$st['count'],
    'errors'      => (int)$st['errors'],
    'last_result' => $st['last_result'],
    'last_error'  => $st['last_error'],
    'ops'         => count($live),
    'gated'       => $gated,
    'station'     => $cfg['object_name'],
    'time'        => gmdate('H:i:s') . 'Z',
    'link_server' => (string)$st['last_server'],
    'link_logresp'=> (string)$st['last_logresp'],
    'link_host'   => $cfg['aprs_host'] . ':' . (int)$cfg['aprs_port'],
    'login'       => aprs_login_call($cfg),
));
