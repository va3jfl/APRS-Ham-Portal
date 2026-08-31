<?php
/**
 * edit.php -- change your position, status and APRS opt-in after signing in.
 */
define('PORTAL_ROOT', __DIR__);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/tiles.php';

if (!config_is_setup()) { header('Location: index.php'); exit; }
$me   = require_login();
$cfg  = config_load();
$msg  = ''; $err = '';
$tileUrl = tile_client_url();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $err = 'Session token expired, please try again.';
    } else {
        $patch = array(
            'name'      => aprs_clean(isset($_POST['name']) ? $_POST['name'] : '', 32),
            'note'      => aprs_clean(isset($_POST['note']) ? $_POST['note'] : '', 80),
            'equipment' => aprs_clean(isset($_POST['equipment']) ? $_POST['equipment'] : '', 48),
            'aprs_comment' => aprs_clean(isset($_POST['aprs_comment']) ? $_POST['aprs_comment'] : '', 40),
        );

        $latS = trim((string)(isset($_POST['lat']) ? $_POST['lat'] : ''));
        $lonS = trim((string)(isset($_POST['lon']) ? $_POST['lon'] : ''));
        if ($latS === '' && $lonS === '') {
            $patch['lat'] = null; $patch['lon'] = null; $patch['grid'] = '';
        } else {
            $la = parse_coord($latS, true);
            $lo = parse_coord($lonS, false);
            if ($la === null || $lo === null) {
                $err = 'Those coordinates did not parse. Try decimal degrees like 45.42 and -75.70, or click the map.';
            } else {
                $patch['lat'] = $la; $patch['lon'] = $lo; $patch['grid'] = maidenhead($la, $lo);
                $patch['_moved'] = ($me['lat'] === null || $me['lat'] === ''
                    || abs($la - (float)$me['lat']) > 0.000001
                    || abs($lo - (float)$me['lon']) > 0.000001);
            }
        }

        if ($err === '' && isset($_POST['passcode']) && trim($_POST['passcode']) !== '') {
            if (!aprs_passcode_valid($me['call'], $_POST['passcode'])) {
                $err = 'That passcode does not match ' . $me['call'] . '.';
            } else {
                $patch['verified'] = true;
            }
        }

        if ($err === '') {
            $want = !empty($_POST['aprs_opt']);
            if ($want && (!isset($patch['lat']) || $patch['lat'] === null)) {
                $err = 'Set a position before turning on APRS gating.';
            } elseif ($want && !empty($cfg['require_passcode'])
                     && empty($patch['verified']) && empty($me['verified'])) {
                $err = 'This gateway requires a verified APRS passcode before gating you.';
            } else {
                $patch['aprs_opt'] = $want;
                if ($want && (empty($me['aprs_opt']) || !empty($patch['_moved']))) {
                    $patch['last_gated'] = 0;   // newly opted in, or moved: report promptly
                }
            }
        }

        if ($err === '') {
            unset($patch['_moved']);
            session_patch($me['token'], $patch);
            portal_log('UPDATE ' . $me['call'] . ' via edit page');
            header('Location: portal.php?saved=1');
            exit;
        }
    }
    $me = array_merge($me, $_POST);
}

$csrf = csrf_token();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $err !== '') {
    // A failed save re-shows exactly what was typed, not a re-formatted guess.
    $latVal = (string)(isset($_POST['lat']) ? $_POST['lat'] : '');
    $lonVal = (string)(isset($_POST['lon']) ? $_POST['lon'] : '');
} else {
    $latVal = ($me['lat'] !== null && $me['lat'] !== '') ? format_dm($me['lat'], true) : '';
    $lonVal = ($me['lon'] !== null && $me['lon'] !== '') ? format_dm($me['lon'], false) : '';
    // format_dm emits HTML entities; strip them back to plain text for an input value
    $latVal = html_entity_decode(strip_tags($latVal), ENT_QUOTES, 'UTF-8');
    $lonVal = html_entity_decode(strip_tags($lonVal), ENT_QUOTES, 'UTF-8');
}

