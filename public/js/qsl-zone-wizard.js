/* Zone division wizard (Alpine). Server side: App\Filament\App\Pages\ZoneDivision.
 * Flow: country map → city → zone from administrative units or freehand drawing
 * → drivers / vehicles. Geometry is clipped to land and never overlaps other zones. */
(function () {
    const PALETTE = ['#6366f1', '#ef4444', '#f59e0b', '#10b981', '#06b6d4', '#8b5cf6', '#ec4899', '#64748b'];
    const KIND_LABEL = { rayon: 'rayon', qesebe: 'qəsəbə', kend: 'kənd', mehelle: 'məhəllə', seher: 'şəhər', diger: '—' };
    const KIND_COLOR = { rayon: '#6366f1', qesebe: '#0ea5e9', kend: '#16a34a', mehelle: '#a855f7', seher: '#f59e0b', diger: '#94a3b8' };
    const LEVELS = { rayon: ['rayon'], yer: ['seher', 'qesebe', 'kend', 'mehelle', 'diger'] };
    const MIN_PART = 1e-8; // ≈ 95 m² at 40°N; slivers smaller than this are dropped
    const LABEL_ZOOM = 12;

    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const polysOf = (g) => !g ? [] : (g.type === 'MultiPolygon' ? g.coordinates : [g.coordinates]);
    const ringArea = (r) => { let s = 0; for (let i = 0; i < r.length - 1; i++) s += r[i][0] * r[i + 1][1] - r[i + 1][0] * r[i][1]; return Math.abs(s) / 2; };
    const geomArea = (g) => polysOf(g).reduce((sum, p) => sum + p.reduce((a, r, i) => a + (i ? -ringArea(r) : ringArea(r)), 0), 0);
    const toGeom = (polys) => {
        const keep = (polys || []).filter((p) => p.length && ringArea(p[0]) >= MIN_PART);
        if (!keep.length) return null;
        return keep.length === 1 ? { type: 'Polygon', coordinates: keep[0] } : { type: 'MultiPolygon', coordinates: keep };
    };
    const unitKey = (f) => `${f.properties.osm_type}/${f.properties.osm_id}`;

    function loadScript(src) {
        if (window.polygonClipping) return Promise.resolve();
        return new Promise((resolve) => {
            const s = document.createElement('script');
            s.src = src;
            s.onload = resolve;
            s.onerror = resolve; // clipping is optional; geometry is then saved as drawn
            document.head.appendChild(s);
        });
    }

    function simplify(points, tol) {
        const dist = (p, a, b) => {
            const dx = b.x - a.x, dy = b.y - a.y;
            if (!dx && !dy) return Math.hypot(p.x - a.x, p.y - a.y);
            let t = ((p.x - a.x) * dx + (p.y - a.y) * dy) / (dx * dx + dy * dy);
            t = Math.max(0, Math.min(1, t));
            return Math.hypot(p.x - (a.x + t * dx), p.y - (a.y + t * dy));
        };
        const dp = (pts) => {
            if (pts.length < 3) return pts;
            let dmax = 0, idx = 0;
            for (let i = 1; i < pts.length - 1; i++) {
                const d = dist(pts[i], pts[0], pts[pts.length - 1]);
                if (d > dmax) { dmax = d; idx = i; }
            }
            return dmax > tol ? [...dp(pts.slice(0, idx + 1)).slice(0, -1), ...dp(pts.slice(idx))] : [pts[0], pts[pts.length - 1]];
        };
        return dp(points);
    }

    window.qslZoneWizard = function (boot) {
        // Leaflet objects and large GeoJSON stay outside Alpine's reactive proxy.
        const H = { ly: {}, unitLayers: new Map(), units: [], cityGeoms: new Map(), cityLand: null };
        return {
            boot,
            step: 1,
            view: 'country',
            loading: '',
            message: '',
            cities: [],
            citySearch: '',
            city: null,
            mode: 'units',
            level: 'rayon',
            selectedKeys: [],
            unitCounts: { rayon: 0, yer: 0 },
            drawn: null,
            zones: boot.zones,
            editingId: null,
            form: { name: '', code: '', color: PALETTE[0], warehouse_id: null, delivery_days: [1, 2, 3, 4, 5, 6], note: '' },
            pickedDrivers: [],
            pickedVehicles: [],
            resTab: 'drivers',
            resSearch: '',
            palette: PALETTE,
            kindLabel: KIND_LABEL,
            kindColor: KIND_COLOR,
            saving: false,

            async init() {
                await loadScript(this.boot.clippingUrl);
                this.initMap();
                this.loadCountry();
            },

            // ------------------------------------------------ map
            initMap() {
                const map = L.map(this.$refs.map, { zoomControl: true, preferCanvas: true }).setView([40.3, 47.8], 7);
                // CARTO basemaps now require an API key; OSM standard tiles are used everywhere.
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19, attribution: '&copy; OpenStreetMap',
                }).addTo(map);
                H.ly.country = L.geoJSON(null, {
                    style: (f) => f.properties.kind === 'city'
                        ? { color: '#b45309', weight: 1, fillColor: '#f59e0b', fillOpacity: 0.35 }
                        : { color: '#64748b', weight: 1, fillColor: '#cbd5e1', fillOpacity: 0.35 },
                    onEachFeature: (f, layer) => {
                        layer.bindTooltip(esc(f.properties.name), { sticky: true, direction: 'top' });
                        layer.on({
                            mouseover: (e) => e.target.setStyle({ weight: 2, fillOpacity: 0.55 }),
                            mouseout: (e) => H.ly.country.resetStyle(e.target),
                            click: () => this.selectCity(f.properties),
                        });
                    },
                }).addTo(map);
                H.ly.units = L.geoJSON(null).addTo(map);
                H.ly.zones = L.layerGroup().addTo(map);
                H.ly.draw = L.layerGroup().addTo(map);
                H.ly.labels = L.layerGroup().addTo(map);
                H.ly.labelsMinor = L.layerGroup();
                map.on('zoomend', () => this.syncLabels());
                H.map = map;
                setTimeout(() => map.invalidateSize(), 200);
            },
            syncLabels() {
                const show = H.map.getZoom() >= LABEL_ZOOM;
                if (show && !H.map.hasLayer(H.ly.labelsMinor)) H.map.addLayer(H.ly.labelsMinor);
                if (!show && H.map.hasLayer(H.ly.labelsMinor)) H.map.removeLayer(H.ly.labelsMinor);
            },
            label(center, text, major) {
                return L.marker([center[1], center[0]], {
                    interactive: false,
                    icon: L.divIcon({ className: major ? 'qzw-label qzw-label-major' : 'qzw-label', html: esc(text), iconSize: null }),
                });
            },
            toast(text) {
                this.message = text;
                clearTimeout(H.toast);
                H.toast = setTimeout(() => this.message = '', 4500);
            },

            // ------------------------------------------------ step 1: country
            async loadCountry() {
                this.loading = 'Siyasi-inzibati xəritə yüklənir…';
                try {
                    const data = await (await fetch(this.boot.geoUrl)).json();
                    H.ly.country.clearLayers().addData(data);
                    this.cities = data.features.map((f) => f.properties);
                    H.cityGeoms = new Map(data.features.map((f) => [f.properties.osm_id, f.geometry]));
                    this.drawCountryLabels();
                    H.map.fitBounds(H.ly.country.getBounds(), { padding: [16, 16] });
                } catch (e) {
                    this.toast('Xəritə yüklənmədi');
                } finally {
                    this.loading = '';
                }
            },
            drawCountryLabels() {
                H.ly.labels.clearLayers();
                H.ly.labelsMinor.clearLayers();
                this.cities.forEach((p) => (p.kind === 'city' ? H.ly.labels : H.ly.labelsMinor).addLayer(this.label(p.center, p.short, p.kind === 'city')));
                this.syncLabels();
            },
            cityMatches(kind) {
                const q = this.citySearch.trim().toLowerCase();
                return this.cities.filter((c) => (kind === 'city' ? c.kind === 'city' : c.kind !== 'city')
                    && (!q || c.short.toLowerCase().includes(q) || c.name.toLowerCase().includes(q) || (c.name_en || '').toLowerCase().includes(q)));
            },
            zonesInCity(osmId) {
                return this.zones.filter((z) => z.city_osm_id === osmId).length;
            },

            // ------------------------------------------------ step 2: city
            async selectCity(props) {
                this.city = props;
                H.cityLand = H.cityGeoms.get(props.osm_id) || null;
                this.view = 'city';
                this.step = 2;
                this.resetForm();
                H.map.removeLayer(H.ly.country);
                H.ly.labels.clearLayers();
                H.ly.labelsMinor.clearLayers();
                const [w, s, e, n] = props.bbox || [46, 40, 50, 41];
                H.map.fitBounds([[s, w], [n, e]], { padding: [16, 16] });
                this.renderZones();
                await this.loadUnits(props.osm_id);
            },
            backToCountry() {
                this.view = 'country';
                this.step = 1;
                this.city = null;
                H.cityLand = null;
                H.units = [];
                this.unitCounts = { rayon: 0, yer: 0 };
                this.resetForm();
                this.setDrawing(false);
                H.ly.units.clearLayers();
                H.unitLayers.clear();
                H.ly.zones.clearLayers();
                H.ly.draw.clearLayers();
                H.map.addLayer(H.ly.country);
                this.drawCountryLabels();
                H.map.fitBounds(H.ly.country.getBounds(), { padding: [16, 16] });
            },
            async loadUnits(osmId) {
                this.loading = 'İnzibati sərhədlər yüklənir… ilk dəfə 1–2 dəqiqə çəkə bilər';
                H.ly.units.clearLayers();
                H.unitLayers.clear();
                const url = this.boot.unitsUrl.replace('__ID__', osmId);
                try {
                    for (let attempt = 0; attempt < 60; attempt++) {
                        const res = await fetch(url, { headers: { Accept: 'application/json' } });
                        if (this.city?.osm_id !== osmId) return; // user navigated away
                        if (res.status === 202) { await new Promise((r) => setTimeout(r, 4000)); continue; }
                        const data = await res.json();
                        if (!res.ok) {
                            this.toast(data.error || 'Sərhədlər yüklənmədi');
                            this.setMode('draw');
                            return;
                        }
                        H.units = data.units?.features || [];
                        this.clipUnitsToLand();
                        this.unitCounts = { rayon: this.levelFeats('rayon').length, yer: this.levelFeats('yer').length };
                        this.level = this.unitCounts.rayon ? 'rayon' : 'yer';
                        this.renderUnits();
                        if (data.stale) this.toast('OSM cavab vermir — keşdəki sərhədlər göstərilir');
                        if (!H.units.length) { this.toast('İnzibati vahid tapılmadı — əl ilə çəkin'); this.setMode('draw'); }
                        return;
                    }
                    this.toast('Sərhədlər hələ hazır deyil — bir az sonra yenidən açın və ya əl ilə çəkin');
                    this.setMode('draw');
                } catch (e) {
                    this.toast('Sərhədlər yüklənmədi');
                    this.setMode('draw');
                } finally {
                    this.loading = '';
                }
            },
            clipUnitsToLand() {
                if (!H.cityLand || !window.polygonClipping) return;
                for (const f of H.units) {
                    if (!['rayon', 'seher'].includes(f.properties.kind)) continue;
                    try { const c = this.clipToLand(f.geometry); if (c) f.geometry = c; } catch (e) { /* keep original */ }
                }
            },
            levelFeats(level) {
                return H.units.filter((f) => LEVELS[level].includes(f.properties.kind));
            },
            setLevel(level) {
                if (level === this.level) return;
                if (this.selectedKeys.length) { this.selectedKeys = []; this.toast('Səviyyə dəyişdi — seçim sıfırlandı'); }
                this.level = level;
                this.renderUnits();
            },
            unitStyle(f, selected) {
                const c = KIND_COLOR[f.properties.kind] || '#94a3b8';
                return selected ? { color: this.form.color, weight: 2.5, fillColor: this.form.color, fillOpacity: 0.45 } : { color: c, weight: 1, fillColor: c, fillOpacity: 0.08 };
            },
            renderUnits() {
                H.ly.units.clearLayers();
                H.unitLayers.clear();
                H.ly.labels.clearLayers();
                H.ly.labelsMinor.clearLayers();
                const feats = this.levelFeats(this.level);
                const major = this.level === 'rayon';
                if (feats.length) {
                    H.ly.units.addData({ type: 'FeatureCollection', features: feats });
                    H.ly.units.eachLayer((layer) => {
                        const key = unitKey(layer.feature);
                        H.unitLayers.set(key, layer);
                        layer.setStyle(this.unitStyle(layer.feature, this.selectedKeys.includes(key)));
                        layer.bindTooltip(`${esc(layer.feature.properties.name)} <span style="opacity:.6">${KIND_LABEL[layer.feature.properties.kind] || ''}</span>`, { sticky: true, direction: 'top' });
                        layer.on('click', () => this.toggleUnit(key));
                    });
                }
                feats.forEach((f) => (major ? H.ly.labels : H.ly.labelsMinor).addLayer(this.label(f.properties.center, f.properties.name, major)));
                this.syncLabels();
                H.ly.units.bringToBack();
            },
            toggleUnit(key) {
                if (!this.boot.canEdit || this.mode !== 'units') return;
                const layer = H.unitLayers.get(key);
                if (!layer) return;
                const on = !this.selectedKeys.includes(key);
                this.selectedKeys = on ? [...this.selectedKeys, key] : this.selectedKeys.filter((k) => k !== key);
                layer.setStyle(this.unitStyle(layer.feature, on));
                if (on) this.step = Math.max(this.step, 2);
                this.suggestName();
            },
            get selectedUnits() {
                return this.selectedKeys.map((k) => H.units.find((f) => unitKey(f) === k)).filter(Boolean);
            },
            setMode(mode) {
                this.mode = mode;
                this.setDrawing(mode === 'draw' && this.boot.canEdit);
                if (mode === 'draw') {
                    this.selectedKeys = [];
                    this.renderUnits();
                } else {
                    this.drawn = null;
                    H.ly.draw.clearLayers();
                }
            },
            recolor(color) {
                this.form.color = color;
                H.unitLayers.forEach((layer, key) => layer.setStyle(this.unitStyle(layer.feature, this.selectedKeys.includes(key))));
                if (this.drawn) this.drawShape(this.drawn);
            },

            // ------------------------------------------------ geometry
            clipToLand(geom) {
                if (!geom || !H.cityLand || !window.polygonClipping) return geom;
                try { return toGeom(polygonClipping.intersection(polysOf(geom), polysOf(H.cityLand))); } catch (e) { return geom; }
            },
            subtractZones(geom) {
                if (!geom || !window.polygonClipping) return geom;
                const others = this.zones.filter((z) => z.id !== this.editingId && z.polygon && z.is_active);
                if (!others.length) return geom;
                try { return toGeom(polygonClipping.difference(polysOf(geom), ...others.map((z) => polysOf(z.polygon)))); } catch (e) { return geom; }
            },
            finalize(raw) {
                const a0 = geomArea(raw) || 1;
                const onLand = this.clipToLand(raw);
                if (!onLand) return { geom: null, reason: 'land' };
                const a1 = geomArea(onLand);
                const solo = this.subtractZones(onLand);
                if (!solo) return { geom: null, reason: 'overlap' };
                if (1 - a1 / a0 > 0.01) this.toast('Sahə şəhərin quru sərhədinə uyğunlaşdırıldı');
                if (a1 && 1 - geomArea(solo) / a1 > 0.01) this.toast('Digər zonalarla kəsişən hissə çıxarıldı');
                return { geom: solo, reason: null };
            },
            unitsGeometry() {
                const polys = this.selectedUnits.flatMap((f) => polysOf(f.geometry));
                if (!polys.length) return null;
                if (window.polygonClipping) {
                    try { return toGeom(polygonClipping.union(...polys.map((p) => [p]))); } catch (e) { /* fall through */ }
                }
                return polys.length === 1 ? { type: 'Polygon', coordinates: polys[0] } : { type: 'MultiPolygon', coordinates: polys };
            },

            // ------------------------------------------------ freehand drawing
            setDrawing(on) {
                const el = H.map?.getContainer();
                if (!el) return;
                el.style.cursor = on ? 'crosshair' : '';
                H.onDown ??= (ev) => this.drawDown(ev);
                if (on) {
                    H.map.dragging.disable();
                    H.map.doubleClickZoom.disable();
                    el.addEventListener('pointerdown', H.onDown);
                } else {
                    H.map.dragging.enable();
                    H.map.doubleClickZoom.enable();
                    el.removeEventListener('pointerdown', H.onDown);
                    H.draw = null;
                }
            },
            drawDown(ev) {
                if (this.mode !== 'draw' || ev.button === 2 || ev.target.closest('.leaflet-control')) return;
                ev.preventDefault();
                const el = H.map.getContainer();
                el.setPointerCapture?.(ev.pointerId);
                H.ly.draw.clearLayers();
                this.drawn = null;
                const pt = H.map.mouseEventToContainerPoint(ev);
                H.draw = { pts: [pt], line: L.polyline([H.map.containerPointToLatLng(pt)], { color: this.form.color, weight: 3, dashArray: '4 3' }).addTo(H.ly.draw) };
                H.onMove ??= (e) => this.drawMove(e);
                H.onUp ??= (e) => this.drawUp(e);
                el.addEventListener('pointermove', H.onMove);
                el.addEventListener('pointerup', H.onUp);
                el.addEventListener('pointercancel', H.onUp);
            },
            drawMove(ev) {
                if (!H.draw) return;
                ev.preventDefault();
                const pt = H.map.mouseEventToContainerPoint(ev);
                if (pt.distanceTo(H.draw.pts[H.draw.pts.length - 1]) < 3) return;
                H.draw.pts.push(pt);
                H.draw.line.addLatLng(H.map.containerPointToLatLng(pt));
            },
            drawUp(ev) {
                const el = H.map.getContainer();
                el.removeEventListener('pointermove', H.onMove);
                el.removeEventListener('pointerup', H.onUp);
                el.removeEventListener('pointercancel', H.onUp);
                el.releasePointerCapture?.(ev.pointerId);
                if (!H.draw) return;
                const pts = simplify(H.draw.pts, 2);
                H.draw = null;
                H.ly.draw.clearLayers();
                if (pts.length < 3) { this.toast('Sahə çox kiçikdir — yenidən çəkin'); return; }
                const ring = pts.map((p) => H.map.containerPointToLatLng(p)).map((ll) => [+ll.lng.toFixed(6), +ll.lat.toFixed(6)]);
                ring.push(ring[0]);
                const r = this.finalize({ type: 'Polygon', coordinates: [ring] });
                if (!r.geom) {
                    this.toast(r.reason === 'overlap' ? 'Çəkilmiş sahə tamamilə başqa zonalara aiddir' : 'Çəkilmiş sahə şəhərin quru ərazisindən kənardadır');
                    return;
                }
                this.drawn = r.geom;
                this.drawShape(r.geom);
                this.suggestName();
            },
            drawShape(geom) {
                H.ly.draw.clearLayers();
                L.geoJSON(geom, { style: { color: this.form.color, weight: 2.5, fillColor: this.form.color, fillOpacity: 0.35 } }).addTo(H.ly.draw);
            },

            // ------------------------------------------------ zones
            cityZones() {
                return this.city ? this.zones.filter((z) => z.city_osm_id === this.city.osm_id || (!z.city_osm_id && this.inCityBbox(z))) : [];
            },
            inCityBbox(z) {
                const [w, s, e, n] = this.city.bbox || [0, 0, 0, 0];
                const p = polysOf(z.polygon)[0]?.[0]?.[0];
                return p && p[0] >= w && p[0] <= e && p[1] >= s && p[1] <= n;
            },
            renderZones() {
                H.ly.zones.clearLayers();
                this.cityZones().forEach((z) => {
                    if (!z.polygon) return;
                    const layer = L.geoJSON(z.polygon, {
                        style: { color: z.color, weight: z.id === this.editingId ? 1 : 2, dashArray: z.id === this.editingId ? '4' : null, fillColor: z.color, fillOpacity: z.id === this.editingId ? 0.05 : 0.3 },
                    }).bindTooltip(`<b>${esc(z.name)}</b><br>${z.driver_ids.length} sürücü · ${z.vehicle_ids.length} maşın · ${z.customers} müştəri`, { sticky: true });
                    layer.addTo(H.ly.zones);
                });
            },
            editZone(z) {
                this.resetForm();
                this.editingId = z.id;
                this.form = { name: z.name, code: z.code, color: z.color, warehouse_id: z.warehouse_id, delivery_days: [...z.delivery_days], note: z.note || '' };
                this.pickedDrivers = [...z.driver_ids];
                this.pickedVehicles = [...z.vehicle_ids];
                if (z.mode === 'units' && z.units?.length && H.units.length) {
                    this.setMode('units');
                    const keys = z.units.map((u) => `${u.osm_type}/${u.osm_id}`);
                    const kinds = H.units.filter((f) => keys.includes(unitKey(f))).map((f) => f.properties.kind);
                    this.level = kinds.some((k) => k === 'rayon') ? 'rayon' : 'yer';
                    this.selectedKeys = keys.filter((k) => H.units.some((f) => unitKey(f) === k));
                    this.renderUnits();
                } else {
                    this.setMode('draw');
                    this.drawn = z.polygon;
                    this.drawShape(z.polygon);
                }
                this.step = 3;
                this.renderZones();
                if (z.polygon) H.map.fitBounds(L.geoJSON(z.polygon).getBounds(), { padding: [24, 24] });
            },
            async deleteZone(z) {
                if (H.confirmDelete !== z.id) {
                    H.confirmDelete = z.id;
                    this.toast(`"${z.name}" silinsin? Təsdiq üçün yenidən 🗑 düyməsinə basın.`);
                    setTimeout(() => H.confirmDelete = null, 5000);
                    return;
                }
                H.confirmDelete = null;
                const zones = await this.$wire.deleteZone(z.id);
                if (zones) { this.zones = zones; if (this.editingId === z.id) this.resetForm(); this.renderZones(); }
            },
            resetForm() {
                this.selectedKeys = [];
                this.drawn = null;
                this.editingId = null;
                this.form = { name: '', code: '', color: PALETTE[this.zones.length % PALETTE.length], warehouse_id: this.boot.warehouses[0]?.id ?? null, delivery_days: [1, 2, 3, 4, 5, 6], note: '' };
                this.pickedDrivers = [];
                this.pickedVehicles = [];
                if (H.ly.draw) H.ly.draw.clearLayers();
                if (H.unitLayers.size) this.renderUnits();
                if (H.ly.zones) this.renderZones();
                if (this.view === 'city') this.step = 2;
            },
            suggestName() {
                if (!this.form.name && !this.editingId) {
                    const u = this.selectedUnits;
                    this.form.name = u.length === 1 ? u[0].properties.name : `Zona ${this.cityZones().length + 1}`;
                }
            },
            get hasArea() {
                return this.mode === 'draw' ? !!this.drawn : this.selectedKeys.length > 0;
            },
            toggleDay(d) {
                this.form.delivery_days = this.form.delivery_days.includes(d) ? this.form.delivery_days.filter((x) => x !== d) : [...this.form.delivery_days, d].sort();
            },
            resList() {
                const q = this.resSearch.trim().toLowerCase();
                const list = this.resTab === 'drivers'
                    ? this.boot.drivers.map((d) => ({ id: d.id, title: d.name, sub: `${d.code}${d.phone ? ' · ' + d.phone : ''}` }))
                    : this.boot.vehicles.map((v) => ({ id: v.id, title: v.plate, sub: `${v.name || v.type} · ${Math.round(v.kg)} kq` }));
                return list.filter((r) => !q || (r.title + ' ' + r.sub).toLowerCase().includes(q));
            },
            isPicked(id) {
                return (this.resTab === 'drivers' ? this.pickedDrivers : this.pickedVehicles).includes(id);
            },
            togglePick(id) {
                const key = this.resTab === 'drivers' ? 'pickedDrivers' : 'pickedVehicles';
                this[key] = this[key].includes(id) ? this[key].filter((x) => x !== id) : [...this[key], id];
            },
            driverName(id) { const d = this.boot.drivers.find((x) => x.id === id); return d ? d.name : '#' + id; },
            vehiclePlate(id) { const v = this.boot.vehicles.find((x) => x.id === id); return v ? v.plate : '#' + id; },

            async save() {
                if (this.saving) return;
                let geometry;
                if (this.mode === 'units') {
                    const raw = H.unitsGeometry();
                    if (!raw && !this.editingId) { this.toast('Xəritədən ərazi seçin'); return; }
                    const r = raw ? this.finalize(raw) : { geom: this.zones.find((z) => z.id === this.editingId)?.polygon };
                    if (!r.geom) { this.toast(r.reason === 'overlap' ? 'Seçilmiş ərazi tamamilə başqa zonalara aiddir' : 'Seçilmiş ərazi quru xaricindədir'); return; }
                    geometry = r.geom;
                } else {
                    geometry = this.drawn;
                    if (!geometry) { this.toast('Xəritədə basıb-saxlayaraq sərhəd çəkin'); return; }
                }
                if (!this.form.name.trim()) { this.toast('Zona adını yazın'); return; }

                this.saving = true;
                try {
                    const zones = await this.$wire.saveZone({
                        id: this.editingId,
                        ...this.form,
                        city_osm_id: this.city?.osm_id ?? null,
                        city_name: this.city?.short ?? null,
                        mode: this.mode,
                        polygon: geometry,
                        units: this.mode === 'units' ? this.selectedUnits.map((f) => ({ osm_id: f.properties.osm_id, osm_type: f.properties.osm_type, name: f.properties.name, kind: f.properties.kind })) : [],
                        driver_ids: this.pickedDrivers,
                        vehicle_ids: this.pickedVehicles,
                    });
                    if (zones) {
                        this.zones = zones;
                        this.resetForm();
                        this.renderZones();
                    }
                } finally {
                    this.saving = false;
                }
            },
        };
    };
})();
