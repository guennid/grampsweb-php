/**
 * Interaktive Landkarte (Leaflet + OpenStreetMap + MarkerCluster).
 * Laedt die Marker als JSON von map_data.php (gleiche Filter wie die Seite),
 * gruppiert sie per MarkerCluster und zeigt Popups mit Links zu
 * Orten/Ereignissen/Personen. CSP-konform, keine Inline-Skripte.
 */
(function () {
    'use strict';

    var mapEl = document.getElementById('map');
    if (!mapEl || typeof window.L === 'undefined') {
        return;
    }
    var statusEl = document.getElementById('map-status');
    var countEl = document.getElementById('map-count');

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
    placeLayer.addTo(map);
    eventLayer.addTo(map);

    if (typeof L.control.layers === 'function') {
        L.control.layers(null, (function () {
            var overlays = {};
            overlays[attr('data-layer-places', 'Orte')] = placeLayer;
            overlays[attr('data-layer-events', 'Ereignisse')] = eventLayer;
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

    function fetchData() {
        var base = attr('data-map-url', 'map_data.php');
        var url = base + (window.location.search || '');
        setStatus(msg('loading', 'Lade Karte …'), false);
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
        placeLayer.clearLayers();
        eventLayer.clearLayers();
        var bounds = L.latLngBounds([]);
        var places = data.places || [];
        var events = data.events || [];

        places.forEach(function (p) {
            var m = L.marker([p.lat, p.lng], { icon: placeIcon });
            m.bindPopup(placePopup(p));
            placeLayer.addLayer(m);
            bounds.extend([p.lat, p.lng]);
        });
        events.forEach(function (ev) {
            var m = L.marker([ev.lat, ev.lng], { icon: eventIcon });
            m.bindPopup(eventPopup(ev));
            eventLayer.addLayer(m);
            bounds.extend([ev.lat, ev.lng]);
        });

        if (bounds.isValid()) {
            map.fitBounds(bounds.pad(0.15), { maxZoom: 12 });
        } else {
            map.setView(defaultCenter, defaultZoom);
        }

        if (countEl) {
            var tpl = attr('data-count-tpl', '%s Orte, %s Ereignisse');
            countEl.textContent = tpl.replace('%s', String(places.length)).replace('%s', String(events.length));
        }
        if (!places.length && !events.length) {
            setStatus(msg('empty', 'Keine Orte oder Ereignisse mit Koordinaten.'), false);
        } else if (data.truncated) {
            var tplT = msg('truncated', 'Es werden maximal %s Ereignisse angezeigt.');
            setStatus(tplT.replace('%s', String(data.limit || '')), false);
        } else {
            setStatus('', false);
        }
    }

    fetchData();
})();