page_head('Edit my details', array('me' => $me));
?>
<div class="wrap wrap-narrow">
  <p><a href="portal.php" class="btn btn-sm btn-ghost">&larr; Back to the station page</a></p>

  <?php if ($err !== ''): ?><div class="notice notice-err"><?= h($err) ?></div><?php endif; ?>

  <form method="post" action="edit.php">
  <input type="hidden" name="csrf" value="<?= h($csrf) ?>">

  <div class="card accent">
    <div class="card-head"><h2><?= h($me['call']) ?> &mdash; your details</h2></div>
    <div class="card-body">
      <div class="row">
        <div class="field">
          <label for="name">Name or handle</label>
          <input type="text" id="name" name="name" maxlength="32" value="<?= h($me['name']) ?>">
        </div>
        <div class="field">
          <label for="equipment">Rig / setup</label>
          <input type="text" id="equipment" name="equipment" maxlength="48"
                 value="<?= h(isset($me['equipment']) ? $me['equipment'] : '') ?>">
        </div>
      </div>
      <div class="field" style="margin-bottom:0">
        <label for="note">Status message</label>
        <input type="text" id="note" name="note" maxlength="80" value="<?= h($me['note']) ?>">
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><h2>Position</h2></div>
    <div class="card-body">
      <div class="mapbox">
        <canvas id="pickMap"></canvas>
        <div class="map-tools">
          <button type="button" id="mZoomIn">+</button>
          <button type="button" id="mZoomOut">&minus;</button>
          <button type="button" id="mHome" style="font-size:11px">&#9650;</button>
          <button type="button" id="mSave" title="Save this map as a PNG image"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/></svg></button>
        </div>
        <div class="map-hud" id="mapHud"></div>
      </div>
      <div class="row" style="margin-top:14px">
        <div class="field"><label for="lat">Latitude</label>
          <input type="text" id="lat" name="lat" class="mono" value="<?= h($latVal) ?>" placeholder="decimal or deg min"></div>
        <div class="field"><label for="lon">Longitude</label>
          <input type="text" id="lon" name="lon" class="mono" value="<?= h($lonVal) ?>" placeholder="west is negative"></div>
      </div>
      <div class="row" style="align-items:center">
        <button type="button" class="btn btn-sm" id="gpsBtn" style="flex:0 0 auto">Use my device GPS</button>
        <button type="button" class="btn btn-sm" id="clearLoc" style="flex:0 0 auto">Clear position</button>
        <span class="small muted" id="gridOut" style="flex:1;text-align:right"></span>
      </div>
    </div>
  </div>

  <div class="card amber">
    <div class="card-head"><h2>APRS</h2></div>
    <div class="card-body">
      <label class="check">
        <input type="checkbox" name="aprs_opt" id="aprsOpt" value="1" <?= !empty($me['aprs_opt']) ? 'checked' : '' ?>>
        <span><strong>Gate my position to APRS through <?= h($cfg['object_name']) ?>.</strong><br>
        <span class="muted small">Shown on the map with this station as the hop that heard you.</span></span>
      </label>
      <div class="field">
        <label for="aprs_comment">APRS comment</label>
        <input type="text" id="aprs_comment" name="aprs_comment" maxlength="40"
               value="<?= h(isset($me['aprs_comment']) ? $me['aprs_comment'] : '') ?>"
               placeholder="<?= h($cfg['user_comment']) ?>">
      </div>
      <?php if (empty($me['verified'])): ?>
      <div class="field" style="margin-bottom:0">
        <label for="passcode">APRS-IS passcode <span class="muted" style="text-transform:none">(optional)</span></label>
        <input type="text" id="passcode" name="passcode" class="mono" inputmode="numeric"
               maxlength="5" placeholder="12345" style="max-width:190px">
        <div class="hint">Verified locally to confirm the callsign is yours. Never stored, never sent.</div>
      </div>
      <?php else: ?>
        <p class="small"><span class="tag tag-vfd">verified</span> Your callsign ownership is confirmed for this session.</p>
      <?php endif; ?>
    </div>
  </div>

  <div class="card"><div class="card-body center">
    <button type="submit" class="btn btn-primary btn-lg btn-block">Save</button>
  </div></div>
  </form>
