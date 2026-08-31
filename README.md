# HamPortal

A welcome portal and APRS iGate for amateur-radio WiFi networks. Plain PHP,
flat files, no database, no cron, no command line. Runs on a Windows or Linux
web server. Written for **VA3JFL-W**, an open 900 MHz network in Cochrane,
Ontario, and built so any ham can run it: enter your callsign and position once,
and everything follows.

## Screenshots

<table>
  <tr>
    <td width="50%" align="center">
      <b>Welcome & Sign-In Portal</b><br>
      <img src="screenshots/welcome%20Page.png" alt="Welcome Page" width="100%">
    </td>
    <td width="50%" align="center">
      <b>APRS Setup & Opt-In</b><br>
      <img src="screenshots/welcome%20Page%202.png" alt="Welcome Page 2" width="100%">
    </td>
  </tr>
  <tr>
    <td width="50%" align="center">
      <b>Portal Features & Tools</b><br>
      <img src="screenshots/welcome%20Page%203.png" alt="Welcome Page 3" width="100%">
    </td>
    <td width="50%" align="center">
      <b>Beacon Kiosk Screen</b><br>
      <img src="screenshots/4-beacon-page.png" alt="Beacon Page" width="100%">
    </td>
  </tr>
  <tr>
    <td width="50%" align="center">
      <b>Sysop Console & Logs</b><br>
      <img src="screenshots/1-console.png" alt="Sysop Console" width="100%">
    </td>
    <td width="50%" align="center">
      <b>APRS Gateway Settings</b><br>
      <img src="screenshots/2-aprs-tab.png" alt="APRS Tab" width="100%">
    </td>
  </tr>
  <tr>
    <td width="50%" align="center">
      <b>Station Position Coordinates</b><br>
      <img src="screenshots/3-station-map.png" alt="Station Map" width="100%">
    </td>
    <td width="50%" align="center">
      <b>Live Operator Map</b><br>
      <img src="screenshots/5-maptab2.png" alt="Operator Map" width="100%">
    </td>
  </tr>
</table>
<br>





**This is not network authentication.** Your captive portal decides who gets on
the WiFi; (A simple user provided wildcard DNS static entry can do the job) it just redirects the browser here. HamPortal is the *welcome page* 
where an operator says who they are, where they are, and whether they'd like
your station to put them on APRS.

Throughout this file the station is called `{CALL}-W`; on your install it will
read as your own callsign.

## What it does

**The welcome page** (`index.php`) asks for three things, in order:

1. **A callsign.** No password. That is the whole login. Optional name, rig and
   status message.
2. **A position.** Typed as decimal or degrees-and-minutes, clicked on a map, or
   read from the device's GPS. The map is drawn from scratch on a canvas, so it
   works with **no internet at all**  Coordinate graticule, range rings from the
   station, live distance and bearing.
3. **An APRS passcode — optional.** Used *only* to confirm the callsign belongs to
   the person typing it. It is checked on your box with the standard published
   algorithm, needs no network, is never stored and never transmitted. Operators
   who supply it get a `verified` mark.

**The station page** (`portal.php`) is what they land on:

- A live sidebar of every signed-in operator, with distance and bearing.
- Click anyone for direct messaging, file transfer, and the useful bit —
  **their IP address**.
- A tab explaining how to use ordinary TCP/IP services between each other: SSH,
  web servers, SMB shares, Mumble, SIP, `rigctld`, fldigi, WSJT-X, AX.25 over IP,
  Winlink, netcat, mDNS discovery, and the firewall advice that saves the
  inevitable support call.
- A map with everyone on it.
- An APRS tab showing the operator their exact packet and explaining the path.

**The APRS gateway** puts the station on the map and gates opted-in operators
through it.

---

## The interesting part: the WiFi hop shows on the APRS map

The station beacons itself exactly as specified:

```
{CALL}>APRS,TCPIP*:;{CALL}-W *301234z4903.60N\08101.20W8{BAND} Open WiFi
```

That is your `PBEACON objname="{CALL}-W" lat=49^03.60N long=081^01.20W
symbol="\8" comment=... every=60` line, on the wire. The shipped default comment is “{CALL} {BAND} WiFi Gateway”.

When an operator opts in, their position is gated **the way a real RF iGate gates
a packet it heard**:

