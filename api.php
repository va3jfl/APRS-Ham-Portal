<?php
/**
 * api.php -- JSON endpoints for the portal page.
 *
 *   GET  ?a=roster                     live operators + unread counts
 *   GET  ?a=thread&with=CALL&since=N   conversation
 *   POST  a=send                       text message
 *   POST  a=upload                     file to another operator (multipart)
 *   GET  ?a=download&id=N              retrieve a file you sent or received
 *   POST  a=update                     change my position / status / APRS opt-in
 *   GET  ?a=beacon                     kick a beacon cycle (used by kiosk.html)
 */

define('PORTAL_ROOT', __DIR__);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/health.php';

$action = isset($_GET['a']) ? $_GET['a'] : (isset($_POST['a']) ? $_POST['a'] : '');
$cfg    = config_load();
if (!config_is_setup()) { json_out(array('ok' => false, 'error' => 'station not set up yet'), 503); }

/* The beacon endpoint is reachable without a portal login: it is driven by the
   sysop's kiosk tab on the gateway itself. Everything else needs a session. */
if ($action === 'beacon') {
    require __DIR__ . '/beacon.php';
    exit;
}

$me = current_session();
if (!$me) {
    json_out(array('ok' => false, 'error' => 'not signed in', 'redirect' => 'index.php'), 401);
}
touch_session($me['token']);

$isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
if ($isPost && !csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
    json_out(array('ok' => false, 'error' => 'bad csrf token'), 403);
}

