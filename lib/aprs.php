<?php
/**
 * lib/aprs.php -- the APRS-IS gateway.
 *
 * WHAT THIS DOES, IN PLAIN ENGLISH
 * --------------------------------
 * 1. Beacons the station (e.g. VA3JFL-W) onto the APRS map, either as an OBJECT
 *    (matching a Direwolf `PBEACON objname=` line) or as its own POSITION.
 *
 * 2. When a ham signs in at the portal and opts in, gates that operator's
 *    position onto APRS *through this station*, exactly the way a real
 *    RF iGate does. The packet carries VA3JFL-W as a used digipeater and
 *    as the receiving iGate, so the map shows the real link path:
 *
 *        VE3ABC  --(900 MHz WiFi)-->  VA3JFL-W  --(TCP/IP)-->  APRS-IS
 *
 *    On the wire that is:
 *
 *        VE3ABC>APRS,VA3JFL-W*,qAR,VA3JFL:=4903.60N/08101.20W-comment
 *                    ^^^^^^^^^      ^^^^^^
 *                    heard via      gated by (must equal the login call)
 *
 *    That is a legitimate iGate construct: an iGate does not need the
 *    originating station's passcode to gate a packet it heard. The
 *    operator's own optional passcode is used here to *prove they own
 *    the callsign* before we put them on the map -- not to transmit.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/store.php';

/* ------------------------------------------------------------------ */
/* Passcode                                                            */
/* ------------------------------------------------------------------ */

/**
 * The standard APRS-IS passcode algorithm (published, used by every client).
 * Derived from the base callsign; the SSID is ignored, so VE3ABC and
 * VE3ABC-9 share a passcode.
 */
function aprs_passcode($call)
{
    $call = call_base($call);
    if ($call === '') { return -1; }
    $hash = 0x73e2;
    $len  = strlen($call);
    for ($i = 0; $i < $len; $i += 2) {
        $hash ^= (ord($call[$i]) << 8);
        if ($i + 1 < $len) {
            $hash ^= ord($call[$i + 1]);
        }
    }
    return $hash & 0x7fff;
}

/** True if $code is the correct passcode for $call. */
function aprs_passcode_valid($call, $code)
{
    $code = trim((string)$code);
    if ($code === '' || !preg_match('/^-?\d{1,5}$/', $code)) { return false; }
    return ((int)$code) === aprs_passcode($call);
}

/* ------------------------------------------------------------------ */
/* Coordinate formatting                                               */
/* ------------------------------------------------------------------ */

/** Decimal degrees -> APRS latitude "4903.60N" (8 chars). */
function aprs_lat($deg)
{
    $deg  = max(-90.0, min(90.0, (float)$deg));
    $hemi = $deg >= 0 ? 'N' : 'S';
    $a    = abs($deg);
    $d    = (int)floor($a);
    $m    = ($a - $d) * 60.0;
    if ($m >= 59.995) { $m = 0.0; $d++; }        // guard the rounding edge
    return sprintf('%02d%05.2f%s', $d, $m, $hemi);
}

/** Decimal degrees -> APRS longitude "08101.20W" (9 chars). */
function aprs_lon($deg)
{
    $deg  = max(-180.0, min(180.0, (float)$deg));
    $hemi = $deg >= 0 ? 'E' : 'W';
    $a    = abs($deg);
    $d    = (int)floor($a);
    $m    = ($a - $d) * 60.0;
    if ($m >= 59.995) { $m = 0.0; $d++; }
    return sprintf('%03d%05.2f%s', $d, $m, $hemi);
}

/** Strip anything that would corrupt a TNC2 line. */
function aprs_clean($text, $max = 43)
{
    $t = preg_replace('/[\r\n\x00-\x1f\x7f]/', ' ', (string)$text);
    $t = preg_replace('/\s+/', ' ', trim($t));
    if (function_exists('mb_substr')) {
        $t = mb_substr($t, 0, $max, 'UTF-8');
    } else {
        $t = substr($t, 0, $max);
    }
    return $t;
}

