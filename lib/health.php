<?php
/**
 * lib/health.php -- one honest answer to "is it on?".
 *
 * The Beacon page (kiosk.php) is what keeps the station beaconing: while it
 * is open it calls beacon.php every 15 seconds. This file tracks whether a
 * Beacon page is open anywhere, and turns that plus the transmit history into
 * a single lamp: on / stalled / error / off, with the reason and the fix.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/aprs.php';

define('KIOSK_POLL_FILE', DATA_DIR . '/.beacon_page');
define('KIOSK_STALE', 45);      // no poll for this long = the page is not open

/** beacon.php calls this on every authorised poll. */
function kiosk_poll_touch()
{
    store_ensure_dirs();
    @file_put_contents(KIOSK_POLL_FILE, (string)time(), LOCK_EX);
}

/** Seconds since a Beacon page last checked in, or null if never. */
function kiosk_poll_age()
{
    if (!is_file(KIOSK_POLL_FILE)) { return null; }
    $t = (int)@file_get_contents(KIOSK_POLL_FILE);
    return $t > 0 ? time() - $t : null;
}

function kiosk_open()
{
    $age = kiosk_poll_age();
    return $age !== null && $age < KIOSK_STALE;
}

/**
 *   on       green  a beacon went out within the last two intervals
 *   error    red    transmit is failing (server, passcode, network)
 *   stalled  amber  enabled, but no Beacon page is open to drive it
 *   off      grey   transmit disabled or no valid passcode
 */
function beacon_health()
{
    $cfg   = config_load();
    $st    = beacon_state();
    $now   = time();
    $every = max(15, (int)$cfg['beacon_every']);
    $age   = (int)$st['last_beacon'] > 0 ? $now - (int)$st['last_beacon'] : null;
    $login = aprs_login_call($cfg);
    $pass  = trim((string)$cfg['aprs_passcode']);
    $pollAge = kiosk_poll_age();
    $open  = ($pollAge !== null && $pollAge < KIOSK_STALE);

    $h = array(
        'state' => 'off', 'label' => '', 'detail' => '', 'next' => '',
        'age' => $age, 'login' => $login,
        'page_open' => $open, 'page_age' => $pollAge,
    );

    if (empty($cfg['aprs_enabled'])) {
        $h['label']  = 'Transmit is off';
        $h['detail'] = 'Nothing is being sent to APRS-IS.';
        $h['next']   = 'APRS gateway tab: enter the passcode, tick Enable APRS-IS transmit, save.';
        return $h;
    }
    if ($pass === '' || !aprs_passcode_valid($login, $pass)) {
        $h['label']  = 'No valid passcode for ' . $login;
        $h['detail'] = 'Transmit is enabled but APRS-IS will reject the login.';
        $h['next']   = 'APRS gateway tab: enter the passcode for ' . $login . ' (the field turns green when it is right).';
        return $h;
    }
    if ($age !== null && $age < 2 * $every) {
        $h['state']  = 'on';
        $h['label']  = 'On the air';
        $h['detail'] = $cfg['object_name'] . ' beaconed ' . human_ago($st['last_beacon'])
                     . ($st['last_server'] !== '' ? ' via ' . $st['last_server'] : '')
                     . ', next in about ' . max(0, $every - $age) . ' s.';
        if (!$open) {
            $h['next'] = 'The Beacon page seems to have closed. Open it again and leave it open, or the beacons stop after this one.';
        }
        return $h;
    }
    $lastTry = (int)$st['last_try'];
    if ($st['last_error'] !== '' && $lastTry > 0 && ($now - $lastTry) < 3 * $every) {
        $h['state']  = 'error';
        $h['label']  = 'Transmit is failing';
        $h['detail'] = $st['last_error'];
        $h['next']   = 'APRS gateway tab: run "Test the connection". Check the server name, the passcode, and that this box can reach the internet.';
        return $h;
    }
    if ($open) {
        $h['state']  = 'on';
        $h['label']  = 'Beacon page is open, first beacon due';
        $h['detail'] = 'It will transmit within ' . $every . ' s.';
        return $h;
    }
    $h['state']  = 'stalled';
    $h['label']  = 'Enabled, but the Beacon page is not open';
    $h['detail'] = $age === null ? 'No beacon has ever gone out.' : 'Last beacon was ' . human_ago($st['last_beacon']) . '.';
    $h['next']   = 'Open the Beacon page and leave it open. That page is what sends the beacons.';
    return $h;
}
