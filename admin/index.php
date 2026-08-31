<?php
/**
 * admin/index.php -- sysop backend.
 *
 * Everything the station needs: exact coordinates (typed or clicked on a map),
 * APRS passcode, symbol, comment, beacon interval and gating rules, plus a
 * live view of who is on the air and what has hit the air.
 */

define('PORTAL_ROOT', dirname(__DIR__));
require_once dirname(__DIR__) . '/lib/auth.php';
require_once dirname(__DIR__) . '/lib/layout.php';
require_once dirname(__DIR__) . '/lib/tools.php';
require_once dirname(__DIR__) . '/lib/tiles.php';
require_once dirname(__DIR__) . '/lib/health.php';

$cfg    = config_load();
$notice = ''; $noticeKind = 'ok'; $preview = null;

/* ---------------- login ---------------- */
if (isset($_GET['logout'])) { admin_logout(); header('Location: index.php'); exit; }

if (!admin_is_authed()) {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['adminpass'])) {
        if (admin_login($_POST['adminpass'])) {
            header('Location: index.php' . (isset($_GET['next']) && $_GET['next'] === 'kiosk' ? '?goto=kiosk' : ''));
            exit;
        }
        $err = 'Wrong password.';
        sleep(1);
    }
    page_head('Admin', array('base' => '../'));
    ?>
    <div class="wrap wrap-narrow" style="max-width:430px">
      <div class="card accent" style="margin-top:44px">
        <div class="card-head"><h2>Sysop login</h2></div>
        <div class="card-body">
          <?php if ($err): ?><div class="notice notice-err"><?= h($err) ?></div><?php endif; ?>
          <form method="post">
            <div class="field">
              <label for="adminpass">Admin password</label>
              <input type="password" id="adminpass" name="adminpass" autofocus required>
              <?php if ($cfg['admin_hash'] === portal_defaults()['admin_hash']): ?>
                <div class="hint" style="color:var(--accent)">
                  <strong><?= h($cfg['admin_hint']) ?></strong> &mdash; change it immediately after logging in.
                </div>
              <?php endif; ?>
            </div>
            <button class="btn btn-primary btn-block" type="submit">Sign in</button>
          </form>
          <p class="small muted center" style="margin:16px 0 0">
            <a href="../index.php">&larr; back to the portal</a>
          </p>
        </div>
      </div>
    </div>
    <?php
    page_foot(array('base' => '../'));
    exit;
}

if (isset($_GET['goto']) && $_GET['goto'] === 'kiosk') {
    header('Location: ../kiosk.php'); exit;
}

