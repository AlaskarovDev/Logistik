/* QS Logistics map components (Leaflet + Alpine). Loaded on every panel page. */
(function () {
    const TILE_URL = 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';
    const TILE_ATTR = '&copy; OpenStreetMap';
    const BAKU = [40.4093, 49.8671];

    function baseMap(el, opts = {}) {
        const map = L.map(el, Object.assign({ zoomControl: true, preferCanvas: true }, opts)).setView(BAKU, 11);
        L.tileLayer(TILE_URL, { maxZoom: 19, attribution: TILE_ATTR }).addTo(map);
        // Containers inside tabs/sections may be sized after init.
        setTimeout(() => map.invalidateSize(), 250);
        return map;
    }

    function esc(text) {
        const d = document.createElement('div');
        d.textContent = text == null ? '' : String(text);
        return d.innerHTML;
    }

    function numberedIcon(n, color) {
        return L.divIcon({
            className: '',
            html: `<div style="background:${color};color:#fff;border:2px solid #fff;border-radius:999px;width:24px;height:24px;display:flex;align-items:center;justify-content:center;font:600 11px/1 system-ui;box-shadow:0 1px 3px rgba(0,0,0,.4)">${esc(n)}</div>`,
            iconSize: [24, 24],
            iconAnchor: [12, 12],
        });
    }

    function depotIcon() {
        return L.divIcon({
            className: '',
            html: '<div style="background:#0f172a;color:#fff;border-radius:6px;padding:3px 6px;font:700 11px/1 system-ui;box-shadow:0 1px 3px rgba(0,0,0,.4)">⌂</div>',
            iconSize: [22, 20],
            iconAnchor: [11, 10],
        });
    }

    function fit(map, layers) {
        const group = L.featureGroup(layers.filter(Boolean));
        if (!group.getLayers().length) {
            return;
        }
        const apply = () => map.fitBounds(group.getBounds().pad(0.15), { maxZoom: 15 });
        // A container that is not laid out yet has no size: fitting then zooms out to the whole world.
        if (map.getSize().y === 0) {
            setTimeout(() => { map.invalidateSize(); apply(); }, 300);
        } else {
            apply();
        }
    }

    /* Planning board: pool orders + day's trips; click a marker to (de)select it. */
    window.qslPlanningMap = function (initial) {
        return {
            map: null,
            layer: null,
            init() {
                this.map = baseMap(this.$refs.map);
                this.layer = L.layerGroup().addTo(this.map);
                this.render(initial, true);
                window.addEventListener('planning-map', (e) => this.render(e.detail.data, false));
            },
            render(data, fitBounds) {
                this.layer.clearLayers();
                const all = [];
                if (data.depot) {
                    all.push(L.marker([data.depot[0], data.depot[1]], { icon: depotIcon() }).bindTooltip(esc(data.depot[2])).addTo(this.layer));
                }
                (data.trips || []).forEach((t) => {
                    if (t.line && t.line.length > 1) {
                        all.push(L.polyline(t.line, { color: t.color, weight: 4, opacity: 0.75 }).bindTooltip(esc(t.number)).addTo(this.layer));
                    }
                    t.stops.forEach((s) => {
                        all.push(L.marker([s[0], s[1]], { icon: numberedIcon(s[2], t.color) }).bindTooltip(`${esc(t.number)} #${esc(s[2])} — ${esc(s[3])}`).addTo(this.layer));
                    });
                });
                (data.orders || []).forEach((o) => {
                    const m = L.circleMarker([o.lat, o.lng], {
                        radius: o.selected ? 9 : 7,
                        color: o.selected ? '#0f172a' : '#fff',
                        weight: o.selected ? 3 : 1.5,
                        fillColor: o.color,
                        fillOpacity: 0.9,
                    }).bindTooltip(`${esc(o.label)}<br>${esc(o.kg)} kq`).addTo(this.layer);
                    m.on('click', () => this.$wire.toggleOrder(o.id));
                    all.push(m);
                });
                if (fitBounds) {
                    fit(this.map, all);
                }
            },
        };
    };

    /* Single trip: route line + numbered stops (+ live driver position). */
    window.qslTripMap = function (data) {
        return {
            init() {
                const map = baseMap(this.$refs.map);
                const layers = [];
                if (data.depot) {
                    layers.push(L.marker(data.depot, { icon: depotIcon() }).addTo(map));
                }
                if (data.line && data.line.length > 1) {
                    layers.push(L.polyline(data.line, { color: '#2563eb', weight: 5, opacity: 0.8 }).addTo(map));
                }
                (data.stops || []).forEach((s) => {
                    layers.push(L.marker([s.lat, s.lng], { icon: numberedIcon(s.seq, s.color) })
                        .bindPopup(`<b>#${esc(s.seq)} ${esc(s.name)}</b><br>${esc(s.status)}<br>${esc(s.eta || '')}`).addTo(map));
                });
                if (data.driver) {
                    layers.push(L.circleMarker(data.driver, { radius: 9, color: '#fff', weight: 3, fillColor: '#16a34a', fillOpacity: 1 })
                        .bindTooltip(esc(data.driverLabel || '')).addTo(map));
                }
                fit(map, layers);
                // Full-screen toggle resizes the container.
                map.on('resize', () => fit(map, layers));
            },
        };
    };

    /* Zone editor bound to a hidden form field holding GeoJSON geometry. */
    window.qslZoneEditor = function (config) {
        return {
            map: null,
            state: config.state,
            init() {
                this.map = baseMap(this.$refs.map);
                const others = L.layerGroup().addTo(this.map);
                (config.others || []).forEach((z) => {
                    if (z.polygon) {
                        L.geoJSON(z.polygon, { style: { color: z.color, weight: 1, fillOpacity: 0.08, dashArray: '4' } }).bindTooltip(esc(z.name)).addTo(others);
                    }
                });
                (config.customers || []).forEach((c) => {
                    L.circleMarker([c[0], c[1]], { radius: 3, weight: 0, fillColor: '#334155', fillOpacity: 0.6 }).addTo(this.map);
                });

                const editable = L.featureGroup().addTo(this.map);
                const current = this.state ? (typeof this.state === 'string' ? JSON.parse(this.state) : this.state) : null;
                if (current) {
                    L.geoJSON(current, { style: { color: config.color || '#0ea5e9' } }).eachLayer((l) => editable.addLayer(l));
                    this.map.fitBounds(editable.getBounds().pad(0.2));
                }

                if (!config.readonly && this.map.pm) {
                    this.map.pm.addControls({ position: 'topleft', drawMarker: false, drawCircleMarker: false, drawPolyline: false, drawText: false, drawCircle: false, cutPolygon: true, rotateMode: false });
                    this.map.pm.setGlobalOptions({ layerGroup: editable });
                    const sync = () => {
                        const features = editable.toGeoJSON().features.filter((f) => f.geometry && f.geometry.type.endsWith('Polygon'));
                        if (!features.length) {
                            this.state = null;
                        } else if (features.length === 1) {
                            this.state = features[0].geometry;
                        } else {
                            this.state = { type: 'MultiPolygon', coordinates: features.map((f) => f.geometry.type === 'Polygon' ? f.geometry.coordinates : f.geometry.coordinates[0]) };
                        }
                    };
                    this.map.on('pm:create', (e) => { e.layer.on('pm:edit', sync); sync(); });
                    this.map.on('pm:remove', sync);
                    this.map.on('pm:cut', sync);
                    editable.eachLayer((l) => l.on('pm:edit', sync));
                }
            },
        };
    };

    /* Live fleet map: refreshes positions every 20 s through Livewire. */
    window.qslLiveMap = function (initial) {
        return {
            map: null,
            layer: null,
            first: true,
            init() {
                this.map = baseMap(this.$refs.map);
                this.layer = L.layerGroup().addTo(this.map);
                this.render(initial);
                window.addEventListener('live-map', (e) => this.render(e.detail.data));
            },
            render(data) {
                this.layer.clearLayers();
                const all = [];
                (data.drivers || []).forEach((d) => {
                    const color = d.online ? '#16a34a' : '#94a3b8';
                    all.push(L.circleMarker([d.lat, d.lng], { radius: 9, color: '#fff', weight: 3, fillColor: color, fillOpacity: 1 })
                        .bindPopup(`<b>${esc(d.name)}</b><br>${esc(d.trip || '')}<br>${esc(d.seen)}${d.battery != null ? ' · 🔋' + esc(d.battery) + '%' : ''}`)
                        .bindTooltip(esc(d.name), { permanent: true, direction: 'top', offset: [0, -8] })
                        .addTo(this.layer));
                    if (d.track && d.track.length > 1) {
                        L.polyline(d.track, { color, weight: 3, opacity: 0.6 }).addTo(this.layer);
                    }
                });
                (data.stops || []).forEach((s) => {
                    all.push(L.marker([s.lat, s.lng], { icon: numberedIcon(s.seq, s.color) }).bindTooltip(`${esc(s.trip)} #${esc(s.seq)} ${esc(s.name)}`).addTo(this.layer));
                });
                if (this.first || data.fit) {
                    fit(this.map, all);
                    this.first = false;
                }
            },
        };
    };

    /* Dispatcher: every active route, the selected trip highlighted, drivers labelled with their plate. */
    window.qslDispatchMap = function (initial) {
        return {
            map: null,
            layer: null,
            first: true,
            init() {
                this.map = baseMap(this.$refs.map);
                this.layer = L.layerGroup().addTo(this.map);
                this.render(initial);
                window.addEventListener('live-map', (e) => this.render(e.detail.data));
            },
            render(data) {
                this.layer.clearLayers();
                const all = [];
                const focus = [];
                (data.routes || []).filter((r) => !r.selected).forEach((r) => {
                    all.push(L.polyline(r.line, { color: '#94a3b8', weight: 4, opacity: 0.7 }).addTo(this.layer));
                });
                (data.routes || []).filter((r) => r.selected).forEach((r) => {
                    L.polyline(r.line, { color: '#ffffff', weight: 9, opacity: 0.9 }).addTo(this.layer);
                    const line = L.polyline(r.line, { color: '#2563eb', weight: 5, opacity: 0.95 }).addTo(this.layer);
                    all.push(line);
                    focus.push(line);
                });
                (data.stops || []).forEach((s) => {
                    const m = s.selected
                        ? L.marker([s.lat, s.lng], { icon: numberedIcon(s.seq, s.color), zIndexOffset: 500 })
                        : L.circleMarker([s.lat, s.lng], { radius: 5, color: '#fff', weight: 2, fillColor: '#94a3b8', fillOpacity: 1 });
                    m.bindTooltip(`${esc(s.trip)} #${esc(s.seq)} ${esc(s.name)}`).addTo(this.layer);
                    all.push(m);
                    if (s.selected) {
                        focus.push(m);
                    }
                });
                (data.drivers || []).forEach((d) => {
                    const color = d.mock ? '#dc2626' : (d.selected ? '#2563eb' : (d.online ? '#16a34a' : '#94a3b8'));
                    const label = esc(d.plate || d.name)
                        + (d.temp ? ` <span style="color:${d.temp.bad ? '#fca5a5' : '#93c5fd'}">${esc(d.temp.text)}</span>` : '');
                    const icon = L.divIcon({
                        className: '',
                        html: `<div style="display:flex;flex-direction:column;align-items:center;gap:4px;transform:translate(-50%,calc(-100% + 12px));position:absolute;white-space:nowrap">`
                            + `<span style="background:#111827;color:#fff;border-radius:7px;padding:3px 7px;font:600 11px/1.2 ui-monospace,Menlo,monospace">${label}</span>`
                            + `<span style="width:18px;height:18px;border-radius:50%;background:${color};border:3px solid #fff;box-shadow:0 0 0 ${d.selected ? 6 : 0}px rgba(37,99,235,.25),0 1px 3px rgba(0,0,0,.35)"></span></div>`,
                        iconSize: [0, 0],
                        iconAnchor: [0, 0],
                    });
                    const m = L.marker([d.lat, d.lng], { icon, zIndexOffset: d.selected ? 1000 : 600 })
                        .bindPopup(`<b>${esc(d.name)}</b><br>${esc(d.trip || '')}<br>${esc(d.seen)}${d.battery != null ? ' · ' + esc(d.battery) + '%' : ''}${d.mock ? '<br><b style="color:#dc2626">⚠ ' + esc(d.mock) + '</b>' : ''}`)
                        .addTo(this.layer);
                    all.push(m);
                    if (d.selected) {
                        focus.push(m);
                    }
                });
                if (data.focus && focus.length) {
                    fit(this.map, focus);
                } else if (this.first || data.fit) {
                    fit(this.map, all);
                }
                this.first = false;
            },
        };
    };
})();