/* ------------------------------------------------------------------ */
/* Packet construction                                                 */
/* ------------------------------------------------------------------ */

/** Which callsign we log in to APRS-IS as. */
function aprs_login_call($cfg = null)
{
    $cfg = $cfg ? $cfg : config_load();
    // In 'position' mode VA3JFL-W is itself the station on the map, so we
    // log in as it. In 'object' mode we log in as the base station and
    // beacon VA3JFL-W as an object it owns.
    return ($cfg['beacon_mode'] === 'position')
        ? normalize_call($cfg['object_name'])
        : normalize_call($cfg['station_call']);
}

/**
 * The station beacon, as a complete TNC2 line.
 *
 * object   : VA3JFL>APRS,TCPIP*:;VA3JFL-W *301234z4903.60N\08101.20W8900 MHz Open WiFi
 * position : VA3JFL-W>APRS,TCPIP*:=4903.60N\08101.20W8900 MHz Open WiFi
 */
function aprs_station_packet($cfg = null)
{
    $cfg   = $cfg ? $cfg : config_load();
    $login = aprs_login_call($cfg);
    $lat   = aprs_lat($cfg['lat']);
    $lon   = aprs_lon($cfg['lon']);
    $tbl   = substr((string)$cfg['sym_table'], 0, 1);
    $sym   = substr((string)$cfg['sym_code'], 0, 1);
    if ($tbl === '') { $tbl = '\\'; }
    if ($sym === '') { $sym = '8'; }

    $comment = aprs_clean($cfg['comment'], 40);
    if ($cfg['altitude_m'] !== null && $cfg['altitude_m'] !== '') {
        $ft = (int)round(((float)$cfg['altitude_m']) * 3.28084);
        $comment .= sprintf('/A=%06d', max(0, $ft));
    }

    if ($cfg['beacon_mode'] === 'position') {
        $info = '=' . $lat . $tbl . $lon . $sym . $comment;
    } else {
        $name = normalize_call($cfg['object_name']);
        $name = str_pad(substr($name, 0, 9), 9, ' ');   // object names are exactly 9 chars
        $ts   = gmdate('dHi') . 'z';                    // DDHHMM zulu
        $info = ';' . $name . '*' . $ts . $lat . $tbl . $lon . $sym . $comment;
    }

    return $login . '>APRS,TCPIP*:' . $info;
}

/**
 * Gate one logged-in operator's position through this station.
 *
 * $sess needs: call, lat, lon, and optionally comment/verified.
 * Returns a TNC2 line, or null if the session has no usable position.
 */
function aprs_user_packet($sess, $cfg = null)
{
    $cfg = $cfg ? $cfg : config_load();

    if (!isset($sess['lat']) || !isset($sess['lon'])
        || $sess['lat'] === null || $sess['lon'] === null) {
        return null;
    }
    $src = normalize_call($sess['call']);
    if (!is_valid_call($src)) { return null; }

    $lat = aprs_lat($sess['lat']);
    $lon = aprs_lon($sess['lon']);
    $tbl = substr((string)$cfg['user_sym_table'], 0, 1);
    $sym = substr((string)$cfg['user_sym_code'], 0, 1);
    if ($tbl === '') { $tbl = '/'; }
    if ($sym === '') { $sym = '-'; }

    $comment = aprs_clean(
        isset($sess['aprs_comment']) && $sess['aprs_comment'] !== ''
            ? $sess['aprs_comment']
            : $cfg['user_comment'],
        40
    );

    $login = aprs_login_call($cfg);
    $digi  = normalize_call($cfg['object_name']);

    // Path: the WiFi hop (marked used with *) then the q construct naming
    // the iGate. This is what makes the map show VA3JFL-W in the middle.
    $path = array();
    // Always include the WiFi hop when enabled -- even in 'position' mode,
    // where VA3JFL-W is both the digipeater that heard it and the iGate that
    // gated it. That is exactly what a real iGate emits, and it is what makes
    // aprs.fi draw the operator -> VA3JFL-W -> APRS-IS path instead of a bare
    // direct TCP/IP position.
    if (!empty($cfg['show_wifi_hop']) && $digi !== '') {
        $path[] = $digi . '*';
    }
    $path[] = 'qAR';
    $path[] = $login;

    $tocall = normalize_call($cfg['user_tocall']);
    if ($tocall === '') { $tocall = 'APRS'; }

    return $src . '>' . $tocall . ',' . implode(',', $path)
         . ':=' . $lat . $tbl . $lon . $sym . $comment;
}

