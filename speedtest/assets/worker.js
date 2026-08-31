/* =============================================================================
 * Private SpeedTest - measurement engine
 *
 * Runs in a Web Worker so that gauge animation on the main thread can never
 * steal time from the byte counters. Everything here is plain ES2017.
 *
 * Messages in : { cmd: 'start', cfg: {...} } | { cmd: 'abort' }
 * Messages out: { type: 'phase',  phase }
 *               { type: 'ping',   ping, jitter, progress }
 *               { type: 'update', phase, speed, avg, progress }
 *               { type: 'phaseDone', phase, value }
 *               { type: 'done',   result }
 *               { type: 'error',  message }
 * ========================================================================== */
'use strict';

var cfg = null;
var stopped = false;
var controllers = new Set(); // in-flight fetch AbortControllers
var xhrs = new Set();        // in-flight XMLHttpRequests
var result = { ping: null, jitter: null, dl: null, ul: null };

var CAN_STREAM = (function () {
    try {
        return typeof fetch === 'function' &&
               typeof ReadableStream === 'function' &&
               'body' in Response.prototype;
    } catch (e) { return false; }
})();

self.onmessage = function (e) {
    var msg = e.data || {};
    if (msg.cmd === 'start') {
        if (cfg) { return; }
        cfg = msg.cfg;
        stopped = false;
        run();
    } else if (msg.cmd === 'abort') {
        abortAll();
    }
};

function post(o) { try { self.postMessage(o); } catch (e) {} }
function now() { return performance.now(); }
function rnd() { return Math.random().toString(36).slice(2) + Date.now().toString(36); }
function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

function abortAll() {
    stopped = true;
    controllers.forEach(function (c) { try { c.abort(); } catch (e) {} });
    controllers.clear();
    xhrs.forEach(function (x) { try { x.abort(); } catch (e) {} });
    xhrs.clear();
}

/* ---------------------------------------------------------------- main --- */
function run() {
    testPing()
        .then(function () { return stopped ? null : testDownload(); })
        .then(function () { return stopped ? null : testUpload(); })
        .then(function () {
            if (!stopped) { post({ type: 'done', result: result }); }
        })
        .catch(function (err) {
            if (!stopped) {
                post({ type: 'error', message: (err && err.message) ? err.message : String(err) });
            }
        });
}

/* ---------------------------------------------------------------- ping --- */
/* Latency is the *lowest* round trip we saw (that is the honest floor of the
 * link); jitter is the mean absolute difference between consecutive samples. */
function testPing() {
    post({ type: 'phase', phase: 'ping' });
    var url = cfg.backend + 'empty.php';
    var samples = [];
    var count = Math.max(3, cfg.pingCount | 0);
    var i = 0;

    function step() {
        if (stopped) { return Promise.resolve(); }
        return pingOnce(url).then(function (t) {
            i++;
            // The first request also pays for DNS + TCP + TLS setup, so it is
            // measured but never counted.
            if (t !== null && i > 1) { samples.push(t); }
            var p = summarise(samples);
            result.ping = p.ping;
            result.jitter = p.jitter;
            post({ type: 'ping', ping: p.ping, jitter: p.jitter, progress: i / count });
            if (i < count) { return step(); }
        });
    }

    return step().then(function () {
        try { performance.clearResourceTimings(); } catch (e) {}
        if (!stopped && !samples.length) {
            throw new Error('No reply from ' + url + ' - check that the backend folder ' +
                            'is where index.php expects it and that PHP is running.');
        }
        post({ type: 'phaseDone', phase: 'ping', value: result.ping });
    });
}

function summarise(s) {
    if (!s.length) { return { ping: null, jitter: null }; }
    var min = Math.min.apply(null, s);
    var jit = null;
    if (s.length > 1) {
        var sum = 0;
        for (var i = 1; i < s.length; i++) { sum += Math.abs(s[i] - s[i - 1]); }
        jit = sum / (s.length - 1);
    }
    return { ping: min, jitter: jit === null ? 0 : jit };
}