/* ---------------- actions ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['do'])) {
    $raw = config_raw();     // modify and save THIS, never the expanded $cfg
    if (!csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $notice = 'Session token expired. Nothing was saved &mdash; try again.'; $noticeKind = 'err';
    } else {
        switch ($_POST['do']) {

        case 'station':
            $lat = parse_coord(isset($_POST['lat']) ? $_POST['lat'] : '', true);
            $lon = parse_coord(isset($_POST['lon']) ? $_POST['lon'] : '', false);
            if ($lat === null || $lon === null) {
                $notice = 'Those coordinates did not parse. Accepted: <span class="mono">45.42</span>, '
                        . '<span class="mono">49 03.60 N</span>, <span class="mono">49&deg;03.60&prime;N</span>.';
                $noticeKind = 'err';
                break;
            }
            $call = normalize_call($_POST['station_call']);
            $obj  = strtoupper(trim((string)$_POST['object_name']));
            if (strpos($obj, '{') === false) { $obj = normalize_call($obj); }
            if ($obj === '') { $obj = '{CALL}-W'; }
            if (!is_valid_call($call)) { $notice = 'Your callsign looks wrong. Example: VE3ABC'; $noticeKind = 'err'; break; }
            $probe = $raw; $probe['station_call'] = $call; $probe['object_name'] = $obj;
            $probeName = config_expand($probe)['object_name'];
            if ($probeName === '' || strlen($probeName) > 9) { $notice = 'Station name must be 1&ndash;9 characters (it reads as "' . h($probeName) . '").'; $noticeKind = 'err'; break; }

            $sym = isset($_POST['symbol_pick']) && $_POST['symbol_pick'] !== 'custom'
                 ? $_POST['symbol_pick']
                 : ((string)$_POST['sym_table'] . (string)$_POST['sym_code']);

            $raw['station_call'] = $call;
            $raw['object_name']  = $obj;
            $raw['station_qth']  = aprs_clean(isset($_POST['station_qth']) ? $_POST['station_qth'] : '', 48);
            $raw['network_band'] = aprs_clean(isset($_POST['network_band']) ? $_POST['network_band'] : $raw['network_band'], 32);
            $raw['lat']          = $lat;
            $raw['lon']          = $lon;
            $raw['sym_table']    = substr($sym, 0, 1);
            $raw['sym_code']     = substr($sym, 1, 1);
            $raw['comment']      = aprs_clean($_POST['comment'], 40);
            $raw['beacon_every'] = max(15, min(3600, (int)$_POST['beacon_every']));
            $raw['beacon_mode']  = (isset($_POST['beacon_mode']) && $_POST['beacon_mode'] === 'object') ? 'object' : 'position';
            $raw['altitude_m']   = (trim((string)$_POST['altitude_m']) === '') ? null : (float)$_POST['altitude_m'];
            config_save($raw);
            $cfg = config_load();
            portal_log('ADMIN saved station settings');
            $notice = 'Station settings saved. New beacon: <span class="mono">'
                    . h(aprs_station_packet($cfg)) . '</span>';
            break;

        case 'aprs':
            $pass = trim((string)$_POST['aprs_passcode']);
            $cfg2 = $raw;
            $cfg2['aprs_passcode']  = $pass;
            $cfg2['aprs_host']      = preg_replace('/[^a-z0-9\.\-]/i', '', (string)$_POST['aprs_host']);
            $cfg2['aprs_port']      = max(1, min(65535, (int)$_POST['aprs_port']));
            $cfg2['aprs_filter']    = aprs_clean($_POST['aprs_filter'], 120);
            $cfg2['aprs_enabled']   = !empty($_POST['aprs_enabled']);
            $cfg2['gate_users']     = !empty($_POST['gate_users']);
            $cfg2['show_wifi_hop']  = !empty($_POST['show_wifi_hop']);
            $cfg2['require_passcode']= !empty($_POST['require_passcode']);
            $cfg2['user_every']     = max(30, min(7200, (int)$_POST['user_every']));
            $cfg2['user_tocall']    = normalize_call($_POST['user_tocall']) ?: 'APRS';
            $cfg2['user_sym_table'] = substr((string)$_POST['user_sym'], 0, 1) ?: '/';
            $cfg2['user_sym_code']  = substr((string)$_POST['user_sym'], 1, 1) ?: '-';
            $cfg2['user_comment']   = aprs_clean($_POST['user_comment'], 40);

            $login = aprs_login_call(config_expand($cfg2));
            if ($cfg2['aprs_enabled'] && $pass === '') {
                $notice = 'Enter your APRS-IS passcode before enabling transmit.'; $noticeKind = 'err'; break;
            }
            if ($pass !== '' && !aprs_passcode_valid($login, $pass)) {
                $notice = 'That passcode is not valid for <span class="mono">' . h($login)
                        . '</span>. Check the callsign, or leave transmit off until you have the right code.';
                $noticeKind = 'err'; break;
            }
            $raw = $cfg2;
            config_save($raw);
            $cfg = config_load();
            portal_log('ADMIN saved APRS settings (enabled=' . ($cfg['aprs_enabled'] ? 'yes' : 'no') . ')');
            $notice = 'APRS settings saved.'
                    . ($cfg['aprs_enabled'] ? ' Transmit is <strong>ON</strong> as <span class="mono">'
                        . h($login) . '</span>.' : ' Transmit is <strong>off</strong>.');
            if ($cfg['aprs_enabled'] && !kiosk_open()) {
                $notice .= ' <strong>Now open the Beacon page and leave it open</strong> &mdash; that page is what sends the beacons.';
                $noticeKind = 'warn';
            }
            break;

        case 'portal':
            $sc = strtoupper(trim((string)$_POST['sysop_call']));
            if (strpos($sc, '{') === false) { $sc = normalize_call($sc); }
            $raw['site_title']      = aprs_clean($_POST['site_title'], 60);
            $raw['site_subtitle']   = aprs_clean($_POST['site_subtitle'], 90);
            $raw['sysop_name']      = aprs_clean($_POST['sysop_name'], 32);
            $raw['sysop_call']      = $sc;
            $raw['network_ssid']    = aprs_clean($_POST['network_ssid'], 32);
            $raw['welcome_note']    = aprs_clean($_POST['welcome_note'], 400);
            $raw['session_ttl']     = max(600, min(86400, (int)$_POST['session_ttl'] * 60));
            $raw['idle_timeout']    = max(60, min(3600, (int)$_POST['idle_timeout']));
            $raw['max_upload_mb']   = max(1, min(500, (int)$_POST['max_upload_mb']));
            $raw['allow_files']     = !empty($_POST['allow_files']);
            $raw['allow_chat']      = !empty($_POST['allow_chat']);
            $raw['require_location']= !empty($_POST['require_location']);
            config_save($raw);
            $cfg = config_load();
            portal_log('ADMIN saved portal settings');
            $notice = 'Portal settings saved.';
            break;

        case 'tiles':
            $prov = (string)$_POST['tile_provider'];
            if (!array_key_exists($prov, tile_providers())) { $prov = 'osm'; }
            $raw['tile_enabled']     = !empty($_POST['tile_enabled']);
            $raw['tile_provider']    = $prov;
            $raw['tile_url']         = trim((string)$_POST['tile_url']);
            $raw['tile_attribution'] = aprs_clean($_POST['tile_attribution'], 120);
            $raw['tile_max_zoom']    = max(6, min(19, (int)$_POST['tile_max_zoom']));
            $raw['tile_radius_km']   = max(0, min(2000, (int)$_POST['tile_radius_km']));
            $raw['tile_cache_days']  = max(0, min(3650, (int)$_POST['tile_cache_days']));
            config_save($raw);
            $cfg = config_load();
            portal_log('ADMIN saved map settings (provider=' . $prov . ')');

            // Prove it works rather than making Joe go and look.
            $t = tile_provider();
            if ($cfg['tile_enabled'] && $t['url'] !== '') {
                list($tx, $ty) = tile_xy((float)$cfg['lat'], (float)$cfg['lon'], 12);
                $probe = tile_get(12, $tx, $ty);
                if ($probe['ok']) {
                    $notice = 'Map settings saved. Test tile fetched from <strong>'
                            . h($t['name']) . '</strong> (' . h(human_size(strlen($probe['body'])))
                            . ', ' . h($probe['source']) . ').';
                } else {
                    $notice = 'Settings saved, but the test fetch failed: <span class="mono">'
                            . h(isset($probe['error']) ? $probe['error'] : 'unknown')
                            . '</span>. Check that this gateway can reach the internet.';
                    $noticeKind = 'err';
                }
            } else {
                $notice = 'Map settings saved. Tile fetching is off &mdash; maps fall back to the drawn grid.';
            }
            break;

        case 'purgetiles':
            $n = tile_cache_purge(isset($_POST['prov']) && $_POST['prov'] !== '' ? $_POST['prov'] : null);
            $notice = 'Removed ' . (int)$n . ' cached tile(s).';
            break;

        case 'tools':
            $rows = isset($_POST['t']) && is_array($_POST['t']) ? $_POST['t'] : array();
            $out  = array();
            $seen = array();
            $builtin = array();
            foreach ((array)portal_defaults()['tools'] as $d) { $builtin[$d['id']] = true; }
            $removed = array_map('strval', (array)(isset($raw['tools_removed']) ? $raw['tools_removed'] : array()));
            foreach ($rows as $r) {
                if (!is_array($r)) { continue; }
                if (!empty($r['delete'])) {
                    $rid = preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)(isset($r['id']) ? $r['id'] : '')));
                    if (isset($builtin[$rid]) && !in_array($rid, $removed, true)) { $removed[] = $rid; }
                    continue;
                }
                $name = aprs_clean(isset($r['name']) ? $r['name'] : '', 48);
                $url  = trim((string)(isset($r['url']) ? $r['url'] : ''));
                if ($name === '' || $url === '') { continue; }

                // Reject dangerous schemes BEFORE any normalisation -- otherwise
                // prepending a slash turns javascript:x into /javascript:x and
                // sails past the check. Strip whitespace and control characters
                // first so java\tscript: cannot slip through either.
                $probe = strtolower(preg_replace('/[\s\x00-\x1f]/', '', $url));
                if (preg_match('#^(javascript|data|vbscript|file|blob):#', $probe)) { continue; }
                // Anything else is either an http(s) URL or a path on this server.
                if (!preg_match('#^(/|https?://)#i', $url)) { $url = '/' . ltrim($url, '/'); }

                $id = preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)(isset($r['id']) ? $r['id'] : '')));
                if ($id === '' || isset($seen[$id])) {
                    $base = substr(preg_replace('/[^a-z0-9]/', '', strtolower($name)), 0, 18);
                    if ($base === '') { $base = 'tool'; }
                    $id = $base; $n = 2;
                    while (isset($seen[$id])) { $id = $base . $n; $n++; }
                }
                $seen[$id] = true;

                $icon = isset($r['icon']) ? (string)$r['icon'] : 'link';
                if (!in_array($icon, tool_icon_names(), true)) { $icon = 'link'; }

                $out[] = array(
                    'id'           => $id,
                    'name'         => $name,
                    'url'          => $url,
                    'icon'         => $icon,
                    'blurb'        => aprs_clean(isset($r['blurb']) ? $r['blurb'] : '', 260),
                    'badge'        => aprs_clean(isset($r['badge']) ? $r['badge'] : '', 20),
                    'enabled'      => !empty($r['enabled']),
                    'newtab'       => !empty($r['newtab']),
                    'members_only' => !empty($r['members_only']),
                    'pass_station' => !empty($r['pass_station']),
                    'featured'     => !empty($r['featured']),
                );
            }
            $raw['tools'] = $out;
            $raw['tools_removed'] = array_values($removed);
            config_save($raw);
            $cfg = config_load();
            portal_log('ADMIN saved tools (' . count($out) . ' configured)');
            $notice = count($out) . ' tool' . (count($out) === 1 ? '' : 's') . ' saved.';
            break;

        case 'tools_restore':
            $rid = preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$_POST['id']));
            $raw['tools_removed'] = array_values(array_diff(
                array_map('strval', (array)(isset($raw['tools_removed']) ? $raw['tools_removed'] : array())), array($rid)));
            config_save($raw);
            $cfg = config_load();
            $notice = 'Built-in tool restored. It is listed below with its default settings.';
            break;

        case 'password':
            $new = (string)$_POST['newpass'];
            if (strlen($new) < 6) {
                $notice = 'Pick a password of at least 6 characters.'; $noticeKind = 'err'; break;
            }
            if ($new !== (string)$_POST['newpass2']) {
                $notice = 'The two passwords do not match.'; $noticeKind = 'err'; break;
            }
            $raw['admin_hash'] = password_hash($new, PASSWORD_DEFAULT);
            $raw['admin_hint'] = '';
            config_save($raw);
            admin_logout();
            portal_log('ADMIN password changed');
            header('Location: index.php?changed=1'); exit;

        case 'testlogin':
            $t = aprs_test_login($cfg);
            if ($t['ok']) {
                $notice = 'Connected and <strong>verified</strong>'
                        . ($t['server'] !== '' ? ' by <span class="mono">' . h($t['server']) . '</span>' : '')
                        . '. Server said: <span class="mono">' . h($t['logresp']) . '</span>. '
                        . 'Nothing was transmitted &mdash; you are clear to enable transmit.';
            } else {
                $notice = 'Connection test failed: ' . h($t['error'])
                        . ($t['logresp'] !== '' ? ' <span class="mono">' . h($t['logresp']) . '</span>' : '');
                $noticeKind = 'err';
            }
            break;

        case 'testbeacon':
            $out = aprs_beacon_cycle(true);
            if (!empty($out['transmitted'])) {
                $notice = 'Sent. ' . (int)$out['result']['sent'] . ' packet(s) accepted'
                        . ($out['result']['server'] ? ' by <span class="mono">' . h($out['result']['server']) . '</span>' : '')
                        . '. Check <span class="mono">aprs.fi/' . h($cfg['object_name']) . '</span> in a minute.';
            } elseif (!empty($out['skipped'])) {
                $notice = 'Nothing sent: ' . h($out['skipped']) . '.'; $noticeKind = 'warn';
            } else {
                $notice = 'Failed: ' . h(isset($out['result']['error']) ? $out['result']['error'] : 'unknown error');
                $noticeKind = 'err';
            }
            break;

        case 'kick':
            $tok = (string)$_POST['token'];
            $s = session_get($tok);
            if ($s) { portal_log('ADMIN removed ' . $s['call']); session_delete($tok); }
            $notice = 'Operator removed from the roster.';
            break;

        case 'clearlog':
            @unlink(LOG_FILE);
            $notice = 'Log cleared.';
            break;

        case 'clearfiles':
            $n = 0;
            foreach ((array)glob(UPLOAD_DIR . '/*.bin') as $f) { if (@unlink($f)) { $n++; } }
            store_write(MESSAGE_FILE, array());
            $notice = 'Cleared ' . $n . ' stored file(s) and the message history.';
            break;

        case 'newkey':
            $raw['beacon_key'] = random_token(12);
            config_save($raw);
            $cfg = config_load();
            $notice = 'New beacon key generated &mdash; re-open the Beacon page and update its bookmark.';
            $noticeKind = 'warn';
            break;
        }
    }
    $cfg = config_load();
}

if (isset($_GET['changed'])) { $notice = 'Admin password changed. Sign in again.'; }

$csrf    = csrf_token();
$rawc    = config_raw();                 // templates, for the form inputs
$setup   = config_is_setup();
$preview = aprs_preview($cfg);
$bstate  = beacon_state();
$live    = sessions_live();
$tileUrl = tile_client_url('../');
$defaults = portal_defaults();

$symbols = array(
  '\\8' => '802.11 / WiFi node   \\8   (recommended for this station)',
  '\\#' => 'Digipeater (alt)      \\#',
  '/#'  => 'Digipeater            /#',
  '/&'  => 'HF Gateway / iGate    /&',
  '\\&' => 'iGate (alternate)     \\&',
  '/-'  => 'House / QTH           /-',
  '\\-' => 'House, HF             \\-',
  '/y'  => 'Yagi at QTH           /y',
  '/r'  => 'Repeater              /r',
  '/I'  => 'TCP/IP node           /I',
  '/n'  => 'Node / network        /n',
  '\\n' => 'Node (alternate)      \\n',
  '/T'  => 'SSTV / TV             /T',
  '/w'  => 'Water / weather stn   /w',
);
$curSym = $cfg['sym_table'] . $cfg['sym_code'];

/** Hint line under a templated field showing what it expands to right now. */
function reads_as($rawVal, $expanded)
{
    if (strpos((string)$rawVal, '{') === false) { return ''; }
    return '<div class="hint">Currently reads: <strong>' . h($expanded) . '</strong></div>';
}
page_head('Admin', array('base' => '../'));
?>
<div class="wrap">
  <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:18px">
    <h1 style="margin:0">Sysop console</h1>
    <div style="flex:1"></div>
    <a class="btn btn-sm" href="../portal.php">Portal</a>
    <a class="btn btn-sm" href="../kiosk.php" target="_blank" rel="noopener">Beacon page</a>
    <a class="btn btn-sm" href="?logout=1">Sign out</a>
  </div>

  <?php if ($notice): ?>
    <div class="notice notice-<?= h($noticeKind) ?>"><?= $notice ?></div>
  <?php endif; ?>

  <?php if (!$setup): ?>
    <div class="card accent">
      <div class="card-head"><h2>Welcome &mdash; set up your station</h2></div>
      <div class="card-body">
        <p>Enter <strong>your callsign</strong> and <strong>where the station is</strong> below, then save.
           Everything else &mdash; the station name on the air, the beacon comment, the page titles, the SSID
           shown to operators &mdash; is derived from the callsign automatically and can be changed later.
           The portal stays closed to operators until this is done.</p>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($cfg['admin_hash'] === $defaults['admin_hash']): ?>
    <div class="notice notice-err">
      <strong>This console is still on the default password.</strong>
      Anyone who reaches this page can transmit as your station. Change it in
      <a href="#pw" onclick="document.querySelector('[data-tab=security]').click()">Security</a> now.
    </div>
  <?php endif; ?>

  <?php
    $health  = beacon_health();
    $login   = aprs_login_call($cfg);
    $passOk  = trim((string)$cfg['aprs_passcode']) !== '' && aprs_passcode_valid($login, $cfg['aprs_passcode']);
    $passSet = trim((string)$cfg['aprs_passcode']) !== '';
    $lampCls = array('on' => 'on', 'error' => 'error', 'stalled' => 'stalled', 'off' => 'off');
  ?>
  <?php if ($setup): ?>
  <!-- ======== IS IT ON? ======== -->
  <div class="card health health-<?= h($lampCls[$health['state']]) ?>">
    <div class="card-head"><h2>Is <?= h($cfg['object_name']) ?> on the air?</h2>
      <div class="spacer"></div>
      <span class="small muted">live &middot; updates every 4 s</span>
    </div>
    <div class="card-body">
      <div class="lamp-row">
        <span class="lamp lamp-<?= h($health['state']) ?>" id="lamp"></span>
        <div style="flex:1;min-width:0">
          <div class="lamp-label" id="lampLabel"><?= h($health['label']) ?></div>
          <div class="lamp-detail" id="lampDetail"><?= h($health['detail']) ?></div>
        </div>
        <div class="lamp-counts">
          <div><b id="cPackets"><?= (int)$bstate['count'] ?></b><span>packets</span></div>
          <div><b id="cErrors"><?= (int)$bstate['errors'] ?></b><span>errors</span></div>
          <div><b id="cOps"><?= count($live) ?></b><span>on air</span></div>
          <div><b id="cGated">&ndash;</b><span>gated</span></div>
        </div>
      </div>
      <div class="notice notice-warn" id="lampNext" style="margin:14px 0 0;<?= $health['next'] === '' ? 'display:none' : '' ?>">
        <strong>Next step:</strong> <span id="lampNextText"><?= h($health['next']) ?></span>
      </div>

      <!-- live feed: what the server is doing, updated every 4 s -->
      <div class="feed" style="margin-top:16px">
        <div class="feed-head">
          <span class="feed-title">APRS-IS LINK</span>
          <span id="linkLine" class="mono">
            <?php if ((int)$bstate['last_tx_at']): ?>
              last session <?= h(human_ago($bstate['last_tx_at'])) ?> &rarr;
              <?= h($bstate['last_server'] !== '' ? $bstate['last_server'] : $cfg['aprs_host']) ?>
              &middot; <?= h($bstate['last_logresp'] !== '' ? $bstate['last_logresp'] : 'no server reply recorded') ?>
            <?php else: ?>
              no session yet &middot; will log in to <?= h($cfg['aprs_host']) ?>:<?= (int)$cfg['aprs_port'] ?> as <?= h($login) ?>
            <?php endif; ?>
          </span>
          <span class="feed-title">BEACON PAGE</span>
          <span id="pageLine" class="mono"><?= $health['page_open'] ? 'open &middot; last check-in ' . (int)$health['page_age'] . ' s ago' : 'not open anywhere' ?></span>
        </div>
        <div class="console" id="feed"><?php
          $tail = portal_log_tail(50);
          if (!$tail) { echo '<div class="sys">nothing logged yet</div>'; }
          foreach ($tail as $line) {
              $cls = 'sys';
              if (strpos($line, '] TX ') !== false) { $cls = 'tx'; }
              elseif (stripos($line, 'ERROR') !== false || stripos($line, 'FAILED') !== false) { $cls = 'err'; }
              elseif (strpos($line, ' LOGIN ') !== false || strpos($line, ' LOGOUT ') !== false || strpos($line, ' UPDATE ') !== false) { $cls = 'op'; }
              echo '<div class="' . $cls . '">' . h($line) . '</div>';
          }
        ?></div>
        <div class="feed-foot small muted">
          Live. Green lines are packets accepted by APRS-IS, red are failures, blue are operators signing in and moving.
          <span id="feedClock" style="float:right"></span>
        </div>
      </div>

      <h3 style="margin-top:22px">Setup, in order</h3>
      <ol class="setup">
        <li class="ok">
          <div><strong>Station position and beacon text</strong>
            <span class="setup-val"><?= format_dm($cfg['lat'], true) ?> <?= format_dm($cfg['lon'], false) ?>
              &middot; grid <?= h(maidenhead($cfg['lat'], $cfg['lon'])) ?> &middot; comment
              &ldquo;<?= h($cfg['comment']) ?>&rdquo;</span></div>
          <a class="btn btn-sm" href="#station" data-goto="station">Station &amp; position</a>
        </li>
        <li class="<?= $passOk ? 'ok' : 'todo' ?>">
          <div><strong>APRS-IS passcode for <?= h($login) ?></strong>
            <span class="setup-val"><?= $passOk ? 'valid' : ($passSet ? 'ENTERED BUT WRONG for ' . h($login) : 'not entered') ?></span></div>
          <a class="btn btn-sm" href="#aprs" data-goto="aprs">APRS gateway</a>
        </li>
        <li class="<?= $cfg['aprs_enabled'] ? 'ok' : 'todo' ?>">
          <div><strong>Transmit enabled</strong>
            <span class="setup-val"><?= $cfg['aprs_enabled'] ? 'on' : 'off' ?></span></div>
          <a class="btn btn-sm" href="#aprs" data-goto="aprs">APRS gateway</a>
        </li>
        <li class="<?= ($health['page_open'] || ($health['age'] !== null && $health['age'] < 2 * (int)$cfg['beacon_every'])) ? 'ok' : 'todo' ?>">
          <div><strong>The Beacon page is open somewhere</strong>
            <span class="setup-val">
              <?php if ($health['page_open']): ?>
                open &mdash; it checked in <?= (int)$health['page_age'] ?> s ago. Leave it open; it is what sends
                the beacons every <?= (int)$cfg['beacon_every'] ?> s.
              <?php else: ?>
                not open. Open it on this PC (or any device on the network) and leave it open. Bookmark it;
                on Windows, put a shortcut to it in the Startup folder and it comes back after a reboot.
              <?php endif; ?>
            </span></div>
          <a class="btn btn-sm <?= $health['page_open'] ? '' : 'btn-primary' ?>" href="../kiosk.php" target="_blank" rel="noopener">Open the Beacon page</a>
        </li>
        <li class="<?= $health['state'] === 'on' && $health['age'] !== null ? 'ok' : 'todo' ?>">
          <div><strong>Seen on APRS-IS</strong>
            <span class="setup-val">
              <span id="seenVal"><?php if ((int)$bstate['last_beacon']): ?>
                last beacon <?= h(human_ago($bstate['last_beacon'])) ?>, <?= (int)$bstate['count'] ?> packets sent,
                <?= (int)$bstate['errors'] ?> errors
              <?php else: ?>
                nothing sent yet
              <?php endif; ?></span>
              &middot; <a href="https://aprs.fi/?call=<?= h(rawurlencode($cfg['object_name'])) ?>" target="_blank" rel="noopener">check aprs.fi</a>
            </span></div>
          <a class="btn btn-sm" href="../kiosk.php" target="_blank" rel="noopener">Beacon page</a>
        </li>
      </ol>

      <details class="howto">
        <summary>How the beaconing works</summary>
        <p><strong><?= h($cfg['object_name']) ?> logs in to APRS-IS as itself</strong>, with the passcode
           for <?= h($login) ?>, and sends its position every <?= (int)$cfg['beacon_every'] ?> seconds
           with the comment above. Operators who opt in at the portal are sent through it too, with
           <span class="mono"><?= h(normalize_call($cfg['object_name'])) ?>*</span> in their path so the
           900&nbsp;MHz hop shows on the map.</p>
        <p><strong>The Beacon page</strong> is what sends them. While it is open in a browser it asks this
           server to run the beacon cycle every 15 seconds; the server does the APRS-IS connection. Open it,
           bookmark it, leave it open &mdash; on the gateway PC, a spare laptop, or a phone on the network.
           Close it and the beacons stop; open it again and they resume.</p>
        <p><strong>The lamp above</strong> is the truth: green means a beacon went out within the last two
           intervals. Anything else tells you what is wrong and where to fix it.</p>
      </details>
    </div>
  </div>
  <?php endif; ?>

  <div class="card">
    <div class="tabs" id="tabs" <?= $setup ? '' : 'style="display:none"' ?>>
      <button class="on" data-tab="station">Station &amp; position</button>
      <button data-tab="aprs">APRS gateway</button>
      <button data-tab="portal">Portal</button>
      <button data-tab="tools">Tools</button>
      <button data-tab="ops">Operators</button>
      <button data-tab="log">Log</button>
      <button data-tab="security">Security</button>
      <button data-tab="help">Help</button>
    </div>

    <!-- =================== STATION =================== -->
    <div class="tabpane on" data-pane="station">
      <div class="card-body">
        <p class="tab-intro">Who and where the station is, and exactly what its beacon says.</p>
        <form method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="do" value="station">

        <div class="row">
          <div class="field">
            <label for="station_call">Your callsign</label>
            <input type="text" id="station_call" name="station_call" class="mono"
                   value="<?= h($rawc['station_call']) ?>" maxlength="9" required placeholder="VA3JFL">
            <div class="hint">Your licensed call, without an SSID. Everything below can follow it automatically.</div>
          </div>
          <div class="field">
            <label for="object_name">Station name on the air</label>
            <input type="text" id="object_name" name="object_name" class="mono"
                   value="<?= h($rawc['object_name']) ?>" maxlength="12">
            <div class="hint">Max 9 characters once expanded. What appears on aprs.fi and in operators' paths.</div>
            <?= reads_as($rawc['object_name'], $cfg['object_name']) ?>
          </div>
        </div>
        <div class="row">
          <div class="field">
            <label for="station_qth">Town / location</label>
            <input type="text" id="station_qth" name="station_qth" maxlength="48"
                   value="<?= h($rawc['station_qth']) ?>" placeholder="Cochrane, Ontario">
            <div class="hint">Free text. Shown in the page subtitle and footer as <span class="mono">{QTH}</span>.</div>
          </div>
          <div class="field">
            <label for="network_band">Band label</label>
            <input type="text" id="network_band" name="network_band" maxlength="32"
                   value="<?= h($rawc['network_band']) ?>">
            <div class="hint">Shown in the header and diagrams. The part in brackets is dropped where
              <span class="mono">{BAND}</span> is used, e.g. &ldquo;900 MHz&rdquo;.</div>
          </div>
        </div>
        <div class="notice notice-info">
          <strong>Placeholders.</strong> Any text field here may contain
          <span class="mono">{CALL}</span> (your callsign), <span class="mono">{STATION}</span> (the station
          name), <span class="mono">{BAND}</span> or <span class="mono">{QTH}</span>. They are replaced live,
          so changing the callsign updates everything that still uses them. Overtype a field with plain
          text and it stays exactly as typed.
        </div>

        <div class="field">
          <label>Beacon style</label>
          <label class="check">
            <input type="radio" name="beacon_mode" value="position" <?= $cfg['beacon_mode'] === 'position' ? 'checked' : '' ?>>
            <span><strong><?= h($cfg['object_name']) ?> is the station.</strong> It logs in to APRS-IS as
              <span class="mono"><?= h($cfg['object_name']) ?></span> and beacons its own position.
              <span class="muted small">Recommended. Same passcode as <?= h(call_base($cfg['station_call'])) ?>.</span></span>
          </label>
          <label class="check">
            <input type="radio" name="beacon_mode" value="object" <?= $cfg['beacon_mode'] !== 'position' ? 'checked' : '' ?>>
            <span><strong><?= h($cfg['object_name']) ?> is an object sent by <?= h($cfg['station_call']) ?>.</strong>
              Logs in as <span class="mono"><?= h($cfg['station_call']) ?></span> and emits
              <span class="mono"><?= h($cfg['object_name']) ?></span> as an APRS object &mdash; the Direwolf
              <span class="mono">PBEACON objname=</span> style.
              <span class="muted small">Only if you specifically want that.</span></span>
          </label>
        </div>

        <hr>
        <h3>Exact coordinates</h3>
        <p class="small muted">Click the map to place the station, or type the coordinates. Both are kept in sync.</p>

        <div class="mapbox">
          <canvas id="admMap"></canvas>
          <div class="map-tools">
            <button type="button" id="aZoomIn">+</button>
            <button type="button" id="aZoomOut">&minus;</button>
            <button type="button" id="aSave" title="Save this map as a PNG image"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/></svg></button>
          </div>
          <div class="map-hud" id="admHud"></div>
        </div>

        <div class="row" style="margin-top:14px">
          <div class="field">
            <label for="lat">Latitude</label>
            <input type="text" id="lat" name="lat" class="mono" required
                   value="<?= $rawc['lat'] === null || $rawc['lat'] === '' ? '' : h(sprintf('%.6f', (float)$rawc['lat'])) ?>">
          </div>
          <div class="field">
            <label for="lon">Longitude</label>
            <input type="text" id="lon" name="lon" class="mono" required
                   value="<?= $rawc['lon'] === null || $rawc['lon'] === '' ? '' : h(sprintf('%.6f', (float)$rawc['lon'])) ?>">
          </div>
          <div class="field">
            <label for="altitude_m">Altitude (m, optional)</label>
            <input type="text" id="altitude_m" name="altitude_m" class="mono"
                   value="<?= h($cfg['altitude_m'] === null ? '' : $cfg['altitude_m']) ?>" placeholder="272">
          </div>
        </div>
        <p class="small muted" id="admReadout"></p>

        <hr>
        <div class="row">
          <div class="field">
            <label for="symbol_pick">Map symbol</label>
            <select id="symbol_pick" name="symbol_pick">
              <?php foreach ($symbols as $k => $label): ?>
                <option value="<?= h($k) ?>" <?= $curSym === $k ? 'selected' : '' ?>><?= h($label) ?></option>
              <?php endforeach; ?>
              <option value="custom" <?= !isset($symbols[$curSym]) ? 'selected' : '' ?>>Custom…</option>
            </select>
            <div class="hint">First character is the table (<span class="mono">/</span> primary,
              <span class="mono">\</span> alternate), second is the symbol.</div>
          </div>
          <div class="field" style="flex:0 0 105px">
            <label for="sym_table">Table</label>
            <input type="text" id="sym_table" name="sym_table" class="mono" maxlength="1"
                   value="<?= h($cfg['sym_table']) ?>">
          </div>
          <div class="field" style="flex:0 0 105px">
            <label for="sym_code">Symbol</label>
            <input type="text" id="sym_code" name="sym_code" class="mono" maxlength="1"
                   value="<?= h($cfg['sym_code']) ?>">
          </div>
        </div>

        <div class="row">
          <div class="field">
            <label for="comment">Beacon comment</label>
            <input type="text" id="comment" name="comment" maxlength="40"
                   value="<?= h($rawc['comment']) ?>">
            <div class="hint">Up to 40 characters once expanded.</div>
            <?= reads_as($rawc['comment'], $cfg['comment']) ?>
          </div>
          <div class="field" style="flex:0 0 190px">
            <label for="beacon_every">Beacon every (seconds)</label>
            <input type="number" id="beacon_every" name="beacon_every" min="15" max="3600"
                   value="<?= (int)$cfg['beacon_every'] ?>">
            <div class="hint">60 is polite for a fixed station.</div>
          </div>
        </div>

        <div class="notice notice-info" style="margin-bottom:16px">
          <strong>This will go on the air:</strong>
          <div class="pkt" style="margin-top:8px"><?= h($preview['station']) ?></div>
        </div>

        <button class="btn btn-primary" type="submit">Save station settings</button>
        </form>

        <hr>
        <h3>Map tiles</h3>
        <p class="small">
          Operators on the captive portal have no route to the internet, but this gateway does.
          With tile fetching on, the gateway pulls map tiles once, caches them to disk and serves
          them locally &mdash; so every map in the portal shows real terrain and roads while the
          clients stay entirely offline. Each tile is only ever fetched from upstream once.
        </p>

        <form method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="do" value="tiles">

        <label class="check">
          <input type="checkbox" name="tile_enabled" value="1" <?= $cfg['tile_enabled'] ? 'checked' : '' ?>>
          <span><strong>Fetch and cache map tiles on the gateway.</strong>
            <span class="muted small">Off means every map falls back to the drawn coordinate grid.</span></span>
        </label>

        <div class="field" style="margin-top:14px">
          <label for="tile_provider">Tile provider</label>
          <select id="tile_provider" name="tile_provider">
            <?php foreach (tile_providers() as $k => $tp): ?>
              <option value="<?= h($k) ?>" <?= $cfg['tile_provider'] === $k ? 'selected' : '' ?>>
                <?= h($tp['name']) ?><?= $k === 'topo' ? '  (recommended)' : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
          <div class="hint" id="provNote"></div>
        </div>

        <div class="row" id="customRow" style="display:<?= $cfg['tile_provider'] === 'custom' ? 'flex' : 'none' ?>">
          <div class="field" style="flex:2 1 280px">
            <label for="tile_url">Custom URL template</label>
            <input type="text" id="tile_url" name="tile_url" class="mono"
                   value="<?= h($cfg['tile_url']) ?>" placeholder="https://example.com/{z}/{x}/{y}.png?key=...">
          </div>
          <div class="field">
            <label for="tile_attribution">Attribution</label>
            <input type="text" id="tile_attribution" name="tile_attribution"
                   value="<?= h($cfg['tile_attribution']) ?>">
          </div>
        </div>

        <div class="row">
          <div class="field" style="flex:0 0 165px">
            <label for="tile_max_zoom">Maximum zoom</label>
            <input type="number" id="tile_max_zoom" name="tile_max_zoom" min="6" max="19"
                   value="<?= (int)$cfg['tile_max_zoom'] ?>">
            <div class="hint">16 is plenty for path work.</div>
          </div>
          <div class="field" style="flex:0 0 175px">
            <label for="tile_radius_km">Coverage radius (km)</label>
            <input type="number" id="tile_radius_km" name="tile_radius_km" min="0" max="2000"
                   value="<?= (int)$cfg['tile_radius_km'] ?>">
            <div class="hint">Tiles outside this are refused, so nobody can use your gateway as a
              world-wide tile proxy. 0 removes the limit.</div>
          </div>
          <div class="field" style="flex:0 0 175px">
            <label for="tile_cache_days">Re-fetch after (days)</label>
            <input type="number" id="tile_cache_days" name="tile_cache_days" min="0" max="3650"
                   value="<?= (int)$cfg['tile_cache_days'] ?>">
            <div class="hint">0 keeps tiles forever.</div>
          </div>
        </div>

        <button class="btn btn-primary" type="submit">Save map settings and fetch a test tile</button>
        </form>

        <?php $ts = tile_cache_stats(); ?>
        <div class="op-facts" style="border:1px solid var(--rule);border-radius:5px;overflow:hidden;margin:18px 0">
          <div class="fact"><dt>Cached tiles</dt><dd><?= (int)$ts['count'] ?></dd></div>
          <div class="fact"><dt>Disk used</dt><dd><?= h($ts['human']) ?></dd></div>
          <div class="fact"><dt>Active provider</dt><dd><?= h(tile_provider()['name']) ?></dd></div>
          <div class="fact"><dt>Served at</dt><dd>/tiles.php</dd></div>
        </div>

        <form method="post" onsubmit="return confirm('Delete every cached tile? They will be re-fetched as operators pan the map.')">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="do" value="purgetiles">
          <button class="btn btn-sm" type="submit">Clear the tile cache</button>
        </form>

        <div class="notice notice-info" style="margin-top:16px">
          <strong>Be a good neighbour.</strong>
          These are free services run on donated infrastructure. The coverage radius and the
          on-disk cache mean a busy night on your network costs the provider a few hundred tiles
          once, and nothing thereafter. Leave the radius tight, and read
          <span class="mono">operations.osmfoundation.org/policies/tiles/</span> before you widen it.
        </div>
      </div>
    </div>

    <!-- =================== APRS =================== -->
    <div class="tabpane" data-pane="aprs">
      <div class="card-body">
        <p class="tab-intro">The APRS-IS login for this station, and how signed-in operators are put on the map through it.</p>
        <form method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="do" value="aprs">

        <div class="field">
          <label for="aprs_passcode">APRS-IS passcode for <span class="mono"><?= h(aprs_login_call($cfg)) ?></span></label>
          <input type="text" id="aprs_passcode" name="aprs_passcode" class="mono" inputmode="numeric"
                 maxlength="5" style="max-width:190px" value="<?= h($cfg['aprs_passcode']) ?>">
          <div class="hint" id="pcHint">
            The passcode derives from the base callsign, so <span class="mono"><?= h(call_base($cfg['station_call'])) ?></span>
            and <span class="mono"><?= h($cfg['object_name']) ?></span> share one.
            Stored in <span class="mono">data/config.json</span> because the gateway needs it to log in &mdash;
            keep that directory unreadable from the web.
          </div>
        </div>

        <label class="check">
          <input type="checkbox" name="aprs_enabled" value="1" <?= $cfg['aprs_enabled'] ? 'checked' : '' ?>>
          <span><strong>Enable APRS-IS transmit.</strong>
            <span class="muted small">Master switch. With this off nothing ever reaches the network.</span></span>
        </label>

        <div class="row" style="margin-top:14px">
          <div class="field">
            <label for="aprs_host">APRS-IS server</label>
            <input type="text" id="aprs_host" name="aprs_host" class="mono" value="<?= h($cfg['aprs_host']) ?>">
            <div class="hint"><span class="mono">rotate.aprs2.net</span> picks a healthy tier-2 server for you.
              <span class="mono">noam.aprs2.net</span> pins it to North America.</div>
          </div>
          <div class="field" style="flex:0 0 130px">
            <label for="aprs_port">Port</label>
            <input type="number" id="aprs_port" name="aprs_port" value="<?= (int)$cfg['aprs_port'] ?>">
          </div>
          <div class="field" style="flex:0 0 170px">
            <label for="aprs_filter">Server filter</label>
            <input type="text" id="aprs_filter" name="aprs_filter" class="mono" value="<?= h($cfg['aprs_filter']) ?>">
            <div class="hint">Only matters for receive.</div>
          </div>
        </div>

        <hr>
        <h3>Gating logged-in operators</h3>
        <p class="small">
          When an operator opts in at the portal, this station puts their position on APRS the way an
          RF iGate does. The path carries <span class="mono"><?= h(normalize_call($cfg['object_name'])) ?>*</span>
          as the hop that heard them, so the WiFi link shows on the map instead of a bare internet position.
        </p>

        <label class="check">
          <input type="checkbox" name="gate_users" value="1" <?= $cfg['gate_users'] ? 'checked' : '' ?>>
          <span><strong>Gate opted-in operators to APRS.</strong></span>
        </label>
        <label class="check">
          <input type="checkbox" name="show_wifi_hop" value="1" <?= $cfg['show_wifi_hop'] ? 'checked' : '' ?>>
          <span><strong>Show the WiFi hop in the path.</strong>
            <span class="muted small">Inserts <span class="mono"><?= h(normalize_call($cfg['object_name'])) ?>*</span>
            as a used digipeater. This is the feature that draws the link on the map. Turn it off for a
            plain <span class="mono">TCPIP*</span> path.</span></span>
        </label>
        <label class="check">
          <input type="checkbox" name="require_passcode" value="1" <?= $cfg['require_passcode'] ? 'checked' : '' ?>>
          <span><strong>Require an APRS passcode before gating anyone.</strong>
            <span class="muted small">Stricter: only operators who proved callsign ownership get on the map.
            They can still sign in and use the network without one.</span></span>
        </label>

        <div class="row" style="margin-top:14px">
          <div class="field" style="flex:0 0 190px">
            <label for="user_every">Per-operator interval (s)</label>
            <input type="number" id="user_every" name="user_every" min="30" max="7200"
                   value="<?= (int)$cfg['user_every'] ?>">
            <div class="hint">Seconds between reports per operator (minimum 30). A position
              change is reported on the next cycle regardless, so a mobile station tracks.</div>
          </div>
          <div class="field" style="flex:0 0 130px">
            <label for="user_sym">Their symbol</label>
            <input type="text" id="user_sym" name="user_sym" class="mono" maxlength="2"
                   value="<?= h($cfg['user_sym_table'] . $cfg['user_sym_code']) ?>">
            <div class="hint"><span class="mono">/-</span> house, <span class="mono">/&gt;</span> car.</div>
          </div>
          <div class="field" style="flex:0 0 130px">
            <label for="user_tocall">Destination</label>
            <input type="text" id="user_tocall" name="user_tocall" class="mono" maxlength="6"
                   value="<?= h($cfg['user_tocall']) ?>">
            <div class="hint">Leave as <span class="mono">APRS</span>.</div>
          </div>
          <div class="field">
            <label for="user_comment">Default comment for gated operators</label>
            <input type="text" id="user_comment" name="user_comment" maxlength="40"
                   value="<?= h($rawc['user_comment']) ?>">
            <?= reads_as($rawc['user_comment'], $cfg['user_comment']) ?>
          </div>
        </div>

        <div class="notice notice-info">
          <strong>Example gated packet</strong> (a demo operator 5&nbsp;km from you):
          <div class="pkt" style="margin-top:8px"><?= h($preview['user']) ?></div>
          <p class="small" style="margin:9px 0 0">
            <span class="mono"><?= h(normalize_call($cfg['object_name'])) ?>*</span> = heard via this station
            (the <span class="mono">*</span> marks the hop as used).
            <span class="mono">qAR,<?= h($preview['login']) ?></span> = gated onto APRS-IS by this station.
          </p>
        </div>

        <button class="btn btn-primary" type="submit">Save APRS settings</button>
        </form>

        <hr>
        <h3>Prove it works</h3>
        <div style="display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap">
          <form method="post" style="margin:0">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="do" value="testlogin">
            <button class="btn" type="submit">1&nbsp;&middot;&nbsp;Test the connection</button>
          </form>
          <form method="post" style="margin:0">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="do" value="testbeacon">
            <button class="btn" type="submit" <?= $cfg['aprs_enabled'] ? '' : 'disabled' ?>>
              2&nbsp;&middot;&nbsp;Send a beacon right now
            </button>
          </form>
        </div>
        <p class="small muted" style="margin-top:10px">
          The connection test logs in to <span class="mono"><?= h($cfg['aprs_host']) ?></span> with your
          passcode and reports the server's verdict <strong>without transmitting anything</strong> &mdash;
          run it before enabling transmit. The beacon test transmits once; give
          <span class="mono">aprs.fi/?call=<?= h(rawurlencode($cfg['object_name'])) ?></span> a minute
          and your station should appear with the comment
          &ldquo;<?= h($cfg['comment']) ?>&rdquo;.
        </p>
        <?php if ($bstate['last_result']): ?>
          <p class="small muted" style="margin-top:10px">Last result: <span class="mono"><?= h($bstate['last_result']) ?></span></p>
        <?php endif; ?>
      </div>
    </div>

    <!-- =================== PORTAL =================== -->
    <div class="tabpane" data-pane="portal">
      <div class="card-body">
        <p class="tab-intro">The words and behaviour of the pages operators see.</p>
        <form method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="do" value="portal">

        <div class="row">
          <div class="field"><label for="site_title">Site title</label>
            <input type="text" id="site_title" name="site_title" value="<?= h($rawc['site_title']) ?>">
            <div class="hint">Page titles and the footer.</div>
            <?= reads_as($rawc['site_title'], $cfg['site_title']) ?></div>
          <div class="field"><label for="site_subtitle">Subtitle</label>
            <input type="text" id="site_subtitle" name="site_subtitle" value="<?= h($rawc['site_subtitle']) ?>">
            <div class="hint">The line under the callsign in the black header bar.</div>
            <?= reads_as($rawc['site_subtitle'], $cfg['site_subtitle']) ?></div>
        </div>
        <div class="row">
          <div class="field"><label for="sysop_call">Sysop callsign</label>
            <input type="text" id="sysop_call" name="sysop_call" class="mono" value="<?= h($rawc['sysop_call']) ?>">
            <div class="hint">Named in the footer and the operating-rules note as the licensee.</div>
            <?= reads_as($rawc['sysop_call'], $cfg['sysop_call']) ?></div>
          <div class="field"><label for="sysop_name">Sysop name</label>
            <input type="text" id="sysop_name" name="sysop_name" value="<?= h($rawc['sysop_name']) ?>">
            <div class="hint">Optional, shown beside your callsign.</div></div>
        </div>
        <div class="row">
          <div class="field"><label for="network_ssid">SSID</label>
            <input type="text" id="network_ssid" name="network_ssid" class="mono" value="<?= h($rawc['network_ssid']) ?>">
            <div class="hint">Shown on the welcome page so operators can confirm they joined the right network. Blank hides it.</div>
            <?= reads_as($rawc['network_ssid'], $cfg['network_ssid']) ?></div>
        </div>
        <div class="notice notice-info">
          <strong>Placeholders</strong> <span class="mono">{CALL}</span>, <span class="mono">{STATION}</span>,
          <span class="mono">{BAND}</span> and <span class="mono">{QTH}</span> work in every text field here
          and follow the Station &amp; position tab automatically.
        </div>
        <div class="field">
          <label for="welcome_note">Welcome text</label>
          <textarea id="welcome_note" name="welcome_note" rows="3" maxlength="400"><?= h($cfg['welcome_note']) ?></textarea>
        </div>

        <hr>
        <div class="row">
          <div class="field" style="flex:0 0 175px"><label for="session_ttl">Session length (minutes)</label>
            <input type="number" id="session_ttl" name="session_ttl" min="10" max="1440"
                   value="<?= (int)round(((int)$cfg['session_ttl']) / 60) ?>"></div>
          <div class="field" style="flex:0 0 175px"><label for="idle_timeout">Idle after (seconds)</label>
            <input type="number" id="idle_timeout" name="idle_timeout" min="60" max="3600"
                   value="<?= (int)$cfg['idle_timeout'] ?>">
            <div class="hint">Roster dot turns amber.</div></div>
          <div class="field" style="flex:0 0 175px"><label for="max_upload_mb">Max file size (MB)</label>
            <input type="number" id="max_upload_mb" name="max_upload_mb" min="1" max="500"
                   value="<?= (int)$cfg['max_upload_mb'] ?>">
            <div class="hint">Also bounded by PHP's <span class="mono">upload_max_filesize</span>.</div></div>
        </div>

        <label class="check"><input type="checkbox" name="allow_chat" value="1" <?= $cfg['allow_chat'] ? 'checked' : '' ?>>
          <span><strong>Allow messaging between operators.</strong></span></label>
        <label class="check"><input type="checkbox" name="allow_files" value="1" <?= $cfg['allow_files'] ? 'checked' : '' ?>>
          <span><strong>Allow file transfer through the portal.</strong>
            <span class="muted small">Peer-to-peer transfer between operators is unaffected either way.</span></span></label>
        <label class="check"><input type="checkbox" name="require_location" value="1" <?= $cfg['require_location'] ? 'checked' : '' ?>>
          <span><strong>Require a position before an operator can enter.</strong>
            <span class="muted small">Off by default &mdash; some operators would rather not say.</span></span></label>

        <button class="btn btn-primary" type="submit" style="margin-top:8px">Save portal settings</button>
        </form>
      </div>
    </div>

    <!-- =================== TOOLS =================== -->
    <div class="tabpane" data-pane="tools">
      <div class="card-body">
        <p class="tab-intro">Other services on this box, shown as launch cards on the portal.</p>
        <h3>Local services offered to operators</h3>
        <p class="small">
          Anything else you host on this box. Each one becomes a launch card on the portal.
          Leave a row's name blank to ignore it; tick <strong>Remove</strong> to delete an
          existing one. URLs starting with <span class="mono">/</span> are paths on this
          server &mdash; that is what you want for something living beside this portal.
        </p>

        <form method="post">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="do" value="tools">

        <?php
          $rows = tools_all();
          for ($i = 0; $i < 2; $i++) { $rows[] = tool_normalize(array()); }
          foreach ($rows as $i => $t):
            $blank = ($t['name'] === '');
        ?>
          <div class="toolrow <?= $blank ? 'blank' : '' ?>">
            <div class="toolrow-head">
              <span class="tool-ic" style="width:32px;height:32px;border-radius:6px"><?= tool_icon($t['icon'], 17) ?></span>
              <strong style="flex:1"><?= $blank ? 'Add a tool' : h($t['name']) ?></strong>
              <?php if (!$blank): ?>
                <span class="n"><?= h($t['id']) ?></span>
                <label class="check" style="margin:0">
                  <input type="checkbox" name="t[<?= $i ?>][delete]" value="1">
                  <span style="font-size:.8rem">Remove</span>
                </label>
              <?php endif; ?>
            </div>

            <input type="hidden" name="t[<?= $i ?>][id]" value="<?= h($t['id']) ?>">
            <div class="row">
              <div class="field" style="flex:2 1 200px">
                <label>Name</label>
                <input type="text" name="t[<?= $i ?>][name]" maxlength="48"
                       value="<?= h($t['name']) ?>" placeholder="Weather camera">
              </div>
              <div class="field" style="flex:2 1 200px">
                <label>URL or path</label>
                <input type="text" name="t[<?= $i ?>][url]" class="mono" maxlength="200"
                       value="<?= h($t['url']) ?>" placeholder="/webcam/">
              </div>
              <div class="field" style="flex:0 0 150px">
                <label>Icon</label>
                <select name="t[<?= $i ?>][icon]">
                  <?php foreach (tool_icon_names() as $ic): ?>
                    <option value="<?= h($ic) ?>" <?= $t['icon'] === $ic ? 'selected' : '' ?>><?= h($ic) ?></option>
                  <?php endforeach; ?>
                </select>
            <div class="hint">Must contain <span class="mono">{z}</span>, <span class="mono">{x}</span> and <span class="mono">{y}</span>.</div>
              </div>
              <div class="field" style="flex:0 0 150px">
                <label>Badge</label>
                <input type="text" name="t[<?= $i ?>][badge]" maxlength="20"
                       value="<?= h($t['badge']) ?>" placeholder="Local">
              </div>
            </div>
            <div class="field" style="margin-bottom:6px">
              <label>Description</label>
              <textarea name="t[<?= $i ?>][blurb]" rows="2" maxlength="260"
                        placeholder="One or two sentences shown on the card."><?= h($t['blurb']) ?></textarea>
            </div>
            <div class="toolflags">
              <label class="check"><input type="checkbox" name="t[<?= $i ?>][enabled]" value="1" <?= $t['enabled'] ? 'checked' : '' ?>><span>Enabled</span></label>
              <label class="check"><input type="checkbox" name="t[<?= $i ?>][newtab]" value="1" <?= $t['newtab'] ? 'checked' : '' ?>><span>Open in a new tab</span></label>
              <label class="check"><input type="checkbox" name="t[<?= $i ?>][members_only]" value="1" <?= $t['members_only'] ? 'checked' : '' ?>><span>Signed-in operators only</span></label>
              <label class="check"><input type="checkbox" name="t[<?= $i ?>][featured]" value="1" <?= $t['featured'] ? 'checked' : '' ?>><span>Also show on the Station tab</span></label>
              <label class="check"><input type="checkbox" name="t[<?= $i ?>][pass_station]" value="1" <?= $t['pass_station'] ? 'checked' : '' ?>><span>Hand over callsign &amp; position</span></label>
            </div>
          </div>
        <?php endforeach; ?>

        <button class="btn btn-primary" type="submit">Save tools</button>
        </form>

        <?php $gone = tools_removed_builtins(); if (count($gone)): ?>
          <p class="small muted" style="margin-top:14px">Built-in entries you removed:
            <?php foreach ($gone as $g): ?>
              <form method="post" style="display:inline;margin:0 6px 0 0">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="do" value="tools_restore">
                <input type="hidden" name="id" value="<?= h($g['id']) ?>">
                <button class="btn btn-sm" type="submit">Restore <?= h($g['name']) ?></button>
              </form>
            <?php endforeach; ?>
          </p>
        <?php endif; ?>

        <hr>
        <h3>Handing over the operator's station details</h3>
        <p class="small">
          With <strong>Hand over callsign &amp; position</strong> ticked, the launch link carries
          the signed-in operator's details as query parameters, so the target app can fill in its
          own settings instead of asking a second time:
        </p>
        <div class="pkt" style="border-left-color:var(--blue);color:#bcd7ea">/hamradiostudio/?call=VE3ABC&amp;name=Dave&amp;grid=EN99mc&amp;lat=49.090000&amp;lon=-80.970000&amp;gw=<?= h(normalize_call($cfg['object_name'])) ?>&amp;src=hamportal</div>
        <p class="small muted" style="margin-top:10px">
          Ham Radio Studio keeps callsign, grid, latitude and longitude in its Station panel &mdash;
          these are exactly those four fields. <span class="mono">README.md</span> has a short
          snippet you can paste into the Studio to read them on load.
          Only tick this for apps you host yourself: it puts the operator's position in a URL,
          which ends up in browser history and any log the target keeps.
        </p>
      </div>
    </div>

    <!-- =================== OPERATORS =================== -->
    <div class="tabpane" data-pane="ops">
      <div class="card-body">
        <p class="tab-intro">Who is signed in right now, and the files and messages stored on the gateway.</p>
        <h3>On the air now (<?= count($live) ?>)</h3>
        <?php if (!count($live)): ?>
          <p class="muted">Nobody signed in.</p>
        <?php else: ?>
        <div style="border:1px solid var(--rule);border-radius:5px;overflow:auto">
        <table class="tbl">
          <thead><tr>
            <th>Call</th><th>Name</th><th>IP</th><th>MAC</th><th>Position</th>
            <th>APRS</th><th>Seen</th><th></th>
          </tr></thead>
          <tbody>
          <?php foreach ($live as $tok => $s): ?>
            <tr>
              <td><span class="plate"><?= h($s['call']) ?></span>
                  <?= !empty($s['verified']) ? '<span class="tag tag-vfd">vfd</span>' : '' ?></td>
              <td><?= h($s['name']) ?: '<span class="muted">—</span>' ?></td>
              <td class="mono"><?= h($s['ip']) ?></td>
              <td class="mono small"><?= h($s['mac']) ?: '<span class="muted">—</span>' ?></td>
              <td class="mono small">
                <?php if ($s['lat'] !== null): ?>
                  <?= h($s['grid']) ?><br>
                  <span class="muted"><?= sprintf('%.4f, %.4f', $s['lat'], $s['lon']) ?></span>
                <?php else: ?><span class="muted">—</span><?php endif; ?>
              </td>
              <td><?= !empty($s['aprs_opt'])
                    ? '<span class="tag tag-aprs">on</span>' . ((int)$s['last_gated']
                        ? '<br><span class="small muted">' . h(human_ago($s['last_gated'])) . '</span>' : '')
                    : '<span class="muted">—</span>' ?></td>
              <td class="small"><?= h(human_ago($s['last_seen'])) ?></td>
              <td>
                <form method="post" style="margin:0">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                  <input type="hidden" name="do" value="kick">
                  <input type="hidden" name="token" value="<?= h($tok) ?>">
                  <button class="btn btn-sm" type="submit">Remove</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php endif; ?>

        <hr>
        <h3>Stored data</h3>
        <?php
          $files = (array)glob(UPLOAD_DIR . '/*.bin');
          $bytes = 0; foreach ($files as $f) { $bytes += (int)@filesize($f); }
        ?>
        <p class="small">
          <?= count($files) ?> transferred file(s) using <?= h(human_size($bytes)) ?>,
          <?= count(messages_all()) ?> message(s) in history.
        </p>
        <form method="post" onsubmit="return confirm('Delete all transferred files and the message history?')">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="do" value="clearfiles">
          <button class="btn btn-sm" type="submit">Clear files and messages</button>
        </form>
      </div>
    </div>

    <!-- =================== LOG =================== -->
    <div class="tabpane" data-pane="log">
      <div class="card-body">
        <p class="tab-intro">Every login, transmission and error, newest last.</p>
        <h3>Recent activity</h3>
        <div class="pkt" style="max-height:420px;overflow:auto;border-left-color:var(--rule-2);color:#cfc4b2"><?php
          $tail = portal_log_tail(120);
          echo $tail ? h(implode("\n", $tail)) : 'Nothing logged yet.';
        ?></div>
        <form method="post" style="margin-top:14px">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="do" value="clearlog">
          <button class="btn btn-sm" type="submit">Clear log</button>
        </form>
      </div>
    </div>

    <!-- =================== SECURITY =================== -->
    <div class="tabpane" data-pane="security">
      <div class="card-body">
        <p class="tab-intro">Admin password, the beacon key the kiosk uses, and where the data lives.</p>
        <h3 id="pw">Admin password</h3>
        <form method="post" style="max-width:390px">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="do" value="password">
          <div class="field"><label for="newpass">New password</label>
            <input type="password" id="newpass" name="newpass" required minlength="6">
            <div class="hint">At least 6 characters. This protects transmitting as your station &mdash; make it a real one.</div></div>
          <div class="field"><label for="newpass2">Repeat it</label>
            <input type="password" id="newpass2" name="newpass2" required minlength="6">
            <div class="hint">Typed again to catch a slip.</div></div>
          <button class="btn btn-primary" type="submit">Change password</button>
          <p class="hint">You will be signed out and every existing admin session ends.</p>
        </form>

        <hr>
        <h3>Beacon key</h3>
        <p class="small">
          The Beacon page presents this key so nobody else can trigger your beacon. It is embedded in
          the Beacon page URL, which is why that URL keeps working after your admin login expires.
        </p>
        <div class="pkt" style="border-left-color:var(--blue);color:#bcd7ea;user-select:all"><?= h($cfg['beacon_key']) ?></div>
        <form method="post" style="margin-top:12px"
              onsubmit="return confirm('Generate a new key? The old kiosk bookmark will stop working.')">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="do" value="newkey">
          <button class="btn btn-sm" type="submit">Generate a new key</button>
        </form>

        <hr>
        <h3>Where things live</h3>
        <dl class="kv" style="max-width:560px">
          <dt>Config</dt><dd>data/config.json</dd>
          <dt>Sessions</dt><dd>data/sessions.json</dd>
          <dt>Messages</dt><dd>data/messages.json</dd>
          <dt>Files</dt><dd>data/uploads/</dd>
          <dt>Log</dt><dd>data/aprs.log</dd>
        </dl>
        <div class="notice notice-warn" style="margin-top:14px">
          <strong>Your APRS passcode sits in data/config.json.</strong>
          The shipped <span class="mono">.htaccess</span> blocks web access to that directory on Apache.
          On nginx or lighttpd add your own deny rule, or move the <span class="mono">data/</span>
          directory outside the webroot and point <span class="mono">DATA_DIR</span> in
          <span class="mono">lib/config.php</span> at the new location.
        </div>
      </div>
    </div>

    <!-- =================== HELP =================== -->
    <div class="tabpane" data-pane="help">
      <div class="card-body help">
        <p class="tab-intro">The operating manual for this console. Everything here is also in <span class="mono">README.md</span>.</p>

        <h3>What this station does</h3>
        <p><span class="plate station"><?= h($cfg['object_name']) ?></span> is an APRS iGate for your 900&nbsp;MHz
           WiFi network. Every <?= (int)$cfg['beacon_every'] ?> seconds it sends its own position and the comment
           &ldquo;<?= h($cfg['comment']) ?>&rdquo; to the worldwide APRS-IS network, so it appears on aprs.fi and
           every APRS map. Operators who sign in at the portal and opt in are sent through it too, with
           <span class="mono"><?= h(normalize_call($cfg['object_name'])) ?>*</span> in their path &mdash; the map
           then shows the operator, the hop to your station, and out to the internet: the actual link.</p>

        <h3>Turning it on &mdash; the five steps</h3>
        <ol class="steps">
          <li><strong>Station &amp; position tab.</strong> Confirm the callsign, the station name
              (<?= h($cfg['object_name']) ?>), click the map or type the coordinates, check the comment.
              The blue box shows the exact packet that will be sent.</li>
          <li><strong>APRS gateway tab: passcode.</strong> Enter the APRS-IS passcode for
              <?= h(aprs_login_call($cfg)) ?>. It is the same number as for <?= h(call_base($cfg['station_call'])) ?>
              because passcodes derive from the base callsign. The field turns green when it is right.</li>
          <li><strong>Same tab: Test the connection.</strong> Logs in to the server with your passcode and shows
              its reply &mdash; nothing is transmitted. If it says <em>verified</em>, tick
              <strong>Enable APRS-IS transmit</strong> and save.</li>
          <li><strong>Open the Beacon page and leave it open.</strong> That page is what sends the beacons,
              every <?= (int)$cfg['beacon_every'] ?> seconds, for as long as it stays open.</li>
          <li><strong>Watch the lamp turn green</strong>, then look yourself up on aprs.fi. Done.</li>
        </ol>

        <h3>Walking away</h3>
        <p>Leave the Beacon page open on a PC that stays on &mdash; the gateway PC is the natural choice.
           It keeps the screen awake where the browser allows it. Bookmark its URL (it carries a key so
           it works without logging in). On Windows, put a shortcut to that URL in the Startup folder
           (<span class="mono">Win+R</span>, <span class="mono">shell:startup</span>) and the page comes
           back by itself after a reboot.</p>
        <p>To check on it from anywhere on the network: open this console and read the lamp. From outside,
           aprs.fi shows the last time <?= h($cfg['object_name']) ?> was heard.</p>

        <h3>Reading the lamp</h3>
        <table class="tbl" style="max-width:820px;margin-bottom:18px">
          <thead><tr><th>Lamp</th><th>Means</th><th>Do</th></tr></thead>
          <tbody>
            <tr><td><span class="lamp lamp-on" style="width:12px;height:12px"></span> <strong>On the air</strong></td>
                <td>A beacon went out within the last two intervals.</td><td>Nothing.</td></tr>
            <tr><td><span class="lamp lamp-stalled" style="width:12px;height:12px"></span> <strong>Stalled</strong></td>
                <td>Transmit is enabled and the passcode is fine, but no Beacon page is open.</td>
                <td>Open the Beacon page and leave it open.</td></tr>
            <tr><td><span class="lamp lamp-error" style="width:12px;height:12px"></span> <strong>Failing</strong></td>
                <td>The cycle is running but APRS-IS is refusing or unreachable.</td>
                <td>Run <em>Test the connection</em>; check server name, passcode, and that this box has internet.</td></tr>
            <tr><td><span class="lamp lamp-off" style="width:12px;height:12px"></span> <strong>Off</strong></td>
                <td>Transmit is disabled, or there is no valid passcode.</td>
                <td>APRS gateway tab.</td></tr>
          </tbody>
        </table>

        <h3>Operators on APRS</h3>
        <p>An operator who ticks the APRS box at sign-in is reported through this station about every
           <?= h(format_every($cfg['user_every'])) ?> (APRS gateway tab, <em>Per-operator interval</em>), and
           <strong>immediately after any change of position</strong> &mdash; typed, clicked on the map, or from
           the <em>Follow my GPS</em> switch on their station page. Their report stops when they sign out or
           their session expires. Tick <em>Require an APRS passcode before gating anyone</em> if you only want
           operators who have proved they own their callsign on the map.</p>

        <h3>Glossary</h3>
        <dl class="gloss">
          <dt>Passcode</dt><dd>The number APRS-IS uses to check a callsign is licensed. Derived from the base
              callsign by a published algorithm, so <?= h(call_base($cfg['station_call'])) ?> and
              <?= h($cfg['object_name']) ?> share one. Never sent to operators.</dd>
          <dt>Station vs object</dt><dd>Station: <?= h($cfg['object_name']) ?> logs in as itself and beacons its
              own position (default). Object: <?= h($cfg['station_call']) ?> logs in and emits
              <?= h($cfg['object_name']) ?> as an object it owns, the way a Direwolf <span class="mono">PBEACON objname=</span>
              line does. Both put the same thing on the map.</dd>
          <dt>Path, qAR</dt><dd>The part of an operator's packet between <span class="mono">&gt;</span> and
              <span class="mono">:</span>. <span class="mono"><?= h(normalize_call($cfg['object_name'])) ?>*</span>
              says &ldquo;heard by this station&rdquo;; <span class="mono">qAR,<?= h(aprs_login_call($cfg)) ?></span>
              says which gateway put it on the internet. That is what draws the hop.</dd>
          <dt>Beacon page</dt><dd>The page that sends the beacons while it is open. Also shows a live lamp, countdown and log.</dd>
          <dt>Beacon key</dt><dd>A random secret in the Beacon page URL so only you can trigger transmissions. Security tab.</dd>
          <dt>Tile proxy</dt><dd>This box fetches map tiles from the internet once and caches them, so operators
              with no internet still see real maps. Station &amp; position tab, bottom.</dd>
        </dl>

        <h3>When something is wrong</h3>
        <table class="tbl" style="max-width:900px">
          <thead><tr><th>Symptom</th><th>Usual cause</th><th>Fix</th></tr></thead>
          <tbody>
            <tr><td>Passcode field stays red</td><td>Wrong number, or typed for a different call</td>
                <td>It must be the passcode for <?= h(aprs_login_call($cfg)) ?> (same as <?= h(call_base($cfg['station_call'])) ?>).</td></tr>
            <tr><td>Test the connection: &ldquo;could not reach&rdquo;</td><td>This box has no internet, or the server name is wrong</td>
                <td>Try <span class="mono">rotate.aprs2.net</span> port 14580; check the box's own connectivity.</td></tr>
            <tr><td>Test says <em>unverified</em></td><td>Passcode rejected by the server</td><td>Re-check step 2.</td></tr>
            <tr><td>Lamp goes amber after a while</td><td>The Beacon page was closed, or the PC slept</td>
                <td>Open it again. Set the PC not to sleep, or use the Startup-folder shortcut.</td></tr>
            <tr><td>Lamp green but not on aprs.fi</td><td>aprs.fi lags a minute; or you searched the wrong call</td>
                <td>Search exactly <span class="mono"><?= h($cfg['object_name']) ?></span>. Check the Log tab for <span class="mono">TX</span> lines.</td></tr>
            <tr><td>Nothing after a reboot</td><td>The Beacon page is not open yet</td>
                <td>Open the bookmark, or add it to the Startup folder so it opens by itself.</td></tr>
            <tr><td>Operator opted in but not on the map</td><td>No position set, or <em>Require passcode</em> is on and they did not give one</td>
                <td>Operators tab shows who has a position and who is gated.</td></tr>
          </tbody>
        </table>

        <h3>Where things live</h3>
        <p class="small">Settings <span class="mono">data/config.json</span> &middot; sessions
           <span class="mono">data/sessions.json</span> &middot; log <span class="mono">data/aprs.log</span> &middot;
           uploaded files <span class="mono">data/uploads/</span>.
           Back up <span class="mono">data/config.json</span> and you have everything.</p>
      </div>
    </div>
  </div>