/**
 * An APRS status line announcing the portal. Optional flavour.
 */
function aprs_status_packet($text, $cfg = null)
{
    $cfg   = $cfg ? $cfg : config_load();
    $login = aprs_login_call($cfg);
    return $login . '>APRS,TCPIP*:>' . aprs_clean($text, 60);
}

/* ------------------------------------------------------------------ */
/* APRS-IS transport                                                   */
/* ------------------------------------------------------------------ */

/**
 * Connect to APRS-IS, log in, send packets, disconnect.
 *
 * Returns array(ok => bool, sent => int, server => string, error => string,
 *               packets => array).
 */
function aprs_send($packets, $cfg = null)
{
    $cfg = $cfg ? $cfg : config_load();
    $res = array('ok' => false, 'sent' => 0, 'server' => '', 'banner' => '', 'logresp' => '',
                 'error' => '', 'packets' => array());

    $packets = array_values(array_filter((array)$packets, function ($p) {
        return is_string($p) && trim($p) !== '';
    }));
    if (!count($packets)) {
        $res['error'] = 'nothing to send';
        return $res;
    }
    if (empty($cfg['aprs_enabled'])) {
        $res['error'] = 'APRS-IS is disabled in the admin settings';
        return $res;
    }

    $login = aprs_login_call($cfg);
    $pass  = trim((string)$cfg['aprs_passcode']);
    if ($pass === '') {
        $res['error'] = 'no APRS passcode configured';
        return $res;
    }
    if (!aprs_passcode_valid($login, $pass)) {
        $res['error'] = 'passcode does not match ' . $login;
        return $res;
    }

    $host    = (string)$cfg['aprs_host'];
    $port    = (int)$cfg['aprs_port'];
    $timeout = (int)$cfg['aprs_timeout'];
    $errno = 0; $errstr = '';

    $fp = @stream_socket_client(
        'tcp://' . $host . ':' . $port,
        $errno, $errstr, $timeout,
        STREAM_CLIENT_CONNECT
    );
    if (!$fp) {
        $res['error'] = 'connect failed: ' . ($errstr !== '' ? $errstr : ('errno ' . $errno));
        portal_log('APRS connect FAILED ' . $host . ':' . $port . ' -- ' . $res['error']);
        return $res;
    }
    stream_set_timeout($fp, $timeout);

    // Server banner, e.g. "# aprsc 2.1.10-g...".
    $banner = fgets($fp, 512);
    if ($banner !== false && preg_match('/#\s*(\S+)/', $banner, $m)) {
        $res['server'] = trim($m[1]);
        $res['banner'] = trim($banner);
    }

    $ver    = 'HamPortal 1.0';
    $filter = trim((string)$cfg['aprs_filter']);
    $loginLine = 'user ' . $login . ' pass ' . (int)$pass . ' vers ' . $ver
               . ($filter !== '' ? ' filter ' . $filter : '') . "\r\n";
    @fwrite($fp, $loginLine);

    // Look for "# logresp CALL verified".
    $verified = false; $logresp = '';
    for ($i = 0; $i < 4; $i++) {
        $line = fgets($fp, 1024);
        if ($line === false) { break; }
        $line = trim($line);
        if ($line === '') { continue; }
        if (stripos($line, 'logresp') !== false) {
            $logresp = $line;
            $verified = (stripos($line, 'verified') !== false
                      && stripos($line, 'unverified') === false);
            break;
        }
    }
    $res['logresp'] = $logresp;
    // "# logresp VA3JFL-W verified, server T2ONTARIO" -- keep the server name too
    if (preg_match('/server\s+(\S+)/i', $logresp, $sm)) { $res['server'] = rtrim($sm[1], ','); }
    if (!$verified) {
        $res['error'] = 'login not verified' . ($logresp !== '' ? ' -- ' . $logresp : '');
        fclose($fp);
        portal_log('APRS login FAILED as ' . $login . ' -- ' . $res['error']);
        return $res;
    }

    foreach ($packets as $p) {
        $line = rtrim($p, "\r\n");
        if (@fwrite($fp, $line . "\r\n") !== false) {
            $res['sent']++;
            $res['packets'][] = $line;
            portal_log('TX ' . $line);
        }
    }

    // Give the server a beat to complain about anything malformed.
    stream_set_timeout($fp, 1);
    $chatter = '';
    for ($i = 0; $i < 3; $i++) {
        $l = fgets($fp, 1024);
        if ($l === false) { break; }
        $l = trim($l);
        if ($l !== '' && strpos($l, '#') === 0) { $chatter .= $l . ' '; }
    }

    fclose($fp);
    $res['ok'] = ($res['sent'] > 0);
    if ($chatter !== '') { $res['server_note'] = trim($chatter); }
    return $res;
}

