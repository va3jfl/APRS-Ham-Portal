<?php
/**
 * portal.php -- the station page an operator lands on after signing in.
 *
 * Left  : live roster of everyone on the air (click for messaging / files).
 * Right : station info, the network guide, the map, and your APRS status.
 */

define('PORTAL_ROOT', __DIR__);
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/layout.php';
require_once __DIR__ . '/lib/tools.php';
require_once __DIR__ . '/lib/tiles.php';
require_once __DIR__ . '/lib/health.php';

if (!config_is_setup()) { header('Location: index.php'); exit; }
$me   = require_login();
$cfg  = config_load();
$gw   = beacon_health();
$live = sessions_live();
$csrf = csrf_token();
$tileUrl = tile_client_url();
$tileProv = tile_provider();

$myPacket = null;
if (!empty($me['aprs_opt']) && $me['lat'] !== null) {
    $myPacket = aprs_user_packet($me, $cfg);
}
$stationPacket = aprs_station_packet($cfg);
$bstate = beacon_state();
$myTools   = tools_visible($me);
$featured  = array_values(array_filter($myTools, function ($t) { return $t['featured']; }));
$studio    = tool_by_id('studio');
$studioOn  = ($studio && $studio['enabled']);
$drop      = tool_by_id('filedrop');
$dropOn    = ($drop && $drop['enabled']);

$distTxt = '';
if ($me['lat'] !== null) {
    $km = geo_distance_km($cfg['lat'], $cfg['lon'], $me['lat'], $me['lon']);
    $bg = geo_bearing($cfg['lat'], $cfg['lon'], $me['lat'], $me['lon']);
    $distTxt = sprintf('%.1f km %s of %s', $km, geo_compass($bg), $cfg['object_name']);
}

page_head('Station', array('live_count' => count($live), 'me' => $me));
?>
<div class="wrap">

<?php if (isset($_GET['welcome'])): ?>
  <div class="notice notice-ok">
    <strong>You are on the air, <?= h($me['call']) ?>.</strong>
    <?= $me['lat'] !== null ? 'Position locked in &mdash; ' . h($distTxt) . '.' : 'No position set &mdash; you can add one any time from the Map tab.' ?>
    <?= !empty($me['aprs_opt']) ? ' Your position is being gated to APRS through ' . h($cfg['object_name']) . '.' : '' ?>
  </div>
<?php endif; ?>

