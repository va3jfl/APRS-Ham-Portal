<?php
/**
 * index.php -- the captive portal welcome / sign-in page.
 *
 * Your gateway redirects newly-associated clients here. There is NO password
 * for the local network: an operator types a callsign, optionally sets a
 * location, optionally proves callsign ownership with an APRS passcode, and
 * is admitted to the station page.
 */

define('PORTAL_ROOT', __DIR__);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/tools.php';
require_once __DIR__ . '/lib/tiles.php';
require_once __DIR__ . '/lib/health.php';

$cfg   = config_load();
if (!config_is_setup()) { render_not_setup(); }
$error = '';
$prefill = array('call' => '', 'name' => '', 'lat' => '', 'lon' => '', 'note' => '', 'equipment' => '');

// Already signed in? Straight through.
$existing = current_session();
if ($existing && empty($_GET['switch'])) {
    header('Location: portal.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $error = 'Your session token expired. Please try again.';
    } else {
        $res = login_operator($_POST);
        if ($res['ok']) {
            header('Location: portal.php?welcome=1');
            exit;
        }
        $error = $res['error'];
    }
    foreach (array_keys($prefill) as $k) {
        if (isset($_POST[$k])) { $prefill[$k] = (string)$_POST[$k]; }
    }
}

$live      = sessions_live();
$token     = csrf_token();
$openTools = tools_visible(null);                              // no sign-in needed
$memberTools = array_values(array_filter(tools_all(), function ($t) {
    return $t['enabled'] && $t['members_only'];                 // teased, not linked
}));
$tileUrl = tile_client_url();
$tileProv = tile_provider();

