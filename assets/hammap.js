/* ==========================================================================
   hammap.js -- a slippy map that works with NO INTERNET.

   A captive portal client has no route to the outside world, so Leaflet +
   OpenStreetMap tiles would show a grey void. This draws its own map on a
   canvas: Web Mercator projection, lat/long graticule, range rings from the
   station, scale bar, click-to-place marker.

   If you pre-cache real tiles into assets/tiles/{z}/{x}/{y}.png (see
   tools/fetch-tiles.sh) they are drawn underneath automatically. Missing
   tiles are simply skipped -- the map still works.

   No dependencies. No network calls unless local tiles exist.
   ========================================================================== */
(function (global) {
  'use strict';

  var TILE = 256;
  var D2R = Math.PI / 180, R2D = 180 / Math.PI;

  function lonToWorld(lon) { return (lon + 180) / 360; }
  function latToWorld(lat) {
    var s = Math.sin(Math.max(-85.05, Math.min(85.05, lat)) * D2R);
    return 0.5 - Math.log((1 + s) / (1 - s)) / (4 * Math.PI);
  }
  function worldToLon(x) { return x * 360 - 180; }
  function worldToLat(y) {
    var n = Math.PI * (1 - 2 * y);
    return R2D * Math.atan(0.5 * (Math.exp(n) - Math.exp(-n)));
  }

  function haversine(a1, o1, a2, o2) {
    var R = 6371.0088, dp = (a2 - a1) * D2R, dl = (o2 - o1) * D2R;
    var h = Math.sin(dp / 2) * Math.sin(dp / 2) +
            Math.cos(a1 * D2R) * Math.cos(a2 * D2R) * Math.sin(dl / 2) * Math.sin(dl / 2);
    return R * 2 * Math.atan2(Math.sqrt(h), Math.sqrt(1 - h));
  }
  function bearing(a1, o1, a2, o2) {
    var p1 = a1 * D2R, p2 = a2 * D2R, dl = (o2 - o1) * D2R;
    var y = Math.sin(dl) * Math.cos(p2);
    var x = Math.cos(p1) * Math.sin(p2) - Math.sin(p1) * Math.cos(p2) * Math.cos(dl);
    return (Math.atan2(y, x) * R2D + 360) % 360;
  }
  var PTS = ['N','NNE','NE','ENE','E','ESE','SE','SSE','S','SSW','SW','WSW','W','WNW','NW','NNW'];
  function compass(d) { return PTS[Math.round((d % 360) / 22.5) % 16]; }

  function grid6(lat, lon) {
    var A = 'ABCDEFGHIJKLMNOPQRSTUVWX';
    var la = lat + 90, lo = lon + 180;
    return A[Math.floor(lo / 20)] + A[Math.floor(la / 10)] +
           Math.floor((lo % 20) / 2) + Math.floor(la % 10) +
           (A[Math.floor((lo % 2) * 12)] + A[Math.floor((la % 1) * 24)]).toLowerCase();
  }

  function dm(v, isLat) {
    var hemi = isLat ? (v >= 0 ? 'N' : 'S') : (v >= 0 ? 'E' : 'W');
    var a = Math.abs(v), d = Math.floor(a), m = (a - d) * 60;
    // 59.997' rounds to 60.00' -- carry into the degrees instead of printing
    // nonsense like 080°60.00'W for what is really 081°00.00'W.
    if (m >= 59.995) { m = 0; d += 1; }
    var ds = isLat ? ('0' + d).slice(-2) : ('00' + d).slice(-3);
    var ms = (m < 10 ? '0' : '') + m.toFixed(2);
    return ds + '°' + ms + "'" + hemi;
  }

  /* ---------------------------------------------------------------- */

  function HamMap(canvas, opts) {
    opts = opts || {};
    this.cv     = canvas;
    this.ctx    = canvas.getContext('2d');
    this.station= opts.station || null;          // {lat, lon, label}
    this.zoom   = opts.zoom || 11;
    this.minZoom= 3; this.maxZoom = 16;
    this.center = { lat: opts.lat, lon: opts.lon };
    this.marker = (opts.markerLat != null) ? { lat: opts.markerLat, lon: opts.markerLon } : null;
    this.points = opts.points || [];             // [{lat,lon,label,color,link}]
    this.readOnly = !!opts.readOnly;
    this.onPick = opts.onPick || function () {};
    this.onHover= opts.onHover || function () {};
    this.rings  = opts.rings !== false;
    this.tileUrl= opts.tileUrl || null;          // e.g. 'assets/tiles/{z}/{x}/{y}.png'
    this.tiles  = {};                            // cache: key -> Image | 'bad'
    this._pending = 0;                           // tile images still loading
    this._tileBoost = 0;                         // +1 during export for sharper tiles
    this.hover  = null;
    this._dragging = false;
    this._moved = 0;

    if (this.center.lat == null && this.station) {
      this.center = { lat: this.station.lat, lon: this.station.lon };
    }
    if (this.center.lat == null) { this.center = { lat: 20, lon: 0 }; this.zoom = Math.min(this.zoom, 2); }

    this._bind();
    this.resize();
  }

  HamMap.prototype.resize = function () {
    var box = this.cv.parentNode.getBoundingClientRect();
    var w = Math.max(240, Math.round(box.width));
    var h = Math.round(Math.min(430, Math.max(240, w * 0.62)));
    var dpr = global.devicePixelRatio || 1;
    this.w = w; this.h = h; this.dpr = dpr;
    this.cv.width = w * dpr; this.cv.height = h * dpr;
    this.cv.style.width = w + 'px'; this.cv.style.height = h + 'px';
    this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    this.draw();
  };

  /* --- projection helpers, screen <-> geo --- */
  HamMap.prototype.scale = function () { return TILE * Math.pow(2, this.zoom); };
  HamMap.prototype.project = function (lat, lon) {
    var s = this.scale();
    return {
      x: (lonToWorld(lon) - lonToWorld(this.center.lon)) * s + this.w / 2,
      y: (latToWorld(lat) - latToWorld(this.center.lat)) * s + this.h / 2
    };
  };
  HamMap.prototype.unproject = function (px, py) {
    var s = this.scale();
    return {
      lat: worldToLat(latToWorld(this.center.lat) + (py - this.h / 2) / s),
      lon: worldToLon(lonToWorld(this.center.lon) + (px - this.w / 2) / s)
    };
  };

  /* --- events --- */
  HamMap.prototype._bind = function () {
    var self = this, last = null;

    function pt(e) {
      var r = self.cv.getBoundingClientRect();
      var t = e.touches ? e.touches[0] : e;
      return { x: t.clientX - r.left, y: t.clientY - r.top };
    }

    function down(e) {
      self._dragging = true; self._moved = 0; last = pt(e);
      self.cv.style.cursor = 'grabbing';
    }
    function move(e) {
      var p = pt(e);
      if (self._dragging && last) {
        var dx = p.x - last.x, dy = p.y - last.y;
        self._moved += Math.abs(dx) + Math.abs(dy);
        var s = self.scale();
        self.center = {
          lat: worldToLat(latToWorld(self.center.lat) - dy / s),
          lon: worldToLon(lonToWorld(self.center.lon) - dx / s)
        };
        last = p;
        self.draw();
        if (e.cancelable) e.preventDefault();
      } else {
        self.hover = self.unproject(p.x, p.y);
        self.onHover(self.hover);
        self.draw();
      }
    }
    function up(e) {
      if (self._dragging && self._moved < 5 && !self.readOnly) {
        var p = pt(e.changedTouches ? { touches: e.changedTouches } : e);
        var g = self.unproject(p.x, p.y);
        self.setMarker(g.lat, g.lon, true);
      }
      self._dragging = false; last = null;
      self.cv.style.cursor = 'crosshair';
    }

    this.cv.addEventListener('mousedown', down);
    global.addEventListener('mousemove', move);
    global.addEventListener('mouseup', up);
    this.cv.addEventListener('mouseleave', function () { self.hover = null; self.draw(); });

    this.cv.addEventListener('touchstart', down, { passive: true });
    this.cv.addEventListener('touchmove', move, { passive: false });
    this.cv.addEventListener('touchend', up);

    this.cv.addEventListener('wheel', function (e) {
      e.preventDefault();
      var p = pt(e), before = self.unproject(p.x, p.y);
      self.setZoom(self.zoom + (e.deltaY < 0 ? 0.6 : -0.6), true);
      var after = self.unproject(p.x, p.y);
      self.center = {
        lat: worldToLat(latToWorld(self.center.lat) + latToWorld(before.lat) - latToWorld(after.lat)),
        lon: worldToLon(lonToWorld(self.center.lon) + lonToWorld(before.lon) - lonToWorld(after.lon))
      };
      self.draw();
    }, { passive: false });

    global.addEventListener('resize', function () { self.resize(); });
  };

  HamMap.prototype.setZoom = function (z, quiet) {
    this.zoom = Math.max(this.minZoom, Math.min(this.maxZoom, z));
    if (!quiet) this.draw();
  };
  HamMap.prototype.zoomBy = function (d) { this.setZoom(this.zoom + d); };

  HamMap.prototype.setMarker = function (lat, lon, fire) {
    this.marker = { lat: lat, lon: lon };
    this.draw();
    if (fire !== false) this.onPick(lat, lon);
  };
  HamMap.prototype.panTo = function (lat, lon, zoom) {
    this.center = { lat: lat, lon: lon };
    if (zoom) this.zoom = zoom;
    this.draw();
  };
  HamMap.prototype.setPoints = function (pts) {
    this.points = pts || [];
    this.draw();
  };

  /* Zoom/pan so the station and every point are visible. */
  HamMap.prototype.fitAll = function () {
    var pts = (this.points || []).slice();
    if (this.station) pts.push(this.station);
    if (this.marker)  pts.push(this.marker);
    if (!pts.length) return;
    if (pts.length === 1) { this.panTo(pts[0].lat, pts[0].lon, 12); return; }

    var minLa = 90, maxLa = -90, minLo = 180, maxLo = -180;
    pts.forEach(function (p) {
      minLa = Math.min(minLa, p.lat); maxLa = Math.max(maxLa, p.lat);
      minLo = Math.min(minLo, p.lon); maxLo = Math.max(maxLo, p.lon);
    });
    var cLat = (minLa + maxLa) / 2, cLon = (minLo + maxLo) / 2;
    // generous padding so the pin labels are not clipped at the edges
    var padW = Math.max(80, this.w - 150), padH = Math.max(80, this.h - 150);
    var dx = Math.abs(lonToWorld(maxLo) - lonToWorld(minLo)) || 1e-6;
    var dy = Math.abs(latToWorld(minLa) - latToWorld(maxLa)) || 1e-6;
    var z = Math.min(Math.log2(padW / (dx * TILE)), Math.log2(padH / (dy * TILE)));
    this.center = { lat: cLat, lon: cLon };
    this.setZoom(Math.min(14, Math.max(this.minZoom, z - 0.25)));
  };

  HamMap.prototype.homeToStation = function () {
    if (this.station) this.panTo(this.station.lat, this.station.lon, 12);
  };

  /* --- tiles (optional, local only) --- */
  HamMap.prototype._tile = function (z, x, y) {
    if (!this.tileUrl) return null;
    var key = z + '/' + x + '/' + y, t = this.tiles[key];
    if (t === 'bad') return null;
    if (t) return t.complete && t.naturalWidth ? t : null;
    var self = this, img = new Image();
    this.tiles[key] = img;
    this._pending++;
    img.onload  = function () { self._pending--; self.draw(); };
    img.onerror = function () { self._pending--; self.tiles[key] = 'bad'; };
    img.src = this.tileUrl.replace('{z}', z).replace('{x}', x).replace('{y}', y);
    return null;
  };

  HamMap.prototype._drawTiles = function (ctx) {
    if (!this.tileUrl) return;
    var z = Math.round(this.zoom) + (this._tileBoost || 0);
    if (z < 0 || z > 19) return;
    var s = TILE * Math.pow(2, z), k = this.scale() / s;
    var n = Math.pow(2, z);
    var wx = lonToWorld(this.center.lon) * s, wy = latToWorld(this.center.lat) * s;
    var x0 = Math.floor((wx - this.w / 2 / k) / TILE), x1 = Math.floor((wx + this.w / 2 / k) / TILE);
    var y0 = Math.floor((wy - this.h / 2 / k) / TILE), y1 = Math.floor((wy + this.h / 2 / k) / TILE);
    for (var ty = y0; ty <= y1; ty++) {
      if (ty < 0 || ty >= n) continue;
      for (var tx = x0; tx <= x1; tx++) {
        var mx = ((tx % n) + n) % n;
        var img = this._tile(z, mx, ty);
        if (!img) continue;
        var px = (tx * TILE - wx) * k + this.w / 2;
        var py = (ty * TILE - wy) * k + this.h / 2;
        ctx.drawImage(img, px, py, TILE * k + 1, TILE * k + 1);
      }
    }
  };

  /* --- graticule step chosen so labels never crowd --- */
  HamMap.prototype._step = function () {
    var steps = [10, 5, 2, 1, 0.5, 0.25, 0.1, 0.05, 0.025, 0.01, 0.005, 0.002, 0.001];
    var s = this.scale();
    for (var i = 0; i < steps.length; i++) {
      // pixels between two meridians at this step
      var px = (lonToWorld(this.center.lon + steps[i]) - lonToWorld(this.center.lon)) * s;
      if (px < 190) return steps[i];
    }
    return 0.001;
  };

  HamMap.prototype.draw = function () {
    var ctx = this.ctx, w = this.w, h = this.h;
    if (!w) return;

    // Expose the current view on the element. Handy for styling hooks, and it
    // makes the map's state readable from outside for testing.
    if (this.cv && this.cv.dataset && ctx === this.ctx) {
      this.cv.dataset.zoom = this.zoom.toFixed(2);
      this.cv.dataset.lat  = this.center.lat.toFixed(5);
      this.cv.dataset.lon  = this.center.lon.toFixed(5);
    }

    // ground
    ctx.fillStyle = '#eef1e8';
    ctx.fillRect(0, 0, w, h);
    this._drawTiles(ctx);

    // graticule
    var step = this._step();
    var tl = this.unproject(0, 0), br = this.unproject(w, h);
    ctx.lineWidth = 1;
    ctx.font = '10px ui-monospace, Menlo, Consolas, monospace';
    ctx.textBaseline = 'top';

    var lon0 = Math.floor(tl.lon / step) * step;
    for (var lo = lon0; lo <= br.lon + step; lo += step) {
      var p = this.project(this.center.lat, lo);
      if (p.x < -40 || p.x > w + 40) continue;
      var major = Math.abs(lo / (step * 5) - Math.round(lo / (step * 5))) < 1e-6;
      ctx.strokeStyle = major ? 'rgba(90,80,65,.30)' : 'rgba(90,80,65,.14)';
      ctx.beginPath(); ctx.moveTo(p.x + .5, 0); ctx.lineTo(p.x + .5, h); ctx.stroke();
      if (major) {
        var lbl = dm(lo, false);
        ctx.fillStyle = 'rgba(255,255,255,.8)';
        ctx.fillRect(p.x + 2, 2, ctx.measureText(lbl).width + 6, 13);
        ctx.fillStyle = '#5a5041'; ctx.fillText(lbl, p.x + 5, 4);
      }
    }
    var lat0 = Math.ceil(tl.lat / step) * step;
    for (var la = lat0; la >= br.lat - step; la -= step) {
      var q = this.project(la, this.center.lon);
      if (q.y < -40 || q.y > h + 40) continue;
      var maj = Math.abs(la / (step * 5) - Math.round(la / (step * 5))) < 1e-6;
      ctx.strokeStyle = maj ? 'rgba(90,80,65,.30)' : 'rgba(90,80,65,.14)';
      ctx.beginPath(); ctx.moveTo(0, q.y + .5); ctx.lineTo(w, q.y + .5); ctx.stroke();
      if (maj) {
        var l2 = dm(la, true);
        ctx.fillStyle = 'rgba(255,255,255,.8)';
        ctx.fillRect(2, q.y + 2, ctx.measureText(l2).width + 6, 13);
        ctx.fillStyle = '#5a5041'; ctx.fillText(l2, 5, q.y + 4);
      }
    }

    // range rings from the station
    if (this.station && this.rings) {
      var sp = this.project(this.station.lat, this.station.lon);
      var kmPerPx = haversine(
        this.center.lat, this.center.lon,
        this.center.lat, this.unproject(w / 2 + 100, h / 2).lon) / 100;
      ctx.setLineDash([4, 5]);
      [1, 2, 5, 10, 20, 50].forEach(function (km) {
        var r = km / kmPerPx;
        if (r < 22 || r > Math.max(w, h) * 1.4) return;
        ctx.strokeStyle = 'rgba(156,43,30,.28)';
        ctx.beginPath(); ctx.arc(sp.x, sp.y, r, 0, Math.PI * 2); ctx.stroke();
        ctx.fillStyle = 'rgba(156,43,30,.62)';
        ctx.font = '9px ui-monospace, Menlo, monospace';
        ctx.fillText(km + ' km', sp.x + 3, sp.y - r - 11);
      });
      ctx.setLineDash([]);

      // link line station <-> marker
      if (this.marker) {
        var mp = this.project(this.marker.lat, this.marker.lon);
        ctx.setLineDash([6, 4]);
        ctx.strokeStyle = 'rgba(31,91,134,.75)'; ctx.lineWidth = 2;
        ctx.beginPath(); ctx.moveTo(sp.x, sp.y); ctx.lineTo(mp.x, mp.y); ctx.stroke();
        ctx.setLineDash([]); ctx.lineWidth = 1;

        var midx = (sp.x + mp.x) / 2, midy = (sp.y + mp.y) / 2;
        var km = haversine(this.station.lat, this.station.lon, this.marker.lat, this.marker.lon);
        var bg = bearing(this.station.lat, this.station.lon, this.marker.lat, this.marker.lon);
        var txt = km.toFixed(1) + ' km ' + compass(bg);
        ctx.font = '10px ui-monospace, Menlo, monospace';
        var tw = ctx.measureText(txt).width;
        ctx.fillStyle = 'rgba(255,255,255,.92)';
        ctx.fillRect(midx - tw / 2 - 4, midy - 8, tw + 8, 15);
        ctx.strokeStyle = 'rgba(31,91,134,.4)';
        ctx.strokeRect(midx - tw / 2 - 4.5, midy - 8.5, tw + 9, 16);
        ctx.fillStyle = '#1f5b86';
        ctx.fillText(txt, midx - tw / 2, midy - 6);
      }

      this._pin(ctx, sp.x, sp.y, '#9c2b1e', this.station.label || 'STATION', true);
    }

    // extra operators
    if (this.points && this.points.length) {
      var sp2 = this.station ? this.project(this.station.lat, this.station.lon) : null;
      var self = this;
      // links first, so pins sit on top
      if (sp2) {
        ctx.setLineDash([5, 4]); ctx.lineWidth = 1.5;
        this.points.forEach(function (p) {
          if (p.link === false) return;
          var pp = self.project(p.lat, p.lon);
          ctx.strokeStyle = p.color ? p.color + '99' : 'rgba(31,91,134,.5)';
          ctx.beginPath(); ctx.moveTo(sp2.x, sp2.y); ctx.lineTo(pp.x, pp.y); ctx.stroke();
        });
        ctx.setLineDash([]); ctx.lineWidth = 1;
      }
      this.points.forEach(function (p) {
        var pp = self.project(p.lat, p.lon);
        self._pin(ctx, pp.x, pp.y, p.color || '#1f5b86', p.label || '', false);
      });
    }

    if (this.marker) {
      var m = this.project(this.marker.lat, this.marker.lon);
      this._pin(ctx, m.x, m.y, '#1f5b86', 'YOU', false);
    }

    this._scaleBar(ctx);
  };

  HamMap.prototype._pin = function (ctx, x, y, color, label, isTower) {
    ctx.save();
    if (isTower) {
      // little mast icon
      ctx.strokeStyle = color; ctx.lineWidth = 2;
      ctx.beginPath();
      ctx.moveTo(x, y); ctx.lineTo(x - 7, y + 12);
      ctx.moveTo(x, y); ctx.lineTo(x + 7, y + 12);
      ctx.moveTo(x - 4.5, y + 4); ctx.lineTo(x + 4.5, y + 4);
      ctx.stroke();
      ctx.beginPath(); ctx.arc(x, y - 3, 4, 0, Math.PI * 2);
      ctx.fillStyle = color; ctx.fill();
      ctx.strokeStyle = '#fff'; ctx.lineWidth = 1.5; ctx.stroke();
      // radiating arcs
      ctx.strokeStyle = color; ctx.globalAlpha = .55; ctx.lineWidth = 1.5;
      [8, 13].forEach(function (r) {
        ctx.beginPath(); ctx.arc(x, y - 3, r, -2.5, -0.65); ctx.stroke();
        ctx.beginPath(); ctx.arc(x, y - 3, r, Math.PI + 0.65, Math.PI + 2.5); ctx.stroke();
      });
      ctx.globalAlpha = 1;
    } else {
      ctx.beginPath();
      ctx.arc(x, y - 9, 7, Math.PI, 0);
      ctx.lineTo(x, y);
      ctx.closePath();
      ctx.fillStyle = color; ctx.fill();
      ctx.strokeStyle = '#fff'; ctx.lineWidth = 2; ctx.stroke();
      ctx.beginPath(); ctx.arc(x, y - 9, 2.6, 0, Math.PI * 2);
      ctx.fillStyle = '#fff'; ctx.fill();
    }
    ctx.font = 'bold 10px ui-monospace, Menlo, monospace';
    var tw = ctx.measureText(label).width;
    var ly = isTower ? y + 15 : y + 4;
    ctx.fillStyle = 'rgba(255,255,255,.92)';
    ctx.fillRect(x - tw / 2 - 4, ly, tw + 8, 14);
    ctx.strokeStyle = color; ctx.lineWidth = 1;
    ctx.strokeRect(x - tw / 2 - 4.5, ly - .5, tw + 9, 15);
    ctx.fillStyle = color;
    ctx.fillText(label, x - tw / 2, ly + 2);
    ctx.restore();
  };

  HamMap.prototype._scaleBar = function (ctx) {
    var kmPerPx = haversine(this.center.lat, this.center.lon,
                            this.center.lat, this.unproject(this.w / 2 + 100, this.h / 2).lon) / 100;
    var target = 90, km = kmPerPx * target;
    var nice = [0.1, 0.2, 0.5, 1, 2, 5, 10, 20, 50, 100, 200, 500];
    var pick = nice[0];
    for (var i = 0; i < nice.length; i++) { if (nice[i] <= km) pick = nice[i]; }
    var px = pick / kmPerPx;
    var x = this.w - px - 12, y = this.h - 16;
    ctx.strokeStyle = '#3a352c'; ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.moveTo(x, y - 5); ctx.lineTo(x, y); ctx.lineTo(x + px, y); ctx.lineTo(x + px, y - 5);
    ctx.stroke();
    ctx.font = '10px ui-monospace, Menlo, monospace';
    var t = pick < 1 ? (pick * 1000) + ' m' : pick + ' km';
    var tw = ctx.measureText(t).width;
    ctx.fillStyle = 'rgba(255,255,255,.85)';
    ctx.fillRect(x + px / 2 - tw / 2 - 3, y - 18, tw + 6, 13);
    ctx.fillStyle = '#3a352c';
    ctx.fillText(t, x + px / 2 - tw / 2, y - 17);
  };

  /* ------------------------------------------------------------------ */
  /* PNG export                                                          */
  /*                                                                     */
  /* Composes a standalone image: title bar, the map exactly as drawn    */
  /* (background tiles included when they exist), and a footer carrying  */
  /* the centre coordinates, grid square, scale and a legend of every    */
  /* station on it. Rendered at 2x so it prints and shares well.         */
  /* ------------------------------------------------------------------ */

  HamMap.prototype._waitForTiles = function (ms) {
    var self = this;
    return new Promise(function (resolve) {
      if (!self.tileUrl || !ms) { resolve(); return; }
      var t0 = Date.now(), quiet = 0;
      (function poll() {
        if (Date.now() - t0 > ms) { resolve(); return; }
        if (self._pending <= 0) {
          // Loading a tile can queue its neighbours, so require two
          // consecutive quiet polls before calling it done.
          if (++quiet >= 2) { resolve(); return; }
        } else {
          quiet = 0;
        }
        setTimeout(poll, 150);
      })();
    });
  };

  /**
   * Returns a Promise resolving to a canvas containing the finished image.
   * opts: {title, subtitle, scale, legend:[{label,color,sub}], note}
   */
  HamMap.prototype.exportCanvas = function (opts) {
    opts = opts || {};
    var self  = this;
    var k     = opts.scale || 2;
    var mapW  = this.w, mapH = this.h;
    var HEAD  = 54, FOOT = 0;

    var legend = opts.legend || [];
    var cols   = Math.max(1, Math.min(3, Math.ceil(legend.length / 4)));
    var rows   = Math.ceil(legend.length / cols);
    if (legend.length) { FOOT = 30 + rows * 17 + 12; } else { FOOT = 40; }

    // Warm the tile cache at the boosted zoom before composing. On a cold
    // cache these are fresh fetches through the gateway, so give them a real
    // budget -- and if they still have not arrived, drop back to the tiles
    // already on screen rather than exporting a half-empty map.
    var boost = (k >= 2 && this.tileUrl) ? 1 : 0;
    this._tileBoost = boost;
    if (boost) { this._drawTiles(this.ctx); }

    return this._waitForTiles(boost ? 12000 : 0).then(function () {
      if (boost && self._pending > 0) {
        // Still waiting on upstream. Use the loaded (lower-zoom) tiles: a
        // slightly softer map beats one with holes in it.
        self._tileBoost = 0;
      }
    }).then(function () {
      var out = document.createElement('canvas');
      out.width  = Math.round(mapW * k);
      out.height = Math.round((mapH + HEAD + FOOT) * k);
      var o = out.getContext('2d');
      o.setTransform(k, 0, 0, k, 0, 0);

      // paper
      o.fillStyle = '#ffffff';
      o.fillRect(0, 0, mapW, mapH + HEAD + FOOT);

      /* ---- title bar ---- */
      o.fillStyle = '#211e1a';
      o.fillRect(0, 0, mapW, HEAD);
      o.fillStyle = '#9c2b1e';
      o.fillRect(0, HEAD - 3, mapW, 3);

      o.fillStyle = '#ffffff';
      o.font = '700 19px ui-monospace, Menlo, Consolas, monospace';
      o.textBaseline = 'alphabetic';
      var title = opts.title || (self.station && self.station.label) || 'Map';
      o.fillText(title, 16, 26);

      o.fillStyle = '#b6ab99';
      o.font = '11px -apple-system, "Segoe UI", Roboto, sans-serif';
      if (opts.subtitle) { o.fillText(opts.subtitle, 16, 42); }

      var stamp = new Date().toISOString().slice(0, 16).replace('T', ' ') + 'Z';
      o.fillStyle = '#8f8676';
      o.font = '11px ui-monospace, Menlo, monospace';
      var sw = o.measureText(stamp).width;
      o.fillText(stamp, mapW - sw - 16, 26);
      if (self.tileUrl) {
        var attrib = 'Map data \u00A9 OpenStreetMap contributors';
        var aw = o.measureText(attrib).width;
        o.font = '9px -apple-system, sans-serif';
        aw = o.measureText(attrib).width;
        o.fillText(attrib, mapW - aw - 16, 42);
      }

      /* ---- the map, drawn by the live renderer into this context ---- */
      var savedCtx = self.ctx;
      o.save();
      o.translate(0, HEAD);
      o.beginPath(); o.rect(0, 0, mapW, mapH); o.clip();
      self.ctx = o;
      try { self.draw(); } catch (e) { /* keep going, we still want a file */ }
      self.ctx = savedCtx;
      o.restore();

      // hairline around the map
      o.strokeStyle = '#c9bfa9'; o.lineWidth = 1;
      o.strokeRect(0.5, HEAD + 0.5, mapW - 1, mapH - 1);

      /* ---- footer ---- */
      var fy = HEAD + mapH;
      o.fillStyle = '#f6f2e9';
      o.fillRect(0, fy, mapW, FOOT);
      o.strokeStyle = '#ddd4c2';
      o.beginPath(); o.moveTo(0, fy + 0.5); o.lineTo(mapW, fy + 0.5); o.stroke();

      o.fillStyle = '#7d7466';
      o.font = '10px ui-monospace, Menlo, monospace';
      var centreTxt = 'Centre ' + dm(self.center.lat, true) + '  ' + dm(self.center.lon, false) +
                      '   Grid ' + grid6(self.center.lat, self.center.lon) +
                      '   Zoom ' + self.zoom.toFixed(1);
      o.fillText(centreTxt, 16, fy + 18);

      if (opts.note) {
        var nw = o.measureText(opts.note).width;
        o.fillText(opts.note, mapW - nw - 16, fy + 18);
      }

      if (legend.length) {
        var colW = (mapW - 32) / cols;
        legend.forEach(function (item, i) {
          var c = Math.floor(i / rows), r = i % rows;
          var x = 16 + c * colW, y = fy + 34 + r * 17;
          o.fillStyle = item.color || '#1f5b86';
          o.beginPath(); o.arc(x + 4, y + 3, 4, 0, Math.PI * 2); o.fill();
          o.fillStyle = '#211e1a';
          o.font = '700 11px ui-monospace, Menlo, monospace';
          o.fillText(item.label, x + 14, y + 7);
          if (item.sub) {
            var lw = o.measureText(item.label).width;
            o.fillStyle = '#7d7466';
            o.font = '10px -apple-system, "Segoe UI", sans-serif';
            o.fillText(item.sub, x + 20 + lw, y + 7);
          }
        });
      }

      self._tileBoost = 0;
      self.draw();
      return out;
    });
  };

  /** Compose and hand the browser a download. Returns a Promise. */
  HamMap.prototype.savePNG = function (filename, opts) {
    return this.exportCanvas(opts).then(function (canvas) {
      return new Promise(function (resolve, reject) {
        var done = function (url, revoke) {
          var a = document.createElement('a');
          a.href = url;
          a.download = filename || 'map.png';
          document.body.appendChild(a);
          a.click();
          setTimeout(function () {
            a.remove();
            if (revoke) URL.revokeObjectURL(url);
          }, 400);
          resolve(true);
        };
        try {
          if (canvas.toBlob) {
            canvas.toBlob(function (b) {
              if (!b) { reject(new Error('could not encode the image')); return; }
              done(URL.createObjectURL(b), true);
            }, 'image/png');
          } else {
            done(canvas.toDataURL('image/png'), false);
          }
        } catch (e) {
          // A tainted canvas means a tile came from another origin.
          reject(new Error('the map could not be saved because a background tile came from another server'));
        }
      });
    });
  };

  global.HamMap = {
    create: function (canvas, opts) { return new HamMap(canvas, opts); },
    stamp: function () {
      // 2026-08-30T18:24:20.123Z  ->  20260830182420Z
      return new Date().toISOString().replace(/[-:T]/g, '').split('.')[0] + 'Z';
    },
    grid: grid6, dm: dm, distance: haversine, bearing: bearing, compass: compass
  };
})(window);
