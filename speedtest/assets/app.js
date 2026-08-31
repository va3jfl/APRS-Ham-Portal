/* =============================================================================
   Private SpeedTest - interface
   Gauge, live graph, worker orchestration, settings and history.
   ========================================================================== */
(function () {
'use strict';

var BOOT = window.SPEEDTEST_BOOT || {};
var DEF  = BOOT.defaults || {};
// The worker lives in assets/, so relative URLs inside it would resolve
// against assets/ and 404. Absolutise against the document up front.
var BACKEND = (function () {
    var rel = BOOT.backend || 'backend/';
    try { return new URL(rel, location.href).href; } catch (e) { return rel; }
})();

function $(id) { return document.getElementById(id); }
function on(el, ev, fn) { if (el) { el.addEventListener(ev, fn); } }

/* ------------------------------------------------------------ settings --- */
var KEY = 'privateSpeedtest.settings.v1';

var store = (function () {
    var usable = true, mem = null;
    try {
        localStorage.setItem('__st_probe', '1');
        localStorage.removeItem('__st_probe');
    } catch (e) { usable = false; }
    return {
        get: function () {
            if (usable) {
                try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) {}
            }
            return mem;
        },
        set: function (v) {
            mem = v;
            if (usable) { try { localStorage.setItem(KEY, JSON.stringify(v)); } catch (e) {} }
        },
        clear: function () {
            mem = null;
            if (usable) { try { localStorage.removeItem(KEY); } catch (e) {} }
        }
    };
})();

function defaults() {
    return {
        pingCount: +DEF.pingCount || 10,
        dlTime:    +DEF.dlTime    || 10,
        ulTime:    +DEF.ulTime    || 10,
        dlStreams: +DEF.dlStreams || 6,
        ulStreams: +DEF.ulStreams || 4,
        dlCkSize:  +DEF.dlCkSize  || 100,
        ulCkSize:  +DEF.ulCkSize  || 4,
        graceTime: (DEF.graceTime === undefined ? 1.5 : +DEF.graceTime),
        overhead:  (DEF.overhead  === undefined ? 1.06 : +DEF.overhead),
        save:      BOOT.saveResults !== false
    };
}

var settings = (function () {
    var s = defaults(), saved = store.get();
    if (saved) { for (var k in s) { if (saved[k] !== undefined) { s[k] = saved[k]; } } }
    if (!BOOT.saveResults) { s.save = false; }
    return s;
})();

/* --------------------------------------------------------------- gauge --- */
var TAU    = Math.PI * 2;
var START  = Math.PI * 0.75;   // 135deg - bottom-left
var SWEEP  = Math.PI * 1.5;    // 270deg of dial, gap at the bottom

var SCALES = [
    [0, 0.5, 1, 2, 3, 5, 7.5, 10],
    [0, 1, 5, 10, 20, 30, 50, 75, 100],
    [0, 5, 10, 25, 50, 100, 250, 500, 750, 1000],
    [0, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000]
];

var THEMES = {
    idle:     ['#39415a', '#4b5570'],
    download: ['#22d3ee', '#34d399'],
    upload:   ['#a78bfa', '#f472b6'],
    ping:     ['#fbbf24', '#f59e0b']
};

function Gauge(canvas) {
    this.cv  = canvas;
    this.ctx = canvas.getContext('2d');
    this.w = 0; this.h = 0;
    this.scaleIdx = 1;
    this.target = 0;
    this.cur = 0;
    this.theme = THEMES.idle;
    this.raf = null;
    this.resize();
}

Gauge.prototype.resize = function () {
    var r = this.cv.getBoundingClientRect();
    var dpr = Math.min(window.devicePixelRatio || 1, 2.5);
    this.w = Math.max(1, Math.round(r.width));
    this.h = Math.max(1, Math.round(r.height));
    this.cv.width  = Math.round(this.w * dpr);
    this.cv.height = Math.round(this.h * dpr);
    this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    this.draw();
};

Gauge.prototype.setTheme = function (name) {
    this.theme = THEMES[name] || THEMES.idle;
    this.kick();
};

/* Scales only ever grow during a phase, so the dial never jumps backwards. */
Gauge.prototype.reset = function () {
    this.scaleIdx = 0;
    this.target = 0;
    this.cur = 0;
    this.kick();
};

/* Idle dial: a familiar 0-100 face, needle parked and dimmed. */
Gauge.prototype.rest = function () {
    this.scaleIdx = 1;
    this.target = 0;
    this.cur = 0;
    this.theme = THEMES.idle;
    this.draw();
};

Gauge.prototype.set = function (v) {
    if (!isFinite(v) || v < 0) { v = 0; }
    while (this.scaleIdx < SCALES.length - 1 &&
           v > SCALES[this.scaleIdx][SCALES[this.scaleIdx].length - 1] * 0.97) {
        this.scaleIdx++;
    }
    this.target = v;
    this.kick();
};

Gauge.prototype.kick = function () {
    if (this.raf) { return; }
    var self = this;
    var step = function () {
        var d = self.target - self.cur;
        self.cur += d * 0.19;
        if (Math.abs(d) < 0.004) { self.cur = self.target; self.raf = null; self.draw(); return; }
        self.draw();
        self.raf = requestAnimationFrame(step);
    };
    this.raf = requestAnimationFrame(step);
};

/* Piecewise-linear: every labelled tick gets equal arc, exactly like the dial
   on speedtest.net. Keeps 2 Mbps and 900 Mbps both readable. */
function frac(v, s) {
    var n = s.length;
    if (v <= s[0]) { return 0; }
    for (var i = 0; i < n - 1; i++) {
        if (v <= s[i + 1]) { return (i + (v - s[i]) / (s[i + 1] - s[i])) / (n - 1); }
    }
    return 1;
}

function tickText(v) {
    if (v === 0) { return '0'; }
    if (v >= 1000) { return (v / 1000) + 'k'; }
    if (v < 1) { return String(v).replace('0.', '.'); }
    return String(v);
}

Gauge.prototype.draw = function () {
    var ctx = this.ctx, w = this.w, h = this.h;
    if (!w || !h) { return; }
    ctx.clearRect(0, 0, w, h);

    var cx = w / 2, cy = h / 2;
    var R    = Math.min(w, h) / 2 - 6;
    var arcW = Math.max(8, R * 0.052);
    var rArc = R - arcW / 2;
    var scale = SCALES[this.scaleIdx];
    var f = frac(this.cur, scale);
    var a1 = START + SWEEP * f;
    var c1 = this.theme[0], c2 = this.theme[1];

    ctx.lineCap = 'round';

    /* track */
    ctx.lineWidth = arcW;
    ctx.strokeStyle = 'rgba(255,255,255,0.055)';
    ctx.beginPath();
    ctx.arc(cx, cy, rArc, START, START + SWEEP);
    ctx.stroke();

    /* filled portion */
    if (f > 0.002) {
        var g = ctx.createLinearGradient(cx - rArc, cy + rArc, cx + rArc, cy - rArc);
        g.addColorStop(0, c1);
        g.addColorStop(1, c2);
        ctx.strokeStyle = g;
        ctx.shadowColor = c2;
        ctx.shadowBlur = 16;
        ctx.beginPath();
        ctx.arc(cx, cy, rArc, START, a1);
        ctx.stroke();
        ctx.shadowBlur = 0;
    }

    /* ticks and labels, inside the ring */
    var n = scale.length;
    var rTickOut = rArc - arcW / 2 - 4;
    var rLabel   = rTickOut - 17;
    ctx.font = '600 ' + Math.max(9, Math.round(R * 0.058)) + 'px ' +
               getComputedStyle(document.body).fontFamily;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';

    for (var i = 0; i < n; i++) {
        var tf = i / (n - 1);
        var a  = START + SWEEP * tf;
        var lit = tf <= f + 0.0001;

        ctx.strokeStyle = lit ? 'rgba(255,255,255,.55)' : 'rgba(255,255,255,.17)';
        ctx.lineWidth = 1.6;
        ctx.beginPath();
        ctx.moveTo(cx + Math.cos(a) * rTickOut, cy + Math.sin(a) * rTickOut);
        ctx.lineTo(cx + Math.cos(a) * (rTickOut - 8), cy + Math.sin(a) * (rTickOut - 8));
        ctx.stroke();

        ctx.fillStyle = lit ? 'rgba(233,237,247,.85)' : 'rgba(233,237,247,.34)';
        ctx.fillText(tickText(scale[i]),
                     cx + Math.cos(a) * rLabel,
                     cy + Math.sin(a) * rLabel);

        /* minor ticks between labels */
        if (i < n - 1) {
            for (var m = 1; m < 5; m++) {
                var am = START + SWEEP * ((i + m / 5) / (n - 1));
                ctx.strokeStyle = 'rgba(255,255,255,.10)';
                ctx.lineWidth = 1;
                ctx.beginPath();
                ctx.moveTo(cx + Math.cos(am) * rTickOut, cy + Math.sin(am) * rTickOut);
                ctx.lineTo(cx + Math.cos(am) * (rTickOut - 4), cy + Math.sin(am) * (rTickOut - 4));
                ctx.stroke();
            }
        }
    }

    /* pointer - starts clear of the centre readout */
    var resting = (this.theme === THEMES.idle);
    var rIn  = rArc * 0.63;
    var rOut = rTickOut - 3;
    ctx.strokeStyle = resting ? 'rgba(242,245,251,.30)' : '#f2f5fb';
    ctx.lineWidth = Math.max(2.5, R * 0.017);
    if (!resting) { ctx.shadowColor = c2; ctx.shadowBlur = 12; }
    ctx.beginPath();
    ctx.moveTo(cx + Math.cos(a1) * rIn,  cy + Math.sin(a1) * rIn);
    ctx.lineTo(cx + Math.cos(a1) * rOut, cy + Math.sin(a1) * rOut);
    ctx.stroke();

    /* bead riding the ring */
    ctx.globalAlpha = resting ? 0.45 : 1;
    ctx.fillStyle = c2;
    ctx.beginPath();
    ctx.arc(cx + Math.cos(a1) * rArc, cy + Math.sin(a1) * rArc, arcW * 0.36, 0, TAU);
    ctx.fill();
    ctx.globalAlpha = 1;
    ctx.shadowBlur = 0;
};

/* --------------------------------------------------------- live graph --- */
function Graph(canvas) {
    this.cv = canvas;
    this.ctx = canvas.getContext('2d');
    this.samples = [];
    this.expected = 200;
    this.w = 0; this.h = 0;
    this.resize();
}

Graph.prototype.resize = function () {
    var r = this.cv.getBoundingClientRect();
    var dpr = Math.min(window.devicePixelRatio || 1, 2.5);
    this.w = Math.max(1, Math.round(r.width));
    this.h = Math.max(1, Math.round(r.height));
    this.cv.width  = Math.round(this.w * dpr);
    this.cv.height = Math.round(this.h * dpr);
    this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    this.draw();
};

Graph.prototype.clear = function () { this.samples = []; this.draw(); };

Graph.prototype.push = function (phase, v) {
    this.samples.push({ p: phase, v: v });
    if (this.samples.length > 4000) { this.samples.shift(); }
    this.draw();
};

Graph.prototype.draw = function () {
    var ctx = this.ctx, w = this.w, h = this.h, s = this.samples;
    ctx.clearRect(0, 0, w, h);
    if (!s.length) { return; }

    var max = 0, i;
    for (i = 0; i < s.length; i++) { if (s[i].v > max) { max = s[i].v; } }
    if (max <= 0) { max = 1; }
    max *= 1.18;

    var slots = Math.max(this.expected, s.length);
    var dx = w / slots;
    var pad = 3;
    var self = this;

    function run(from, to, phase) {
        var c = THEMES[phase] || THEMES.idle;
        var grad = ctx.createLinearGradient(0, 0, 0, h);
        grad.addColorStop(0, hexA(c[1], .34));
        grad.addColorStop(1, hexA(c[1], 0));

        ctx.beginPath();
        var x0 = from * dx;
        ctx.moveTo(x0, h);
        for (var j = from; j <= to; j++) {
            var x = j * dx;
            var y = h - pad - (s[j].v / max) * (h - pad * 2);
            ctx.lineTo(x, y);
        }
        ctx.lineTo(to * dx, h);
        ctx.closePath();
        ctx.fillStyle = grad;
        ctx.fill();

        ctx.beginPath();
        for (var k = from; k <= to; k++) {
            var xx = k * dx;
            var yy = h - pad - (s[k].v / max) * (h - pad * 2);
            if (k === from) { ctx.moveTo(xx, yy); } else { ctx.lineTo(xx, yy); }
        }
        ctx.strokeStyle = c[1];
        ctx.lineWidth = 1.8;
        ctx.lineJoin = 'round';
        ctx.stroke();
    }

    var start = 0;
    for (i = 1; i <= s.length; i++) {
        if (i === s.length || s[i].p !== s[start].p) {
            if (i - 1 > start) { run(start, i - 1, s[start].p); }
            start = i;
        }
    }
};

function hexA(hex, a) {
    var v = hex.replace('#', '');
    if (v.length === 3) { v = v[0] + v[0] + v[1] + v[1] + v[2] + v[2]; }
    var n = parseInt(v, 16);
    return 'rgba(' + ((n >> 16) & 255) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
}

/* ------------------------------------------------------------ elements --- */
var gauge = new Gauge($('gauge'));
var graph = new Graph($('graph'));

var elGo       = $('go');
var elReadout  = $('readout');
var elPhaseTxt = $('phaseText');
var elPhaseIco = $('phaseIcon');
var elVal      = $('speedVal');
var elUnit     = document.querySelector('.readout .unit');
var elActions  = $('actions');
var elMsg      = $('msg');

var TILES = {
    ping:   { box: $('statPing'),   val: $('valPing'),   unit: 'ms' },
    jitter: { box: $('statJitter'), val: $('valJitter'), unit: 'ms' },
    dl:     { box: $('statDl'),     val: $('valDl'),     unit: 'Mbps' },
    ul:     { box: $('statUl'),     val: $('valUl'),     unit: 'Mbps' }
};

var ICONS = {
    ping:     '<path d="M2 12h4l3-8 6 16 3-8h4"/>',
    download: '<path d="M12 4v14M6 13l6 6 6-6"/>',
    upload:   '<path d="M12 20V6M6 11l6-6 6 6"/>'
};

var LABELS = { ping: 'Latency', download: 'Download', upload: 'Upload' };

function fmtSpeed(v) {
    if (v === null || v === undefined || !isFinite(v)) { return '–'; }
    if (v >= 1000) { return v.toFixed(0); }
    if (v >= 100)  { return v.toFixed(1); }
    return v.toFixed(2);
}
function fmtMs(v) {
    if (v === null || v === undefined || !isFinite(v)) { return '–'; }
    return v < 10 ? v.toFixed(1) : String(Math.round(v));
}

function setTile(key, text) {
    var t = TILES[key];
    t.val.innerHTML = text + '<small>' + t.unit + '</small>';
}

function resetUI() {
    for (var k in TILES) {
        TILES[k].box.classList.remove('active', 'done');
        setTile(k, '–');
    }
    elMsg.hidden = true;
    elMsg.textContent = '';
    graph.clear();
    gauge.rest();
}

/* ------------------------------------------------------------- running --- */
var worker = null;
var running = false;
var lastResult = null;

function setPhase(phase) {
    elReadout.hidden = false;
    elGo.hidden = true;
    elReadout.className = 'readout' + (phase === 'download' ? ' is-dl' : phase === 'upload' ? ' is-ul' : '');
    elPhaseIco.innerHTML = ICONS[phase] || '';
    elPhaseTxt.textContent = LABELS[phase] || '';
    elUnit.textContent = phase === 'ping' ? 'ms' : 'Mbps';

    for (var k in TILES) { TILES[k].box.classList.remove('active'); }
    if (phase === 'ping') {
        TILES.ping.box.classList.add('active');
        TILES.jitter.box.classList.add('active');
        gauge.setTheme('ping');
    } else if (phase === 'download') {
        TILES.dl.box.classList.add('active');
        gauge.reset();
        gauge.setTheme('download');
    } else if (phase === 'upload') {
        TILES.ul.box.classList.add('active');
        gauge.reset();
        gauge.setTheme('upload');
    }
}

function start() {
    if (running) { return; }
    if (location.protocol === 'file:') {
        showError('Open this through your Apache server (for example http://localhost/speedtest/), not as a local file – browsers block Web Workers on file:// URLs.');
        return;
    }
    if (typeof Worker === 'undefined') {
        showError('This browser has no Web Worker support, which the test engine needs.');
        return;
    }

    running = true;
    lastResult = null;
    resetUI();
    graph.expected = Math.ceil(((settings.graceTime + settings.dlTime) +
                                (settings.graceTime + settings.ulTime)) * 10) + 12;
    $('graph').classList.add('on');
    graph.resize();

    elActions.innerHTML = '';
    var stop = document.createElement('button');
    stop.className = 'ghost-btn';
    stop.type = 'button';
    stop.textContent = 'Abort';
    on(stop, 'click', abort);
    elActions.appendChild(stop);

    try {
        worker = new Worker('assets/worker.js?v=1');
    } catch (e) {
        running = false;
        showError('Could not start the test engine: ' + e.message);
        return;
    }

    worker.onmessage = onWorkerMessage;
    worker.onerror = function (e) {
        showError('Test engine error: ' + (e.message || 'unknown'));
        finish(false);
    };

    worker.postMessage({
        cmd: 'start',
        cfg: {
            backend:   BACKEND,
            pingCount: +settings.pingCount,
            dlTime:    +settings.dlTime,
            ulTime:    +settings.ulTime,
            dlStreams: +settings.dlStreams,
            ulStreams: +settings.ulStreams,
            dlCkSize:  +settings.dlCkSize,
            ulCkSize:  +settings.ulCkSize,
            graceTime: +settings.graceTime,
            overhead:  +settings.overhead
        }
    });
}

function onWorkerMessage(e) {
    var m = e.data || {};

    if (m.type === 'phase') {
        setPhase(m.phase);

    } else if (m.type === 'ping') {
        setTile('ping', fmtMs(m.ping));
        setTile('jitter', fmtMs(m.jitter));
        elVal.textContent = fmtMs(m.ping);

    } else if (m.type === 'update') {
        gauge.set(m.speed);
        elVal.textContent = fmtSpeed(m.speed);
        graph.push(m.phase, m.speed);
        if (m.avg > 0) { setTile(m.phase === 'download' ? 'dl' : 'ul', fmtSpeed(m.avg)); }

    } else if (m.type === 'phaseDone') {
        if (m.phase === 'ping') {
            TILES.ping.box.classList.remove('active');
            TILES.jitter.box.classList.remove('active');
            TILES.ping.box.classList.add('done');
            TILES.jitter.box.classList.add('done');
        } else {
            var key = m.phase === 'download' ? 'dl' : 'ul';
            TILES[key].box.classList.remove('active');
            TILES[key].box.classList.add('done');
            setTile(key, fmtSpeed(m.value));
            gauge.set(m.value);
            elVal.textContent = fmtSpeed(m.value);
        }

    } else if (m.type === 'done') {
        lastResult = m.result;
        finish(true);

    } else if (m.type === 'error') {
        showError(m.message);
        finish(false);
    }
}

function abort() {
    if (worker) { worker.postMessage({ cmd: 'abort' }); }
    finish(false);
}

function finish(ok) {
    running = false;
    if (worker) { worker.terminate(); worker = null; }

    for (var k in TILES) { TILES[k].box.classList.remove('active'); }

    elActions.innerHTML = '';
    var again = document.createElement('button');
    again.className = 'btn primary';
    again.type = 'button';
    again.textContent = 'Test again';
    on(again, 'click', function () {
        elReadout.hidden = true;
        elGo.hidden = false;
        elActions.innerHTML = '';
        resetUI();
        $('graph').classList.remove('on');
    });
    elActions.appendChild(again);

    if (ok && lastResult && settings.save && BOOT.saveResults) { saveResult(lastResult); }
}

function showError(text) {
    elMsg.textContent = text;
    elMsg.hidden = false;
}

/* --------------------------------------------------------- persistence --- */
function saveResult(r) {
    var body = {
        ping: r.ping, jitter: r.jitter, dl: r.dl, ul: r.ul,
        agent: (navigator.userAgent || '').slice(0, 60)
    };
    fetch(BACKEND + 'results.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
        cache: 'no-store'
    }).then(function (res) { return res.json(); })
      .then(function (j) { if (j && j.ok === false) { showError('Result not saved: ' + j.error); } })
      .catch(function () { showError('Result not saved – could not reach results.php.'); });
}

