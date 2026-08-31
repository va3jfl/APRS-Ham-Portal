<?php
/**
 * lib/store.php -- flat-file JSON store with proper locking.
 *
 * Every write goes through store_mutate(), which holds an exclusive flock
 * for the whole read-modify-write cycle and then renames a temp file into
 * place. That makes concurrent portal hits safe without a database.
 */

require_once __DIR__ . '/config.php';

/** A deny-all .htaccess that is valid on Apache 2.4 with or without mod_access_compat. */
function htaccess_deny()
{
    return "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
         . "<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n";
}

function store_ensure_dirs()
{
    foreach (array(DATA_DIR, UPLOAD_DIR) as $d) {
        if (!is_dir($d)) {
            @mkdir($d, 0770, true);
        }
    }
    // Belt and braces: deny web access to the data directory.
    $ht = DATA_DIR . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, htaccess_deny());
    }
    $idx = DATA_DIR . '/index.html';
    if (!is_file($idx)) {
        @file_put_contents($idx, '');
    }
}

/** Read a JSON file into an array. Returns $default on any problem. */
function store_read($file, $default = array())
{
    if (!is_file($file)) {
        return $default;
    }
    $fh = @fopen($file, 'rb');
    if (!$fh) {
        return $default;
    }
    @flock($fh, LOCK_SH);
    $raw = stream_get_contents($fh);
    @flock($fh, LOCK_UN);
    fclose($fh);
    $data = json_decode((string)$raw, true);
    return is_array($data) ? $data : $default;
}

/** Atomically write an array as JSON. */
function store_write($file, $data)
{
    store_ensure_dirs();
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return false;
    }
    $tmp = $file . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $json) === false) {
        return false;
    }
    @chmod($tmp, 0660);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Atomic read-modify-write.
 *   store_mutate($file, function ($data) { $data[] = 'x'; return $data; });
 * The callback receives the current array and must return the new array
 * (or null to abort the write). Returns the value the callback returned.
 */
function store_mutate($file, $fn, $default = array())
{
    store_ensure_dirs();
    $lockPath = $file . '.lock';
    $lock = @fopen($lockPath, 'c');
    if (!$lock) {
        // Fall back to a non-locked cycle rather than losing the write entirely.
        $data = store_read($file, $default);
        $new  = call_user_func($fn, $data);
        if ($new !== null) { store_write($file, $new); }
        return $new;
    }
    @flock($lock, LOCK_EX);
    $data = store_read($file, $default);
    $new  = call_user_func($fn, $data);
    if ($new !== null) {
        store_write($file, $new);
    }
    @flock($lock, LOCK_UN);
    fclose($lock);
    return $new;
}

/* ------------------------------------------------------------------ */
/* Sessions                                                            */
/* ------------------------------------------------------------------ */

function sessions_all()
{
    return store_read(SESSION_FILE, array());
}

/** Drop sessions past their TTL. Returns the surviving set. */
function sessions_gc($sessions)
{
    $ttl = (int)cfg('session_ttl', 14400);
    $now = time();
    foreach ($sessions as $tok => $s) {
        $last = isset($s['last_seen']) ? (int)$s['last_seen'] : 0;
        if ($now - $last > $ttl) {
            unset($sessions[$tok]);
        }
    }
    return $sessions;
}

/** Live sessions only (GC'd), sorted by callsign. */
function sessions_live()
{
    $s = sessions_gc(sessions_all());
    uasort($s, function ($a, $b) {
        return strcmp((string)$a['call'], (string)$b['call']);
    });
    return $s;
}

function session_get($token)
{
    if (!$token) { return null; }
    $all = sessions_all();
    return isset($all[$token]) ? $all[$token] : null;
}

/** Find the live session for a callsign (most recently seen wins). */
function session_by_call($call)
{
    $call = strtoupper(trim((string)$call));
    $best = null;
    foreach (sessions_live() as $tok => $s) {
        if (strtoupper($s['call']) === $call) {
            if ($best === null || (int)$s['last_seen'] > (int)$best['last_seen']) {
                $s['token'] = $tok;
                $best = $s;
            }
        }
    }
    return $best;
}

function session_put($token, $sess)
{
    store_mutate(SESSION_FILE, function ($all) use ($token, $sess) {
        $all = sessions_gc($all);
        $all[$token] = $sess;
        return $all;
    });
}