```
VE3ABC>APRS,{CALL}-W*,qAR,{CALL}:=4905.40N/08058.20W-via {CALL}-W {BAND} WiFi portal
             ─────────  ──────────
             heard via   gated by
```

- `{CALL}-W*` is a **used digipeater** in the path. That is the {BAND} link.
- `qAR,{CALL}` says which gateway put the packet onto APRS-IS.

So on the map the operator is not a plain internet position.The packet visibly
travelled **operator → {CALL}-W → APRS-IS**. Being connected to your WiFi *is*
their APRS path, and the link itself shows up. 

### Why this is legitimate

An iGate does not need the originating station's passcode. It gates packets it
hears, under its own credentials, and identifies itself in the `q` construct.
That is what `qAR` is *for*. The operator's consent is captured at the portal
(they tick the box), the gateway identifies itself honestly, and nothing is
forged. Their own passcode is used for the one thing it is genuinely good for
locally: proving they own the callsign.

### Two beacon styles

| Mode | Login as | Station appears as | Notes |
|---|---|---|---|
| **object** (default) | `{CALL}` | an object owned by {CALL} | Matches your Direwolf `PBEACON objname=` line exactly. |
| **position** | `{CALL}-W` | a station in its own right | aprs.fi resolves the digipeater hop more reliably when the hop callsign is a real station rather than an object. |

Both are one click in the admin UI. If the hop line does not draw the way you want
on aprs.fi, try **position**.

---

## Keeping it on the air: the Beacon page

`/kiosk.php` is the Beacon page. **While it is open in a browser, the station
beacons.** It asks the gateway every 15 seconds to run the beacon cycle. The
station's own position every 60 s, opted-in operators on their interval or
immediately after they move and the gateway makes the APRS-IS connection.
Close the page and the beacons stop; open it and they resume.

Open it once from the sysop console, bookmark the address it shows you (it
carries a key, so it needs no login), and leave it open on a PC that stays on.
The gateway PC is the natural choice. It keeps the screen awake where the
browser allows it. To have it come back by itself after a reboot on Windows,
put a shortcut to that address in the Startup folder (`Win+R`, `shell:startup`).

The sysop console's lamp is computed from what actually happened: green only
if a beacon went out within the last two intervals; amber if transmit is enabled
but no Beacon page is open; red if APRS-IS is refusing or unreachable, with the
reason; grey if transmit is off. Under it, live: the server it last spoke to, the
server's own `logresp … verified` line, whether a Beacon page is open, and every
packet as it goes out.

There is no background process, no cron job and no command line anywhere in
this. `beacon.php?key=…` is an ordinary URL if you ever want to drive it some
other way, but nothing requires it.

## Install and first hour

```
Requirements: PHP 7.4+ (8.x fine) and a web server, Windows or Linux. No database,
no command line, no cron.
```

1. Copy the directory into your webroot and make `data/` writable:
   ```sh
   chown -R www-data:www-data data/ && chmod 770 data data/uploads
   ```

2. **Open the sysop console** at `/admin/index.php` (every page links it in
   the footer). The default password is **`changeme`**  The console nags until
   you change it (Security tab).

3. **First run: enter your callsign and click the map.** That is the whole
   setup. The station name on the air (`{CALL}-W`), the beacon comment, the page
   titles and the SSID shown to operators are all derived from the callsign.
   Until this is done the public pages show "not set up yet".

   Every text field in the console may contain `{CALL}`, `{STATION}`, `{BAND}`
   or `{QTH}`. They are expanded live, so changing the callsign later updates
   everything that still uses them; overtype a field with plain text and it
   stays as typed. The console shows "Currently reads: …" under each such field.

4. **Enter your APRS-IS passcode**  APRS gateway tab, top field. It validates
   as you type: green border, correct; red, wrong. It is the passcode for
   `{CALL}` (the `-W` shares it, since passcodes derive from the base call).

5. **Prove it works, in order**  same tab:
   - **1 · Test the connection** logs in to APRS-IS with your passcode and
     shows the server's own `logresp … verified` line. *Nothing is
     transmitted.* Run this first; it tests the settings as last saved.
   - Tick **Enable APRS-IS transmit**, save.
   - **2 · Send a beacon right now** transmits once and reports how many
     packets the server accepted. Then check `aprs.fi/?call=YOURCALL-W` — your
     station should show with the comment **“{CALL} {BAND} WiFi Gateway”**.
   - From then on the lamp and live feed at the top of the console show
     exactly what is happening; the Beacon page shows the same.

