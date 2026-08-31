<?php
/**
 * Private SpeedTest - the page.
 * Reads backend/config.php and hands the browser its starting values, plus
 * who the client is and what this server calls itself.
 */

$cfg = require __DIR__ . '/backend/config.php';

function st_client_ip() {
    $keys = array('HTTP_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR');
    foreach ($keys as $k) {
        if (!empty($_SERVER[$k])) {
            $parts = explode(',', $_SERVER[$k]);
            $ip = trim($parts[0]);
            if ($ip !== '') { return $ip; }
        }
    }
    return 'unknown';
}

$clientIp = st_client_ip();
if ($clientIp === '::1') { $clientIp = '127.0.0.1 (::1)'; }

$clientHost = '';
if (!empty($cfg['reverse_dns']) && filter_var(preg_replace('/\s.*$/', '', $clientIp), FILTER_VALIDATE_IP)) {
    $h = @gethostbyaddr(preg_replace('/\s.*$/', '', $clientIp));
    if ($h && $h !== $clientIp) { $clientHost = $h; }
}

$serverName = trim((string) $cfg['server_name']);
if ($serverName === '') {
    $serverName = @php_uname('n');
    if (!$serverName) { $serverName = isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : 'Local server'; }
}

$boot = array(
    'defaults'    => $cfg['defaults'],
    'saveResults' => (bool) $cfg['save_results'],
    'allowClear'  => (bool) $cfg['allow_clear'],
    'backend'     => 'backend/',
    'client'      => array('ip' => $clientIp, 'host' => $clientHost),
    'server'      => array(
        'name' => $serverName,
        'soft' => isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '',
        'php'  => PHP_VERSION,
        'postMax' => ini_get('post_max_size'),
    ),
);

$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="dark">
<title>SpeedTest &middot; <?php echo htmlspecialchars($serverName, ENT_QUOTES, 'UTF-8'); ?></title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><circle cx='16' cy='16' r='13' fill='none' stroke='%2322d3ee' stroke-width='3'/><path d='M16 16 L23 10' stroke='%2334d399' stroke-width='3' stroke-linecap='round'/></svg>">
<link rel="stylesheet" href="assets/style.css?v=1">
</head>
<body>