/**
 * Run one beacon cycle: station beacon if due, plus any opted-in operators
 * whose position report is due. Safe to call as often as you like -- it
 * only transmits when the configured intervals have elapsed.
 *
 * $force  bypasses the interval check for the station beacon (admin "Send now").
 */
function aprs_beacon_cycle($force = false)
{
    $cfg   = config_load();
    $st    = beacon_state();
    $now   = time();
    $out   = array(
        'transmitted' => false, 'station' => false, 'users' => array(),
        'skipped' => '', 'result' => null, 'next_in' => 0,
    );

    if (empty($cfg['aprs_enabled'])) {
        $out['skipped'] = 'APRS-IS disabled';
        return $out;
    }

    $packets = array();
    $every   = max(15, (int)$cfg['beacon_every']);
    $due     = $force || (($now - (int)$st['last_beacon']) >= $every);

    if ($due) {
        $packets[] = aprs_station_packet($cfg);
        $out['station'] = true;
    }

    // Opted-in operators.
    $gatedCalls = array();
    if (!empty($cfg['gate_users'])) {
        $userEvery = max(30, (int)$cfg['user_every']);    // floor of 30 s per operator
        $sessions  = sessions_live();
        foreach ($sessions as $tok => $s) {
            if (empty($s['aprs_opt']))                      { continue; }
            if (!isset($s['lat']) || $s['lat'] === null)    { continue; }
            if (!empty($cfg['require_passcode']) && empty($s['verified'])) { continue; }
            $last = isset($s['last_gated']) ? (int)$s['last_gated'] : 0;
            if (!$force && ($now - $last) < $userEvery)     { continue; }

            $p = aprs_user_packet($s, $cfg);
            if ($p === null) { continue; }
            $packets[] = $p;
            $gatedCalls[$tok] = strtoupper($s['call']);
        }
    }

    if (!count($packets)) {
        $out['skipped']  = 'nothing due';
        $out['next_in']  = max(0, $every - ($now - (int)$st['last_beacon']));
        return $out;
    }

    $res = aprs_send($packets, $cfg);
    $out['result'] = $res;

    if ($res['ok']) {
        $out['transmitted'] = true;
        if ($out['station']) {
            $st['last_beacon'] = $now;
            $st['last_packet'] = $packets[0];
        }
        $st['last_tx_at']   = $now;
        $st['last_server']  = $res['server'];
        $st['last_banner']  = $res['banner'];
        $st['last_logresp'] = $res['logresp'];
        $st['last_tx']      = $res['packets'];
        $st['count']       = (int)$st['count'] + $res['sent'];
        $st['last_result'] = 'ok: sent ' . $res['sent']
                           . ($res['server'] !== '' ? ' via ' . $res['server'] : '');
        foreach ($gatedCalls as $tok => $call) {
            session_patch($tok, array('last_gated' => $now));
            $out['users'][] = $call;
        }
    } else {
        $st['errors']     = (int)$st['errors'] + 1;
        $st['last_error'] = $res['error'];
        $st['last_result']= 'error: ' . $res['error'];
        portal_log('BEACON ERROR ' . $res['error']);
    }
    $st['last_try'] = $now;
    beacon_state_save($st);
    $out['next_in'] = max(0, $every - (time() - (int)$st['last_beacon']));
    return $out;
}

