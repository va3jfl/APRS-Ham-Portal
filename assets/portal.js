/* ==========================================================================
   portal.js -- roster, messaging, file transfer and the network map.
   Plain ES5-ish JavaScript, no build step, no dependencies.
   ========================================================================== */
(function () {
  'use strict';

  var P = window.PORTAL;
  var $ = function (id) { return document.getElementById(id); };
  var current = null;          // callsign of the open conversation
  var lastId  = 0;
  var ops     = [];
  var pending = null;          // File waiting to be sent
  var netMap  = null;
  var rosterTimer, threadTimer;

  /* ---------------------------------------------------------------- */
  /* helpers                                                           */
  /* ---------------------------------------------------------------- */

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  /* Stable colour per callsign so avatars are recognisable at a glance. */
  var PALETTE = ['#9c2b1e','#1f5b86','#2c6e49','#b9822a','#6b4c8a','#0f6b74',
                 '#a4463c','#33608f','#7a5c1e','#4c6b2f','#8a3f6b','#2f5f5f'];
  function colorFor(call) {
    var h = 0;
    for (var i = 0; i < call.length; i++) { h = (h * 31 + call.charCodeAt(i)) >>> 0; }
    return PALETTE[h % PALETTE.length];
  }
  function initials(call) {
    var base = call.split('-')[0];
    return base.length <= 4 ? base : base.slice(0, 2) + base.slice(-2);
  }

  function api(action, opts) {
    opts = opts || {};
    var url = 'api.php?a=' + encodeURIComponent(action);
    if (opts.query) {
      for (var k in opts.query) {
        url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(opts.query[k]);
      }
    }
    var init = { credentials: 'same-origin', cache: 'no-store' };
    if (opts.body) {
      init.method = 'POST';
      if (opts.body instanceof FormData) {
        opts.body.append('csrf', P.csrf);
        init.body = opts.body;
      } else {
        opts.body.csrf = P.csrf;
        var fd = new FormData();
        for (var f in opts.body) { fd.append(f, opts.body[f]); }
        init.body = fd;
      }
    }
    return fetch(url, init).then(function (r) {
      if (r.status === 401) { location.href = 'index.php'; throw new Error('signed out'); }
      return r.json();
    });
  }

  function toast(msg, kind) {
    var el = document.createElement('div');
    el.className = 'notice notice-' + (kind || 'info');
    el.style.cssText = 'position:fixed;left:50%;bottom:22px;transform:translateX(-50%);' +
      'z-index:99;max-width:min(440px,92vw);box-shadow:0 6px 24px rgba(0,0,0,.16);margin:0';
    el.textContent = msg;
    document.body.appendChild(el);
    setTimeout(function () { el.remove(); }, 4200);
  }

  /* ---------------------------------------------------------------- */
  /* roster                                                            */
  /* ---------------------------------------------------------------- */

  function renderRoster(data) {
    ops = data.ops || [];
    var list = $('rosterList');
    var others = ops.filter(function (o) { return !o.self; });

    $('rosterCount').innerHTML = '<span class="dot" style="background:var(--green)"></span>' + ops.length;

    var ab = $('allBadge');
    if (data.all_unread > 0 && current !== '*ALL') {
      ab.style.display = ''; ab.textContent = data.all_unread;
    } else { ab.style.display = 'none'; }

    if (!ops.length) {
      list.innerHTML = '<li class="roster-empty">Nobody signed in.</li>';
    } else {
      var html = '';
      // put myself first, then everyone else
      ops.slice().sort(function (a, b) {
        if (a.self !== b.self) { return a.self ? -1 : 1; }
        return a.call.localeCompare(b.call);
      }).forEach(function (o) {
        var sub = [];
        if (o.name) sub.push(o.name);
        if (o.dist_km != null) sub.push(o.dist_km + ' km ' + o.compass);
        else if (o.grid) sub.push(o.grid);
        if (!sub.length) sub.push(o.ip);

        html += '<li class="roster-item' +
                (o.self ? ' self' : '') +
                (current === o.call ? ' active' : '') +
                '" data-call="' + esc(o.call) + '"' + (o.self ? '' : ' tabindex="0"') + '>' +
          '<div class="avatar" style="background:' + colorFor(o.call) + '">' +
            esc(initials(o.call)) + '</div>' +
          '<div class="roster-main">' +
            '<div class="roster-call">' + esc(o.call) +
              (o.self ? ' <span class="muted" style="font-weight:400;letter-spacing:0">(you)</span>' : '') +
            '</div>' +
            '<div class="roster-sub">' + esc(sub.join(' · ')) + '</div>' +
          '</div>' +
          '<div class="roster-right">' +
            '<span class="status-dot' + (o.online ? '' : ' idle') + '" title="' +
              (o.online ? 'active' : 'idle, last seen ' + esc(o.ago)) + '"></span>' +
            (o.unread ? '<span class="badge">' + o.unread + '</span>' :
              (o.aprs ? '<span class="tag tag-aprs">aprs</span>' : '')) +
          '</div>' +
        '</li>';
      });
      list.innerHTML = html;
    }

    renderIpTable(others);
    fillPeerIps(others);
    updateNetMap();
    if (current) { refreshOpHeader(); }
  }

  /* The command examples must never show an invented address. Substitute a
     real signed-in operator's IP when there is one; otherwise leave the
     placeholder wording alone. */
  function fillPeerIps(others) {
    var withIp = others.filter(function (o) { return o.ip && o.ip !== '0.0.0.0'; });
    var spans = document.querySelectorAll('.peer-ip');
    if (!spans.length) return;
    if (!withIp.length) {
      spans.forEach(function (el) {
        if (el.dataset.filled) {
          el.textContent = el.dataset.placeholder || el.textContent;
          el.classList.add('placeholder');
          delete el.dataset.filled;
        } else {
          el.classList.add('placeholder');
        }
      });
      return;
    }
    var ip = withIp[0].ip;
    spans.forEach(function (el) {
      if (!el.dataset.placeholder) { el.dataset.placeholder = el.textContent; }
      el.textContent = ip;
      el.classList.remove('placeholder');
      el.dataset.filled = '1';
    });
  }

  function renderIpTable(others) {
    var tb = $('ipTable');
    if (!tb) return;
    if (!others.length) {
      tb.innerHTML = '<tr><td colspan="4" class="muted">' +
        'Nobody else is signed in yet. Their IP addresses will appear here.</td></tr>';
      return;
    }
    tb.innerHTML = others.map(function (o) {
      return '<tr>' +
        '<td><span class="plate">' + esc(o.call) + '</span>' +
          (o.verified ? ' <span class="tag tag-vfd">vfd</span>' : '') + '</td>' +
        '<td class="mono"><span class="copyable" data-copy="' + esc(o.ip) + '">' + esc(o.ip) + '</span></td>' +
        '<td>' + esc(o.name || '—') + '</td>' +
        '<td class="small muted">' + esc(o.equipment || '—') + '</td>' +
      '</tr>';
    }).join('');
  }

  function pollRoster() {
    api('roster').then(renderRoster).catch(function () { /* keep trying */ });
  }

  /* ---------------------------------------------------------------- */
  /* conversation                                                      */
  /* ---------------------------------------------------------------- */

  function opByCall(call) {
    for (var i = 0; i < ops.length; i++) { if (ops[i].call === call) return ops[i]; }
    return null;
  }

  function openOp(call) {
    if (call !== '*ALL') {
      var o = opByCall(call);
      if (!o || o.self) return;
    }
    current = call;
    lastId = 0;
    $('chatLog').innerHTML = '<div class="chat-empty">Loading…</div>';
    $('opPane').style.display = '';
    clearPending();
    refreshOpHeader();
    loadThread(true);
    if (threadTimer) clearInterval(threadTimer);
    threadTimer = setInterval(function () { loadThread(false); }, 3000);
    document.querySelectorAll('.roster-item').forEach(function (el) {
      el.classList.toggle('active', el.dataset.call === call);
    });
    $('opPane').scrollIntoView({ behavior: 'smooth', block: 'start' });
    $('chatInput').focus();
  }

  function closeOp() {
    current = null;
    if (threadTimer) { clearInterval(threadTimer); threadTimer = null; }
    $('opPane').style.display = 'none';
    document.querySelectorAll('.roster-item').forEach(function (el) {
      el.classList.remove('active');
    });
  }

  function refreshOpHeader() {
    if (!current) return;
    var av = $('opAvatar'), facts = $('opFacts');

    if (current === '*ALL') {
      av.style.background = 'var(--ink-2)'; av.textContent = 'ALL';
      $('opCall').textContent = 'Everyone';
      $('opTags').innerHTML = '';
      $('opSub').textContent = 'Open channel — every signed-in operator sees this.';
      facts.innerHTML = '<div class="fact"><dt>Operators</dt><dd>' + ops.length + '</dd></div>' +
        '<div class="fact"><dt>Channel</dt><dd>*ALL</dd></div>' +
        '<div class="fact"><dt>Files</dt><dd>' + (P.allowFiles ? 'allowed' : 'disabled') + '</dd></div>';
      return;
    }

    var o = opByCall(current);
    if (!o) {
      $('opSub').textContent = 'This operator has signed out.';
      return;
    }
    av.style.background = colorFor(o.call);
    av.textContent = initials(o.call);
    $('opCall').textContent = o.call;
    $('opTags').innerHTML =
      (o.verified ? '<span class="tag tag-vfd">verified</span> ' : '') +
      (o.aprs ? '<span class="tag tag-aprs">on aprs</span>' : '');
    $('opSub').textContent =
      (o.name ? o.name + ' · ' : '') +
      (o.online ? 'active now' : 'idle, last seen ' + o.ago) +
      (o.note ? ' · “' + o.note + '”' : '');

    var f = '';
    f += '<div class="fact"><dt>IP address</dt><dd><span class="copyable" data-copy="' +
         esc(o.ip) + '">' + esc(o.ip) + '</span></dd></div>';
    if (o.dist_km != null) {
      f += '<div class="fact"><dt>Range from ' + esc(P.station.label) + '</dt><dd>' +
           o.dist_km + ' km ' + o.compass + ' (' + o.bearing + '°)</dd></div>';
    }
    if (o.grid) { f += '<div class="fact"><dt>Grid</dt><dd>' + esc(o.grid) + '</dd></div>'; }
    if (o.equipment) { f += '<div class="fact"><dt>Rig</dt><dd style="font-family:var(--sans)">' + esc(o.equipment) + '</dd></div>'; }
    f += '<div class="fact"><dt>Signed in</dt><dd>' +
         new Date(o.since * 1000).toISOString().slice(11, 16) + 'Z</dd></div>';
    f += '<div class="fact"><dt>Try it</dt><dd style="font-size:.78rem">ping ' + esc(o.ip) + '</dd></div>';
    facts.innerHTML = f;
  }

  function loadThread(scroll) {
    if (!current) return;
    var target = current;
    api('thread', { query: { with: target, since: lastId } }).then(function (d) {
      if (!d.ok || current !== target) return;
      var log = $('chatLog');
      if (lastId === 0) { log.innerHTML = ''; }
      if (!d.msgs.length && lastId === 0) {
        log.innerHTML = '<div class="chat-empty">No messages yet.</div>';
        return;
      }
      if (d.msgs.length) {
        var empty = log.querySelector('.chat-empty');
        if (empty) empty.remove();
      }
      d.msgs.forEach(function (m) {
        if (m.id > lastId) lastId = m.id;
        log.appendChild(renderMsg(m));
      });
      if (d.msgs.length || scroll) { log.scrollTop = log.scrollHeight; }
    }).catch(function () {});
  }

  function renderMsg(m) {
    var d = document.createElement('div');
    d.className = 'msg ' + (m.mine ? 'me' : 'them');
    var who = (current === '*ALL' && !m.mine) ? esc(m.from) + ' · ' : '';
    var inner = '';

    if (m.type === 'file' && m.file) {
      inner += '<div class="msg-file">' +
        '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">' +
        '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>' +
        '<path d="M14 2v6h6"/></svg>' +
        '<div><a href="' + esc(m.file.url) + '" download style="' +
          (m.mine ? 'color:#ffe0da' : '') + '"><strong>' + esc(m.file.name) + '</strong></a>' +
          '<br><span style="opacity:.7;font-size:.8em">' + esc(m.file.human) + '</span></div>' +
        '</div>';
      if (m.body) { inner += '<div style="margin-top:6px">' + linkify(m.body) + '</div>'; }
    } else {
      inner += linkify(m.body);
    }
    inner += '<div class="meta">' + who + esc(m.time) + '</div>';
    d.innerHTML = inner;
    return d;
  }

  /* Turn bare IPs and URLs into something clickable -- handy on a network
     where swapping addresses is half the conversation. */
  function linkify(text) {
    var out = esc(text).replace(/\n/g, '<br>');
    out = out.replace(/\b(https?:\/\/[^\s<]+)/g, '<a href="$1" rel="noopener">$1</a>');
    out = out.replace(/\b((?:\d{1,3}\.){3}\d{1,3})(?::(\d{1,5}))?\b/g, function (m0, ip, port) {
      return '<a href="http://' + ip + (port ? ':' + port : '') + '" rel="noopener">' + m0 + '</a>';
    });
    return out;
  }

  /* ---------------------------------------------------------------- */
  /* sending                                                           */
  /* ---------------------------------------------------------------- */

  function clearPending() {
    pending = null;
    var pf = $('pendingFile');
    if (pf) pf.style.display = 'none';
    var fi = $('fileInput');
    if (fi) fi.value = '';
  }

  function sendNow() {
    if (!current) return;
    var input = $('chatInput');
    var body  = input.value.trim();
    if (!body && !pending) return;

    var btn = $('chatSend');
    btn.disabled = true;

    var done = function (d) {
      btn.disabled = false;
      if (!d.ok) { toast(d.error || 'Could not send', 'err'); return; }
      input.value = '';
      input.style.height = 'auto';
      clearPending();
      loadThread(true);
    };
    var fail = function () { btn.disabled = false; toast('Network error — message not sent', 'err'); };

    if (pending) {
      var fd = new FormData();
      fd.append('file', pending);
      fd.append('to', current);
      fd.append('body', body);
      btn.textContent = 'Sending…';
      api('upload', { body: fd })
        .then(function (d) { btn.textContent = 'Send'; done(d); })
        .catch(function () { btn.textContent = 'Send'; fail(); });
    } else {
      api('send', { body: { to: current, body: body } }).then(done).catch(fail);
    }
  }

  /* ---------------------------------------------------------------- */
  /* network map                                                       */
  /* ---------------------------------------------------------------- */

  function initNetMap() {
    var cv = $('netMap');
    if (!cv || netMap) return;
    netMap = HamMap.create(cv, {
      station: P.station,
      zoom: 10,
      readOnly: true,
      tileUrl: P.tiles,
      onHover: function (g) {
        $('netHud').innerHTML = HamMap.dm(g.lat, true) + '<br>' + HamMap.dm(g.lon, false);
      }
    });
    $('nZoomIn').onclick  = function () { netMap.zoomBy(1); };
    $('nZoomOut').onclick = function () { netMap.zoomBy(-1); };
    $('nHome').onclick    = function () { netMap.fitAll(); };
    $('nSave').onclick    = saveNetMap;
    if ($('nSaveBig')) { $('nSaveBig').onclick = saveNetMap; }
    updateNetMap();
    setTimeout(function () { netMap.resize(); netMap.fitAll(); }, 60);
  }

  /* Save the network map -- background tiles and every operator on it --
     as a PNG with a title bar, timestamp and a legend of who was on the air. */
  function saveNetMap() {
    if (!netMap) return;
    var btns = [$('nSave'), $('nSaveBig')].filter(Boolean);
    var big = $('nSaveBig'), label = big ? big.textContent : '';
    btns.forEach(function (b) { b.disabled = true; });
    if (big) { big.textContent = 'Preparing the image…'; }

    var legend = [{ label: P.station.label, color: '#9c2b1e', sub: '  gateway' }];
    ops.filter(function (o) { return o.lat != null; }).forEach(function (o) {
      legend.push({
        label: o.call,
        color: colorFor(o.call),
        sub: '  ' + (o.dist_km != null ? o.dist_km + ' km ' + o.compass + '  ' : '') + (o.grid || '')
      });
    });

    var withPos = legend.length - 1;
    netMap.savePNG(P.station.label + '-network-' + HamMap.stamp() + '.png', {
      title: P.station.label + ' network',
      subtitle: ops.length + ' operator' + (ops.length === 1 ? '' : 's') + ' on the air, ' +
                withPos + ' with a position',
      legend: legend,
      note: ''
    }).then(function () {
      btns.forEach(function (b) { b.disabled = false; });
      if (big) { big.textContent = label; }
      toast('Map saved to your downloads');
    }).catch(function (e) {
      btns.forEach(function (b) { b.disabled = false; });
      if (big) { big.textContent = label; }
      toast(e.message, 'err');
    });
  }

  function updateNetMap() {
    if (!netMap) return;
    netMap.setPoints(ops.filter(function (o) { return o.lat != null; })
      .map(function (o) {
        return { lat: o.lat, lon: o.lon, label: o.call, color: colorFor(o.call) };
      }));
  }

  /* ---------------------------------------------------------------- */
  /* wiring                                                            */
  /* ---------------------------------------------------------------- */

  document.addEventListener('click', function (e) {
    var item = e.target.closest ? e.target.closest('.roster-item') : null;
    if (item && !item.classList.contains('self')) {
      openOp(item.dataset.call);
      return;
    }
    var cp = e.target.closest ? e.target.closest('[data-copy]') : null;
    if (cp) {
      var v = cp.dataset.copy;
      var ok = function () { toast('Copied ' + v); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(v).then(ok, function () { toast(v); });
      } else {
        var ta = document.createElement('textarea');
        ta.value = v; document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); ok(); } catch (err) { toast(v); }
        ta.remove();
      }
    }
  });

  document.addEventListener('keydown', function (e) {
    var item = e.target.closest ? e.target.closest('.roster-item') : null;
    if (item && (e.key === 'Enter' || e.key === ' ') && !item.classList.contains('self')) {
      e.preventDefault(); openOp(item.dataset.call);
    }
  });

  $('opClose').onclick = closeOp;

  $('chatForm').addEventListener('submit', function (e) { e.preventDefault(); sendNow(); });

  var ci = $('chatInput');
  ci.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendNow(); }
  });
  ci.addEventListener('input', function () {
    this.style.height = 'auto';
    this.style.height = Math.min(110, this.scrollHeight) + 'px';
  });

  if ($('attachBtn')) {
    $('attachBtn').onclick = function () { $('fileInput').click(); };
    $('fileInput').addEventListener('change', function () {
      var f = this.files[0];
      if (!f) return;
      if (f.size > P.maxUpload * 1024 * 1024) {
        toast('That file is larger than the ' + P.maxUpload + ' MB limit', 'err');
        this.value = ''; return;
      }
      pending = f;
      $('pendingName').textContent = 'Ready to send: ' + f.name +
        ' (' + (f.size < 1048576 ? Math.round(f.size / 1024) + ' KB'
                                 : (f.size / 1048576).toFixed(1) + ' MB') + ')';
      $('pendingFile').style.display = '';
    });
    $('pendingCancel').onclick = clearPending;
  }

  /* drag & drop a file onto the conversation */
  var pane = $('opPane');
  ['dragover', 'drop'].forEach(function (ev) {
    pane.addEventListener(ev, function (e) {
      e.preventDefault();
      if (ev === 'drop' && P.allowFiles && e.dataTransfer.files.length) {
        var f = e.dataTransfer.files[0];
        if (f.size > P.maxUpload * 1024 * 1024) {
          toast('That file is larger than the ' + P.maxUpload + ' MB limit', 'err'); return;
        }
        pending = f;
        $('pendingName').textContent = 'Ready to send: ' + f.name;
        $('pendingFile').style.display = '';
      }
    });
  });

  /* tabs */
  $('tabs').addEventListener('click', function (e) {
    var b = e.target.closest('button');
    if (!b) return;
    var name = b.dataset.tab;
    this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); });
    document.querySelectorAll('.tabpane').forEach(function (p) {
      p.classList.toggle('on', p.dataset.pane === name);
    });
    if (name === 'map') { initNetMap(); if (netMap) { netMap.resize(); netMap.fitAll(); } }
    try { history.replaceState(null, '', '#' + name); } catch (err) {}
  });

  if (location.hash) {
    var want = location.hash.slice(1);
    var btn = document.querySelector('#tabs button[data-tab="' + want + '"]');
    if (btn) btn.click();
  }

  /* ---------------------------------------------------------------- */
  /* GPS follow -- the mobile story                                     */
  /*                                                                    */
  /* While enabled and this page is open, the operator's position       */
  /* tracks their device: watchPosition feeds api.php?a=update, which   */
  /* resets the gating clock, so the next beacon cycle carries the new  */
  /* position. Jitter under 20 m within 30 s is ignored.                */
  /* ---------------------------------------------------------------- */

  var gpsCb = $('gpsFollow'), gpsWatchId = null, gpsLast = null;

  function gpsPush(la, lo) {
    api('update', { body: { lat: la.toFixed(6), lon: lo.toFixed(6) } }).then(function (d) {
      if (!d.ok || !d.session) return;
      var g = $('myGrid');
      if (g && d.session.grid) { g.textContent = d.session.grid; }
      var r = $('myRange');
      if (r && d.session.lat != null && window.HamMap) {
        var km = HamMap.distance(P.station.lat, P.station.lon, d.session.lat, d.session.lon);
        var bg = HamMap.bearing(P.station.lat, P.station.lon, d.session.lat, d.session.lon);
        r.textContent = km.toFixed(1) + ' km ' + HamMap.compass(bg) + ' of ' + P.station.label;
      }
    }).catch(function () {});
  }

  function gpsStart() {
    if (!navigator.geolocation) {
      toast('This browser has no geolocation support', 'err');
      if (gpsCb) gpsCb.checked = false;
      return;
    }
    if (gpsWatchId !== null) return;
    gpsWatchId = navigator.geolocation.watchPosition(function (pos) {
      var la = pos.coords.latitude, lo = pos.coords.longitude, now = Date.now();
      if (gpsLast && window.HamMap) {
        var m = HamMap.distance(gpsLast.la, gpsLast.lo, la, lo) * 1000;
        if (m < 20 && (now - gpsLast.t) < 30000) return;
      }
      gpsLast = { la: la, lo: lo, t: now };
      gpsPush(la, lo);
    }, function (err) {
      // Losing the fix for a moment is NORMAL for a moving station -- a
      // tunnel, tree cover, a slow cold start. Keep the watch alive and take
      // the next fix. Only an actual permission denial ends the follow.
      if (err.code === 1) {
        toast('GPS permission denied by the browser', 'err');
        if (gpsCb) gpsCb.checked = false;
        gpsStop();
      }
    }, { enableHighAccuracy: true, maximumAge: 5000, timeout: 20000 });
  }

  function gpsStop(tellServer) {
    if (gpsWatchId !== null) {
      navigator.geolocation.clearWatch(gpsWatchId);
      gpsWatchId = null;
    }
    gpsLast = null;
    if (tellServer !== false) {
      api('update', { body: { gps_follow: '0' } }).catch(function () {});
    }
  }

  if (gpsCb) {
    gpsCb.addEventListener('change', function () {
      if (this.checked) {
        api('update', { body: { gps_follow: '1' } }).catch(function () {});
        gpsStart();
      } else {
        gpsStop();
      }
    });
    if (P.gpsFollow && gpsCb.checked) { gpsStart(); }
  }

  /* keep the session alive and the roster fresh */
  pollRoster();
  rosterTimer = setInterval(pollRoster, 5000);

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      clearInterval(rosterTimer);
      if (threadTimer) clearInterval(threadTimer);
    } else {
      pollRoster();
      rosterTimer = setInterval(pollRoster, 5000);
      if (current) {
        loadThread(false);
        threadTimer = setInterval(function () { loadThread(false); }, 3000);
      }
    }
  });
})();
