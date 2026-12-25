/* Manual RMS grouping board (Alpine). Server side: App\Filament\App\Pages\GroupBuilder. */
(function () {
    const PALETTE = ['#2563eb', '#16a34a', '#dc2626', '#9333ea', '#ea580c', '#0891b2', '#ca8a04', '#db2777', '#4f46e5', '#059669'];
    const NO_VEHICLE = 0;
    // Cardboard tones for the pallets drawn on the vehicle image (same as the load plan).
    const CRATES = ['#f5e6c8', '#e9c9a0', '#d9a877', '#efd9b4', '#d8b48a', '#c99a6b', '#f1dfc2', '#e2bf94'];

    function esc(text) {
        const d = document.createElement('div');
        d.textContent = text == null ? '' : String(text);
        return d.innerHTML;
    }

    function fmt(n, digits = 0) {
        return Number(n || 0).toLocaleString('az-AZ', { minimumFractionDigits: digits, maximumFractionDigits: digits });
    }

    window.qslGroupBuilder = function (boot) {
        // Leaflet objects stay outside Alpine's reactive proxy (a proxied map breaks Leaflet's own events).
        const lf = { map: null, layer: null };
        return {
            boot,
            header: {
                region_id: boot.defaults.region_id,
                date: boot.defaults.date,
                reys_no: boot.defaults.reys_no,
                driver_id: boot.defaults.driver_id,
                notes: '',
            },
            filters: { date_from: '', date_to: '', type: '', zone_id: '', salesman: '', document: '', visit_day: '', customer: '', district: '' },
            orders: [],
            loading: false,
            saving: false,
            vehicleSearch: '',
            selectedVehicles: [...boot.defaults.vehicle_ids],
            drivers: {},          // vehicleId => driverId
            assigned: {},         // orderId => vehicleId (NO_VEHICLE when no vehicle is selected)
            checked: [],          // order ids checked in the pool table
            active: null,         // active vehicle id
            modalVehicle: null,
            detail: null,
            poolView: 'list',     // 'list' | 'map' — the order pool as a table or on the map
            areaSelect: false,    // map tool: drag a rectangle to check every order inside
            dragIds: [],
            dragOver: null,

            init() {
                (boot.defaults.vehicle_ids || []).forEach((id) => this.drivers[id] = boot.defaults.driver_id || this.defaultDriver(id));
                this.active = this.selectedVehicles[0] ?? null;
                this.load();
                // Another day: a driver who is on leave then is no longer suggested.
                this.$watch('header.date', () => Object.keys(this.drivers).forEach((v) => {
                    const d = this.boot.drivers.find((x) => x.id === this.drivers[v]);
                    if (!d || this.away(d)) this.drivers[v] = this.defaultDriver(Number(v));
                }));
                ['assigned', 'checked', 'orders', 'selectedVehicles'].forEach((k) => this.$watch(k, () => this.renderMap()));
            },

            // ---------------- data ----------------
            async load() {
                this.loading = true;
                try {
                    this.orders = await this.$wire.loadOrders({ ...this.filters, region_id: this.header.region_id });
                    const ids = new Set(this.orders.map((o) => o.id));
                    // Keep assignments of orders that are still visible.
                    Object.keys(this.assigned).forEach((id) => { if (!ids.has(Number(id))) delete this.assigned[id]; });
                    this.checked = this.checked.filter((id) => ids.has(id));
                } finally {
                    this.loading = false;
                }
                this.renderMap(true);
            },
            resetFilters() {
                Object.keys(this.filters).forEach((k) => this.filters[k] = '');
                this.load();
            },
            regionChanged() {
                this.assigned = {};
                this.checked = [];
                this.load();
            },

            get pool() {
                return this.orders.filter((o) => this.assigned[o.id] === undefined);
            },
            get regionVehicles() {
                const q = this.vehicleSearch.trim().toLowerCase();
                return this.boot.vehicles
                    .filter((v) => !q || [v.plate, v.name, v.driver].join(' ').toLowerCase().includes(q))
                    .sort((a, b) => (b.region_id === this.header.region_id) - (a.region_id === this.header.region_id));
            },
            vehicle(id) {
                return this.boot.vehicles.find((v) => v.id === id);
            },
            color(vehicleId) {
                const i = this.selectedVehicles.indexOf(vehicleId);
                return PALETTE[(i < 0 ? 0 : i) % PALETTE.length];
            },
            defaultDriver(vehicleId) {
                return this.boot.drivers.find((d) => d.default_vehicle_id === vehicleId && !this.away(d))?.id ?? null;
            },
            // Leave covering the trip date: [from, to, label]
            away(d) {
                return (d?.away || []).find(([from, to]) => from <= this.header.date && to >= this.header.date) || null;
            },
            driverLabel(d) {
                const away = this.away(d);
                return `${d.code} · ${d.name}` + (away ? ` (${away[2]})` : '');
            },
            driverName(id) {
                const d = this.boot.drivers.find((x) => x.id === Number(id));
                return d ? `${d.code} · ${d.name}` : '';
            },

            // ---------------- vehicles ----------------
            get cards() {
                // The "no vehicle" group only shows once orders were put on it (nothing on page load).
                if (this.selectedVehicles.length) return this.selectedVehicles;
                return this.ordersOf(NO_VEHICLE).length ? [NO_VEHICLE] : [];
            },
            toggleVehicle(id) {
                const i = this.selectedVehicles.indexOf(id);
                if (i >= 0) {
                    this.removeVehicle(id);
                } else {
                    // Orders collected without a vehicle move to the first real one.
                    const first = this.selectedVehicles.length === 0;
                    this.selectedVehicles.push(id);
                    this.drivers[id] = this.defaultDriver(id) || this.header.driver_id || null;
                    if (first) {
                        Object.keys(this.assigned).forEach((o) => { if (this.assigned[o] === NO_VEHICLE) this.assigned[o] = id; });
                    }
                    this.active = this.active ?? id;
                }
            },
            removeVehicle(id) {
                this.selectedVehicles = this.selectedVehicles.filter((v) => v !== id);
                Object.keys(this.assigned).forEach((o) => { if (this.assigned[o] === id) delete this.assigned[o]; });
                delete this.drivers[id];
                if (this.active === id) this.active = this.selectedVehicles[0] ?? null;
                if (this.modalVehicle === id) this.modalVehicle = null;
            },
            ordersOf(vehicleId) {
                return this.orders.filter((o) => this.assigned[o.id] === vehicleId);
            },
            stats(vehicleId) {
                const list = this.ordersOf(vehicleId);
                const v = this.vehicle(vehicleId);
                const kg = list.reduce((s, o) => s + o.kg, 0);
                const m3 = list.reduce((s, o) => s + o.m3, 0);
                const pctKg = v && v.kg ? Math.round(kg / v.kg * 100) : 0;
                const pctM3 = v && v.m3 ? Math.round(m3 / v.m3 * 100) : 0;
                const pct = Math.max(pctKg, pctM3);
                return {
                    count: list.filter((o) => o.type !== 'return').length,
                    returns: list.filter((o) => o.type === 'return').length,
                    kg, m3, pct, pctKg, pctM3,
                    amount: list.filter((o) => o.type !== 'return').reduce((s, o) => s + o.amount, 0),
                    boxes: list.reduce((s, o) => s + o.boxes, 0),
                };
            },
            fillColor(pct) {
                if (pct <= 0) return '#94a3b8';
                if (pct < 50) return '#3b82f6';
                if (pct < 80) return '#f59e0b';
                if (pct <= 100) return '#16a34a';
                return '#dc2626';
            },
            /**
             * Pallet places of a vehicle filled with its orders, front first, as columns
             * of a bottom-first stack (rows across the width). An order takes as many
             * places as its weight/volume needs (as App\Support\Rms\LoadPlan does).
             */
            layout(vehicleId) {
                const v = this.vehicle(vehicleId);
                if (!v) return { cols: [], used: 0, total: 0, overflow: 0 };
                const total = v.rows * v.cols;
                const perKg = v.kg > 0 ? v.kg / total : 0;
                const perM3 = v.m3 > 0 ? v.m3 / total : 0;
                // Orders fill pallet places in proportion to weight / volume (whichever is larger),
                // so several small shop orders share one pallet. Without capacity data: one place each.
                const slots = [];
                let pos = 0;
                this.ordersOf(vehicleId).forEach((o, i) => {
                    let share = 1;
                    if (perKg || perM3) share = Math.max(perKg ? o.kg / perKg : 0, perM3 ? o.m3 / perM3 : 0, 0.02);
                    const from = pos;
                    pos += share;
                    for (let k = Math.floor(from); k < Math.ceil(pos - 1e-9); k++) {
                        const part = Math.min(pos, k + 1) - Math.max(from, k);
                        const slot = slots[k] || (slots[k] = { orders: [], best: -1, color: '', ret: false });
                        slot.orders.push(`${o.number} · ${o.customer || ''} · ${fmt(o.kg, 1)} kq`);
                        if (part > slot.best) {
                            slot.best = part;
                            slot.color = CRATES[i % CRATES.length];
                            slot.ret = o.type === 'return';
                        }
                    }
                });
                slots.forEach((slot) => { slot.title = slot.orders.join('\n'); });
                const used = Math.ceil(pos - 1e-9);
                const overflow = Math.max(0, used - total);
                const cols = [];
                for (let c = 0; c < v.cols; c++) {
                    const stack = [];
                    for (let r = 0; r < v.rows; r++) stack.push(slots[c * v.rows + r] || null);
                    cols.push({ stack, used: stack.some(Boolean) });
                }
                return { cols, used: Math.min(used, total), total, overflow };
            },
            boxStyle(vehicleId) {
                const v = this.vehicle(vehicleId);
                return v ? `left:${v.box[0]}%;top:${v.box[1]}%;width:${v.box[2]}%;height:${v.box[3]}%;--rows:${v.rows}` : '';
            },
            get cardHeight() {
                return [0, 170, 140, 120][Math.min(3, this.cards.length)] || 120;
            },

            truck(vehicleId) {
                const s = this.stats(vehicleId);
                const w = Math.min(100, s.pct) / 100 * 66;
                const c = this.fillColor(s.pct);
                return `<svg viewBox="0 0 110 52" width="110" height="52" aria-hidden="true">
                    <rect x="2" y="4" width="70" height="34" rx="4" fill="none" stroke="currentColor" stroke-opacity=".45" stroke-width="2"/>
                    <rect x="4" y="6" width="${w}" height="30" rx="3" fill="${c}" fill-opacity=".85"/>
                    <text x="37" y="26" text-anchor="middle" font-size="12" font-weight="700" fill="currentColor">${s.pct}%</text>
                    <path d="M74 14h18l12 12v12H74z" fill="currentColor" fill-opacity=".18" stroke="currentColor" stroke-opacity=".45" stroke-width="2"/>
                    <circle cx="20" cy="44" r="6" fill="currentColor" fill-opacity=".55"/><circle cx="52" cy="44" r="6" fill="currentColor" fill-opacity=".55"/><circle cx="92" cy="44" r="6" fill="currentColor" fill-opacity=".55"/>
                </svg>`;
            },

            // ---------------- assignment ----------------
            assign(ids, vehicleId) {
                if (vehicleId === null || vehicleId === undefined) {
                    vehicleId = this.selectedVehicles.length ? (this.active ?? this.selectedVehicles[0]) : NO_VEHICLE;
                }
                ids.forEach((id) => this.assigned[id] = vehicleId);
                this.assigned = { ...this.assigned };
                this.checked = this.checked.filter((id) => !ids.includes(id));
            },
            unassign(id) {
                delete this.assigned[id];
                this.assigned = { ...this.assigned };
            },
            addChecked() {
                if (!this.checked.length) return;
                this.assign([...this.checked], null);
            },
            toggleAll(e) {
                this.checked = e.target.checked ? this.pool.map((o) => o.id) : [];
            },
            toggleCheck(id) {
                this.checked = this.checked.includes(id) ? this.checked.filter((x) => x !== id) : [...this.checked, id];
            },

            dragStart(e, id) {
                this.dragIds = this.checked.includes(id) ? [...this.checked] : [id];
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', this.dragIds.join(','));
            },
            dragStartAssigned(e, id) {
                this.dragIds = [id];
                e.dataTransfer.effectAllowed = 'move';
                e.dataTransfer.setData('text/plain', String(id));
            },
            drop(e, vehicleId) {
                e.preventDefault();
                this.dragOver = null;
                const ids = this.dragIds.length ? this.dragIds : (e.dataTransfer.getData('text/plain') || '').split(',').map(Number).filter(Boolean);
                this.assign(ids, vehicleId);
                this.dragIds = [];
            },
            dropToPool(e) {
                e.preventDefault();
                this.dragOver = null;
                this.dragIds.forEach((id) => delete this.assigned[id]);
                this.assigned = { ...this.assigned };
                this.dragIds = [];
            },

            get summary() {
                const list = this.orders.filter((o) => this.assigned[o.id] !== undefined);
                return {
                    orders: list.filter((o) => o.type !== 'return').length,
                    returns: list.filter((o) => o.type === 'return').length,
                    kg: list.reduce((s, o) => s + o.kg, 0),
                    m3: list.reduce((s, o) => s + o.m3, 0),
                    boxes: list.reduce((s, o) => s + o.boxes, 0),
                    amount: list.filter((o) => o.type !== 'return').reduce((s, o) => s + o.amount, 0),
                };
            },

            async openDetail(id) {
                this.detail = { loading: true };
                this.detail = await this.$wire.orderLines(id);
            },

            async save(ready) {
                if (this.saving) return;
                const groups = this.cards.map((vid) => ({
                    vehicle_id: vid === NO_VEHICLE ? null : vid,
                    driver_id: vid === NO_VEHICLE ? this.header.driver_id : (this.drivers[vid] || this.header.driver_id || null),
                    order_ids: this.ordersOf(vid).map((o) => o.id),
                }));
                this.saving = true;
                try {
                    const url = await this.$wire.save(this.header, groups, ready);
                    if (url) {
                        window.location.href = url;
                    }
                } finally {
                    this.saving = false;
                }
            },

            // ---------------- map ----------------
            // Pool orders close together on screen merge into one bubble (count + kq); zoomed in,
            // every order is a card with customer, kq and amount. Click a card: check / uncheck.
            setPoolView(view) {
                this.poolView = view;
                if (view !== 'map') return;
                this.$nextTick(() => {
                    if (!lf.map) return this.initMap();
                    lf.map.invalidateSize();
                    this.renderMap(true);
                });
            },
            initMap() {
                if (!window.L || !this.$refs.map) return;
                const center = this.boot.warehouse ? [this.boot.warehouse[0], this.boot.warehouse[1]] : [40.4093, 49.8671];
                // Mouse-wheel zoom only once the map was clicked, so scrolling the page does not zoom it.
                lf.map = L.map(this.$refs.map, { maxZoom: 19, scrollWheelZoom: false }).setView(center, 11);
                lf.map.on('mousedown', () => lf.map.scrollWheelZoom.enable());
                lf.map.getContainer().addEventListener('mouseleave', () => lf.map.scrollWheelZoom.disable());
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(lf.map);
                lf.layer = L.layerGroup().addTo(lf.map);
                // Redraw after Leaflet has finished its own zoom handlers.
                lf.map.on('zoomend', () => setTimeout(() => this.renderMap(), 0));
                this.initAreaSelect();
                setTimeout(() => {
                    lf.map.invalidateSize();
                    this.renderMap(true);
                }, 60);
            },
            /** Greedy screen-space clustering: orders whose cards would overlap at this zoom form one group. */
            clusters() {
                const z = lf.map.getZoom();
                // A card sits above its point (~165×55 px), a bubble is centred on it with its kq label below,
                // so points are kept further apart vertically than the card height alone.
                const W = 165;
                const H = 92;
                const groups = [];
                this.pool.forEach((o) => {
                    if (o.lat == null) return;
                    const p = lf.map.project([o.lat, o.lng], z);
                    const g = groups.find((x) => Math.abs(x.p.x - p.x) < W && Math.abs(x.p.y - p.y) < H);
                    if (g) g.items.push(o);
                    else groups.push({ p, items: [o] });
                });
                return groups;
            },
            get checkedSummary() {
                const set = new Set(this.checked);
                const list = this.pool.filter((o) => set.has(o.id));
                return {
                    count: list.length,
                    kg: list.reduce((a, o) => a + (o.kg || 0), 0),
                    amount: list.reduce((a, o) => a + (o.amount || 0), 0),
                };
            },
            get unmappedCount() {
                return this.pool.filter((o) => o.lat == null).length;
            },
            renderMap(fit = false) {
                if (!lf.map || this.poolView !== 'map') return;
                lf.layer.clearLayers();
                const pts = [];
                if (this.boot.warehouse) {
                    L.marker([this.boot.warehouse[0], this.boot.warehouse[1]], {
                        icon: L.divIcon({ className: '', html: '<div class="qgb-wh">⌂</div>', iconSize: [24, 22], iconAnchor: [12, 11] }),
                        zIndexOffset: -500,
                    }).bindTooltip(esc(this.boot.warehouse[2])).addTo(lf.layer);
                }
                // Orders already put on a vehicle: small dots in the vehicle colour (click: back to the pool).
                this.orders.forEach((o) => {
                    const vid = this.assigned[o.id];
                    if (o.lat == null || vid === undefined) return;
                    L.circleMarker([o.lat, o.lng], {
                        radius: 6, color: '#fff', weight: 1.5, fillOpacity: 0.95,
                        fillColor: vid === NO_VEHICLE ? '#0f172a' : this.color(vid),
                    }).bindTooltip(`${esc(o.customer)} · ${fmt(o.kg, 1)} kq${vid !== NO_VEHICLE ? '<br>→ ' + esc(this.vehicle(vid)?.plate) : ''}<br><i>${esc('Klik: maşından çıxar')}</i>`)
                        .on('click', () => this.unassign(o.id))
                        .addTo(lf.layer);
                    pts.push([o.lat, o.lng]);
                });
                const checked = new Set(this.checked);
                this.clusters().forEach((g) => {
                    g.items.forEach((o) => pts.push([o.lat, o.lng]));
                    if (g.items.length === 1) {
                        this.orderPin(g.items[0], checked.has(g.items[0].id)).addTo(lf.layer);
                    } else {
                        this.clusterPin(g, checked).addTo(lf.layer);
                    }
                });
                if (fit && pts.length) {
                    lf.map.fitBounds(L.latLngBounds(pts).pad(0.08), { maxZoom: 15 });
                }
            },
            orderPin(o, on) {
                const html = `<div class="qgb-pin${on ? ' is-on' : ''}${o.type === 'return' ? ' is-ret' : ''}">`
                    + `<span class="qgb-pin-chk">${on ? '✓' : ''}</span>`
                    + `<span class="qgb-pin-body"><b>${esc(o.customer || o.number)}</b>`
                    + `<small>${fmt(o.kg, 1)} kq · ${fmt(o.amount, 2)} ₼</small></span></div>`;
                return L.marker([o.lat, o.lng], {
                    icon: L.divIcon({ className: 'qgb-pin-wrap', html, iconSize: null }),
                    riseOnHover: true,
                    zIndexOffset: on ? 1000 : 0,
                }).bindTooltip(`${esc(o.number)}${o.type === 'return' ? ' · ' + esc('Qaytarma') : ''}<br>${fmt(o.boxes, 0)} qutu · ${fmt(o.m3, 3)} m³`, { direction: 'top', offset: [0, -58] })
                    .on('click', () => this.toggleCheck(o.id));
            },
            clusterPin(g, checked) {
                const n = g.items.length;
                const sel = g.items.filter((o) => checked.has(o.id)).length;
                const kg = g.items.reduce((a, o) => a + (o.kg || 0), 0);
                const amount = g.items.reduce((a, o) => a + (o.amount || 0), 0);
                const lat = g.items.reduce((a, o) => a + o.lat, 0) / n;
                const lng = g.items.reduce((a, o) => a + o.lng, 0) / n;
                const size = Math.min(60, 36 + Math.round(Math.log2(n) * 5));
                const state = sel === 0 ? '' : (sel === n ? ' is-all' : ' is-some');
                const html = `<div class="qgb-cl${state}" style="--s:${size}px"><b>${n}</b>${sel && sel < n ? `<i>${sel}</i>` : ''}</div>`
                    + `<div class="qgb-cl-kg">${fmt(kg, 0)} kq</div>`;
                return L.marker([lat, lng], {
                    icon: L.divIcon({ className: 'qgb-cl-wrap', html, iconSize: [size, size], iconAnchor: [size / 2, size / 2] }),
                    zIndexOffset: 500,
                }).bindTooltip(`<b>${n} ${esc('sifariş')}</b>${sel ? ` · ${sel} ${esc('seçilib')}` : ''}<br>${fmt(kg, 1)} kq · ${fmt(amount, 2)} ₼<br><i>${esc('Klik: yaxınlaşdır')}</i>`, { direction: 'top', offset: [0, -size / 2] })
                    .on('click', () => this.openCluster(g, [lat, lng]));
            },
            /** Zoom into a group; when it cannot be split any more (same building), list its orders. */
            openCluster(g, center) {
                const bounds = L.latLngBounds(g.items.map((o) => [o.lat, o.lng]));
                const z = lf.map.getZoom();
                const target = Math.min(lf.map.getMaxZoom(), Math.max(z + 2, lf.map.getBoundsZoom(bounds.pad(0.3))));
                if (z < 17 && target > z) {
                    lf.map.flyTo(bounds.getCenter(), target, { duration: 0.45 });
                    return;
                }
                const el = document.createElement('div');
                el.className = 'qgb-cl-list';
                const head = document.createElement('div');
                head.className = 'qgb-cl-list-h';
                head.innerHTML = `<b>${g.items.length} ${esc('sifariş')}</b>`;
                const all = document.createElement('button');
                all.type = 'button';
                all.textContent = 'Hamısını seç';
                all.onclick = () => {
                    this.checked = [...new Set([...this.checked, ...g.items.map((o) => o.id)])];
                    el.querySelectorAll('.qgb-cl-row').forEach((r) => r.classList.add('is-on'));
                };
                head.appendChild(all);
                el.appendChild(head);
                g.items.forEach((o) => {
                    const row = document.createElement('button');
                    row.type = 'button';
                    row.className = 'qgb-cl-row' + (this.checked.includes(o.id) ? ' is-on' : '');
                    row.innerHTML = `<span class="qgb-pin-chk"></span><span><b>${esc(o.customer || o.number)}</b><small>${esc(o.number)} · ${fmt(o.kg, 1)} kq · ${fmt(o.amount, 2)} ₼</small></span>`;
                    row.onclick = () => {
                        this.toggleCheck(o.id);
                        row.classList.toggle('is-on', this.checked.includes(o.id));
                    };
                    el.appendChild(row);
                });
                L.popup({ maxWidth: 320, className: 'qgb-cl-popup' }).setLatLng(center).setContent(el).openOn(lf.map);
            },
            fitMap() {
                this.renderMap(true);
            },
            toggleArea(on = !this.areaSelect) {
                this.areaSelect = on;
                if (!lf.map) return;
                lf.map.getContainer().classList.toggle('is-area', on);
                on ? lf.map.dragging.disable() : lf.map.dragging.enable();
            },
            /** "Sahə ilə seç": drag a rectangle, every pool order inside it gets checked. */
            initAreaSelect() {
                let start = null;
                let rect = null;
                lf.map.on('mousedown', (e) => {
                    if (!this.areaSelect) return;
                    start = e.latlng;
                    rect = L.rectangle([start, start], { color: '#2563eb', weight: 1.5, dashArray: '5 4', fillOpacity: 0.08, interactive: false }).addTo(lf.map);
                });
                lf.map.on('mousemove', (e) => {
                    if (start && rect) rect.setBounds(L.latLngBounds(start, e.latlng));
                });
                lf.map.on('mouseup', (e) => {
                    if (!start) return;
                    const box = L.latLngBounds(start, e.latlng);
                    rect.remove();
                    start = null;
                    rect = null;
                    const ids = this.pool.filter((o) => o.lat != null && box.contains([o.lat, o.lng])).map((o) => o.id);
                    if (ids.length) this.checked = [...new Set([...this.checked, ...ids])];
                    this.toggleArea(false);
                });
            },

            fmt,
        };
    };
})();