<div class="grid-portal">

  <!-- =========================== SIDEBAR =========================== -->
  <aside class="roster">
    <div class="card" style="margin-bottom:14px">
      <div class="card-head">
        <h2>On the air</h2>
        <div class="spacer"></div>
        <span class="chip off" id="rosterCount" style="border-color:var(--rule-2);color:var(--muted);background:transparent">
          <span class="dot" style="background:var(--green)"></span><?= count($live) ?>
        </span>
      </div>

      <div class="roster-item" data-call="*ALL" id="allItem" style="border-bottom:1px solid var(--rule)">
        <div class="avatar" style="background:var(--ink-2)">ALL</div>
        <div class="roster-main">
          <div class="roster-call">Everyone</div>
          <div class="roster-sub">Open channel &mdash; all operators</div>
        </div>
        <div class="roster-right"><span class="badge" id="allBadge" style="display:none">0</span></div>
      </div>

      <ul class="roster-list" id="rosterList">
        <li class="roster-empty">Loading&hellip;</li>
      </ul>
    </div>

    <div class="card">
      <div class="card-head"><h2>Your station</h2></div>
      <div class="card-body" style="padding:13px 15px">
        <div style="margin-bottom:10px">
          <span class="plate lg me"><?= h($me['call']) ?></span>
          <?php if (!empty($me['verified'])): ?><span class="tag tag-vfd" style="vertical-align:middle">verified</span><?php endif; ?>
          <?php if (!empty($me['aprs_opt'])): ?><span class="tag tag-aprs" style="vertical-align:middle">on aprs</span><?php endif; ?>
        </div>
        <dl class="kv">
          <dt>IP</dt><dd class="copyable" data-copy="<?= h($me['ip']) ?>"><?= h($me['ip']) ?></dd>
          <?php if ($me['mac']): ?><dt>MAC</dt><dd><?= h($me['mac']) ?></dd><?php endif; ?>
          <?php if ($me['lat'] !== null): ?>
            <dt>Grid</dt><dd id="myGrid"><?= h($me['grid']) ?></dd>
            <dt>Range</dt><dd id="myRange"><?= h($distTxt) ?></dd>
          <?php else: ?>
            <dt>Position</dt><dd class="muted">not set</dd>
          <?php endif; ?>
          <dt>Since</dt><dd><?= gmdate('H:i', $me['login_at']) ?>Z</dd>
        </dl>
        <label class="check" style="margin:12px 0 0">
          <input type="checkbox" id="gpsFollow" <?= !empty($me['gps_follow']) ? 'checked' : '' ?>>
          <span><strong>Follow my GPS</strong><br>
          <span class="muted small">While this page is open, your position here and on APRS
          tracks your device as you move.</span></span>
        </label>
        <a href="edit.php" class="btn btn-sm btn-block" style="margin-top:12px">Edit my details</a>
      </div>
    </div>
  </aside>

  <!-- ============================ MAIN ============================= -->
  <main>

    <!-- operator conversation pane (hidden until you pick someone) -->
    <div class="card" id="opPane" style="display:none">
      <div class="op-head">
        <div class="avatar" id="opAvatar" style="background:#888">--</div>
        <div style="flex:1;min-width:0">
          <div><span class="plate lg" id="opCall">--</span> <span id="opTags"></span></div>
          <div class="small muted" id="opSub" style="margin-top:4px"></div>
        </div>
        <button class="btn btn-sm" id="opClose" type="button">Close</button>
      </div>

      <dl class="op-facts" id="opFacts"></dl>

      <div class="chat">
        <div class="chat-log" id="chatLog">
          <div class="chat-empty">No messages yet.</div>
        </div>
        <div class="pending-file" id="pendingFile" style="display:none">
          <span id="pendingName"></span>
          <button type="button" class="btn btn-sm" id="pendingCancel">Remove</button>
        </div>
        <form class="chat-form" id="chatForm">
          <input type="file" id="fileInput" style="display:none">
          <?php if (!empty($cfg['allow_files'])): ?>
          <button type="button" class="attach-btn" id="attachBtn" title="Send a file">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
              <path d="M21.4 11.05 12.2 20.2a5.5 5.5 0 0 1-7.8-7.8l9.2-9.1a3.7 3.7 0 0 1 5.2 5.2l-9.2 9.2a1.8 1.8 0 0 1-2.6-2.6l8.5-8.5"/>
            </svg>
          </button>
          <?php endif; ?>
          <textarea id="chatInput" rows="1" placeholder="Message&hellip;  (Enter to send, Shift+Enter for a new line)" maxlength="2000"></textarea>
          <button type="submit" class="btn btn-primary" id="chatSend">Send</button>
        </form>
      </div>
    </div>

    <!-- tabs -->
    <div class="card">
      <div class="tabs" id="tabs">
        <button class="on" data-tab="station">Station</button>
        <button data-tab="network">Using the network</button>
        <button data-tab="tools">Tools<?= count($myTools) ? ' <span class="muted" style="font-weight:400">(' . count($myTools) . ')</span>' : '' ?></button>
        <button data-tab="map">Map</button>
        <button data-tab="aprs">APRS</button>
        <button data-tab="help">Help</button>
      </div>

      <!-- ---------------------- STATION ---------------------- -->
      <div class="tabpane on" data-pane="station">
        <div class="card-body">
          <h2 style="font-size:1.35rem"><?= h($cfg['site_title']) ?></h2>
          <p><?= h($cfg['welcome_note']) ?></p>

          <div class="op-facts" style="margin:18px 0;border-radius:5px;overflow:hidden;border:1px solid var(--rule)">
            <div class="fact"><dt>Station</dt><dd><?= h($cfg['object_name']) ?></dd></div>
            <div class="fact"><dt>Sysop</dt><dd><?= h($cfg['sysop_call']) ?></dd></div>
            <div class="fact"><dt>Band</dt><dd><?= h($cfg['network_band']) ?></dd></div>
            <?php if ($cfg['network_ssid'] !== ''): ?><div class="fact"><dt>SSID</dt><dd><?= h($cfg['network_ssid']) ?></dd></div><?php endif; ?>
            <div class="fact"><dt>Position</dt><dd><?= format_dm($cfg['lat'], true) ?> <?= format_dm($cfg['lon'], false) ?></dd></div>
            <div class="fact"><dt>Grid</dt><dd><?= h(maidenhead($cfg['lat'], $cfg['lon'])) ?></dd></div>
            <div class="fact"><dt>Your IP</dt><dd class="copyable" data-copy="<?= h($me['ip']) ?>"><?= h($me['ip']) ?></dd></div>
          </div>

          <?php if (count($featured)): ?>
            <h3>Station services</h3>
            <div class="tools" style="margin-bottom:22px">
              <?php foreach ($featured as $t): ?>
                <a class="tool <?= $t['id'] === 'studio' ? 'studio' : h($t['icon']) ?>"
                   href="<?= h(tool_url($t, $me)) ?>"
                   <?= $t['newtab'] ? 'target="_blank" rel="noopener"' : '' ?>>
                  <span class="tool-ic"><?= tool_icon($t['icon']) ?></span>
                  <span class="tool-body">
                    <h4><?= h($t['name']) ?>
                      <?php if ($t['badge']): ?><span class="tag tag-aprs"><?= h($t['badge']) ?></span><?php endif; ?>
                    </h4>
                    <p><?= h($t['blurb']) ?></p>
                    <span class="tool-go">Open<?= $t['newtab'] ? ' in a new tab' : '' ?> &rarr;</span>
                  </span>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <h3>How this works</h3>
          <ol class="steps">
            <li><strong>You are already connected.</strong>
              Your device holds a real IP address on this network. Everything below runs over
              plain TCP/IP over the 900&nbsp;MHz link.</li>
            <li><strong>Signing in identifies you to other operators.</strong>
              Your callsign on the roster tells them you are here and reachable. There is no
              password on the local network and no account.</li>
            <li><strong>Talk to anyone directly.</strong>
              Pick an operator on the left for messaging and file transfer through this portal,
              or grab their IP address and connect to them peer-to-peer with whatever tool you like.</li>
            <li><strong>Optionally show up on APRS.</strong>
              <?= h($cfg['object_name']) ?> gates opted-in operators to the worldwide APRS network,
              with this station shown as the hop that heard you.</li>
          </ol>

          <div class="notice notice-info" style="margin-top:20px">
            <strong>Amateur radio rules still apply.</strong>
            This is an amateur station operating under
            <?= h($cfg['sysop_call']) ?>. No encryption of the content of communications,
            no business traffic, no broadcasting, no third-party traffic to countries
            without an agreement. Identify with your callsign.
          </div>
        </div>
      </div>

      <!-- ---------------------- NETWORK ---------------------- -->
      <div class="tabpane" data-pane="network">
        <div class="card-body">
          <h2>Using regular IP services with each other</h2>
          <p>
            <strong>You are on a real IP network with other operators.</strong> Anything two
            computers can do over a LAN works here, directly between machines, with no server in
            the middle and nothing touching the internet. The portal's own chat and file transfer
            are a convenience on top of that.
          </p>
          <p>
            Every signed-in operator's IP address is listed on their card in the roster. Copy it,
            point your software at it, done.
          </p>

          <h3>Who is reachable right now</h3>
          <div style="border:1px solid var(--rule);border-radius:5px;overflow:hidden;margin-bottom:22px">
            <table class="tbl">
              <thead><tr><th>Callsign</th><th>IP address</th><th>Name</th><th>Rig</th></tr></thead>
              <tbody id="ipTable"><tr><td colspan="4" class="muted">Loading&hellip;</td></tr></tbody>
            </table>
          </div>

          <h3>Start here: prove the path</h3>
          <p class="small muted">Open a terminal (Command Prompt on Windows, Terminal on Mac/Linux) and try these against another operator's IP.</p>
