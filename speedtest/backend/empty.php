<?php
/**
 * Two jobs:
 *   GET  - a tiny, uncached 200 used as the latency/jitter target.
 *   POST - the upload sink. Reads and throws away the body as fast as it
 *          arrives, then answers with an empty 200.
 */

@ini_set('zlib.output_compression', 'Off');
@ini_set('output_buffering', 'Off');
@ini_set('max_execution_time', '0');
// Never let a PHP notice leak into the response body - it would break the
// Content-Length we promise below. Errors still go to the Apache log.
@ini_set('display_errors', '0');
@set_time_limit(0);

if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
    @apache_setenv('dont-vary', '1');
}

while (ob_get_level() > 0) { @ob_end_clean(); }

// Headers first, so they are already on the wire before we touch the body.
header('Content-Type: text/plain; charset=utf-8');
header('Content-Encoding: identity');
header('Content-Length: 0');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: 0');
header('Connection: keep-alive');
header('Timing-Allow-Origin: *');
http_response_code(200);

// Drain the request body without ever holding it in memory. Content-Type is
// application/octet-stream, so PHP does not parse it into $_POST; this just
// makes sure every byte is pulled off the socket.
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = @fopen('php://input', 'rb');
    if ($in) {
        while (!feof($in)) {
            if (@fread($in, 65536) === false) { break; }
        }
        @fclose($in);
    }
}

exit(0);
