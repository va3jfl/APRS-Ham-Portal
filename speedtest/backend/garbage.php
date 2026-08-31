<?php
/**
 * Download source. Streams incompressible random bytes as fast as the
 * connection will take them, until the client aborts or ckSize is reached.
 */

// --- make absolutely sure nothing buffers or compresses this response ---
@ini_set('zlib.output_compression', 'Off');
@ini_set('output_buffering', 'Off');
@ini_set('implicit_flush', '1');
// A stray notice inside the stream would be counted as payload. Log, don't print.
@ini_set('display_errors', '0');
@ini_set('max_execution_time', '0');
@set_time_limit(0);
@ignore_user_abort(false);

if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
    @apache_setenv('dont-vary', '1');
}

while (ob_get_level() > 0) { @ob_end_clean(); }
@ob_implicit_flush(true);

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="random.dat"');
header('Content-Transfer-Encoding: binary');
header('Content-Encoding: identity');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: 0');
header('Accept-Ranges: none');

// How many MiB to send. Clamped so a stray URL can't pin the CPU forever.
$chunks = isset($_GET['ckSize']) ? (int) $_GET['ckSize'] : 8;
if ($chunks < 1)    { $chunks = 1; }
if ($chunks > 1024) { $chunks = 1024; }

// One MiB of real random data, reused. Incompressible, and only generated once
// per request so the CPU cost stays flat no matter how big ckSize is.
try {
    $block = random_bytes(1048576);
} catch (Exception $e) {
    $block = str_repeat(md5(mt_rand(), true), 65536); // 16 * 65536 = 1 MiB
}

for ($i = 0; $i < $chunks; $i++) {
    echo $block;
    @flush();
    if (connection_aborted()) { break; }
}