switch ($action) {

/* ------------------------------------------------------------------ */
case 'roster':
    $unread = messages_unread($me['call']);
    $now    = time();
    $idle   = (int)$cfg['idle_timeout'];
    $ops    = array();

    foreach (sessions_live() as $tok => $s) {
        $isMe = (strtoupper($s['call']) === strtoupper($me['call']));
        $row = array(
            'call'      => $s['call'],
            'name'      => $s['name'],
            'ip'        => $s['ip'],
            'mac'       => $s['mac'],
            'note'      => $s['note'],
            'equipment' => isset($s['equipment']) ? $s['equipment'] : '',
            'grid'      => $s['grid'],
            'lat'       => $s['lat'],
            'lon'       => $s['lon'],
            'verified'  => !empty($s['verified']),
            'aprs'      => !empty($s['aprs_opt']),
            'self'      => $isMe,
            'since'     => (int)$s['login_at'],
            'seen'      => (int)$s['last_seen'],
            'online'    => (($now - (int)$s['last_seen']) <= $idle),
            'ago'       => human_ago($s['last_seen']),
            'unread'    => isset($unread[strtoupper($s['call'])]) ? (int)$unread[strtoupper($s['call'])] : 0,
        );
        if ($s['lat'] !== null) {
            $row['dist_km'] = round(geo_distance_km($cfg['lat'], $cfg['lon'], $s['lat'], $s['lon']), 1);
            $bg = geo_bearing($cfg['lat'], $cfg['lon'], $s['lat'], $s['lon']);
            $row['bearing'] = (int)round($bg);
            $row['compass'] = geo_compass($bg);
        }
        $ops[] = $row;
    }

    // unread on the open channel
    $allUnread = 0;
    foreach (messages_all() as $m) {
        if (strtoupper($m['to']) === '*ALL'
            && strtoupper($m['from']) !== strtoupper($me['call'])
            && empty($m['seen_by'][strtoupper($me['call'])])) {
            $allUnread++;
        }
    }

    json_out(array(
        'ok'      => true,
        'me'      => $me['call'],
        'ops'     => $ops,
        'count'   => count($ops),
        'all_unread' => $allUnread,
        'station' => array(
            'call' => $cfg['object_name'],
            'lat'  => (float)$cfg['lat'],
            'lon'  => (float)$cfg['lon'],
        ),
        'now'     => $now,
    ));
    break;

/* ------------------------------------------------------------------ */
case 'thread':
    $with  = normalize_target(isset($_GET['with']) ? $_GET['with'] : '');
    $since = isset($_GET['since']) ? (int)$_GET['since'] : 0;

    if ($with === '*ALL') {
        $msgs = messages_thread($me['call'], '*ALL', $since);
        // mark the open channel seen by me
        if (count($msgs)) {
            $call = strtoupper($me['call']);
            store_mutate(MESSAGE_FILE, function ($all) use ($call) {
                foreach ($all as $i => $m) {
                    if (strtoupper($m['to']) === '*ALL') {
                        if (!isset($all[$i]['seen_by']) || !is_array($all[$i]['seen_by'])) {
                            $all[$i]['seen_by'] = array();
                        }
                        $all[$i]['seen_by'][$call] = true;
                    }
                }
                return $all;
            });
        }
    } else {
        $msgs = messages_thread($me['call'], $with, $since);
        messages_mark_read($me['call'], $with);
    }

    $out = array();
    foreach ($msgs as $m) {
        $out[] = array(
            'id'   => (int)$m['id'],
            'from' => $m['from'],
            'to'   => $m['to'],
            'ts'   => (int)$m['ts'],
            'time' => gmdate('H:i', (int)$m['ts']) . 'Z',
            'mine' => (strtoupper($m['from']) === strtoupper($me['call'])),
            'type' => isset($m['type']) ? $m['type'] : 'text',
            'body' => isset($m['body']) ? $m['body'] : '',
            'file' => isset($m['file']) ? array(
                'name' => $m['file']['name'],
                'size' => (int)$m['file']['size'],
                'human'=> human_size($m['file']['size']),
                'url'  => 'api.php?a=download&id=' . (int)$m['id'],
            ) : null,
        );
    }
    json_out(array('ok' => true, 'msgs' => $out, 'with' => $with));
    break;

/* ------------------------------------------------------------------ */
case 'send':
    if (!$isPost) { json_out(array('ok' => false, 'error' => 'POST required'), 405); }
    if (empty($cfg['allow_chat'])) { json_out(array('ok' => false, 'error' => 'messaging is disabled'), 403); }

    $to   = normalize_target(isset($_POST['to']) ? $_POST['to'] : '');
    $body = trim((string)(isset($_POST['body']) ? $_POST['body'] : ''));
    if ($body === '') { json_out(array('ok' => false, 'error' => 'empty message')); }
    if (strlen($body) > 2000) { $body = substr($body, 0, 2000); }

    if ($to !== '*ALL' && !session_by_call($to)) {
        json_out(array('ok' => false, 'error' => $to . ' is not on the air right now'));
    }

    $msg = array(
        'id'   => next_message_id(),
        'from' => $me['call'],
        'to'   => $to,
        'ts'   => time(),
        'type' => 'text',
        'body' => $body,
        'read' => false,
    );
    message_add($msg);
    json_out(array('ok' => true, 'id' => $msg['id']));
    break;

/* ------------------------------------------------------------------ */
case 'upload':
    if (!$isPost) { json_out(array('ok' => false, 'error' => 'POST required'), 405); }
    if (empty($cfg['allow_files'])) { json_out(array('ok' => false, 'error' => 'file transfer is disabled'), 403); }
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $codes = array(
            UPLOAD_ERR_INI_SIZE   => 'file is larger than the server allows (php.ini upload_max_filesize)',
            UPLOAD_ERR_FORM_SIZE  => 'file is too large',
            UPLOAD_ERR_PARTIAL    => 'upload was interrupted',
            UPLOAD_ERR_NO_FILE    => 'no file was chosen',
            UPLOAD_ERR_NO_TMP_DIR => 'server has no temp directory',
            UPLOAD_ERR_CANT_WRITE => 'server could not write the file',
        );
        $e = isset($_FILES['file']['error']) ? $_FILES['file']['error'] : UPLOAD_ERR_NO_FILE;
        json_out(array('ok' => false, 'error' => isset($codes[$e]) ? $codes[$e] : 'upload failed'));
    }

    $to = normalize_target(isset($_POST['to']) ? $_POST['to'] : '');
    if ($to !== '*ALL' && !session_by_call($to)) {
        json_out(array('ok' => false, 'error' => $to . ' is not on the air right now'));
    }

    $max = (int)$cfg['max_upload_mb'] * 1024 * 1024;
    if ($_FILES['file']['size'] > $max) {
        json_out(array('ok' => false, 'error' => 'file is larger than the ' . (int)$cfg['max_upload_mb'] . ' MB limit'));
    }

    store_ensure_dirs();
    $id    = next_message_id();
    $safe  = preg_replace('/[^A-Za-z0-9._\- ]/', '_', basename($_FILES['file']['name']));
    if ($safe === '' ) { $safe = 'file.bin'; }
    if (strlen($safe) > 90) { $safe = substr($safe, 0, 90); }
    $stored = UPLOAD_DIR . '/' . $id . '-' . bin2hex(random_bytes(6)) . '.bin';

    if (!@move_uploaded_file($_FILES['file']['tmp_name'], $stored)) {
        json_out(array('ok' => false, 'error' => 'could not store the file on the gateway'));
    }
    @chmod($stored, 0640);

    $msg = array(
        'id'   => $id,
        'from' => $me['call'],
        'to'   => $to,
        'ts'   => time(),
        'type' => 'file',
        'body' => trim((string)(isset($_POST['body']) ? $_POST['body'] : '')),
        'read' => false,
        'file' => array(
            'name'   => $safe,
            'size'   => (int)filesize($stored),
            'stored' => basename($stored),
            'mime'   => (string)(isset($_FILES['file']['type']) ? $_FILES['file']['type'] : 'application/octet-stream'),
        ),
    );
    message_add($msg);
    portal_log('FILE ' . $me['call'] . ' -> ' . $to . ' : ' . $safe . ' (' . human_size($msg['file']['size']) . ')');
    json_out(array('ok' => true, 'id' => $id, 'name' => $safe, 'size' => $msg['file']['size']));
    break;

