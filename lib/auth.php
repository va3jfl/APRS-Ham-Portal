<?php
/**
 * lib/auth.php -- portal sign-in.
 *
 * IMPORTANT: this is NOT network authentication. Your captive portal
 * already decides who gets on the WiFi. This is a courtesy roster so
 * operators can see who else is on the air. There are no passwords
 * for the local network -- a callsign is the whole login.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/aprs.php';

define('PORTAL_COOKIE', 'hp_op');

/** Return the caller's live session (array with 'token'), or null. */
function current_session()
{
    $tok = isset($_COOKIE[PORTAL_COOKIE]) ? preg_replace('/[^a-f0-9]/', '', $_COOKIE[PORTAL_COOKIE]) : '';
    if ($tok === '') { return null; }
    $s = session_get($tok);
    if (!$s) { return null; }

    $ttl = (int)cfg('session_ttl', 14400);
    if (time() - (int)$s['last_seen'] > $ttl) {
        session_delete($tok);
        return null;
    }
    $s['token'] = $tok;
    return $s;
}

/** Update last_seen (and IP, in case of a DHCP change). */
function touch_session($token)
{
    session_patch($token, array('last_seen' => time(), 'ip' => client_ip()));
}

/** Redirect anyone not signed in back to the welcome page. */
function require_login()
{
    $s = current_session();
    if (!$s) {
        header('Location: index.php');
        exit;
    }
    touch_session($s['token']);
    return $s;
}

/**
 * Create a session for an operator.
 * $in: call, name, lat, lon, passcode, aprs_opt, aprs_comment, note, equipment
 * Returns array(ok, error, token, session).
 */
function login_operator($in)
{
    $cfg  = config_load();
    $call = normalize_call(isset($in['call']) ? $in['call'] : '');

    if ($call === '') {
        return array('ok' => false, 'error' => 'Enter your callsign.');
    }
    if (!is_valid_call($call)) {
        return array('ok' => false, 'error' => 'That does not look like a valid amateur callsign. Example: VE3ABC or VE3ABC-7');
    }

    $lat = isset($in['lat']) && $in['lat'] !== '' ? parse_coord($in['lat'], true)  : null;
    $lon = isset($in['lon']) && $in['lon'] !== '' ? parse_coord($in['lon'], false) : null;
    if (($lat === null) !== ($lon === null)) {
        return array('ok' => false, 'error' => 'Enter both latitude and longitude, or leave both blank.');
    }
    if (!empty($cfg['require_location']) && $lat === null) {
        return array('ok' => false, 'error' => 'Please set your location before entering.');
    }

    // The passcode is optional and is used ONLY to confirm you own the
    // callsign. It is verified locally with the standard algorithm and is
    // never stored and never sent anywhere.
    $passcode = isset($in['passcode']) ? trim((string)$in['passcode']) : '';
    $verified = false;
    if ($passcode !== '') {
        if (!aprs_passcode_valid($call, $passcode)) {
            return array('ok' => false, 'error' => 'That APRS passcode does not match ' . $call . '. Leave it blank to sign in without it.');
        }
        $verified = true;
    }

    $aprsOpt = !empty($in['aprs_opt']) && $lat !== null;
    if ($aprsOpt && !empty($cfg['require_passcode']) && !$verified) {
        return array('ok' => false, 'error' => 'This gateway requires an APRS passcode before it will put you on the APRS map.');
    }

    // One live session per callsign: retire any older one.
    $prev = session_by_call($call);
    if ($prev && isset($prev['token'])) {
        session_delete($prev['token']);
    }

    $now   = time();
    $token = random_token(20);
    $ip    = client_ip();

    $sess = array(
        'call'         => $call,
        'name'         => aprs_clean(isset($in['name']) ? $in['name'] : '', 32),
        'ip'           => $ip,
        'mac'          => client_mac($ip),
        'lat'          => $lat,
        'lon'          => $lon,
        'grid'         => ($lat !== null) ? maidenhead($lat, $lon) : '',
        'verified'     => $verified,
        'aprs_opt'     => $aprsOpt,
        'aprs_comment' => aprs_clean(isset($in['aprs_comment']) ? $in['aprs_comment'] : '', 40),
        'note'         => aprs_clean(isset($in['note']) ? $in['note'] : '', 80),
        'equipment'    => aprs_clean(isset($in['equipment']) ? $in['equipment'] : '', 48),
        'login_at'     => $now,
        'last_seen'    => $now,
        'last_gated'   => 0,
        'ua'           => substr((string)(isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : ''), 0, 160),
    );

    session_put($token, $sess);
    portal_log('LOGIN ' . $call . ' from ' . $ip
        . ($verified ? ' [passcode verified]' : '')
        . ($aprsOpt ? ' [APRS opt-in]' : '')
        . ($lat !== null ? sprintf(' @ %.4f,%.4f', $lat, $lon) : ' [no position]'));

    setcookie(PORTAL_COOKIE, $token, array(
        'expires'  => $now + (int)$cfg['session_ttl'],
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ));
    $_COOKIE[PORTAL_COOKIE] = $token;

    $sess['token'] = $token;
    return array('ok' => true, 'error' => '', 'token' => $token, 'session' => $sess);
}