6. **Open the Beacon page and leave it open.** The lamp goes green within a
   minute. The Help tab in the console has the full manual, lamp meanings and a
   troubleshooting table.

7. Point your captive portal's post-auth redirect at `/index.php`.

### Operator position reports are mobile-grade

- Each opted-in operator is reported every **2 minutes** by default
  (Per-operator interval, APRS gateway tab; floor 30 s).
- **A position change is reported on the next beacon cycle** — seconds, not
  the standing interval, whether it came from the edit page, the map, or GPS.
- Signed-in operators get a **Follow my GPS** switch on the station page:
  while the page is open their position tracks the device, so driving the
  coverage area paints a real track on aprs.fi through your gateway. Fix
  dropouts (tunnels, tree cover) don't stop the follow; only a permission
  denial does.

### Running your own copy

Nothing about a particular station is in the code. `data/config.json` holds
everything you enter and is ignored by git; the repository ships with defaults
only. To publish your own fork you change nothing. Just don't commit `data/`.

### File layout

```
index.php        welcome / sign-in page (the splash)
portal.php       the station page — roster, messaging, network guide, map, APRS
edit.php         change position, status and APRS opt-in after signing in
logout.php       sign out
api.php          JSON endpoints (roster, thread, send, upload, download, update)
beacon.php       one HTTP call = one beacon cycle (the Beacon page calls it)
kiosk.php        the Beacon page: keeps the station beaconing while open
admin/index.php  sysop console
lib/             config, flat-file store, APRS, health lamp, auth, layout
assets/          style.css, hammap.js (the offline map), portal.js
data/            config.json, sessions.json, messages.json, uploads/, aprs.log
tools/           fetch-tiles.sh
```

### Web server notes

The shipped `.htaccess` files block web access to `data/` and `lib/` on Apache and
map the usual captive-portal probe URLs to the welcome page. **On nginx or
lighttpd you must add your own deny rule**, or move `data/` outside the webroot and
point `DATA_DIR` in `lib/config.php` at the new location. Your APRS passcode lives
in `data/config.json` because the gateway needs it to log in.

nginx:

```nginx
location ~ ^/(data|lib)/ { deny all; return 404; }
```

---

## Maps: the gateway fetches, the clients don't need to

Clients on a captive portal have no route to the internet — but **the gateway
does**, so it fetches the map tiles on their behalf.

`tiles.php` is a caching tile proxy. A client asks it for `z/x/y`; it serves the
tile from `data/tilecache/` if it has it, otherwise fetches it once from the
configured provider, saves it, and serves it. Every operator gets a real map with
terrain, roads and place names while their own device stays entirely offline, and
each tile costs the upstream provider exactly one request, ever.

Configure it in **admin → Station & position → Map tiles**. Saving fetches a test
tile and tells you whether it worked, so you are not left guessing.

| Provider | Good for |
|---|---|
| **OpenTopoMap** *(default)* | Contour lines and relief shading. The most useful one for working out why a {BAND} path does or does not close. |
| OpenStreetMap | Roads, towns, trails. The sensible general-purpose choice. |
| Carto Positron | Very pale, so markers and range rings stay readable on top. |
| Esri World Imagery | Satellite photography — spot the treeline in the path. |
| Esri World Topographic | Topographic with place names. |
| Custom URL template | Any `{z}/{x}/{y}` template, for a provider needing your own key. |

### Being a good neighbour

These are free services on donated infrastructure, so the proxy is bounded:

- **Coverage radius** (`tile_radius_km`, default 150 km) Tiles outside it are
  refused with a 404. Without this your portal would be an open world-wide tile
  proxy for anyone who found the URL.
- **Maximum zoom** (default 16)  Plenty for path work.
- **Disk cache** (default: keep for 90 days)  A busy night costs the provider a
  few hundred tiles once, and nothing after that.
- A descriptive `User-Agent` identifying the station, as the OSM tile policy
  requires.

Read <https://operations.osmfoundation.org/policies/tiles/> before widening any of
that.

### If the gateway has no internet either

Turn tile fetching off and every map falls back to a locally drawn one:
Web Mercator projection, lat/long graticule, range rings from the station, scale
bar, click to place, drag to pan, wheel to zoom. No dependencies, no network,
still perfectly usable for setting a position.