/**
 * Connect to APRS-IS and log in, transmitting NOTHING. Proves the server,
 * port and passcode are right before transmit is ever enabled.
 */
function aprs_test_login($cfg = null)
{
    $cfg = $cfg ? $cfg : config_load();
    $res = array('ok' => false, 'server' => '', 'logresp' => '', 'error' => '');

    $login = aprs_login_call($cfg);
    $pass  = trim((string)$cfg['aprs_passcode']);
    if ($pass === '') {
        $res['error'] = 'no passcode entered yet';
        return $res;
    }
    if (!aprs_passcode_valid($login, $pass)) {
        $res['error'] = 'that passcode is not valid for ' . $login;
        return $res;
    }

    $errno = 0; $errstr = '';
    $fp = @stream_socket_client('tcp://' . $cfg['aprs_host'] . ':' . (int)$cfg['aprs_port'],
                                $errno, $errstr, (int)$cfg['aprs_timeout']);
    if (!$fp) {
        $res['error'] = 'could not reach ' . $cfg['aprs_host'] . ':' . (int)$cfg['aprs_port']
                      . ' -- ' . ($errstr !== '' ? $errstr : 'errno ' . $errno);
        return $res;
    }
    stream_set_timeout($fp, (int)$cfg['aprs_timeout']);
    $banner = fgets($fp, 512);
    if ($banner !== false && preg_match('/#\s*(\S+)/', $banner, $m)) {
        $res['server'] = trim($m[1]);
    }
    @fwrite($fp, 'user ' . $login . ' pass ' . (int)$pass . " vers HamPortal 1.0\r\n");
    for ($i = 0; $i < 4; $i++) {
        $line = fgets($fp, 1024);
        if ($line === false) { break; }
        $line = trim($line);
        if ($line !== '' && stripos($line, 'logresp') !== false) {
            $res['logresp'] = $line;
            $res['ok'] = (stripos($line, 'verified') !== false
                       && stripos($line, 'unverified') === false);
            break;
        }
    }
    fclose($fp);
    if (!$res['ok'] && $res['error'] === '') {
        $res['error'] = 'server did not verify the login'
                      . ($res['logresp'] !== '' ? '' : ' (no logresp received)');
    }
    portal_log('APRS login test as ' . $login . ': ' . ($res['ok'] ? 'VERIFIED' : $res['error']));
    return $res;
}

/**
 * Human-readable preview of what will hit the air. Used by the admin UI
 * so Joe can eyeball the packets before enabling transmit.
 */
function aprs_preview($cfg = null)
{
    $cfg = $cfg ? $cfg : config_load();
    $demo = array(
        'call' => 'VE3ABC',
        'lat'  => (float)$cfg['lat'] + 0.03,
        'lon'  => (float)$cfg['lon'] + 0.05,
    );
    return array(
        'login'   => aprs_login_call($cfg),
        'station' => aprs_station_packet($cfg),
        'user'    => aprs_user_packet($demo, $cfg),
    );
}