<div class="wrap">

    <div class="topbar">
        <div class="brand">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M3.6 18a10 10 0 1 1 16.8 0" stroke="url(#bg1)" stroke-width="2.1" stroke-linecap="round"/>
                <path d="M12 12.6 16.6 8.4" stroke="#e9edf7" stroke-width="2.1" stroke-linecap="round"/>
                <circle cx="12" cy="12.8" r="1.9" fill="#e9edf7"/>
                <defs><linearGradient id="bg1" x1="3" y1="18" x2="21" y2="6">
                    <stop stop-color="#22d3ee"/><stop offset="1" stop-color="#a78bfa"/>
                </linearGradient></defs>
            </svg>
            <span>SpeedTest</span>
            <span class="pill">Private</span>
        </div>
        <div class="topbar-actions">
            <?php if ($cfg['save_results']): ?>
            <button class="ghost-btn" id="btnHistory" type="button">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.2 2"/></svg>
                <span>History</span>
            </button>
            <?php endif; ?>
            <button class="ghost-btn" id="btnSettings" type="button">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2.2"/><circle cx="8" cy="17" r="2.2"/></svg>
                <span>Settings</span>
            </button>
        </div>
    </div>

    <div class="stage">

        <div class="gauge-wrap">
            <canvas id="gauge"></canvas>
            <button class="go" id="go" type="button">GO</button>
            <div class="readout" id="readout" hidden>
                <div class="phase" id="phaseLabel">
                    <svg id="phaseIcon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v14M6 13l6 6 6-6"/></svg>
                    <span id="phaseText">Download</span>
                </div>
                <div class="value" id="speedVal">0.00</div>
                <div class="unit">Mbps</div>
            </div>
        </div>

        <canvas class="graph" id="graph"></canvas>

        <div class="stats">
            <div class="stat" id="statPing">
                <div class="label">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12h4l3-8 6 16 3-8h4"/></svg>
                    Ping
                </div>
                <div class="num" id="valPing">&ndash;<small>ms</small></div>
            </div>
            <div class="stat" id="statJitter">
                <div class="label">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M2 15c2.5 0 2.5-6 5-6s2.5 6 5 6 2.5-6 5-6 2.5 6 5 6"/></svg>
                    Jitter
                </div>
                <div class="num" id="valJitter">&ndash;<small>ms</small></div>
            </div>
            <div class="stat" id="statDl">
                <div class="label">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v14M6 13l6 6 6-6"/></svg>
                    Download
                </div>
                <div class="num" id="valDl">&ndash;<small>Mbps</small></div>
            </div>
            <div class="stat" id="statUl">
                <div class="label">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20V6M6 11l6-6 6 6"/></svg>
                    Upload
                </div>
                <div class="num" id="valUl">&ndash;<small>Mbps</small></div>
            </div>
        </div>

        <div class="msg" id="msg" hidden></div>

        <div class="actions" id="actions"></div>

        <div class="meta">
            <div>Client <b><?php echo htmlspecialchars($clientIp, ENT_QUOTES, 'UTF-8'); ?><?php
                if ($clientHost !== '') { echo ' &middot; ' . htmlspecialchars($clientHost, ENT_QUOTES, 'UTF-8'); } ?></b></div>
            <div>Server <b><?php echo htmlspecialchars($serverName, ENT_QUOTES, 'UTF-8'); ?></b></div>
            <div>PHP <b><?php echo htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8'); ?></b></div>
        </div>

    </div>
</div>

<div class="scrim" id="scrim"></div>

<!-- settings ---------------------------------------------------------- -->
<aside class="panel" id="panelSettings" aria-hidden="true">
    <header>
        <h2>Settings</h2>
        <button class="icon-btn" data-close type="button" aria-label="Close">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M5 5l14 14M19 5L5 19"/></svg>
        </button>
    </header>
    <div class="body">
        <div class="group-title">Duration</div>
        <div class="field">
            <label for="s_dlTime">Download seconds</label>
            <input type="number" id="s_dlTime" min="3" max="60" step="1">
        </div>
        <div class="field">
            <label for="s_ulTime">Upload seconds</label>
            <input type="number" id="s_ulTime" min="3" max="60" step="1">
        </div>
        <div class="field">
            <label for="s_pingCount">Ping samples</label>
            <input type="number" id="s_pingCount" min="3" max="50" step="1">
        </div>
        <div class="field">
            <label for="s_graceTime">Warm-up seconds
                <span class="hint">Ignored at the start of each phase while TCP ramps up.</span>
            </label>
            <input type="number" id="s_graceTime" min="0" max="10" step="0.5">
        </div>

        <div class="group-title">Connections</div>
        <div class="field">
            <label for="s_dlStreams">Download streams
                <span class="hint">More parallel connections saturate a fast link.</span>
            </label>
            <input type="number" id="s_dlStreams" min="1" max="16" step="1">
        </div>
        <div class="field">
            <label for="s_ulStreams">Upload streams</label>
            <input type="number" id="s_ulStreams" min="1" max="16" step="1">
        </div>

        <div class="group-title">Payload</div>
        <div class="field">
            <label for="s_dlCkSize">Download chunk (MiB)
                <span class="hint">Requested per connection. Aborted when time is up, so bigger is harmless.</span>
            </label>
            <input type="number" id="s_dlCkSize" min="1" max="1024" step="1">
        </div>
        <div class="field">
            <label for="s_ulCkSize">Upload chunk (MiB)
                <span class="hint">Must stay under PHP's post_max_size (currently
                    <b id="postMax">?</b>). Lower this if uploads fail.</span>
            </label>
            <input type="number" id="s_ulCkSize" min="1" max="128" step="1">
        </div>

        <div class="group-title">Reporting</div>
        <div class="field">
            <label for="s_overhead">Overhead compensation
                <span class="hint">Multiplier for TCP/IP and HTTP headers so the figure matches what speedtest.net shows. Use 1 for raw payload throughput.</span>
            </label>
            <input type="number" id="s_overhead" min="1" max="1.3" step="0.01">
        </div>
        <div class="field" id="fieldSave">
            <label for="s_save">Save results to file
                <span class="hint">Appends to backend/data/results.json.php.</span>
            </label>
            <input type="checkbox" id="s_save">
        </div>
    </div>
    <footer>
        <button class="btn" id="btnReset" type="button">Restore defaults</button>
        <button class="btn primary" data-close type="button">Done</button>
    </footer>
</aside>

<!-- history ----------------------------------------------------------- -->
<aside class="panel" id="panelHistory" aria-hidden="true">
    <header>
        <h2>Recent tests</h2>
        <button class="icon-btn" data-close type="button" aria-label="Close">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M5 5l14 14M19 5L5 19"/></svg>
        </button>
    </header>
    <div class="body" id="historyBody">
        <div class="empty">Loading&hellip;</div>
    </div>
    <footer>
        <?php if ($cfg['allow_clear']): ?>
        <button class="btn danger" id="btnClear" type="button">Clear history</button>
        <?php endif; ?>
        <button class="btn primary" data-close type="button">Close</button>
    </footer>
</aside>

<script>window.SPEEDTEST_BOOT = <?php echo json_encode($boot, $jsonFlags); ?>;</script>
<script src="assets/app.js?v=1"></script>
</body>
</html>