/* ------------------------------------------------------------------ */
case 'download':
    $id  = (int)(isset($_GET['id']) ? $_GET['id'] : 0);
    $hit = null;
    foreach (messages_all() as $m) {
        if ((int)$m['id'] === $id && isset($m['file'])) { $hit = $m; break; }
    }
    if (!$hit) { http_response_code(404); exit('not found'); }

    $mine = strtoupper($me['call']);
    $ok   = (strtoupper($hit['to']) === '*ALL')
         || (strtoupper($hit['to']) === $mine)
         || (strtoupper($hit['from']) === $mine);
    if (!$ok) { http_response_code(403); exit('not yours'); }

    // Never trust the stored name: rebuild the path from the basename only.
    $path = UPLOAD_DIR . '/' . basename($hit['file']['stored']);
    if (!is_file($path)) { http_response_code(410); exit('file has been cleared from the gateway'); }

    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $hit['file']['name']) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;

/* ------------------------------------------------------------------ */
case 'update':
    if (!$isPost) { json_out(array('ok' => false, 'error' => 'POST required'), 405); }

    $patch = array();
    if (isset($_POST['note']))      { $patch['note']      = aprs_clean($_POST['note'], 80); }
    if (isset($_POST['equipment'])) { $patch['equipment'] = aprs_clean($_POST['equipment'], 48); }
    if (isset($_POST['name']))      { $patch['name']      = aprs_clean($_POST['name'], 32); }

    if (isset($_POST['lat']) && isset($_POST['lon'])) {
        if (trim($_POST['lat']) === '' && trim($_POST['lon']) === '') {
            $patch['lat'] = null; $patch['lon'] = null; $patch['grid'] = '';
            $patch['aprs_opt'] = false;
        } else {
            $la = parse_coord($_POST['lat'], true);
            $lo = parse_coord($_POST['lon'], false);
            if ($la === null || $lo === null) {
                json_out(array('ok' => false, 'error' => 'Those coordinates did not parse. Try 45.42 / -75.70 or 45°25.20\'N / 075°42.00\'W.'));
            }
            $patch['lat'] = $la; $patch['lon'] = $lo; $patch['grid'] = maidenhead($la, $lo);

            // A station that moved gets reported on the next beacon cycle,
            // not at the end of the standing interval.
            $moved = ($me['lat'] === null
                   || abs($la - (float)$me['lat']) > 0.000001
                   || abs($lo - (float)$me['lon']) > 0.000001);
            if ($moved && !empty($me['aprs_opt'])) {
                $patch['last_gated'] = 0;
            }
        }
    }

    if (isset($_POST['gps_follow'])) {
        $patch['gps_follow'] = !empty($_POST['gps_follow']) && $_POST['gps_follow'] !== '0';
    }

    if (isset($_POST['aprs_opt'])) {
        $want = !empty($_POST['aprs_opt']) && $_POST['aprs_opt'] !== '0';
        $lat  = array_key_exists('lat', $patch) ? $patch['lat'] : $me['lat'];
        if ($want && $lat === null) {
            json_out(array('ok' => false, 'error' => 'Set a position before turning on APRS.'));
        }
        if ($want && !empty($cfg['require_passcode']) && empty($me['verified'])) {
            json_out(array('ok' => false, 'error' => 'This gateway requires a verified APRS passcode before gating you.'));
        }
        $patch['aprs_opt'] = $want;
        if ($want) { $patch['last_gated'] = 0; }   // send promptly on the next cycle
    }
    if (isset($_POST['aprs_comment'])) {
        $patch['aprs_comment'] = aprs_clean($_POST['aprs_comment'], 40);
    }

    // Optional late passcode verification.
    if (isset($_POST['passcode']) && trim($_POST['passcode']) !== '') {
        if (!aprs_passcode_valid($me['call'], $_POST['passcode'])) {
            json_out(array('ok' => false, 'error' => 'That passcode does not match ' . $me['call'] . '.'));
        }
        $patch['verified'] = true;
    }

    if (count($patch)) {
        session_patch($me['token'], $patch);
        portal_log('UPDATE ' . $me['call'] . ' ' . implode(',', array_keys($patch)));
    }
    $fresh = session_get($me['token']);
    json_out(array('ok' => true, 'session' => array(
        'lat' => $fresh['lat'], 'lon' => $fresh['lon'], 'grid' => $fresh['grid'],
        'aprs' => !empty($fresh['aprs_opt']), 'verified' => !empty($fresh['verified']),
        'packet' => !empty($fresh['aprs_opt']) ? aprs_user_packet($fresh, $cfg) : null,
    )));
    break;

/* ------------------------------------------------------------------ */
default:
    json_out(array('ok' => false, 'error' => 'unknown action'), 400);
}