<pre class="term"><span class="c"># Is the other station reachable?</span>
<span class="p">$</span> <b>ping <span class="peer-ip">an operator's IP</span></b>

<span class="c"># How many hops, and where is the latency?</span>
<span class="p">$</span> <b>traceroute <span class="peer-ip">an operator's IP</span></b>      <span class="c">(tracert on Windows)</span>

<span class="c"># What is listening on their machine?</span>
<span class="p">$</span> <b>nmap -F <span class="peer-ip">an operator's IP</span></b>
</pre>

          <h3>Share a folder in ten seconds</h3>
          <p class="small muted">
            Almost every machine already has Python. This turns any folder into a web server
            that the other operators can browse.
          </p>
<pre class="term"><span class="c"># On your machine, in the folder you want to share:</span>
<span class="p">$</span> <b>python3 -m http.server 8080</b>

<span class="c"># Everyone else, in a browser:</span>
    <b>http://YOUR-IP:8080/</b>
</pre>
          <p class="small muted">
            Useful for passing around a log file, a photo, a firmware image or a PDF.
          </p>

          <h3>Services worth running on a network like this</h3>
          <div class="svc" style="margin-bottom:22px">
            <div class="svc-item">
              <h4>SSH &amp; SFTP</h4><span class="port">TCP 22</span>
              <p>Remote shell and file copy. <code>ssh user@<span class="peer-ip">their IP</span></code>
                 or <code>scp file user@<span class="peer-ip">their IP</span>:</code>.</p>
            </div>
            <div class="svc-item">
              <h4>Web servers</h4><span class="port">TCP 80 / 8080</span>
              <p>Host a page, a wiki, a Grafana dashboard, a webcam view, or the Python
                 one-liner above.</p>
            </div>
            <div class="svc-item">
              <h4>Windows / SMB file shares</h4><span class="port">TCP 445</span>
              <p>Right-click a folder &rarr; Share. Others open
                 <code>\\<span class="peer-ip">their IP</span>\share</code>. Works with Samba on
                 Linux and macOS.</p>
            </div>
            <div class="svc-item">
              <h4>Mumble voice</h4><span class="port">TCP/UDP 64738</span>
              <p>Low-bandwidth voice chat. One operator runs murmur, everyone else connects
                 to it.</p>
            </div>
            <div class="svc-item">
              <h4>SIP / VoIP</h4><span class="port">UDP 5060</span>
              <p>Point two softphones at each other directly, or run a small Asterisk box
                 and hand out extensions to the network.</p>
            </div>
            <div class="svc-item">
              <h4>Remote rig control</h4><span class="port">TCP 4532 / 12345</span>
              <p><code>rigctld</code> (Hamlib) and <code>flrig</code> both speak plain TCP.
                 Let another operator tune your radio, or run yours from the kitchen.</p>
            </div>
            <div class="svc-item">
              <h4>Fldigi &amp; WSJT-X</h4><span class="port">TCP 7362 / UDP 2237</span>
              <p>Fldigi's XML-RPC interface and WSJT-X's UDP broadcasts both travel fine over
                 IP. Share decodes, or drive a remote modem.</p>
            </div>
            <div class="svc-item">
              <h4>AX.25 over IP</h4><span class="port">UDP 10093</span>
              <p>AXIP / AXUDP tunnels link packet nodes across an IP path. Bridge this WiFi
                 to a 2&nbsp;m packet network.</p>
            </div>
            <div class="svc-item">
              <h4>Winlink (Pat)</h4><span class="port">TCP 8080</span>
              <p>Run Pat in web mode and share the interface, or peer two stations for
                 message forwarding without any internet at all.</p>
            </div>
            <div class="svc-item">
              <h4>APRS clients</h4><span class="port">TCP 14580</span>
              <p>Point YAAC, Xastir or APRSIS32 at this gateway's IP to see and send APRS
                 without your own internet connection.</p>
            </div>
            <div class="svc-item">
              <h4>Video &amp; ATV</h4><span class="port">RTSP 554</span>
              <p>An IP camera on the tower, an RTSP stream from a shack PC, or an
                 ffmpeg feed of the workbench.</p>
            </div>
            <div class="svc-item">
              <h4>Remote desktop</h4><span class="port">VNC 5900 / RDP 3389</span>
              <p>Full desktop of the shack computer, when a terminal is not enough.</p>
            </div>
            <div class="svc-item">
              <h4>NTP time</h4><span class="port">UDP 123</span>
              <p>With no internet, one GPS-disciplined machine can serve accurate time to
                 everyone. FT8 and other timed modes need it.</p>
            </div>
            <div class="svc-item">
              <h4>Netcat, for anything</h4><span class="port">any port</span>
              <p><code>nc -l -p 9000 &gt; got.bin</code> on one end,
                 <code>nc <span class="peer-ip">their IP</span> 9000 &lt; send.bin</code> on the other.</p>
            </div>
          </div>

          <h3>Finding each other without typing IPs</h3>
          <p class="small">
            Most machines announce themselves over mDNS/Bonjour. If another operator's computer
            announces a name, you can <code>ping thatname.local</code> instead of using their
            address. macOS and modern Linux do this out of the box; Windows
            needs Bonjour installed.
          </p>

          <div class="notice notice-warn">
            <strong>If someone cannot reach your service, check your firewall first.</strong>
            Windows blocks inbound connections by default and will treat this WiFi as a
            &ldquo;public&rdquo; network. Set the connection to Private, or add an inbound rule for
            the port you are using. On Linux check <code>ufw</code> or <code>firewalld</code>.
            On macOS, System Settings &rarr; Network &rarr; Firewall.
          </div>

          <div class="notice notice-info">
            <strong>What this network is not.</strong>
            This is a local amateur network, not an internet connection. Unless the sysop has
            said otherwise, there is no route off this segment. Amateur rules also forbid
            obscuring the meaning of your communications, so treat everything you send here as
            public and in the clear.
          </div>
        </div>
      </div>

      <!-- ---------------------- TOOLS ---------------------- -->
      <div class="tabpane" data-pane="tools">
        <div class="card-body">
          <h2>Tools running on this station</h2>
          <p>
            These are hosted right here on <span class="plate"><?= h($cfg['object_name']) ?></span>,
            not out on the internet. They work whether or not the gateway has a link to the
            outside world.
          </p>

          <?php if (!count($myTools)): ?>
            <p class="muted">No tools are configured yet.</p>
          <?php else: ?>
            <div class="tools" style="margin-bottom:26px">
              <?php foreach ($myTools as $t): ?>
                <a class="tool <?= $t['id'] === 'studio' ? 'studio' : h($t['icon']) ?>"
                   href="<?= h(tool_url($t, $me)) ?>"
                   <?= $t['newtab'] ? 'target="_blank" rel="noopener"' : '' ?>>
                  <span class="tool-ic"><?= tool_icon($t['icon']) ?></span>
                  <span class="tool-body">
                    <h4><?= h($t['name']) ?>
                      <?php if ($t['badge']): ?><span class="tag tag-aprs"><?= h($t['badge']) ?></span><?php endif; ?>
                    </h4>
                    <p><?= h($t['blurb']) ?></p>
                    <span class="tool-url"><?= h($t['url']) ?></span>
                    <span class="tool-go">Open<?= $t['newtab'] ? ' in a new tab' : '' ?> &rarr;</span>
                  </span>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <?php if ($studioOn): ?>
          <hr>
          <h2>Ham Radio Studio &mdash; work each other with no radio at all</h2>
          <p>
            The Studio's <strong>Online Link</strong> pairs two browsers with a point-to-point
            Opus audio link. Over this WiFi that means two operators here can work each other in
            any digital mode &mdash; <span class="mono">CW</span>, <span class="mono">RTTY</span>,
            <span class="mono">PSK31</span>, <span class="mono">Hellschreiber</span>,
            <span class="mono">Olivia</span>, <span class="mono">SSTV</span> &mdash; without a
            transmitter, an antenna, or a single watt on the air. The 900&nbsp;MHz link carries
            the audio; everything else behaves exactly like a real contact.
          </p>

          <div class="chain">
            <b>one side creates a link</b><span class="arw">&rarr;</span>
            <b>sends the URL</b><span class="arw">&rarr;</span>
            <b>other side joins</b><span class="arw">&rarr;</span>
            <b>one picks TX, one picks RX</b>
          </div>
          <p class="small muted">
            Paste the link straight into the message panel on the left &mdash; that is the quickest
            way to hand it to whoever you want to work. Whatever you send from a mode tab arrives
            as hi-fi Opus and decodes on the far end.
          </p>

          <div class="row" style="gap:16px">
            <div class="svc-item" style="flex:1 1 260px">
              <h4>Channel simulator</h4>
              <p>Add noise floor, QSB fading, QRN crashes, hum and filters, so the link behaves
                 like a real band rather than a clean patch.</p>
            </div>
            <div class="svc-item" style="flex:1 1 260px">
              <h4>Virtual rig propagation</h4>
              <p>Live NOAA solar data plus both stations' locations, band, power and antennas
                 decide whether the signal would have made the trip.</p>
            </div>
          </div>

          <p class="small" style="margin-top:14px">
            Useful for learning a mode you have not run before, getting a new operator their
            first digital contact, or testing a decoder chain before using it on HF. It also
            works as an ordinary soundcard digital-modes suite if you wire a radio to it, with a
            waterfall, log, grayline and space weather.
          </p>

          <div class="notice notice-ok">
            <strong>Your station details come across automatically.</strong>
            Opening the Studio from this page hands it your callsign
            <span class="mono"><?= h($me['call']) ?></span><?php if ($me['grid']): ?>,
            grid <span class="mono"><?= h($me['grid']) ?></span> and your coordinates<?php endif; ?>
            &mdash; which is also what the propagation model needs to place you.
          </div>

          <p class="small muted">
            One caveat: the grayline map and the space-weather figures come from NOAA, so those
            two panels need the gateway to pass them through. The modes, the waterfall and the
            Online Link itself all run entirely between browsers.
          </p>
          <?php endif; ?>

          <?php if ($dropOn): ?>
          <hr>
          <h2>Moving big files</h2>
          <p>
            The message panel on this portal will carry a file up to
            <?= (int)$cfg['max_upload_mb'] ?>&nbsp;MB, and it stores it here on the gateway so the
            other operator can collect it later even if they were not online when you sent it.
            That suits a log file or a photo.
          </p>
          <p>
            For anything large &mdash; a firmware image, a night of SDR recordings, a video of the
            tower work &mdash; use <a href="<?= h(tool_url($drop, $me)) ?>"
            <?= $drop['newtab'] ? 'target="_blank" rel="noopener"' : '' ?>><strong><?= h($drop['name']) ?></strong></a>
            instead. It opens a direct browser-to-browser connection over this WiFi and streams the
            file across it. Nothing is uploaded to the gateway first, so there is no size limit
            beyond what your own browser can handle, and the transfer runs at the full speed of
            the link rather than twice through the gateway's disk.
          </p>

          <div class="chain">
            <b><?= h($me['call']) ?>'s browser</b><span class="arw">&rarr;</span>
            <b><?= h($cfg['network_band']) ?> WiFi</b><span class="arw">&rarr;</span>
            <b>their browser</b>
          </div>

          <p class="small muted">
            Both ends need the page open while the transfer runs &mdash; close the tab and it stops.
            The connection is encrypted by WebRTC's own DTLS whether you ask for it or not; that
            is transport security between two browsers, not a way to obscure the meaning of an
            amateur transmission, so the usual rules still apply to what you send.
          </p>
          <?php elseif ($drop): ?>
          <hr>
          <h2>Moving big files</h2>
          <p class="small muted">
            Direct browser-to-browser file transfer is configured but not switched on yet.
            For now, files up to <?= (int)$cfg['max_upload_mb'] ?>&nbsp;MB go through the message
            panel, or share an IP address and use one of the methods on the
            <strong>Using the network</strong> tab.
          </p>
          <?php endif; ?>

          <hr>
          <h3>Missing something?</h3>
          <p class="small muted">
            <span class="plate"><?= h($cfg['sysop_call']) ?></span> can add any local service
            to this page &mdash; a wiki, a webcam, Pat, a file dump, a repeater controller.
            Message <?= h($cfg['sysop_call']) ?> on the open channel and ask.
          </p>
        </div>
      </div>

      <!-- ---------------------- MAP ---------------------- -->
      <div class="tabpane" data-pane="map">
        <div class="card-body">
          <h2>Everyone on the map</h2>
          <p class="small muted">
            Operators who set a position appear here with their path back to
            <span class="plate"><?= h($cfg['object_name']) ?></span>.

          </p>
          <div class="mapbox">
            <canvas id="netMap"></canvas>
            <div class="map-tools">
              <button type="button" id="nZoomIn">+</button>
              <button type="button" id="nZoomOut">&minus;</button>
              <button type="button" id="nHome" style="font-size:11px">&#9650;</button>
              <button type="button" id="nSave" title="Save this map as a PNG image"><svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="M7 10l5 5 5-5"/><path d="M12 15V3"/></svg></button>
            </div>
            <div class="map-hud" id="netHud"></div>
          </div>
          <div class="map-legend">
            <span><i style="background:#9c2b1e"></i>Station</span>
            <span><i style="background:#1f5b86"></i>Operators with a position</span>
            <?php if ($tileUrl && $tileProv['attr']): ?>
              <span style="font-size:.7rem"><?= h($tileProv['attr']) ?></span>
            <?php endif; ?>
            <span class="spacer" style="flex:1"></span>
            <button type="button" class="btn btn-sm" id="nSaveBig">Save this map as a PNG</button>
          </div>
          <?php if ($me['lat'] === null): ?>
            <div class="notice notice-warn" style="margin-top:16px">
              You have not set a position, so you are not on this map.
              <a href="edit.php">Add one now</a>.
            </div>
          <?php endif; ?>
        </div>
      </div>

      <!-- ---------------------- APRS ---------------------- -->
      <div class="tabpane" data-pane="aprs">
        <div class="card-body">
          <h2>APRS gateway</h2>
          <p>
            This station beacons itself to the worldwide APRS network and can gate your
            position too. The path is what makes it interesting: your packet is presented as
            <em>heard by <?= h($cfg['object_name']) ?></em> and gated from there, so the 900&nbsp;MHz
            WiFi link shows up on the map as a real hop instead of a plain internet position.
          </p>

          <div class="hop">
            <div class="hop-node"><b><?= h($me['call']) ?></b><small>you</small></div>
            <div class="hop-link"><span><?= h($cfg['network_band']) ?> WiFi</span></div>
            <div class="hop-node station"><b><?= h($cfg['object_name']) ?></b><small>gateway</small></div>
            <div class="hop-link"><span>TCP/IP</span></div>
            <div class="hop-node cloud"><b>APRS&#8209;IS</b><small>the world</small></div>
          </div>

          <p class="small" style="margin:0 0 12px">
            <strong>Gateway status:</strong>
            <?php if ($gw['state'] === 'on'): ?>
              on the air. <?= h($gw['detail']) ?>
            <?php else: ?>
              not currently beaconing. Positions are queued and go out when it is back.
            <?php endif; ?>
          </p>
          <h3>This station's beacon</h3>
          <div class="pkt"><?= h($stationPacket) ?></div>
          <p class="small muted" style="margin-top:8px">
            Sent every <?= (int)$cfg['beacon_every'] ?> seconds.
            <?php if ((int)$bstate['last_beacon'] > 0): ?>
              Last transmitted <?= h(human_ago($bstate['last_beacon'])) ?>
              (<?= (int)$bstate['count'] ?> packets total).
            <?php else: ?>
              Not yet transmitted this session.
            <?php endif; ?>
          </p>

          <h3 style="margin-top:22px">Your packet</h3>
          <?php if ($myPacket): ?>
            <div class="pkt"><?= h($myPacket) ?></div>
            <p class="small muted" style="margin-top:8px">
              <?php if ((int)$me['last_gated'] > 0): ?>
                Last gated <?= h(human_ago($me['last_gated'])) ?>.
              <?php else: ?>
                Queued &mdash; it goes out on the next beacon cycle.
              <?php endif; ?>
              Repeats about every <?= h(format_every($cfg['user_every'])) ?> while you are
              signed in, and a change of position goes out on the next cycle rather than
              waiting for the interval.
            </p>
            <p class="small">
              Read that path from left to right:
              <span class="mono"><?= h($me['call']) ?></span> was heard by
              <span class="mono"><?= h(normalize_call($cfg['object_name'])) ?>*</span>
              (the asterisk means that hop was used), and
              <span class="mono">qAR,<?= h(aprs_login_call($cfg)) ?></span> says which gateway
              put it onto APRS-IS. Look yourself up on
              <span class="mono">aprs.fi/<?= h($me['call']) ?></span> once the internet is back
              in reach.
            </p>
          <?php elseif ($me['lat'] === null): ?>
            <div class="notice notice-warn">
              You have no position set, so there is nothing to gate.
              <a href="edit.php">Set your location</a> and turn on APRS.
            </div>
          <?php else: ?>
            <div class="notice notice-info">
              You have not opted in to APRS gating.
              <a href="edit.php">Turn it on</a> if you would like this station to put you on the map.
              <?php if (!empty($cfg['require_passcode'])): ?>
                This gateway requires your APRS passcode first.
              <?php endif; ?>
            </div>
          <?php endif; ?>

          <hr>
          <h3>Point your own APRS software here</h3>
          <p class="small">
            An APRS client that speaks APRS-IS can use this gateway as its server, so YAAC,
            Xastir, APRSIS32 or aprsdroid will work over this WiFi with no internet of your own.
            Point it at the gateway address on port <span class="mono">14580</span>. Ask
            <span class="plate"><?= h($cfg['sysop_call']) ?></span> whether that service is running &mdash;
            it is a separate daemon from this portal.
          </p>
        </div>
      </div>

      <!-- ---------------------- HELP ---------------------- -->
      <div class="tabpane" data-pane="help">
        <div class="card-body">
          <h2>Questions people actually ask</h2>

          <h3>Do I need a password?</h3>
          <p>No. Not for the WiFi, not for this page. Your callsign is your identity here.
             The only optional secret is your APRS passcode, and that is used purely to
             prove the callsign belongs to you.</p>

          <h3>Where does my APRS passcode go?</h3>
          <p>Nowhere. It is checked on this box against the standard published algorithm,
             which needs no network at all, and then discarded. It is not written to disk,
             not logged, and not transmitted. Only a &ldquo;verified&rdquo; flag survives.
             When this station gates your position it does so under its own credentials,
             the same way any RF iGate gates a packet it hears.</p>

          <h3>Can I get to the internet through this?</h3>
          <p>Not unless the sysop says so. This network connects operators to each other
             rather than to the wider internet.</p>

          <h3>Is my traffic private?</h3>
          <p>Treat it as public. This is radio and it is unencrypted, and amateur regulations
             prohibit obscuring the meaning of your transmissions. Anything you send here can be
             received by anyone in range.</p>

          <h3>How long does my sign-in last?</h3>
          <p><?= (int)round(((int)$cfg['session_ttl']) / 3600) ?> hours, refreshed while this page
             is open. Once it expires you drop off the roster and any APRS gating stops.</p>

          <h3>Someone cannot reach my computer.</h3>
          <p>This is usually a firewall. See the note at the bottom of the
             <strong>Using the network</strong> tab.</p>

          <h3>Who runs this?</h3>
          <p><span class="plate"><?= h($cfg['sysop_call']) ?></span>
             <?= h($cfg['sysop_name']) ?><?= $cfg['station_qth'] !== '' ? ' in ' . h($cfg['station_qth']) : '' ?>.
             Questions go to the open channel.</p>
        </div>
      </div>
    </div>

  </main>
</div>
</div>

<script src="assets/hammap.js"></script>
<script>
window.PORTAL = {
  me:      <?= json_encode($me['call']) ?>,
  csrf:    <?= json_encode($csrf) ?>,
  station: {
    lat:   <?= json_encode((float)$cfg['lat']) ?>,
    lon:   <?= json_encode((float)$cfg['lon']) ?>,
    label: <?= json_encode($cfg['object_name']) ?>
  },
  tiles:   <?= $tileUrl ? json_encode($tileUrl) : 'null' ?>,
  maxUpload: <?= (int)$cfg['max_upload_mb'] ?>,
  allowFiles: <?= !empty($cfg['allow_files']) ? 'true' : 'false' ?>,
  allowChat:  <?= !empty($cfg['allow_chat']) ? 'true' : 'false' ?>,
  gpsFollow:  <?= !empty($me['gps_follow']) ? 'true' : 'false' ?>
};
</script>
<script src="assets/portal.js"></script>
<?php page_foot(); ?>