function pingOnce(url) {
    return new Promise(function (resolve) {
        var full = url + '?ping=' + rnd();
        var t0 = now();
        var xhr = new XMLHttpRequest();
        xhrs.add(xhr);
        xhr.open('GET', full, true);
        xhr.timeout = 5000;
        xhr.onload = function () {
            xhrs.delete(xhr);
            if (xhr.status < 200 || xhr.status >= 300) { resolve(null); return; }
            var t = now() - t0;
            // Resource Timing is far more precise than wall clock here: it
            // excludes the time the request spent queued in the browser.
            try {
                var abs = new URL(full, self.location.href).href;
                var entries = performance.getEntriesByName(abs);
                if (entries && entries.length) {
                    var en = entries[entries.length - 1];
                    if (en.responseStart > 0 && en.requestStart > 0) {
                        t = en.responseStart - en.requestStart;
                    }
                }
            } catch (e) {}
            resolve(t);
        };
        xhr.onerror = function () { xhrs.delete(xhr); resolve(null); };
        xhr.ontimeout = function () { xhrs.delete(xhr); resolve(null); };
        xhr.onabort = function () { xhrs.delete(xhr); resolve(null); };
        xhr.send();
    });
}

/* ------------------------------------------------------------ throughput --
 * Shared shape for both directions:
 *   - N connections run flat out, restarting themselves as they finish
 *   - a sampler ticks every 100 ms and reports instantaneous speed
 *   - the first `graceTime` seconds are thrown away, because TCP has not
 *     finished ramping and the number would read low
 *   - the reported figure is total bytes over the post-grace window
 * ------------------------------------------------------------------------ */
function throughput(phase, durationSec, startStreams) {
    return new Promise(function (resolve, reject) {
        var bytes = 0;
        var errors = 0;
        var failCode = 0;
        var t0 = now();
        var graceMs = Math.max(0, cfg.graceTime * 1000);
        var graceDone = graceMs === 0;
        var windowStart = t0;
        var lastBytes = 0;
        var lastTime = t0;
        var smooth = 0;
        var peak = 0;
        var totalMs = graceMs + durationSec * 1000;
        var finished = false;

        var api = {
            add: function (n) { bytes += n; },
            get stopped() { return stopped || finished; },
            fail: function (e, code) {
                errors++;
                if (code) { failCode = code; }
                if (errors > 30) { finish(e || new Error('Too many failed requests')); }
            }
        };

        var timer = setInterval(function () {
            if (finished) { return; }
            var t = now();

            if (!graceDone && t - t0 >= graceMs) {
                graceDone = true;
                bytes = 0; lastBytes = 0;
                windowStart = t; lastTime = t;
            }

            var dt = t - lastTime;
            if (dt >= 90) {
                var inst = ((bytes - lastBytes) * 8) / (dt / 1000) / 1e6;
                lastBytes = bytes; lastTime = t;
                // light exponential smoothing so the needle does not buzz
                smooth = smooth === 0 ? inst : (smooth * 0.6 + inst * 0.4);
                if (graceDone && smooth > peak) { peak = smooth; }
            }

            var avg = 0;
            if (graceDone) {
                var el = (t - windowStart) / 1000;
                if (el > 0.05) { avg = (bytes * 8) / el / 1e6 * cfg.overhead; }
            }

            post({
                type: 'update',
                phase: phase,
                speed: smooth * cfg.overhead,
                avg: avg,
                progress: Math.min(1, (t - t0) / totalMs)
            });

            if (t - t0 >= totalMs) { finish(null); }
        }, 100);

        function finish(err) {
            if (finished) { return; }
            finished = true;
            clearInterval(timer);
            var el = (now() - windowStart) / 1000;
            var final = (graceDone && el > 0.2) ? (bytes * 8) / el / 1e6 * cfg.overhead : 0;
            cleanup();
            if (err) {
                if (failCode === 413) {
                    err = new Error('The server refused the upload chunk (HTTP 413). Lower ' +
                                    '"Upload chunk" in Settings, or raise post_max_size in php.ini.');
                }
                reject(err);
            } else {
                resolve({ speed: final, peak: peak * cfg.overhead });
            }
        }

        function cleanup() {
            controllers.forEach(function (c) { try { c.abort(); } catch (e) {} });
            controllers.clear();
            xhrs.forEach(function (x) { try { x.abort(); } catch (e) {} });
            xhrs.clear();
            try { performance.clearResourceTimings(); } catch (e) {}
        }

        startStreams(api);
    });
}

/* ------------------------------------------------------------ download --- */
function testDownload() {
    post({ type: 'phase', phase: 'download' });
    var url = cfg.backend + 'garbage.php';

    return throughput('download', cfg.dlTime, function (api) {
        for (var i = 0; i < cfg.dlStreams; i++) {
            if (CAN_STREAM) { streamFetch(api, url); }
            else { streamXhr(api, url); }
        }
    }).then(function (r) {
        result.dl = r.speed;
        post({ type: 'phaseDone', phase: 'download', value: r.speed });
        return sleep(400);
    });
}

