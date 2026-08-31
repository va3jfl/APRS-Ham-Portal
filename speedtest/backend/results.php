<?php
/**
 * Flat-file result store. No database - just one JSON array on disk,
 * written under an exclusive lock and trimmed to max_results entries.
 *
 *   GET  results.php            -> { "enabled": bool, "results": [ ... ] }
 *   POST results.php  (JSON)    -> { "ok": true, "saved": {...} }
 *   POST results.php?clear=1    -> { "ok": true, "cleared": true }
 */

// Warnings must never end up inside the JSON body; they still reach the log.
@ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$cfg  = require __DIR__ . '/config.php';
$file = $cfg['results_file'];
$dir  = dirname($file);

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(array('ok' => false, 'error' => $msg));
    exit;
}

// First line of the store file: makes a direct browser hit return 403
// rather than the contents, even without .htaccess support.
define('RESULTS_GUARD', '<?php http_response_code(403); exit; ?>');

function read_results($file) {
    if (!is_file($file)) { return array(); }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') { return array(); }
    if (strncmp($raw, '<?php', 5) === 0) {
        $nl  = strpos($raw, "\n");
        $raw = ($nl === false) ? '' : substr($raw, $nl + 1);
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : array();
}

/** Write the whole array back atomically-ish, under a lock. */
function write_results($file, $data) {
    $fh = @fopen($file, 'c+');
    if (!$fh) { return false; }
    $ok = false;
    if (@flock($fh, LOCK_EX)) {
        @ftruncate($fh, 0);
        @rewind($fh);
        $out = RESULTS_GUARD . "\n" . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $ok  = @fwrite($fh, $out) !== false;
        @fflush($fh);
        @flock($fh, LOCK_UN);
    }
    @fclose($fh);
    return $ok;
}

function num($v, $min, $max) {
    if (!is_numeric($v)) { return null; }
    $v = (float) $v;
    if (!is_finite($v) || $v < $min || $v > $max) { return null; }
    return round($v, 3);
}

if (empty($cfg['save_results'])) {
    echo json_encode(array('enabled' => false, 'results' => array()));
    exit;
}

if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
if (!is_dir($dir) || !is_writable($dir)) {
    fail('Result folder is not writable: ' . $dir, 500);
}

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

/* ---------------------------------------------------------------- read --- */
if ($method === 'GET') {
    $limit = isset($_GET['limit']) ? max(1, min(200, (int) $_GET['limit'])) : 25;
    $all   = read_results($file);
    echo json_encode(array(
        'enabled' => true,
        'total'   => count($all),
        'results' => array_slice(array_reverse($all), 0, $limit),
    ));
    exit;
}

if ($method !== 'POST') { fail('Method not allowed', 405); }

/* --------------------------------------------------------------- clear --- */
if (isset($_GET['clear'])) {
    if (empty($cfg['allow_clear'])) { fail('Clearing is disabled in config.php', 403); }
    write_results($file, array());
    echo json_encode(array('ok' => true, 'cleared' => true));
    exit;
}

/* ---------------------------------------------------------------- save --- */
$body = file_get_contents('php://input');
$in   = json_decode($body, true);
if (!is_array($in)) { fail('Expected a JSON body'); }

$entry = array(
    'ts'      => gmdate('c'),
    'ping'    => num(isset($in['ping'])   ? $in['ping']   : null, 0, 60000),
    'jitter'  => num(isset($in['jitter']) ? $in['jitter'] : null, 0, 60000),
    'dl'      => num(isset($in['dl'])     ? $in['dl']     : null, 0, 1000000),
    'ul'      => num(isset($in['ul'])     ? $in['ul']     : null, 0, 1000000),
    'ip'      => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
    'agent'   => isset($in['agent']) ? substr(preg_replace('/[^\x20-\x7E]/', '', (string) $in['agent']), 0, 60) : '',
);

if ($entry['dl'] === null && $entry['ul'] === null) { fail('Nothing to save'); }

$all   = read_results($file);
$all[] = $entry;

$max = (int) $cfg['max_results'];
if ($max > 0 && count($all) > $max) { $all = array_slice($all, -$max); }

if (!write_results($file, $all)) { fail('Could not write ' . basename($file), 500); }

echo json_encode(array('ok' => true, 'saved' => $entry, 'total' => count($all)));