page_head('Welcome', array('live_count' => count($live)));
?>
<div class="wrap wrap-narrow">

  <?php if ($error !== ''): ?>
    <div class="notice notice-err"><strong>Hold on.</strong> <?= h($error) ?></div>
  <?php endif; ?>

  <!-- ============================ WELCOME ============================ -->
  <div class="card accent">
    <div class="card-head"><h2>Welcome to the network</h2></div>
    <div class="card-body">
      <p style="font-size:1.04rem"><?= h($cfg['welcome_note']) ?></p>
      <div class="op-facts" style="border:1px solid var(--rule);border-radius:5px;overflow:hidden">
        <div class="fact"><dt>Station</dt><dd><?= h($cfg['object_name']) ?></dd></div>
        <div class="fact"><dt>Band</dt><dd><?= h($cfg['network_band']) ?></dd></div>
        <?php if ($cfg['network_ssid'] !== ''): ?><div class="fact"><dt>SSID</dt><dd><?= h($cfg['network_ssid']) ?></dd></div><?php endif; ?>
        <div class="fact"><dt>Grid</dt><dd><?= h(maidenhead($cfg['lat'], $cfg['lon'])) ?></dd></div>
        <div class="fact"><dt>On the air now</dt><dd><?= count($live) ?> operator<?= count($live) === 1 ? '' : 's' ?></dd></div>
      </div>
      <p class="small muted" style="margin-top:14px">
        There is no password on this network and nothing to pay. All we ask is that you
        identify yourself with your callsign, the same way you would on any other amateur
        band. Your callsign is what other operators here will see.
      </p>
    </div>
  </div>

  <form method="post" action="index.php" id="loginForm" autocomplete="off">
  <input type="hidden" name="csrf" value="<?= h($token) ?>">

  <!-- ============================ CALLSIGN =========================== -->
  <div class="card">
    <div class="card-head"><h2>1 &nbsp;&middot;&nbsp; Who is on the air?</h2></div>
    <div class="card-body">
      <div class="field">
        <label for="call">Your callsign</label>
        <input type="text" id="call" name="call" class="callsign-input" required
               maxlength="9" spellcheck="false" autocapitalize="characters"
               placeholder="VE3ABC" value="<?= h($prefill['call']) ?>" autofocus>
        <div class="hint" id="callHint">
          Add an SSID if you like &mdash; <span class="mono">VE3ABC-7</span> for a handheld,
          <span class="mono">-9</span> for mobile, <span class="mono">-10</span> for a gateway.
        </div>
      </div>
      <div class="row">
        <div class="field">
          <label for="name">Name or handle <span class="muted" style="text-transform:none">(optional)</span></label>
          <input type="text" id="name" name="name" maxlength="32" placeholder="Joe"
                 value="<?= h($prefill['name']) ?>">
        </div>
        <div class="field">
          <label for="equipment">Rig / setup <span class="muted" style="text-transform:none">(optional)</span></label>
          <input type="text" id="equipment" name="equipment" maxlength="48"
                 placeholder="Mikrotik LHG 900 + laptop" value="<?= h($prefill['equipment']) ?>">
        </div>
      </div>
      <div class="field" style="margin-bottom:0">
        <label for="note">Status message <span class="muted" style="text-transform:none">(optional)</span></label>
        <input type="text" id="note" name="note" maxlength="80"
               placeholder="Testing the link from the highway &mdash; happy to chat"
               value="<?= h($prefill['note']) ?>">
      </div>
    </div>
  </div>

  <!-- ============================ LOCATION =========================== -->
  <div class="card">
    <div class="card-head">
      <h2>2 &nbsp;&middot;&nbsp; Where are you?</h2>
      <div class="spacer"></div>
      <span class="small muted">Optional, but it makes the map useful</span>
    </div>
    <div class="card-body">
      <p class="small muted" style="margin-bottom:12px">
        Click anywhere on the map to drop your marker, or type coordinates below.
        The dashed line shows your path to <span class="plate"><?= h($cfg['object_name']) ?></span>
        with distance and bearing.

      </p>

      <div class="mapbox">
        <canvas id="pickMap"></canvas>
        <div class="map-tools">
          <button type="button" id="mZoomIn"  title="Zoom in">+</button>
          <button type="button" id="mZoomOut" title="Zoom out">&minus;</button>
          <button type="button" id="mHome"    title="Centre on the station" style="font-size:11px">&#9650;</button>
          <button type="button" id="mSave"    title="Save this map as a PNG image"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/></svg></button>
        </div>
        <div class="map-hud" id="mapHud"></div>
      </div>
      <div class="map-legend">
        <span><i style="background:#9c2b1e"></i><?= h($cfg['object_name']) ?> station</span>
        <span><i style="background:#1f5b86"></i>Your position</span>
        <span>Rings: 1 / 2 / 5 / 10 / 20 / 50 km</span>
        <?php if ($tileUrl && $tileProv['attr']): ?>
          <span class="spacer" style="flex:1"></span>
          <span style="font-size:.7rem"><?= h($tileProv['attr']) ?></span>
        <?php endif; ?>
      </div>

      <div class="row" style="margin-top:16px">
        <div class="field">
          <label for="lat">Latitude</label>
          <input type="text" id="lat" name="lat" class="mono" placeholder="45&deg;25.20'N or 45.42"
                 value="<?= h($prefill['lat']) ?>">
        </div>
        <div class="field">
          <label for="lon">Longitude</label>
          <input type="text" id="lon" name="lon" class="mono" placeholder="075&deg;42.00'W or -75.70"
                 value="<?= h($prefill['lon']) ?>">
        </div>
      </div>
      <div class="row" style="align-items:center">
        <button type="button" class="btn btn-sm" id="gpsBtn" style="flex:0 0 auto">
          Use my device GPS
        </button>
        <button type="button" class="btn btn-sm" id="clearLoc" style="flex:0 0 auto">
          Clear position
        </button>
        <span class="small muted" id="gridOut" style="flex:1 1 auto;text-align:right"></span>
      </div>
      <p class="hint" style="margin-top:10px">
        GPS works even with no internet connection &mdash; your phone reads the satellites
        directly. Your browser will ask permission first.
      </p>
    </div>
  </div>

  <!-- ============================ APRS =============================== -->
  <div class="card amber">
    <div class="card-head">
      <h2>3 &nbsp;&middot;&nbsp; Put yourself on APRS <span class="muted" style="text-transform:none;letter-spacing:0">&nbsp;(optional)</span></h2>
    </div>
    <div class="card-body">
      <p>
        <?= h($cfg['object_name']) ?> is an APRS gateway. If you opt in, this station will
        report your position to the worldwide APRS network on your behalf &mdash; and because
        it gates the packet the way an RF iGate does, the map shows the <em>actual link path</em>
        rather than a plain internet connection:
      </p>

      <div class="hop">
        <div class="hop-node"><b id="hopCall">YOUR&nbsp;CALL</b><small>you, right here</small></div>
        <div class="hop-link"><span><?= h($cfg['network_band']) ?> WiFi</span></div>
        <div class="hop-node station"><b><?= h($cfg['object_name']) ?></b><small>this gateway</small></div>
        <div class="hop-link"><span>TCP/IP</span></div>
        <div class="hop-node cloud"><b>APRS&#8209;IS</b><small>the world</small></div>
      </div>

      <p class="small muted">
        On aprs.fi your position shows as heard by <?= h($cfg['object_name']) ?> and gated from
        there, so the 900&nbsp;MHz link appears on the map as part of your path.
      </p>

      <hr>

      <label class="check">
        <input type="checkbox" name="aprs_opt" id="aprsOpt" value="1">
        <span><strong>Yes, gate my position to APRS through <?= h($cfg['object_name']) ?>.</strong><br>
        <span class="muted small">Requires a position above. Reported about every
        <?= h(format_every($cfg['user_every'])) ?> while you stay signed in &mdash; and promptly
        whenever your position changes &mdash; stopping the moment you sign out.</span></span>
      </label>

      <div id="aprsExtra" style="display:none;padding-left:27px;border-left:2px solid var(--amber);margin:14px 0 0">
        <div class="field">
          <label for="aprs_comment">APRS comment</label>
          <input type="text" id="aprs_comment" name="aprs_comment" maxlength="40"
                 placeholder="<?= h($cfg['user_comment']) ?>">
          <div class="hint">Up to 40 characters, shown beside your marker. Leave blank for the default.</div>
        </div>
      </div>

      <hr>

      <div class="field" style="margin-bottom:6px">
        <label for="passcode">APRS-IS passcode <span class="muted" style="text-transform:none">(optional)</span></label>
        <input type="text" id="passcode" name="passcode" class="mono" inputmode="numeric"
               maxlength="5" placeholder="12345" style="max-width:190px">
        <div class="hint">
          <strong>This is only used to confirm the callsign is yours.</strong> It is checked
          right here on this box with the standard passcode algorithm, it is never stored,
          and it is never transmitted anywhere. Operators who provide it get a
          <span class="tag tag-vfd">verified</span> mark on the roster.
          <?php if (!empty($cfg['require_passcode'])): ?>
            <br><strong style="color:var(--accent)">This gateway requires a passcode before it will put you on APRS.</strong>
          <?php else: ?>
            Leave it blank if you would rather not &mdash; everything else still works.
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-body center">
      <button type="submit" class="btn btn-primary btn-lg btn-block" id="submitBtn">
        Sign in and open the station page
      </button>
      <p class="small muted" style="margin:13px 0 0">
        By signing in you agree to identify with a valid amateur callsign and to keep
        traffic on this network legal for the amateur service.
        Your callsign, position and status are visible to other signed-in operators.
      </p>
    </div>
  </div>
  </form>

  <!-- ============================ PREVIEW ============================ -->
  <div class="card blue">
    <div class="card-head"><h2>What is waiting on the other side</h2></div>
    <div class="card-body">
      <div class="svc">
        <div class="svc-item">
          <h4>Who is on the air</h4>
          <p>A live roster of every signed-in operator, with distance and bearing from the station.</p>
        </div>
        <div class="svc-item">
          <h4>Direct messaging</h4>
          <p>Click any operator to chat. Everything stays on this box &mdash; nothing leaves the network.</p>
        </div>
        <div class="svc-item">
          <h4>File transfer</h4>
          <p>Send a photo, log file or firmware image to another operator, up to <?= (int)$cfg['max_upload_mb'] ?>&nbsp;MB.</p>
        </div>
        <div class="svc-item">
          <h4>Everyone's IP address</h4>
          <p>SSH, web servers, file shares, VoIP and remote rig control, peer to peer between operators.</p>
        </div>
        <?php foreach ($memberTools as $t): ?>
        <div class="svc-item">
          <h4><?= h($t['name']) ?></h4>
          <p><?= h($t['blurb']) ?></p>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <?php if (count($openTools)): ?>
  <div class="card green">
    <div class="card-head"><h2>Open to everyone, no sign-in needed</h2></div>
    <div class="card-body">
      <div class="tools">
        <?php foreach ($openTools as $t): ?>
          <a class="tool <?= h($t['icon']) ?>" href="<?= h(tool_url($t)) ?>"
             <?= $t['newtab'] ? 'target="_blank" rel="noopener"' : '' ?>>
            <span class="tool-ic"><?= tool_icon($t['icon']) ?></span>
            <span class="tool-body">
              <h4><?= h($t['name']) ?></h4>
              <p><?= h($t['blurb']) ?></p>
              <span class="tool-go">Open &rarr;</span>
            </span>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <?php endif; ?>

