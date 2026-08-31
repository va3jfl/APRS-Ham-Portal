<?php
/**
 * Private SpeedTest - configuration
 * Everything is a plain file. No database anywhere.
 */

$SPEEDTEST_CONFIG = array(

    // Name shown under "Server" in the UI. Leave empty to use the machine name.
    'server_name'       => '',

    // Save finished tests to a flat JSON file and show the history table.
    'save_results'      => true,

    // Where that flat file lives. Must be writable by Apache. The .php
    // extension is deliberate: the file starts with a one-line PHP guard so
    // that fetching it directly in a browser returns 403 instead of your
    // history, even on servers where .htaccess is ignored.
    'results_file'      => __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'results.json.php',

    // Oldest entries are dropped once the file holds this many tests.
    'max_results'       => 200,

    // Let anyone who can load the page wipe the history with the Clear button.
    'allow_clear'       => true,

    // Reverse-DNS the client IP. Off by default: on Windows this can stall
    // for seconds when the lookup has no answer.
    'reverse_dns'       => false,

    // Defaults for the test engine. All of these are editable from the
    // Settings panel in the browser; these are just the starting values.
    'defaults' => array(
        'pingCount'  => 10,     // number of latency samples
        'dlTime'     => 10,     // download measurement seconds
        'ulTime'     => 10,     // upload measurement seconds
        'dlStreams'  => 6,      // parallel download connections
        'ulStreams'  => 4,      // parallel upload connections
        'dlCkSize'   => 100,    // MiB requested per download connection
        'ulCkSize'   => 4,      // MiB posted per upload request (see README:
                                // must stay under PHP's post_max_size)
        'graceTime'  => 1.5,    // seconds ignored at the start of each phase
                                // while TCP ramps up
        'overhead'   => 1.06,   // multiplier for TCP/IP+HTTP header overhead,
                                // so numbers line up with speedtest.net.
                                // Set to 1 for raw payload throughput.
    ),
);

return $SPEEDTEST_CONFIG;