function logout_operator()
{
    $s = current_session();
    if ($s) {
        portal_log('LOGOUT ' . $s['call']);
        session_delete($s['token']);
    }
    setcookie(PORTAL_COOKIE, '', array('expires' => time() - 3600, 'path' => '/'));
    unset($_COOKIE[PORTAL_COOKIE]);
}

/* ------------------------------------------------------------------ */
/* CSRF                                                                */
/* ------------------------------------------------------------------ */

function csrf_token()
{
    if (!isset($_COOKIE['hp_csrf']) || strlen((string)$_COOKIE['hp_csrf']) < 16) {
        $t = random_token(16);
        setcookie('hp_csrf', $t, array('expires' => 0, 'path' => '/', 'samesite' => 'Lax'));
        $_COOKIE['hp_csrf'] = $t;
        return $t;
    }
    return preg_replace('/[^a-f0-9]/', '', $_COOKIE['hp_csrf']);
}

function csrf_ok($given)
{
    $have = isset($_COOKIE['hp_csrf']) ? $_COOKIE['hp_csrf'] : '';
    return $have !== '' && hash_equals((string)$have, (string)$given);
}

/* ------------------------------------------------------------------ */
/* Admin                                                               */
/* ------------------------------------------------------------------ */

define('ADMIN_COOKIE', 'hp_adm');

function admin_login($password)
{
    $hash = (string)cfg('admin_hash');
    if ($hash === '' || !password_verify((string)$password, $hash)) {
        portal_log('ADMIN login FAILED from ' . client_ip());
        return false;
    }
    // Session marker is an HMAC of the stored hash, so changing the password
    // invalidates every existing admin cookie.
    $tok = hash_hmac('sha256', 'admin', $hash);
    setcookie(ADMIN_COOKIE, $tok, array(
        'expires' => time() + 7200, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
    ));
    $_COOKIE[ADMIN_COOKIE] = $tok;
    portal_log('ADMIN login OK from ' . client_ip());
    return true;
}

function admin_is_authed()
{
    $hash = (string)cfg('admin_hash');
    if ($hash === '') { return false; }
    $want = hash_hmac('sha256', 'admin', $hash);
    $have = isset($_COOKIE[ADMIN_COOKIE]) ? (string)$_COOKIE[ADMIN_COOKIE] : '';
    return $have !== '' && hash_equals($want, $have);
}

function admin_logout()
{
    setcookie(ADMIN_COOKIE, '', array('expires' => time() - 3600, 'path' => '/'));
    unset($_COOKIE[ADMIN_COOKIE]);
}