</div>

<script src="../assets/hammap.js"></script>
<script>
(function () {
  var $ = function (i) { return document.getElementById(i); };

  /* checklist buttons jump to a tab */
  document.querySelectorAll('[data-goto]').forEach(function (a) {
    a.addEventListener('click', function (e) {
      e.preventDefault();
      var b = document.querySelector('#tabs button[data-tab="' + this.dataset.goto + '"]');
      if (b) { b.click(); b.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    });
  });
  /* live status: lamp, link line, beacon page, counts, feed -- no page reload */
  function esc(t) { return String(t == null ? '' : t).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }
  function cls(line) {
    if (line.indexOf('] TX ') !== -1) return 'tx';
    if (/ERROR|FAILED/i.test(line)) return 'err';
    if (/ LOGIN | LOGOUT | UPDATE /.test(line)) return 'op';
    return 'sys';
  }
  function pollStatus() {
    fetch('status.php?_=' + Date.now(), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if (r.status === 401) { location.reload(); } return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) return;
        var h = d.health, L = d.link;
        var lamp = $('lamp'); lamp.className = 'lamp lamp-' + h.state;
        $('lampLabel').textContent = h.label;
        $('lampDetail').textContent = h.detail;
        $('lampNext').style.display = h.next ? '' : 'none';
        $('lampNextText').textContent = h.next || '';
        $('cPackets').textContent = L.packets; $('cErrors').textContent = L.errors;
        $('cOps').textContent = d.ops; $('cGated').textContent = d.gated;
        $('linkLine').textContent = L.last_tx_at
          ? 'last session ' + L.last_tx_ago + ' → ' + (L.server || L.host) + ' · ' + (L.logresp || 'no server reply recorded')
            + (L.enabled ? ' · next beacon in ' + L.next_in + ' s' : '')
          : 'no session yet · will log in to ' + L.host + ' as ' + L.login;
        $('pageLine').textContent = h.page_open ? ('open · last check-in ' + h.page_age + ' s ago') : 'not open anywhere';
        var sv = $('seenVal');
        if (sv) sv.textContent = L.last_tx_at
          ? 'last beacon ' + L.last_tx_ago + ', ' + L.packets + ' packets sent, ' + L.errors + ' errors'
          : 'nothing sent yet';
        var feed = $('feed'), atBottom = feed.scrollHeight - feed.scrollTop - feed.clientHeight < 30;
        feed.innerHTML = d.log.length
          ? d.log.map(function (l) { return '<div class="' + cls(l) + '">' + esc(l) + '</div>'; }).join('')
          : '<div class="sys">nothing logged yet</div>';
        if (atBottom) feed.scrollTop = feed.scrollHeight;
        $('feedClock').textContent = d.time;
      }).catch(function () {});
  }
  var feedEl = $('feed'); if (feedEl) feedEl.scrollTop = feedEl.scrollHeight;
  pollStatus();
  setInterval(pollStatus, 4000);

  /* tabs */
  $('tabs').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b) return;
    this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); });
    document.querySelectorAll('.tabpane').forEach(function (p) {
      p.classList.toggle('on', p.dataset.pane === b.dataset.tab);
    });
    if (b.dataset.tab === 'station' && window.__admMap) {
      window.__admMap.resize();
    }
    try { history.replaceState(null, '', '#' + b.dataset.tab); } catch (err) {}
  });
  if (location.hash) {
    var t = document.querySelector('#tabs button[data-tab="' + location.hash.slice(1) + '"]');
    if (t) t.click();
  }

  /* station map picker */
  var latIn = $('lat'), lonIn = $('lon'), hud = $('admHud'), ro = $('admReadout');
  var la0 = parseFloat(latIn.value), lo0 = parseFloat(lonIn.value);
  var haveFix = !isNaN(la0) && !isNaN(lo0);

  var map = HamMap.create($('admMap'), {
    lat: haveFix ? la0 : 20, lon: haveFix ? lo0 : 0, zoom: haveFix ? 12 : 2,
    markerLat: haveFix ? la0 : null, markerLon: haveFix ? lo0 : null,
    tileUrl: <?= $tileUrl ? json_encode($tileUrl) : 'null' ?>,
    onPick: function (la, lo) { sync(la, lo); }
  });
  window.__admMap = map;
  map.station = null;   // the marker IS the station here
  map.draw();

  $('aZoomIn').onclick  = function () { map.zoomBy(1); };
  $('aZoomOut').onclick = function () { map.zoomBy(-1); };
  $('aSave').onclick = function (e) {
    e.preventDefault();
    var b = this; b.disabled = true;
    var la = parseFloat(latIn.value), lo = parseFloat(lonIn.value);
    map.savePNG(<?= json_encode(normalize_call($cfg['object_name'])) ?> + '-site-' + HamMap.stamp() + '.png', {
      title: <?= json_encode($cfg['object_name']) ?>,
      subtitle: 'Station site plan',
      legend: [{ label: <?= json_encode($cfg['object_name']) ?>, color: '#1f5b86',
                 sub: '  ' + HamMap.dm(la, true) + ' ' + HamMap.dm(lo, false) +
                      '  ' + HamMap.grid(la, lo) }]
    }).then(function () { b.disabled = false; })
      .catch(function (err) { b.disabled = false; alert(err.message); });
  };

  function sync(la, lo) {
    latIn.value = la.toFixed(6);
    lonIn.value = lo.toFixed(6);
    hud.innerHTML = HamMap.dm(la, true) + '<br>' + HamMap.dm(lo, false);
    ro.innerHTML = 'APRS format: <span class="mono">' + HamMap.dm(la, true) + '</span> ' +
                   '<span class="mono">' + HamMap.dm(lo, false) + '</span> &nbsp;·&nbsp; Grid ' +
                   '<span class="mono">' + HamMap.grid(la, lo) + '</span>';
  }
  if (haveFix) { sync(la0, lo0); } else { hud.textContent = 'Click where the station is'; }

  function fromInputs() {
    var la = parseFloat(latIn.value), lo = parseFloat(lonIn.value);
    if (isNaN(la) || isNaN(lo)) return;
    map.setMarker(la, lo, false);
    map.panTo(la, lo);
    sync(la, lo);
  }
  latIn.addEventListener('change', fromInputs);
  lonIn.addEventListener('change', fromInputs);

  /* symbol select <-> manual fields */
  var pick = $('symbol_pick'), st = $('sym_table'), sc = $('sym_code');
  pick.addEventListener('change', function () {
    if (this.value === 'custom') { st.focus(); return; }
    st.value = this.value.charAt(0);
    sc.value = this.value.charAt(1);
  });
  [st, sc].forEach(function (el) {
    el.addEventListener('input', function () { pick.value = 'custom'; });
  });

  /* tile provider notes + custom row toggle */
  var provNotes = <?= json_encode(array_map(function ($t) { return $t['note']; }, tile_providers())) ?>;
  var provSel = $('tile_provider'), provNote = $('provNote'), customRow = $('customRow');
  if (provSel) {
    var syncProv = function () {
      provNote.textContent = provNotes[provSel.value] || '';
      customRow.style.display = (provSel.value === 'custom') ? 'flex' : 'none';
    };
    provSel.addEventListener('change', syncProv);
    syncProv();
  }

  /* live passcode check in the APRS tab */
  var pc = $('aprs_passcode');
  if (pc) {
    var callFor = function () {
      var mode = document.querySelector('input[name=beacon_mode]:checked');
      var on = $('object_name').value;
      return (mode && mode.value === 'position' && on.indexOf('{') === -1) ? on : $('station_call').value;
    };
    var code = function (call) {
      var c = String(call).split('-')[0].toUpperCase().replace(/[^A-Z0-9]/g, '');
      if (!c) return -1;
      var h = 0x73e2;
      for (var i = 0; i < c.length; i += 2) {
        h ^= c.charCodeAt(i) << 8;
        if (i + 1 < c.length) h ^= c.charCodeAt(i + 1);
      }
      return h & 0x7fff;
    };
    var check = function () {
      if (!pc.value) { pc.style.borderColor = ''; pc.style.boxShadow = ''; return; }
      var ok = parseInt(pc.value, 10) === code(callFor());
      pc.style.borderColor = ok ? 'var(--green)' : 'var(--accent)';
      pc.style.boxShadow = '0 0 0 3px ' + (ok ? 'var(--green-soft)' : 'var(--accent-soft)');
    };
    pc.addEventListener('input', check);
    check();
  }
})();
</script>
<?php page_foot(array('base' => '../')); ?>