You can also pre-seed tiles for a fully disconnected build — run this on a machine
that *does* have internet, then copy `assets/tiles/` to the gateway:

```sh
./tools/fetch-tiles.sh 49.06 -81.02 9 13 0.6
```

With tile fetching off, that directory is used automatically if it exists.

---

## Local tools: the services registry

Anything else you host on this box becomes a launch card on the portal. It is all
config — **admin → Tools**  So adding one later never means editing code.

Each entry has a name, a URL or path, an icon, a one-line description, and five
switches:

| Switch | What it does |
|---|---|
| **Enabled** | Show it at all. |
| **Open in a new tab** | Keeps the portal open behind it. |
| **Signed-in operators only** | Hidden from the welcome page; teased there by name, linked once signed in. |
| **Also show on the Station tab** | Promotes it to a big card on the landing tab. |
| **Hand over callsign & position** | See below. |

Three come pre-configured: **Network Speed Test** at `/speedtest/`, **Ham Radio
Studio** at `/hamradiostudio/`, and **File Drop** at `/drop/` (switched off until
you install something there).

URLs starting with `/` are paths on this server. External `http(s)://` URLs are
allowed; `javascript:`, `data:`, `vbscript:`, `file:` and `blob:` are rejected.

### Handing over the operator's station details

With **Hand over callsign & position** ticked, the launch link carries the
signed-in operator's details, so the target app can prefill instead of asking a
second time:

```
/hamradiostudio/?call=VE3ABC&name=Dave&grid=EN99mc&lat=49.090000&lon=-80.970000&gw={CALL}-W&src=va3jfl-portal
```

Ham Radio Studio keeps callsign, grid, latitude and longitude in its **Station**
panel. Those are exactly these four fields. A snippet to read them on load:

```js
// Prefill Station settings when opened from the {CALL} portal.
(function () {
  var q = new URLSearchParams(location.search);
  if (q.get('src') !== 'va3jfl-portal') return;

  // Adjust these selectors to match your own Station panel inputs.
  var fields = {
    '#station-callsign': q.get('call'),
    '#station-grid':     q.get('grid'),
    '#station-lat':      q.get('lat'),
    '#station-lon':      q.get('lon')
  };
  Object.keys(fields).forEach(function (sel) {
    var el = document.querySelector(sel);
    if (el && fields[sel]) {
      el.value = fields[sel];
      el.dispatchEvent(new Event('input',  { bubbles: true }));
      el.dispatchEvent(new Event('change', { bubbles: true }));
    }
  });

  history.replaceState(null, '', location.pathname);   // don't re-apply on refresh
})();
```

Only tick that switch for apps you host yourself. Tt puts the operator's position
in a URL, which lands in browser history and any log the target keeps.

### A note on Ham Radio Studio over this network