function loadHistory() {
    var body = $('historyBody');
    body.innerHTML = '<div class="empty">Loading…</div>';
    fetch(BACKEND + 'results.php?limit=25', { cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
            if (!j || !j.results || !j.results.length) {
                body.innerHTML = '<div class="empty">No tests recorded yet.<br>Run one and it will show up here.</div>';
                return;
            }
            var rows = j.results.map(function (r) {
                var d = new Date(r.ts);
                var when = isNaN(d.getTime()) ? r.ts :
                    d.toLocaleDateString(undefined, { month: 'short', day: 'numeric' }) + ' ' +
                    d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
                return '<tr><td>' + esc(when) + '</td>' +
                       '<td>' + fmtMs(r.ping) + '</td>' +
                       '<td>' + fmtMs(r.jitter) + '</td>' +
                       '<td class="dl">' + fmtSpeed(r.dl) + '</td>' +
                       '<td class="ul">' + fmtSpeed(r.ul) + '</td></tr>';
            }).join('');
            body.innerHTML =
                '<table class="hist"><thead><tr>' +
                '<th>When</th><th>Ping</th><th>Jitter</th><th>Down</th><th>Up</th>' +
                '</tr></thead><tbody>' + rows + '</tbody></table>' +
                '<div class="empty" style="padding:14px 0 0">' + j.total + ' test' +
                (j.total === 1 ? '' : 's') + ' stored</div>';
        })
        .catch(function () {
            body.innerHTML = '<div class="empty">Could not read the history file.</div>';
        });
}

