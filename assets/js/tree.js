/**
 * Interaktive Stammbaum-Bedienung:
 * - Zoom/Pan per Maus (Ziehen, Strg+Mausrad), Touch (Ziehen, Pinch) und Tastatur
 * - Vollbildmodus (Fullscreen API)
 * - Mini-Karte mit Ausschnittsrahmen und Klick/Ziehen zum Verschieben
 * - Letzte Position je Baum in localStorage, gespeicherte Ansichten per Formular
 */
(function () {
    'use strict';

    var viewer = document.getElementById('gw-viewer');
    var scroll = document.getElementById('gw-scroll');
    var canvas = document.getElementById('gw-canvas');
    var content = document.getElementById('gw-content');
    if (!viewer || !scroll || !canvas || !content) { return; }

    var MIN_Z = 0.2, MAX_Z = 3;
    var z = 1, tx = 0, ty = 0;
    var baseW = 0, baseH = 0, viewW = 0, viewH = 0;

    var treeKey = viewer.getAttribute('data-tree-key') || 'tree';
    var storeKey = 'gw-tree-pos:' + treeKey;
    var miniPrefKey = 'gw-tree-minimap';
    var pointers = {};
    var pointerCount = 0;
    var panStart = null;
    var pinchStart = null;
    var moved = false;
    var suppressClick = false;
    var miniDragging = false;
    var rafMini = 0;
    var saveTimer = 0;

    var zoomLabel = document.getElementById('gw-zoom-reset');
    var zoomInBtn = document.getElementById('gw-zoom-in');
    var zoomOutBtn = document.getElementById('gw-zoom-out');
    var fitBtn = document.getElementById('gw-fit');
    var fsBtn = document.getElementById('gw-fullscreen');
    var miniBtn = document.getElementById('gw-minimap-toggle');
    var minimap = document.getElementById('gw-minimap');
    var miniCanvas = document.getElementById('gw-minimap-canvas');
    var hiddenZoom = document.getElementById('gw-save-zoom');
    var hiddenCx = document.getElementById('gw-save-cx');
    var hiddenCy = document.getElementById('gw-save-cy');

    function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }

    function clampTx(v) {
        var sw = baseW * z;
        if (sw <= viewW) { return (viewW - sw) / 2; }
        return Math.min(0, Math.max(viewW - sw, v));
    }

    function clampTy(v) {
        var sh = baseH * z;
        if (sh <= viewH) { return (viewH - sh) / 2; }
        return Math.min(0, Math.max(viewH - sh, v));
    }

    function measure() {
        baseW = Math.max(1, content.offsetWidth);
        baseH = Math.max(1, content.offsetHeight);
        viewW = Math.max(1, scroll.clientWidth);
        viewH = Math.max(1, scroll.clientHeight);
    }

    function scrollPoint(clientX, clientY) {
        var r = scroll.getBoundingClientRect();
        return {
            x: clientX - r.left - scroll.clientLeft,
            y: clientY - r.top - scroll.clientTop
        };
    }

    function scheduleSave(cx, cy) {
        clearTimeout(saveTimer);
        saveTimer = setTimeout(function () {
            try {
                localStorage.setItem(storeKey, JSON.stringify({ z: z, cx: cx, cy: cy }));
            } catch (e) { /* localStorage nicht verfuegbar */ }
        }, 150);
    }

    function apply(skipSave) {
        if (!baseW) { measure(); }
        tx = clampTx(tx);
        ty = clampTy(ty);
        canvas.style.transform = 'translate(' + tx.toFixed(2) + 'px,' + ty.toFixed(2) + 'px) scale(' + z.toFixed(4) + ')';
        if (zoomLabel) { zoomLabel.textContent = Math.round(z * 100) + '%'; }
        if (baseW) {
            var cx = (viewW / 2 - tx) / z;
            var cy = (viewH / 2 - ty) / z;
            if (hiddenZoom) { hiddenZoom.value = z.toFixed(3); }
            if (hiddenCx) { hiddenCx.value = Math.max(0, cx).toFixed(1); }
            if (hiddenCy) { hiddenCy.value = Math.max(0, cy).toFixed(1); }
            if (!skipSave) { scheduleSave(cx, cy); }
        }
        scheduleMini();
    }

    function mainWorldCenter() {
        var main = content.querySelector('.gw-card.gw-center')
            || content.querySelector('.hg-here')
            || content.querySelector('.gw-fan');
        if (main) {
            var cr = content.getBoundingClientRect();
            var mr = main.getBoundingClientRect();
            if (mr.width > 0 && mr.height > 0) {
                return {
                    x: (mr.left - cr.left + mr.width / 2) / z,
                    y: (mr.top - cr.top + mr.height / 2) / z
                };
            }
        }
        return { x: baseW / 2, y: baseH / 2 };
    }

    function centerOn(world, newZ) {
        z = clamp(newZ, MIN_Z, MAX_Z);
        tx = viewW / 2 - world.x * z;
        ty = viewH / 2 - world.y * z;
        apply();
    }

    function zoomAt(px, py, newZ) {
        if (!baseW) { return; }
        newZ = clamp(newZ, MIN_Z, MAX_Z);
        if (Math.abs(newZ - z) < 0.0001) { return; }
        var wx = (px - tx) / z;
        var wy = (py - ty) / z;
        z = newZ;
        tx = px - wx * z;
        ty = py - wy * z;
        apply();
    }

    function zoomCenter(factor) {
        zoomAt(viewW / 2, viewH / 2, z * factor);
    }

    function resetZoom() {
        var c = mainWorldCenter();
        centerOn(c, 1);
    }

    function fitToView() {
        var m = 16;
        var nz = Math.min((viewW - m * 2) / baseW, (viewH - m * 2) / baseH);
        nz = clamp(nz, MIN_Z, MAX_Z);
        z = nz;
        tx = (viewW - baseW * z) / 2;
        ty = (viewH - baseH * z) / 2;
        apply();
    }

    function remeasureKeepCenter() {
        if (!baseW) { return; }
        var world = { x: (viewW / 2 - tx) / z, y: (viewH / 2 - ty) / z };
        measure();
        tx = viewW / 2 - world.x * z;
        ty = viewH / 2 - world.y * z;
        apply();
    }

    /* ---------- Mini-Karte ---------- */
    function miniVisible() {
        return !!minimap && !minimap.classList.contains('gw-hidden');
    }

    function miniGeometry() {
        var r = miniCanvas.getBoundingClientRect();
        var cw = Math.max(1, r.width), ch = Math.max(1, r.height);
        var pad = 5;
        var scale = Math.min((cw - pad * 2) / baseW, (ch - pad * 2) / baseH);
        return {
            cw: cw, ch: ch, scale: scale,
            ox: (cw - baseW * scale) / 2,
            oy: (ch - baseH * scale) / 2
        };
    }

    function scheduleMini() {
        if (rafMini) { return; }
        rafMini = requestAnimationFrame(function () {
            rafMini = 0;
            drawMini();
        });
    }

    function domRectToWorld(r, cr) {
        return {
            x: (r.left - cr.left) / z,
            y: (r.top - cr.top) / z,
            w: r.width / z,
            h: r.height / z
        };
    }

    function drawMini() {
        if (!miniCanvas || !baseW || !miniVisible()) { return; }
        var rect = miniCanvas.getBoundingClientRect();
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        var cw = Math.max(1, Math.round(rect.width));
        var ch = Math.max(1, Math.round(rect.height));
        if (miniCanvas.width !== Math.round(cw * dpr) || miniCanvas.height !== Math.round(ch * dpr)) {
            miniCanvas.width = Math.round(cw * dpr);
            miniCanvas.height = Math.round(ch * dpr);
        }
        var ctx = miniCanvas.getContext('2d');
        if (!ctx) { return; }
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, cw, ch);
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, cw, ch);

        var g = miniGeometry();
        var scale = g.scale, ox = g.ox, oy = g.oy;
        function mx(x) { return ox + x * scale; }
        function my(y) { return oy + y * scale; }

        var cr = content.getBoundingClientRect();
        var bx = mx(0), by = my(0), bw = baseW * scale, bh = baseH * scale;
        ctx.fillStyle = '#f8fafc';
        ctx.fillRect(bx, by, bw, bh);
        ctx.strokeStyle = '#cbd5e1';
        ctx.lineWidth = 1;
        ctx.strokeRect(bx + 0.5, by + 0.5, Math.max(0, bw - 1), Math.max(0, bh - 1));

        // Verbindungslinien im Beziehungsdiagramm
        var relSvg = content.querySelector('svg.gw-relsvg');
        if (relSvg) {
            var rr = domRectToWorld(relSvg.getBoundingClientRect(), cr);
            ctx.save();
            ctx.translate(mx(rr.x), my(rr.y));
            ctx.scale(scale, scale);
            ctx.lineWidth = 2 / Math.max(scale, 0.001);
            ctx.strokeStyle = '#9e9e9e';
            var lines = relSvg.querySelectorAll('line, polyline');
            for (var li = 0; li < lines.length; li++) {
                var el = lines[li];
                ctx.beginPath();
                if (el.tagName.toLowerCase() === 'line') {
                    ctx.moveTo(parseFloat(el.getAttribute('x1')) || 0, parseFloat(el.getAttribute('y1')) || 0);
                    ctx.lineTo(parseFloat(el.getAttribute('x2')) || 0, parseFloat(el.getAttribute('y2')) || 0);
                } else {
                    var pts = (el.getAttribute('points') || '').trim().split(/\s+/);
                    for (var pi = 0; pi < pts.length; pi++) {
                        var xy = pts[pi].split(',');
                        if (xy.length === 2) {
                            if (pi === 0) { ctx.moveTo(parseFloat(xy[0]) || 0, parseFloat(xy[1]) || 0); }
                            else { ctx.lineTo(parseFloat(xy[0]) || 0, parseFloat(xy[1]) || 0); }
                        }
                    }
                }
                ctx.stroke();
            }
            ctx.restore();
        }

        // Faecherdiagramm (SVG-Pfade)
        var fan = content.querySelector('svg.gw-fan');
        if (fan && typeof Path2D !== 'undefined' && fan.getContext === undefined) {
            var fr = domRectToWorld(fan.getBoundingClientRect(), cr);
            var paths = fan.querySelectorAll('path');
            ctx.save();
            ctx.translate(mx(fr.x), my(fr.y));
            ctx.scale(scale, scale);
            for (var fi = 0; fi < paths.length; fi++) {
                var pEl = paths[fi];
                var d = pEl.getAttribute('d');
                if (!d) { continue; }
                var cls = pEl.getAttribute('class') || '';
                var fill = cls.indexOf('seg-center') >= 0 ? '#1976d2'
                    : (cls.indexOf('seg-unknown') >= 0 ? '#e5e7eb' : '#bfdbfe');
                try {
                    var path = new Path2D(d);
                    ctx.fillStyle = fill;
                    ctx.fill(path);
                    ctx.strokeStyle = '#ffffff';
                    ctx.lineWidth = 1 / Math.max(scale, 0.001);
                    ctx.stroke(path);
                } catch (e) { /* ungueltiger Pfad */ }
            }
            ctx.restore();
        }

        // Karten als Rechtecke
        var cards = content.querySelectorAll('.gw-card');
        ctx.lineWidth = 1;
        for (var ci = 0; ci < cards.length && ci < 1200; ci++) {
            var card = cards[ci];
            var wr = domRectToWorld(card.getBoundingClientRect(), cr);
            if (wr.w <= 0 || wr.h <= 0) { continue; }
            if (card.classList.contains('gw-center')) { ctx.fillStyle = '#cfe8e4'; }
            else if (card.classList.contains('gw-living')) { ctx.fillStyle = '#fde8e8'; }
            else { ctx.fillStyle = '#ffffff'; }
            ctx.strokeStyle = '#9fb3ae';
            var rx = mx(wr.x), ry = my(wr.y), rw = Math.max(1, wr.w * scale), rh = Math.max(1, wr.h * scale);
            ctx.fillRect(rx, ry, rw, rh);
            ctx.strokeRect(rx + 0.5, ry + 0.5, Math.max(0, rw - 1), Math.max(0, rh - 1));
        }

        // Sichtbarer Ausschnitt
        var vx = (-tx) / z, vy = (-ty) / z;
        var vw = viewW / z, vh = viewH / z;
        var x0 = Math.max(mx(vx), bx), y0 = Math.max(my(vy), by);
        var x1 = Math.min(mx(vx + vw), bx + bw), y1 = Math.min(my(vy + vh), by + bh);
        if (x1 > x0 && y1 > y0) {
            ctx.fillStyle = 'rgba(15,118,110,.14)';
            ctx.fillRect(x0, y0, x1 - x0, y1 - y0);
            ctx.strokeStyle = '#0f766e';
            ctx.lineWidth = 1.5;
            ctx.strokeRect(x0 + 0.25, y0 + 0.25, Math.max(0, x1 - x0 - 0.5), Math.max(0, y1 - y0 - 0.5));
        }
    }

    function miniPan(e) {
        if (!baseW) { return; }
        var r = miniCanvas.getBoundingClientRect();
        var g = miniGeometry();
        var px = e.clientX - r.left, py = e.clientY - r.top;
        var wx = (px - g.ox) / g.scale;
        var wy = (py - g.oy) / g.scale;
        tx = viewW / 2 - wx * z;
        ty = viewH / 2 - wy * z;
        apply();
    }

    function setMiniVisible(show) {
        if (!minimap || !miniBtn) { return; }
        minimap.classList.toggle('gw-hidden', !show);
        miniBtn.setAttribute('aria-pressed', show ? 'true' : 'false');
        var lbl = show ? miniBtn.getAttribute('data-label-hide') : miniBtn.getAttribute('data-label-show');
        if (lbl) { miniBtn.title = lbl; }
        try { localStorage.setItem(miniPrefKey, show ? '1' : '0'); } catch (e) { /* egal */ }
        if (show) { scheduleMini(); }
    }

    /* ---------- Vollbild ---------- */
    var fallbackFs = false;

    function isNativeFullscreen() {
        return document.fullscreenElement === viewer || document.webkitFullscreenElement === viewer;
    }

    function isFullscreen() {
        return isNativeFullscreen() || fallbackFs;
    }

    function setFallbackFullscreen(on) {
        fallbackFs = !!on;
        viewer.classList.toggle('gw-fs-fallback', fallbackFs);
        document.documentElement.classList.toggle('gw-fs-lock', fallbackFs);
        syncFullscreenButton();
        setTimeout(function () {
            remeasureKeepCenter();
            if (fallbackFs) {
                try { scroll.focus({ preventScroll: true }); } catch (e) { scroll.focus(); }
            }
        }, 60);
    }

    function syncFullscreenButton() {
        if (!fsBtn) { return; }
        var on = isFullscreen();
        fsBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
        var lbl = on ? fsBtn.getAttribute('data-label-exit') : fsBtn.getAttribute('data-label-enter');
        var span = fsBtn.querySelector('span');
        if (span) { span.textContent = lbl || ''; }
        if (lbl) { fsBtn.title = lbl; }
    }

    function toggleFullscreen() {
        if (isFullscreen()) {
            if (fallbackFs) { setFallbackFullscreen(false); }
            if (isNativeFullscreen()) {
                var exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) {
                    try {
                        var p2 = exit.call(document);
                        if (p2 && p2.catch) { p2.catch(function () {}); }
                    } catch (e) { /* egal */ }
                }
            }
            return;
        }
        var req = viewer.requestFullscreen || viewer.webkitRequestFullscreen;
        if (!req) { setFallbackFullscreen(true); return; }
        var failed = false;
        try {
            var p = req.call(viewer);
            if (p && typeof p.catch === 'function') {
                p.catch(function () { failed = true; setFallbackFullscreen(true); });
            }
        } catch (e) {
            failed = true;
            setFallbackFullscreen(true);
        }
        if (failed) { setFallbackFullscreen(true); }
    }

    /* ---------- Maus / Touch ---------- */
    function pointerValues() {
        var arr = [];
        for (var id in pointers) {
            if (Object.prototype.hasOwnProperty.call(pointers, id)) { arr.push(pointers[id]); }
        }
        return arr;
    }

    function beginPinch() {
        var pts = pointerValues();
        if (pts.length < 2) { return; }
        var p1 = pts[0], p2 = pts[1];
        var midClientX = (p1.x + p2.x) / 2, midClientY = (p1.y + p2.y) / 2;
        var mid = scrollPoint(midClientX, midClientY);
        pinchStart = {
            dist: Math.max(1, Math.hypot(p2.x - p1.x, p2.y - p1.y)),
            z: z,
            wx: (mid.x - tx) / z,
            wy: (mid.y - ty) / z
        };
        panStart = null;
        moved = true;
    }

    scroll.addEventListener('pointerdown', function (e) {
        if (e.pointerType === 'mouse' && e.button !== 0) { return; }
        pointers[e.pointerId] = { x: e.clientX, y: e.clientY };
        pointerCount++;
        if (pointerCount === 1) {
            moved = false;
            suppressClick = false;
            panStart = { x: e.clientX, y: e.clientY, tx: tx, ty: ty };
            pinchStart = null;
        } else if (pointerCount === 2) {
            beginPinch();
        }
    });

    document.addEventListener('pointermove', function (e) {
        if (!pointers[e.pointerId]) { return; }
        pointers[e.pointerId] = { x: e.clientX, y: e.clientY };
        if (pointerCount >= 2 && pinchStart) {
            var pts = pointerValues();
            if (pts.length >= 2) {
                var p1 = pts[0], p2 = pts[1];
                var dist = Math.max(1, Math.hypot(p2.x - p1.x, p2.y - p1.y));
                var mid = scrollPoint((p1.x + p2.x) / 2, (p1.y + p2.y) / 2);
                z = clamp(pinchStart.z * (dist / pinchStart.dist), MIN_Z, MAX_Z);
                tx = mid.x - pinchStart.wx * z;
                ty = mid.y - pinchStart.wy * z;
                e.preventDefault();
                apply();
            }
        } else if (pointerCount === 1 && panStart) {
            var dx = e.clientX - panStart.x, dy = e.clientY - panStart.y;
            if (!moved && Math.abs(dx) + Math.abs(dy) > 4) {
                moved = true;
                scroll.classList.add('grabbing');
            }
            if (moved) {
                tx = panStart.tx + dx;
                ty = panStart.ty + dy;
                e.preventDefault();
                apply();
            }
        }
    }, { passive: false });

    function endPointer(e) {
        if (!pointers[e.pointerId]) { return; }
        delete pointers[e.pointerId];
        pointerCount = Math.max(0, pointerCount - 1);
        if (pointerCount === 1) {
            var pts = pointerValues();
            if (pts.length) {
                panStart = { x: pts[0].x, y: pts[0].y, tx: tx, ty: ty };
            }
            pinchStart = null;
            moved = true;
        } else if (pointerCount === 0) {
            if (moved) {
                suppressClick = true;
                setTimeout(function () { suppressClick = false; }, 450);
            }
            panStart = null;
            pinchStart = null;
            scroll.classList.remove('grabbing');
        }
    }

    document.addEventListener('pointerup', endPointer);
    document.addEventListener('pointercancel', endPointer);

    scroll.addEventListener('click', function (e) {
        if (suppressClick || moved) {
            e.preventDefault();
            e.stopPropagation();
            suppressClick = false;
            moved = false;
        }
    }, true);
    scroll.addEventListener('dragstart', function (e) { e.preventDefault(); });

    /* ---------- Mausrad / Trackpad ---------- */
    scroll.addEventListener('wheel', function (e) {
        if (!baseW) { return; }
        if (e.ctrlKey || e.metaKey || isFullscreen()) {
            e.preventDefault();
            var pt = scrollPoint(e.clientX, e.clientY);
            var dy = e.deltaMode === 1 ? e.deltaY * 16 : e.deltaY;
            zoomAt(pt.x, pt.y, z * Math.exp(-dy * 0.0015));
            return;
        }
        var canY = baseH * z > viewH + 1;
        var canX = baseW * z > viewW + 1;
        var delta = e.deltaMode === 1 ? e.deltaY * 16 : e.deltaY;
        if (e.shiftKey && canX) {
            e.preventDefault();
            tx = clampTx(tx - delta);
            apply();
        } else if (canY) {
            e.preventDefault();
            ty = clampTy(ty - delta);
            apply();
        }
    }, { passive: false });

    /* ---------- Tastatur ---------- */
    scroll.addEventListener('keydown', function (e) {
        if (e.altKey || e.ctrlKey || e.metaKey) { return; }
        var step = 60;
        switch (e.key) {
            case 'ArrowLeft': e.preventDefault(); tx = clampTx(tx + step); apply(); break;
            case 'ArrowRight': e.preventDefault(); tx = clampTx(tx - step); apply(); break;
            case 'ArrowUp': e.preventDefault(); ty = clampTy(ty + step); apply(); break;
            case 'ArrowDown': e.preventDefault(); ty = clampTy(ty - step); apply(); break;
            case '+': case '=': e.preventDefault(); zoomCenter(1.2); break;
            case '-': case '_': e.preventDefault(); zoomCenter(1 / 1.2); break;
            case '0': e.preventDefault(); resetZoom(); break;
            case 'f': case 'F': e.preventDefault(); toggleFullscreen(); break;
            case 'm': case 'M': e.preventDefault(); if (miniBtn) { miniBtn.click(); } break;
        }
    });

    /* ---------- Schaltflaechen ---------- */
    if (zoomInBtn) { zoomInBtn.addEventListener('click', function () { zoomCenter(1.2); }); }
    if (zoomOutBtn) { zoomOutBtn.addEventListener('click', function () { zoomCenter(1 / 1.2); }); }
    if (zoomLabel) { zoomLabel.addEventListener('click', resetZoom); }
    if (fitBtn) { fitBtn.addEventListener('click', fitToView); }
    if (fsBtn) {
        fsBtn.addEventListener('click', toggleFullscreen);
    }
    if (miniBtn) {
        miniBtn.addEventListener('click', function () { setMiniVisible(!miniVisible()); });
    }
    if (miniCanvas) {
        miniCanvas.addEventListener('pointerdown', function (e) {
            if (e.pointerType === 'mouse' && e.button !== 0) { return; }
            miniDragging = true;
            e.preventDefault();
            miniPan(e);
            try { miniCanvas.setPointerCapture(e.pointerId); } catch (err) { /* egal */ }
        });
        miniCanvas.addEventListener('pointermove', function (e) {
            if (miniDragging) { miniPan(e); }
        });
        function endMini(e) {
            miniDragging = false;
            try { miniCanvas.releasePointerCapture(e.pointerId); } catch (err) { /* egal */ }
        }
        miniCanvas.addEventListener('pointerup', endMini);
        miniCanvas.addEventListener('pointercancel', endMini);
    }

    function onFullscreenChange() {
        if (isNativeFullscreen()) {
            fallbackFs = false;
            viewer.classList.remove('gw-fs-fallback');
            document.documentElement.classList.remove('gw-fs-lock');
        }
        syncFullscreenButton();
        setTimeout(function () {
            remeasureKeepCenter();
            if (isFullscreen()) {
                try { scroll.focus({ preventScroll: true }); } catch (e) { scroll.focus(); }
            }
        }, 60);
    }
    document.addEventListener('fullscreenchange', onFullscreenChange);
    document.addEventListener('webkitfullscreenchange', onFullscreenChange);
    document.addEventListener('keydown', function (e) {
        if (fallbackFs && e.key === 'Escape') {
            e.preventDefault();
            setFallbackFullscreen(false);
        }
    });

    window.addEventListener('resize', function () {
        if (baseW) { remeasureKeepCenter(); }
    });
    window.addEventListener('load', function () {
        if (baseW) { remeasureKeepCenter(); scheduleMini(); }
    });
    if (typeof ResizeObserver !== 'undefined') {
        var ro = new ResizeObserver(function () {
            if (!baseW) { return; }
            if (scroll.clientWidth !== viewW || scroll.clientHeight !== viewH) {
                remeasureKeepCenter();
            } else {
                scheduleMini();
            }
        });
        ro.observe(scroll);
    }

    /* ---------- Initialisierung ---------- */
    measure();

    if (miniBtn && minimap) {
        var pref = null;
        try { pref = localStorage.getItem(miniPrefKey); } catch (e) { /* egal */ }
        if (pref === '0') { setMiniVisible(false); }
    }

    var defaultCenter;
    z = 1;
    defaultCenter = mainWorldCenter();

    var initZoomRaw = parseFloat(viewer.getAttribute('data-init-zoom') || '');
    var initCxRaw = parseFloat(viewer.getAttribute('data-init-cx') || '');
    var initCyRaw = parseFloat(viewer.getAttribute('data-init-cy') || '');
    var initial = null;
    if (isFinite(initZoomRaw) && initZoomRaw > 0) {
        initial = {
            z: clamp(initZoomRaw, MIN_Z, MAX_Z),
            cx: isFinite(initCxRaw) ? initCxRaw : null,
            cy: isFinite(initCyRaw) ? initCyRaw : null
        };
    } else {
        try {
            var raw = localStorage.getItem(storeKey);
            if (raw) {
                var saved = JSON.parse(raw);
                if (saved && isFinite(saved.z) && saved.z > 0) {
                    initial = {
                        z: clamp(saved.z, MIN_Z, MAX_Z),
                        cx: isFinite(saved.cx) ? saved.cx : null,
                        cy: isFinite(saved.cy) ? saved.cy : null
                    };
                }
            }
        } catch (e) { /* egal */ }
    }

    if (initial) {
        z = initial.z;
        var cx = initial.cx !== null ? initial.cx : defaultCenter.x;
        var cy = initial.cy !== null ? initial.cy : defaultCenter.y;
        tx = viewW / 2 - cx * z;
        ty = viewH / 2 - cy * z;
    } else {
        z = 1;
        tx = viewW / 2 - defaultCenter.x;
        ty = viewH / 2 - defaultCenter.y;
    }
    apply();
})();