The reason it earns a place on a local network is **Online Link**: a point-to-point
Opus audio link between two browsers. One operator creates a link, sends the URL
(the portal's own message panel is the obvious way to hand it over), the other
joins, one picks TX and one picks RX. Everything sent from a mode tab  CW, RTTY,
PSK31, Hellschreiber, Olivia, SSTV  travels as audio over the {BAND} link and
decodes on the far end. **Two hams on this network can work each other in any
digital mode without a transmitter, an antenna, or a watt on the air.**

Two things stop that being a trivial patch: a channel simulator (noise floor, QSB
fading, QRN crashes, hum, filters) and a virtual-rig propagation mode that uses
live NOAA solar data plus both stations' locations, band, power and antennas to
decide whether the signal would really have made it. So a marginal path stays
marginal, and practising on it teaches something.

That is what the `pass_station` switch is really for here. The callsign, grid and
coordinates the portal hands over are exactly what the propagation model needs to
place the operator.

It is also an ordinary soundcard digital-modes suite if you wire a radio to it.
---

## Big-file transfer: picking a File Drop

The portal's own file transfer relays through this gateway and is capped at
`max_upload_mb` (25 MB by default). Its advantage is *store and forward* — the
recipient can collect the file later. For genuinely large files you want a direct
browser-to-browser transfer, which is what the `filedrop` tool entry is for.

**The good news:** the WebRTC spec annotates `RTCPeerConnection` as
`[Exposed=Window]` only, **not** `[SecureContext]` — so peer-to-peer data channels
work fine on a plain-HTTP LAN. You do not need TLS for the transfer itself.

Two projects worth considering, and they solve different problems:

| | [PairDrop](https://github.com/schlagmichdoch/PairDrop) | [FilePizza](https://github.com/kern/filepizza) |
|---|---|---|
| Feel | AirDrop for the LAN | share-a-link, Dropbox-style |
| Discovery | automatic — every peer on the same private network sees the others | you send someone a URL |
| Best for | "send this to VE3ABC, who is right here" | "here is a 4 GB file, grab it when you can" |
| Runs on | Node.js or Docker, port 3000 | Node.js (Next.js) or Docker, optional Redis |
| Needs HTTPS? | No for transfers. TLS is only needed for clipboard copy, PWA install, persistent pairing, display-name changes and notifications | Its v2 **streaming download uses a Service Worker, and Service Workers *do* require a secure context** — so on plain HTTP expect the streaming path to degrade |
| Size limit | browser memory | "as big as your browser can handle" |

**On a plain-HTTP captive portal, PairDrop is the safer choice** — nothing it needs
for a transfer is gated behind TLS, and auto-discovery suits a room full of hams
better than passing links around. FilePizza is the better fit if you want the
share-a-URL workflow, but give it HTTPS so the Service Worker streaming works.

Either way, both ends must keep the tab open — these are live connections, not
uploads.

```sh
# PairDrop, reachable at /drop/ via a reverse proxy
docker run -d --restart=unless-stopped --name=pairdrop \
  -p 127.0.0.1:3000:3000 ghcr.io/schlagmichdoch/pairdrop
```

Then proxy it and switch the **File Drop** tool on in admin → Tools:

```nginx
location /drop/ {
    proxy_pass http://127.0.0.1:3000/;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;      # PairDrop signals over WebSocket
    proxy_set_header Connection "upgrade";
    proxy_set_header X-Forwarded-For $remote_addr;
}
```

That `Upgrade`/`Connection` pair is not optional — without it the WebSocket
signalling never connects and peers never see each other.

---

## Saving a map as a PNG

Every map has a save button. It composes a standalone image at 2x — title bar, UTC
timestamp, the map exactly as drawn with its terrain tiles, then a footer with the
centre coordinates, grid square, zoom and a legend of every station on it with
distance and bearing.

- **Welcome page / Edit details** — your position and its path to the station.
- **Portal → Map** — the whole network, every operator with a position.
- **Admin → Station & position** — a site plan for the station itself.

On a cold tile cache the first export waits while the gateway fetches sharper
tiles, and falls back to the ones already on screen rather than saving a map with
holes in it. Exports after that are instant.

Useful for coverage notes, a club newsletter, or attaching a "here is where I
worked you from" picture to a QSL.

---

## Storage

Flat JSON, as requested. `lib/store.php` does every write as a locked
read-modify-write followed by an atomic rename, so simultaneous portal hits do not
clobber each other. Sessions expire on a TTL, message history self-trims at 2000
entries, and the log rotates itself at 512 KB.

---

## What this deliberately does not do

- **It does not touch your captive portal auth.** No MAC handling, no firewall
  rules, no `ndsctl`. That is your homebrew system's job and it is untouched.
- **It does not transmit on behalf of an operator using their passcode.** The
  gateway signs its own packets. See "Why this is legitimate" above.
- **It does not encrypt anything.** This is amateur radio; obscuring the meaning of
  a transmission is not permitted, and the portal says so plainly to every operator.

---

## Security notes, honestly

This is an *open* network by design, and the portal reflects that. Things worth
knowing:

- Anyone on the WiFi can type any callsign. Passcode verification is the only proof
  of ownership offered, and it is optional by default. If that matters to you, turn
  on **Require an APRS passcode before gating anyone** in the admin UI — operators
  can still use the network, they just will not reach the APRS map unverified.
- Files transferred through the portal are stored in `data/uploads/` and are
  readable by the sender, the recipient, and anyone signed in if sent to the open
  channel. Clear them from the admin **Operators** tab.
- The admin console is password-protected and CSRF-protected, and changing the
  password invalidates every existing admin session. Put it behind an IP
  restriction too if the gateway is reachable from anywhere you do not control.
- The beacon key exists so a passer-by cannot spam your beacon. Regenerate it from
  the Security tab if a bookmark leaks.

73 — and have fun with it.