</div>

<script src="assets/hammap.js"></script>
<script>
(function () {
  var STATION = { lat: <?= json_encode((float)$cfg['lat']) ?>,
                  lon: <?= json_encode((float)$cfg['lon']) ?>,
                  label: <?= json_encode($cfg['object_name']) ?> };
  var $ = function (i) { return document.getElementById(i); };
  var latIn = $('lat'), lonIn = $('lon'), hud = $('mapHud'), gridOut = $('gridOut');

  var map = HamMap.create($('pickMap'), {
    station: STATION, zoom: 11,
    tileUrl: <?= $tileUrl ? json_encode($tileUrl) : 'null' ?>,
    markerLat: <?= $me['lat'] !== null && $me['lat'] !== '' ? json_encode((float)$me['lat']) : 'null' ?>,
    markerLon: <?= $me['lon'] !== null && $me['lon'] !== '' ? json_encode((float)$me['lon']) : 'null' ?>,
    onPick: function (la, lo) { show(la, lo); }
  });
  $('mZoomIn').onclick = function () { map.zoomBy(1); };
  $('mZoomOut').onclick = function () { map.zoomBy(-1); };
  $('mHome').onclick = function () { map.homeToStation(); };
  $('mSave').onclick = function () {
    var b = this; b.disabled = true;
    var legend = [{ label: STATION.label, color: '#9c2b1e', sub: '  gateway' }];
    if (map.marker) {
      legend.push({ label: <?= json_encode($me['call']) ?>, color: '#1f5b86',
                    sub: '  ' + HamMap.grid(map.marker.lat, map.marker.lon) });
    }
    map.savePNG(STATION.label + '-map-' + HamMap.stamp() + '.png',
      { title: STATION.label, subtitle: <?= json_encode($cfg['site_title']) ?>, legend: legend })
      .then(function () { b.disabled = false; })
      .catch(function (e) { b.disabled = false; hud.textContent = e.message; });
  };

  function show(la, lo) {
    latIn.value = HamMap.dm(la, true);
    lonIn.value = HamMap.dm(lo, false);
    var km = HamMap.distance(STATION.lat, STATION.lon, la, lo);
    var bg = HamMap.bearing(STATION.lat, STATION.lon, la, lo);
    hud.innerHTML = '<b>' + HamMap.dm(la, true) + '</b><br><b>' + HamMap.dm(lo, false) + '</b>';
    gridOut.textContent = 'Grid ' + HamMap.grid(la, lo) + '  ·  ' + km.toFixed(1) +
                          ' km ' + HamMap.compass(bg) + ' of ' + STATION.label;
  }
  $('clearLoc').onclick = function () {
    latIn.value = ''; lonIn.value = ''; map.marker = null; map.draw();
    gridOut.textContent = ''; $('aprsOpt').checked = false;
  };
  $('gpsBtn').onclick = function () {
    var b = this; b.disabled = true; b.textContent = 'Reading GPS…';
    navigator.geolocation.getCurrentPosition(function (p) {
      map.setMarker(p.coords.latitude, p.coords.longitude, false);
      map.panTo(p.coords.latitude, p.coords.longitude, 13);
      show(p.coords.latitude, p.coords.longitude);
      b.disabled = false; b.textContent = 'Use my device GPS';
    }, function () { b.disabled = false; b.textContent = 'Use my device GPS'; },
      { enableHighAccuracy: true, timeout: 15000 });
  };
  <?php if ($me['lat'] !== null && $me['lat'] !== ''): ?>
  show(<?= json_encode((float)$me['lat']) ?>, <?= json_encode((float)$me['lon']) ?>);
  map.fitAll();
  <?php endif; ?>
})();
</script>
<?php page_foot(); ?>