function session_patch($token, $fields)
{
    return store_mutate(SESSION_FILE, function ($all) use ($token, $fields) {
        if (!isset($all[$token])) { return null; }
        $all[$token] = array_merge($all[$token], $fields);
        return $all;
    });
}

function session_delete($token)
{
    store_mutate(SESSION_FILE, function ($all) use ($token) {
        unset($all[$token]);
        return $all;
    });
}

/* ------------------------------------------------------------------ */
/* Messages                                                            */
/* ------------------------------------------------------------------ */

function messages_all()
{
    return store_read(MESSAGE_FILE, array());
}

/** Append a message; trims history to the last 2000 entries. */
function message_add($msg)
{
    return store_mutate(MESSAGE_FILE, function ($all) use ($msg) {
        $all[] = $msg;
        if (count($all) > 2000) {
            $all = array_slice($all, -2000);
        }
        return $all;
    });
}

/**
 * Conversation between two callsigns, plus anything addressed to *ALL.
 * $sinceId returns only newer messages so the client can poll cheaply.
 */
function messages_thread($me, $them, $sinceId = 0)
{
    $me   = strtoupper($me);
    $them = strtoupper($them);
    $out  = array();
    foreach (messages_all() as $m) {
        if ((int)$m['id'] <= (int)$sinceId) { continue; }
        $f = strtoupper($m['from']);
        $t = strtoupper($m['to']);
        if ($them === '*ALL') {
            if ($t === '*ALL') { $out[] = $m; }
        } elseif (($f === $me && $t === $them) || ($f === $them && $t === $me)) {
            $out[] = $m;
        }
    }
    return $out;
}

/** Unread counts per peer for one operator. */
function messages_unread($me)
{
    $me = strtoupper($me);
    $counts = array();
    foreach (messages_all() as $m) {
        if (strtoupper($m['to']) !== $me) { continue; }
        if (!empty($m['read'])) { continue; }
        $f = strtoupper($m['from']);
        $counts[$f] = isset($counts[$f]) ? $counts[$f] + 1 : 1;
    }
    return $counts;
}

function messages_mark_read($me, $them)
{
    $me = strtoupper($me); $them = strtoupper($them);
    store_mutate(MESSAGE_FILE, function ($all) use ($me, $them) {
        foreach ($all as $i => $m) {
            if (strtoupper($m['to']) === $me && strtoupper($m['from']) === $them) {
                $all[$i]['read'] = true;
            }
        }
        return $all;
    });
}

function next_message_id()
{
    $all = messages_all();
    $max = 0;
    foreach ($all as $m) {
        if ((int)$m['id'] > $max) { $max = (int)$m['id']; }
    }
    return $max + 1;
}

/* ------------------------------------------------------------------ */
/* Beacon state + log                                                  */
/* ------------------------------------------------------------------ */

function beacon_state()
{
    // Merge over the defaults so a state file written by an older version
    // never leaves a key missing.
    $defaults = array(
        'last_beacon'  => 0,
        'last_result'  => '',
        'last_packet'  => '',
        'count'        => 0,
        'errors'       => 0,
        'last_error'   => '',
        'last_try'     => 0,
        'last_tx_at'   => 0,
        'last_server'  => '',
        'last_banner'  => '',
        'last_logresp' => '',
        'last_tx'      => array(),
    );
    $st = store_read(BEACON_FILE, array());
    return array_merge($defaults, is_array($st) ? $st : array());
}

function beacon_state_save($st)
{
    return store_write(BEACON_FILE, $st);
}

function portal_log($line)
{
    store_ensure_dirs();
    $stamp = gmdate('Y-m-d H:i:s') . 'Z';
    @file_put_contents(LOG_FILE, "[$stamp] $line\n", FILE_APPEND | LOCK_EX);
    // Keep the log from growing without bound.
    if (@filesize(LOG_FILE) > 512 * 1024) {
        $lines = @file(LOG_FILE, FILE_IGNORE_NEW_LINES);
        if (is_array($lines)) {
            @file_put_contents(LOG_FILE, implode("\n", array_slice($lines, -1500)) . "\n", LOCK_EX);
        }
    }
}

function portal_log_tail($n = 60)
{
    if (!is_file(LOG_FILE)) { return array(); }
    $lines = @file(LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) { return array(); }
    return array_slice($lines, -$n);
}
