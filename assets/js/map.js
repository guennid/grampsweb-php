/**
 * Interaktive Landkarte (Leaflet + OpenStreetMap + MarkerCluster).
 * Laedt Marker, Bewegungslinien und Heatmap als JSON von map_data.php,
 * unterstuetzt eine Zeitachse mit Playback. CSP-konform, keine Inline-Skripte.
 */
(function () {
    'use strict';

    var mapEl = document.getElementById('map');
    if (!mapEl || typeof window.L === 'undefined') {
        return;
    }
    var statusEl = document.getElementById('map-status');
    var countEl = document.getElementById('map-count');
    var sliderEl = document.getElementById('map-year-slider');
    var yearLabelEl = document.getElementById('map-year-label');
    var playBtn = document.getElementById('map-play-btn');
    var playLabel = document.getElementById('map-play-label');

    function attr(name, fallback) {
        var v = mapEl.getAttribute(name);
        return (v !== null && v !== '') ? v : (fallback || '');
    }
    function msg(key, fallback) { return attr('data-msg-' + key, fallback); }
    function label(key, fallback) { return attr('data-label-' + key, fallback); }
    function setStatus(text, isError) {
        if (!statusEl) { return; }
        statusEl.textContent = text || '';
        statusEl.classList.toggle('u-color-c62828', !!isError);
    }

    var defaultCenter = [51.1657, 10.4515];
    var defaultZoom = 6;

    var map = L.map(mapEl, {
        zoomControl: true,
        attributionControl: true,
        minZoom: 2
    });
    map.setView(defaultCenter, defaultZoom);

    var osmLabel = attr('data-osm-label', 'OpenStreetMap contributors');
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">' + osmLabel + '</a>'
    }).addTo(map);

    var clusterOpts = {
        showCoverageOnHover: false,
        maxClusterRadius: 55,
        spiderfyOnMaxZoom: true,
        disableClusteringAtZoom: 18
    };
    var placeLayer = (typeof L.markerClusterGroup === 'function')
        ? L.markerClusterGroup(clusterOpts) : L.layerGroup();
    var eventLayer = (typeof L.markerClusterGroup === 'function')
        ? L.markerClusterGroup(clusterOpts) : L.layerGroup();
    var movementLayer = L.layerGroup();
    var heatLayer = L.layerGroup();
    placeLayer.addTo(map);
    eventLayer.addTo(map);
    movementLayer.addTo(map);
    heatLayer.addTo(map);

    if (typeof L.control.layers === 'function') {
        L.control.layers(null, (function () {
            var overlays = {};
            overlays[attr('data-layer-places', 'Orte')] = placeLayer;
            overlays[attr('data-layer-events', 'Ereignisse')] = eventLayer;
            overlays[attr('data-layer-movements', 'Bewegungen')] = movementLayer;
            overlays[attr('data-layer-heat', 'Heatmap')] = heatLayer;
            return overlays;
        })(), { collapsed: false, position: 'topright' }).addTo(map);
    }

    var placeIcon = L.divIcon({
        className: 'map-marker map-marker--place',
        html: '<span class="map-marker-pin"></span>',
        iconSize: [24, 24],
        iconAnchor: [12, 24],
        popupAnchor: [0, -22]
    });
    var eventIcon = L.divIcon({
        className: 'map-marker map-marker--event',
        html: '<span class="map-marker-pin"></span>',
        iconSize: [24, 24],
        iconAnchor: [12, 24],
        popupAnchor: [0, -22]
    });

    function makeLink(text, url) {
        var a = document.createElement('a');
        a.href = url;
        a.textContent = text;
        return a;
    }
    function metaLine(text) {
        var span = document.createElement('div');
        span.className = 'map-popup-meta';
        span.textContent = text;
        return span;
    }

    function placePopup(p) {
        var box = document.createElement('div');
        box.className = 'map-popup';
        var h = document.createElement('h4');
        h.appendChild(makeLink(p.name || p.gramps_id || '', p.url || '#'));
        box.appendChild(h);
        var meta = [];
        if (p.type) { meta.push(label('type', 'Typ') + ': ' + p.type); }
        if (p.gramps_id) { meta.push(p.gramps_id); }
        if (meta.length) { box.appendChild(metaLine(meta.join(' · '))); }
        if (p.event_count > 0) {
            box.appendChild(metaLine(label('events', 'Ereignisse') + ': ' + p.event_count));
        }
        return box;
    }

    function eventPopup(ev) {
        var box = document.createElement('div');
        box.className = 'map-popup';
        var h = document.createElement('h4');
        h.appendChild(makeLink((ev.type_label || ev.type || '') + (ev.gramps_id ? ' (' + ev.gramps_id + ')' : ''), ev.url || '#'));
        box.appendChild(h);
        var meta = [];
        if (ev.date) { meta.push(label('date', 'Datum') + ': ' + ev.date); }
        if (ev.place_name) { meta.push(label('place', 'Ort') + ': ' + ev.place_name); }
        if (meta.length) { box.appendChild(metaLine(meta.join(' · '))); }
        if (ev.place_url) {
            var placeLink = document.createElement('div');
            placeLink.className = 'map-popup-meta';
            placeLink.appendChild(makeLink(label('open-place', 'Ort öffnen') + ': ' + (ev.place_name || ''), ev.place_url));
            box.appendChild(placeLink);
        }
        if (ev.description) {
            var desc = document.createElement('div');
            desc.className = 'map-popup-desc';
            desc.textContent = ev.description;
            box.appendChild(desc);
        }
        var persons = ev.persons || [];
        if (persons.length) {
            var pHead = document.createElement('div');
            pHead.className = 'map-popup-meta';
            pHead.textContent = label('persons', 'Personen') + ':';
            box.appendChild(pHead);
            var ul = document.createElement('ul');
            persons.forEach(function (per) {
                var li = document.createElement('li');
                li.appendChild(makeLink(per.name || ('#' + per.id), per.url || '#'));
                ul.appendChild(li);
            });
            box.appendChild(ul);
        }
        if (ev.url) {
            var open = document.createElement('div');
            open.className = 'map-popup-meta';
            open.appendChild(makeLink(label('open-event', 'Ereignis öffnen'), ev.url));
            box.appendChild(open);
        }
        return box;
    }

    function movementPopup(mv) {
        var box = document.createElement('div');
        box.className = 'map-popup';
        var h = document.createElement('h4');
        h.textContent = label('movement', 'Bewegung');
        box.appendChild(h);
        if (mv.person_url && mv.person_name) {
            var who = document.createElement('div');
            who.className = 'map-popup-meta';
            who.appendChild(makeLink(mv.person_name, mv.person_url));
            box.appendChild(who);
        }
        box.appendChild(metaLine(label('from', 'Von') + ': ' + (mv.from_name || '') + ' (' + (mv.from_year || '?') + ')'));
        box.appendChild(metaLine(label('to', 'Nach') + ': ' + (mv.to_name || '') + ' (' + (mv.to_year || '?') + ')'));
        if (mv.label) {
            box.appendChild(metaLine(mv.label));
        }
        return box;
    }

    var palette = ['#1e88e5', '#e53935', '#43a047', '#fb8c00', '#8e24aa', '#00897b', '#6d4c41', '#3949ab'];
    function personColor(id) {
        var n = parseInt(id, 10) || 0;
        return palette[Math.abs(n) % palette.length];
    }

    var currentData = null;
    var currentYear = null;
    var playTimer = null;

    function updateYearLabel(year) {
        if (yearLabelEl) {
            yearLabelEl.textContent = label('timeline', 'Zeitachse') + ': ' + (year === null ? '–' : String(year));
        }
    }

    function renderLayers(data, year, fitBounds) {
        placeLayer.clearLayers();
        eventLayer.clearLayers();
        movementLayer.clearLayers();
        heatLayer.clearLayers();

        var bounds = L.latLngBounds([]);
        var places = data.places || [];
        var events = data.events || [];
        var movements = data.movements || [];
        var heat = data.heat || [];
        var showAll = year === null;

        places.forEach(function (p) {
            var m = L.marker([p.lat, p.lng], { icon: placeIcon });
            m.bindPopup(placePopup(p));
            placeLayer.addLayer(m);
            bounds.extend([p.lat, p.lng]);
        });

        var shownEvents = 0;
        events.forEach(function (ev) {
            if (!showAll && ev.year !== null && ev.year !== undefined && ev.year > year) {
                return;
            }
            var m = L.marker([ev.lat, ev.lng], { icon: eventIcon });
            m.bindPopup(eventPopup(ev));
            eventLayer.addLayer(m);
            shownEvents++;
            bounds.extend([ev.lat, ev.lng]);
        });

        var shownMovements = 0;
        movements.forEach(function (mv) {
            if (!showAll && mv.year > year) {
                return;
            }
            var line = L.polyline([[mv.from_lat, mv.from_lng], [mv.to_lat, mv.to_lng]], {
                color: personColor(mv.person_id),
                weight: 2.5,
                opacity: 0.75
            });
            line.bindPopup(movementPopup(mv));
            movementLayer.addLayer(line);
            shownMovements++;
        });

        var maxCount = 1;
        heat.forEach(function (h) { if (h.count > maxCount) { maxCount = h.count; } });
        heat.forEach(function (h) {
            var ratio = Math.max(0.05, h.count / maxCount);
            var radius = 10 + Math.round(ratio * 28);
            var fill = ratio > 0.66 ? '#d32f2f' : (ratio > 0.33 ? '#f57c00' : '#fbc02d');
            var circle = L.circleMarker([h.lat, h.lng], {
                radius: radius,
                stroke: false,
                fillColor: fill,
                fillOpacity: 0.35
            });
            circle.bindPopup(placePopup({ name: h.name, url: h.url, event_count: h.count }));
            heatLayer.addLayer(circle);
        });

        if (fitBounds && bounds.isValid()) {
            map.fitBounds(bounds.pad(0.15), { maxZoom: 12 });
        } else if (fitBounds) {
            map.setView(defaultCenter, defaultZoom);
        }

        if (countEl) {
            if (year !== null && !showAll) {
                var tplF = attr('data-count-tpl-filtered', '%s Orte, %s Ereignisse');
                countEl.textContent = tplF.replace('%s', String(places.length)).replace('%s', String(shownEvents));
            } else {
                var tpl = attr('data-count-tpl', '%s Orte, %s Ereignisse');
                countEl.textContent = tpl.replace('%s', String(places.length)).replace('%s', String(shownEvents));
            }
        }
        if (!places.length && !events.length) {
            setStatus(msg('empty', 'Keine Orte oder Ereignisse mit Koordinaten.'), false);
        } else if (data.truncated) {
            var tplT = msg('truncated', 'Es werden maximal %s Ereignisse angezeigt.');
            setStatus(tplT.replace('%s', String(data.limit || '')), false);
        } else if (data.movements_truncated) {
            setStatus(msg('movements-truncated', 'Es werden nicht alle Bewegungen angezeigt.'), false);
        } else {
            setStatus('', false);
        }
    }

    function stopPlayback() {
        if (playTimer !== null) {
            window.clearInterval(playTimer);
            playTimer = null;
        }
        if (playLabel) { playLabel.textContent = attr('data-label-play', 'Abspielen'); }
    }

    function startPlayback() {
        if (!currentData || !sliderEl) { return; }
        var min = parseInt(sliderEl.min, 10);
        var max = parseInt(sliderEl.max, 10);
        if (isNaN(min) || isNaN(max) || max <= min) { return; }
        if (currentYear === null || currentYear >= max) {
            currentYear = min;
            sliderEl.value = String(min);
            renderYear(currentYear);
        }
        if (playLabel) { playLabel.textContent = attr('data-label-pause', 'Pause'); }
        playTimer = window.setInterval(function () {
            if (currentYear === null || currentYear >= max) {
                stopPlayback();
                return;
            }
            currentYear += 1;
            sliderEl.value = String(currentYear);
            renderYear(currentYear);
            if (currentYear >= max) {
                stopPlayback();
            }
        }, 450);
    }

    function renderYear(year) {
        updateYearLabel(year);
        if (currentData) {
            renderLayers(currentData, year, false);
        }
    }

    if (sliderEl) {
        sliderEl.addEventListener('input', function () {
            stopPlayback();
            currentYear = parseInt(sliderEl.value, 10);
            renderYear(currentYear);
        });
    }
    if (playBtn) {
        playBtn.addEventListener('click', function () {
            if (playTimer !== null) {
                stopPlayback();
            } else {
                startPlayback();
            }
        });
    }

    function fetchData() {
        var base = attr('data-map-url', 'map_data.php');
        var url = base + (window.location.search || '');
        setStatus(msg('loading', 'Lade Karte ...'), false);
        if (window.fetch) {
            fetch(url, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            }).then(function (r) {
                if (!r.ok) { throw new Error('HTTP ' + r.status); }
                return r.json();
            }).then(render).catch(function () {
                setStatus(msg('error', 'Kartendaten konnten nicht geladen werden.'), true);
                if (countEl) { countEl.textContent = ''; }
            });
        } else {
            var xhr = new XMLHttpRequest();
            xhr.open('GET', url, true);
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.onreadystatechange = function () {
                if (xhr.readyState !== 4) { return; }
                if (xhr.status >= 200 && xhr.status < 300) {
                    try { render(JSON.parse(xhr.responseText)); }
                    catch (e) { setStatus(msg('error', 'Kartendaten konnten nicht geladen werden.'), true); }
                } else {
                    setStatus(msg('error', 'Kartendaten konnten nicht geladen werden.'), true);
                }
            };
            xhr.send();
        }
    }

    function render(data) {
        stopPlayback();
        currentData = data;
        var minYear = data.year_min;
        var maxYear = data.year_max;
        if (sliderEl && minYear !== null && maxYear !== null && !isNaN(minYear) && !isNaN(maxYear)) {
            if (minYear === maxYear) {
                maxYear = minYear + 1;
            }
            sliderEl.min = String(minYear);
            sliderEl.max = String(maxYear);
            sliderEl.value = String(maxYear);
            currentYear = maxYear;
            updateYearLabel(maxYear);
            renderLayers(data, maxYear, true);
            return;
        }
        currentYear = null;
        renderLayers(data, null, true);
    }

    fetchData();
})();