function esc(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
}

/* ------------------------------------------------------------- panels --- */
var scrim = $('scrim');

function openPanel(p) {
    document.querySelectorAll('.panel.open').forEach(function (x) {
        x.classList.remove('open'); x.setAttribute('aria-hidden', 'true');
    });
    p.classList.add('open');
    p.setAttribute('aria-hidden', 'false');
    scrim.classList.add('open');
}
function closePanels() {
    document.querySelectorAll('.panel.open').forEach(function (x) {
        x.classList.remove('open'); x.setAttribute('aria-hidden', 'true');
    });
    scrim.classList.remove('open');
}

on(scrim, 'click', closePanels);
document.querySelectorAll('[data-close]').forEach(function (b) { on(b, 'click', closePanels); });
on(document, 'keydown', function (e) { if (e.key === 'Escape') { closePanels(); } });

on($('btnSettings'), 'click', function () { fillSettings(); openPanel($('panelSettings')); });
on($('btnHistory'),  'click', function () { openPanel($('panelHistory')); loadHistory(); });

on($('btnClear'), 'click', function () {
    fetch(BACKEND + 'results.php?clear=1', { method: 'POST', cache: 'no-store' })
        .then(function () { loadHistory(); })
        .catch(function () {});
});

/* settings form ------------------------------------------------------- */
var FIELDS = ['pingCount', 'dlTime', 'ulTime', 'dlStreams', 'ulStreams',
              'dlCkSize', 'ulCkSize', 'graceTime', 'overhead'];

