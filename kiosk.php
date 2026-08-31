<?php
/**
 * kiosk.php -- the beacon heartbeat tab.
 *
 * Leave this page open in a browser on the gateway machine (or any machine
 * that stays powered on and can reach the internet). It calls beacon.php on
 * a timer, which is what keeps the station beaconing without a cron job or a
 * background daemon.
 *
 * Open it once as the admin, then BOOKMARK THE URL IT SHOWS YOU -- it
 * contains the beacon key, so the tab keeps working forever without a login.
 */

define('PORTAL_ROOT', __DIR__);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';

$cfg = config_load();
if (!config_is_setup()) { header('Location: admin/index.php'); exit; }
if (trim((string)$cfg['beacon_key']) === '') {
    $raw = config_raw();
    $raw['beacon_key'] = random_token(12);
    config_save($raw);
    $cfg = config_load();
}

$key = isset($_GET['key']) ? (string)$_GET['key'] : '';
if (!admin_is_authed() && !hash_equals((string)$cfg['beacon_key'], $key)) {
    header('Location: admin/index.php?next=kiosk');
    exit;
}
$key = $cfg['beacon_key'];

$scheme  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$selfUrl = $scheme . '://' . (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost')
         . dirname($_SERVER['SCRIPT_NAME']) . '/kiosk.php?key=' . $key;
$selfUrl = str_replace('//kiosk.php', '/kiosk.php', $selfUrl);

page_head('Beacon page');
?>
<style>
  .kbig{font-family:var(--mono);font-size:clamp(2.6rem,9vw,5rem);font-weight:700;
        letter-spacing:.09em;line-height:1;margin:0}
  .kstat{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:1px;
         background:var(--rule);border:1px solid var(--rule);border-radius:6px;overflow:hidden}
  .kstat div{background:#fff;padding:15px 16px;text-align:center}
  .kstat b{display:block;font-family:var(--mono);font-size:1.7rem;line-height:1.1;color:var(--ink)}
  .kstat span{font-size:.68rem;letter-spacing:.09em;text-transform:uppercase;color:var(--muted)}
  .klamp{display:inline-flex;align-items:center;gap:10px;padding:9px 18px;border-radius:100px;
         font:700 .88rem/1 var(--sans);letter-spacing:.08em;text-transform:uppercase;border:2px solid}
  .klamp i{width:12px;height:12px;border-radius:50%;background:currentColor}
  .k-idle{border-color:var(--rule-2);color:var(--muted);background:#fff}
  .k-tx{border-color:var(--green);color:var(--green);background:var(--green-soft)}
  .k-err{border-color:var(--accent);color:var(--accent);background:var(--accent-soft)}
  .k-off{border-color:var(--amber);color:#7d5714;background:var(--amber-soft)}
  @keyframes blink{0%,100%{opacity:1}50%{opacity:.25}}
  .k-tx i,.k-err i{animation:blink 1s ease-in-out infinite}
  #klog{font-family:var(--mono);font-size:.76rem;line-height:1.75;max-height:230px;
        overflow-y:auto;background:#211e1a;color:#cfc4b2;padding:12px 14px;border-radius:5px}
  #klog .ok{color:#a8e0bf} #klog .bad{color:#f0a79c} #klog .t{color:#8f8676}
  .kbar{height:7px;background:var(--paper-2);border-radius:100px;overflow:hidden;margin:14px 0 0}
  .kbar i{display:block;height:100%;background:var(--accent);width:0;transition:width .9s linear}
</style>

<div class="wrap wrap-narrow">
  <div class="card accent">
    <div class="card-body center" style="padding:26px 22px">
      <div class="small muted" style="letter-spacing:.14em;text-transform:uppercase">Beacon page &mdash; leave this open</div>
      <p class="kbig" style="margin:10px 0 14px"><?= h($cfg['object_name']) ?></p>
      <div id="lamp" class="klamp k-idle"><i></i><span id="lampText">starting</span></div>
      <div class="kbar"><i id="bar"></i></div>
      <p class="small muted" id="nextTxt" style="margin:10px 0 0">&nbsp;</p>
      <p class="small mono" id="linkTxt" style="margin:8px 0 0;color:var(--ink-2)">&nbsp;</p>
    </div>
  </div>

  <div class="kstat" style="margin-bottom:20px">
    <div><b id="sCount">0</b><span>packets sent</span></div>
    <div><b id="sErr">0</b><span>errors</span></div>
    <div><b id="sOps">0</b><span>ops on air</span></div>
    <div><b id="sGated">0</b><span>gated to aprs</span></div>
  </div>

  <div class="card">
    <div class="card-head"><h2>Last packet</h2><div class="spacer"></div>
      <button class="btn btn-sm" id="forceBtn" type="button">Send now</button></div>
    <div class="card-body">
      <div class="pkt" id="pkt">waiting for the first cycle…</div>
      <p class="small muted" id="lastTxt" style="margin:10px 0 0"></p>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><h2>Activity</h2></div>
    <div class="card-body"><div id="klog"></div></div>
  </div>

  <div class="card blue">
    <div class="card-head"><h2>This page is what keeps <?= h($cfg['object_name']) ?> on the air</h2></div>
    <div class="card-body">
      <p class="small">
        While it is open it asks the gateway to send the beacon every <?= (int)$cfg['beacon_every'] ?> seconds
        and to report opted-in operators. Close it and the beacons stop; open it again and they resume.
        Leave it open on a PC that stays on &mdash; it keeps the screen awake where the browser allows it.
      </p>
      <p class="small"><strong>Bookmark this exact address.</strong> It carries a key, so it keeps working without
        logging in and after a reboot:</p>
      <div class="pkt" style="border-left-color:var(--blue);color:#bcd7ea;user-select:all"><?= h($selfUrl) ?></div>
      <p class="small muted" style="margin-top:12px">
        To have it come back on its own after a reboot on Windows: press <span class="mono">Win+R</span>, type
        <span class="mono">shell:startup</span>, and drop a shortcut to that address into the folder that opens.
        Set the PC not to sleep.
      </p>
    </div>
  </div>
</div>

<script>
(function () {
  'use strict';
  var KEY = <?= json_encode($key) ?>;
  var EVERY = <?= (int)$cfg['beacon_every'] ?>;
  var $ = function (i) { return document.getElementById(i); };
  var nextIn = EVERY, failures = 0, lastLogged = 0;

  function log(msg, cls) {
    var el = $('klog');
    var t = new Date().toISOString().slice(11, 19);
    var line = document.createElement('div');
    line.innerHTML = '<span class="t">' + t + 'Z</span> <span class="' + (cls || '') + '">' + msg + '</span>';
    el.appendChild(line);
    while (el.children.length > 200) { el.removeChild(el.firstChild); }
    el.scrollTop = el.scrollHeight;
  }

  function lamp(cls, text) {
    $('lamp').className = 'klamp ' + cls;
    $('lampText').textContent = text;
  }

  function poll(force) {
    var url = 'beacon.php?key=' + encodeURIComponent(KEY) + (force ? '&force=1' : '') +
              '&_=' + Date.now();
    return fetch(url, { cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { failures++; lamp('k-err', 'refused'); log('beacon.php: ' + (d.error || 'error'), 'bad'); return; }

        $('sCount').textContent = d.count || 0;
        $('sErr').textContent   = d.errors || 0;
        $('sOps').textContent   = d.ops || 0;
        $('sGated').textContent = d.gated || 0;

        if (d.packet) { $('pkt').textContent = d.packet; }
        if (d.last_beacon) {
          $('lastTxt').textContent = 'Last transmitted ' + d.last_ago +
            (d.server ? ' via ' + d.server : '') + '.';
        }
        if (typeof d.next_in === 'number') { nextIn = d.next_in; }
        $('linkTxt').textContent =
          (d.link_server ? 'APRS-IS: ' + d.link_server + ' · ' + (d.link_logresp || '') : 'APRS-IS: ' + d.link_host + ' as ' + d.login);

        if (d.enabled === false) {
          lamp('k-off', 'aprs disabled');
          $('nextTxt').textContent = 'Turn APRS on in the admin settings to start beaconing.';
          return;
        }
        if (d.error) {
          failures++;
          lamp('k-err', 'error');
          log('TX failed: ' + d.error, 'bad');
          return;
        }
        if (d.transmitted) {
          failures = 0;
          lamp('k-tx', 'transmitted');
          var bits = [];
          if (d.station_sent) bits.push('station beacon');
          if (d.users_sent && d.users_sent.length) bits.push('gated ' + d.users_sent.join(', '));
          log('TX ok — ' + (bits.join(' + ') || 'sent') + (d.server ? ' via ' + d.server : ''), 'ok');
          setTimeout(function () { if (!failures) lamp('k-idle', 'standing by'); }, 2500);
        } else if (!d.throttled) {
          lamp('k-idle', 'standing by');
        }
      })
      .catch(function (e) {
        failures++;
        lamp('k-err', 'unreachable');
        if (failures === 1 || failures % 10 === 0) {
          log('cannot reach beacon.php (' + failures + ' in a row)', 'bad');
        }
      });
  }

  $('forceBtn').onclick = function () {
    this.disabled = true; var b = this;
    log('manual send requested');
    poll(true).then(function () { b.disabled = false; });
  };

  /* countdown display */
  setInterval(function () {
    nextIn = Math.max(0, nextIn - 1);
    $('nextTxt').textContent = nextIn > 0
      ? 'Next beacon in ' + nextIn + ' s'
      : 'Beacon due…';
    $('bar').style.width = Math.max(0, Math.min(100, (1 - nextIn / EVERY) * 100)) + '%';
  }, 1000);

  /* the heartbeat itself -- beacon.php decides whether anything is due */
  poll(false);
  setInterval(function () { poll(false); }, 15000);

  /* keep the screen on where the browser allows it */
  var wl = null;
  function keepAwake() {
    if (!('wakeLock' in navigator)) return;
    navigator.wakeLock.request('screen').then(function (l) {
      wl = l;
      l.addEventListener('release', function () { wl = null; });
    }).catch(function () {});
  }
  keepAwake();
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) { if (!wl) keepAwake(); poll(false); }
  });

  log('beacon page open — sending ' + <?= json_encode($cfg['object_name']) ?> +
      ' every ' + EVERY + ' s while this stays open');
})();
</script>
<?php page_foot(); ?>