/* Preferred path: read the response as a stream and drop every chunk on the
 * floor. Nothing is ever buffered, so a 100 MiB request costs no memory. */
function streamFetch(api, url) {
    if (api.stopped) { return; }
    var ac = new AbortController();
    controllers.add(ac);

    fetch(url + '?ckSize=' + cfg.dlCkSize + '&r=' + rnd(), {
        cache: 'no-store',
        signal: ac.signal,
        credentials: 'omit'
    }).then(function (resp) {
        if (!resp.ok) { throw new Error('garbage.php returned HTTP ' + resp.status); }
        var reader = resp.body.getReader();
        function pump() {
            return reader.read().then(function (res) {
                if (res.done) { return; }
                api.add(res.value.byteLength);
                if (api.stopped) { try { reader.cancel(); } catch (e) {} return; }
                return pump();
            });
        }
        return pump();
    }).then(function () {
        controllers.delete(ac);
        streamFetch(api, url);
    }).catch(function (e) {
        controllers.delete(ac);
        if (api.stopped) { return; }
        api.fail(e);
        setTimeout(function () { streamFetch(api, url); }, 120);
    });
}

/* Fallback for browsers without streaming fetch. Smaller chunks keep the
 * buffered response from eating memory. */
function streamXhr(api, url) {
    if (api.stopped) { return; }
    var ck = Math.min(4, cfg.dlCkSize);
    var xhr = new XMLHttpRequest();
    xhrs.add(xhr);
    var prev = 0;
    xhr.open('GET', url + '?ckSize=' + ck + '&r=' + rnd(), true);
    xhr.onprogress = function (ev) {
        api.add(ev.loaded - prev);
        prev = ev.loaded;
        if (api.stopped) { try { xhr.abort(); } catch (e) {} }
    };
    xhr.onload = function () { xhrs.delete(xhr); streamXhr(api, url); };
    xhr.onerror = function () {
        xhrs.delete(xhr);
        if (api.stopped) { return; }
        api.fail(new Error('Download request failed'), xhr.status);
        setTimeout(function () { streamXhr(api, url); }, 120);
    };
    xhr.onabort = function () { xhrs.delete(xhr); };
    xhr.send();
}

/* -------------------------------------------------------------- upload --- */
function testUpload() {
    post({ type: 'phase', phase: 'upload' });
    var url = cfg.backend + 'empty.php';
    var blob = makeRandomBlob(Math.max(1, cfg.ulCkSize | 0) * 1048576);

    return throughput('upload', cfg.ulTime, function (api) {
        for (var i = 0; i < cfg.ulStreams; i++) { uploadStream(api, url, blob); }
    }).then(function (r) {
        result.ul = r.speed;
        post({ type: 'phaseDone', phase: 'upload', value: r.speed });
    });
}

/* fetch() gives no upload progress, so uploads use XHR. */
function uploadStream(api, url, blob) {
    if (api.stopped) { return; }
    var xhr = new XMLHttpRequest();
    xhrs.add(xhr);
    var prev = 0;

    function count(ev) {
        var d = ev.loaded - prev;
        if (d > 0) { api.add(d); prev = ev.loaded; }
    }

    xhr.upload.onprogress = count;
    xhr.upload.onload = count;
    xhr.onload = function () {
        xhrs.delete(xhr);
        if (xhr.status >= 400) {
            api.fail(new Error('Upload rejected: HTTP ' + xhr.status), xhr.status);
        }
        uploadStream(api, url, blob);
    };
    xhr.onerror = function () {
        xhrs.delete(xhr);
        if (api.stopped) { return; }
        api.fail(new Error('Upload request failed'), xhr.status);
        setTimeout(function () { uploadStream(api, url, blob); }, 120);
    };
    xhr.onabort = function () { xhrs.delete(xhr); };
    xhr.open('POST', url + '?r=' + rnd(), true);
    xhr.setRequestHeader('Content-Type', 'application/octet-stream');
    xhr.send(blob);
}

/* Real random bytes, so nothing on the path can compress the payload and
 * flatter the result. getRandomValues caps at 64 KiB per call. */
function makeRandomBlob(size) {
    var buf = new Uint8Array(size);
    for (var o = 0; o < size; o += 65536) {
        crypto.getRandomValues(buf.subarray(o, Math.min(o + 65536, size)));
    }
    return new Blob([buf], { type: 'application/octet-stream' });
}