</div>

<script src="assets/hammap.js"></script>
<script>
(function () {
  'use strict';
  var STATION = {
    lat:   <?= json_encode((float)$cfg['lat']) ?>,
    lon:   <?= json_encode((float)$cfg['lon']) ?>,
    label: <?= json_encode($cfg['object_name']) ?>
  };
  var TILE_URL  = <?= $tileUrl ? json_encode($tileUrl) : 'null' ?>;
  var HAS_TILES = !!TILE_URL;

  var $ = function (id) { return document.getElementById(id); };
  var latIn = $('lat'), lonIn = $('lon'), hud = $('mapHud'), gridOut = $('gridOut');

  /* ---- callsign field: force upper case, live hop preview ---- */
  var callIn = $('call'), hopCall = $('hopCall');
  function syncCall() {
    var v = callIn.value.toUpperCase().replace(/[^A-Z0-9\-\/]/g, '');
    if (v !== callIn.value) { callIn.value = v; }
    hopCall.textContent = v || 'YOUR CALL';
  }
  callIn.addEventListener('input', syncCall);
  syncCall();

  /* ---- map ---- */
  var map = HamMap.create($('pickMap'), {
    station: STATION,
    zoom: 11,
    tileUrl: TILE_URL,
    onPick: function (lat, lon) { setPos(lat, lon, true); },
    onHover: function (g) {
      if (!latIn.value) {
        hud.innerHTML = HamMap.dm(g.lat, true) + '<br>' + HamMap.dm(g.lon, false);
      }
    }
  });

  $('mZoomIn').onclick  = function () { map.zoomBy(1); };
  $('mZoomOut').onclick = function () { map.zoomBy(-1); };
  $('mHome').onclick    = function () { map.homeToStation(); };

  /* Save the map exactly as drawn -- background tiles included when they
     exist -- as a PNG with a title bar, coordinates and a legend. */
  $('mSave').onclick = function () {
    var b = this; b.disabled = true;
    var legend = [{ label: STATION.label, color: '#9c2b1e', sub: '  gateway' }];
    if (map.marker) {
      var km = HamMap.distance(STATION.lat, STATION.lon, map.marker.lat, map.marker.lon);
      var bg = HamMap.bearing(STATION.lat, STATION.lon, map.marker.lat, map.marker.lon);
      legend.push({
        label: (callIn.value || 'YOUR POSITION'), color: '#1f5b86',
        sub: '  ' + km.toFixed(1) + ' km ' + HamMap.compass(bg) + '  ' +
             HamMap.grid(map.marker.lat, map.marker.lon)
      });
    }
    map.savePNG(STATION.label + '-map-' + HamMap.stamp() + '.png', {
      title: STATION.label,
      subtitle: <?= json_encode($cfg['site_title'] . ' · ' . $cfg['network_band']) ?>,
      legend: legend,
      note: ''
    }).then(function () { b.disabled = false; })
      .catch(function (e) { b.disabled = false; hud.textContent = e.message; });
  };

  function setPos(lat, lon, fromMap) {
    latIn.value = HamMap.dm(lat, true);
    lonIn.value = HamMap.dm(lon, false);
    if (!fromMap) { map.setMarker(lat, lon, false); }
    var km = HamMap.distance(STATION.lat, STATION.lon, lat, lon);
    var bg = HamMap.bearing(STATION.lat, STATION.lon, lat, lon);
    hud.innerHTML = '<b>' + HamMap.dm(lat, true) + '</b><br><b>' + HamMap.dm(lon, false) + '</b>' +
                    '<br>' + km.toFixed(1) + ' km ' + HamMap.compass(bg) +
                    ' of ' + STATION.label;
    gridOut.textContent = 'Grid ' + HamMap.grid(lat, lon) + '  ·  ' +
                          km.toFixed(1) + ' km ' + HamMap.compass(bg) + ' of ' + STATION.label;
  }

  /* Parse typed coordinates the same way the server does. */
  function parseCoord(txt, isLat) {
    var t = String(txt).toUpperCase().trim();
    if (!t) return null;
    var hemi = 0, m = t.match(/[NSEW]/);
    if (m) { hemi = (m[0] === 'S' || m[0] === 'W') ? -1 : 1; t = t.replace(/[NSEW]/g, ' '); }
    t = t.replace(/[\^°'"′″,]/g, ' ').replace(/\s+/g, ' ').trim();
    if (!t) return null;
    var parts = t.split(' '), nums = [];
    for (var i = 0; i < parts.length; i++) {
      if (parts[i] === '') continue;
      if (isNaN(parseFloat(parts[i])) || !/^-?\d*\.?\d+$/.test(parts[i])) return null;
      nums.push(parseFloat(parts[i]));
    }
    if (!nums.length) return null;
    var neg = nums[0] < 0; nums[0] = Math.abs(nums[0]);
    var v = nums.length === 1 ? nums[0]
          : nums.length === 2 ? nums[0] + nums[1] / 60
          : nums[0] + nums[1] / 60 + nums[2] / 3600;
    if (hemi) v *= hemi; else if (neg) v = -v;
    var lim = isLat ? 90 : 180;
    return (v < -lim || v > lim) ? null : v;
  }

  function fromInputs() {
    var la = parseCoord(latIn.value, true), lo = parseCoord(lonIn.value, false);
    if (la === null || lo === null) { return; }
    map.setMarker(la, lo, false);
    map.panTo((la + STATION.lat) / 2, (lo + STATION.lon) / 2);
    var km = HamMap.distance(STATION.lat, STATION.lon, la, lo);
    var bg = HamMap.bearing(STATION.lat, STATION.lon, la, lo);
    gridOut.textContent = 'Grid ' + HamMap.grid(la, lo) + '  ·  ' +
                          km.toFixed(1) + ' km ' + HamMap.compass(bg) + ' of ' + STATION.label;
  }
  latIn.addEventListener('change', fromInputs);
  lonIn.addEventListener('change', fromInputs);

  $('clearLoc').onclick = function () {
    latIn.value = ''; lonIn.value = '';
    map.marker = null; map.draw();
    gridOut.textContent = '';
    hud.textContent = '';
    $('aprsOpt').checked = false;
    toggleAprs();
  };

  /* ---- GPS ---- */
  $('gpsBtn').onclick = function () {
    var b = this;
    if (!navigator.geolocation) { alert('This browser has no geolocation support.'); return; }
    b.disabled = true; b.textContent = 'Reading GPS…';
    navigator.geolocation.getCurrentPosition(function (p) {
      setPos(p.coords.latitude, p.coords.longitude, false);
      map.panTo(p.coords.latitude, p.coords.longitude, 13);
      b.disabled = false; b.textContent = 'Use my device GPS';
    }, function (err) {
      b.disabled = false; b.textContent = 'Use my device GPS';
      hud.textContent = 'GPS unavailable (' + err.message + ') — click the map instead';
    }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 });
  };

  /* ---- APRS opt-in ---- */
  var aprsOpt = $('aprsOpt'), aprsExtra = $('aprsExtra');
  function toggleAprs() {
    aprsExtra.style.display = aprsOpt.checked ? 'block' : 'none';
    if (aprsOpt.checked && !latIn.value) {
      hud.textContent = 'Set a position first — APRS needs coordinates';
      aprsOpt.checked = false;
      aprsExtra.style.display = 'none';
      latIn.focus();
    }
  }
  aprsOpt.addEventListener('change', toggleAprs);

  /* ---- passcode: instant local feedback, never sent until submit ---- */
  var pc = $('passcode');
  function apscode(call) {
    var c = call.split('-')[0].toUpperCase().replace(/[^A-Z0-9]/g, '');
    if (!c) return -1;
    var hash = 0x73e2;
    for (var i = 0; i < c.length; i += 2) {
      hash ^= c.charCodeAt(i) << 8;
      if (i + 1 < c.length) hash ^= c.charCodeAt(i + 1);
    }
    return hash & 0x7fff;
  }
  function checkPass() {
    var hint = pc.parentNode.querySelector('.hint');
    pc.style.borderColor = '';
    if (!pc.value || !callIn.value) return;
    var ok = parseInt(pc.value, 10) === apscode(callIn.value);
    pc.style.borderColor = ok ? 'var(--green)' : 'var(--accent)';
    pc.style.boxShadow = '0 0 0 3px ' + (ok ? 'var(--green-soft)' : 'var(--accent-soft)');
  }
  pc.addEventListener('input', checkPass);
  callIn.addEventListener('input', checkPass);

  $('loginForm').addEventListener('submit', function () {
    $('submitBtn').disabled = true;
    $('submitBtn').textContent = 'Signing in…';
  });

  <?php if ($prefill['lat'] !== ''): ?>fromInputs();<?php endif; ?>
})();
</script>
<?php page_foot(); ?>