function fillSettings() {
    FIELDS.forEach(function (f) {
        var el = $('s_' + f);
        if (el) { el.value = settings[f]; }
    });
    var sv = $('s_save');
    if (sv) {
        sv.checked = !!settings.save;
        sv.disabled = !BOOT.saveResults;
    }
    var pm = $('postMax');
    if (pm && BOOT.server) { pm.textContent = BOOT.server.postMax || 'unknown'; }
}

function readSettings() {
    FIELDS.forEach(function (f) {
        var el = $('s_' + f);
        if (!el) { return; }
        var v = parseFloat(el.value);
        if (!isFinite(v)) { return; }
        var lo = parseFloat(el.min), hi = parseFloat(el.max);
        if (isFinite(lo)) { v = Math.max(lo, v); }
        if (isFinite(hi)) { v = Math.min(hi, v); }
        settings[f] = v;
        el.value = v;
    });
    var sv = $('s_save');
    if (sv) { settings.save = sv.checked && BOOT.saveResults !== false; }
    store.set(settings);
}

document.querySelectorAll('#panelSettings input').forEach(function (el) {
    on(el, 'change', readSettings);
});

on($('btnReset'), 'click', function () {
    store.clear();
    var d = defaults();
    for (var k in d) { settings[k] = d[k]; }
    fillSettings();
    store.set(settings);
});

/* --------------------------------------------------------------- boot --- */
on(elGo, 'click', start);

var rz;
on(window, 'resize', function () {
    clearTimeout(rz);
    rz = setTimeout(function () {
        gauge.resize();
        if (!running) { gauge.rest(); }
        graph.resize();
    }, 90);
});

gauge.resize();
gauge.rest();
graph.resize();

/* Fonts can land after first paint and change tick metrics. */
if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(function () { gauge.draw(); });
}

window.SPEEDTEST = { start: start, abort: abort, gauge: gauge, settings: settings };

})();
