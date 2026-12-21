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
            showMap: true,
            map: null,
            mapLayer: null,
            dragIds: [],
            dragOver: null,

            init() {
                (boot.defaults.vehicle_ids || []).forEach((id) => this.drivers[id] = boot.defaults.driver_id || this.defaultDriver(id));
                this.active = this.selectedVehicles[0] ?? null;
                this.load();
                this.$nextTick(() => this.initMap());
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
                return this.boot.drivers.find((d) => d.default_vehicle_id === vehicleId)?.id ?? null;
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
            initMap() {
                if (!window.L || !this.$refs.map) return;
                this.map = L.map(this.$refs.map, { preferCanvas: true }).setView(this.boot.warehouse ? [this.boot.warehouse[0], this.boot.warehouse[1]] : [40.4093, 49.8671], 10);
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(this.map);
                this.mapLayer = L.layerGroup().addTo(this.map);
                setTimeout(() => this.map.invalidateSize(), 250);
                this.renderMap(true);
            },
            toggleMap() {
                this.showMap = !this.showMap;
                if (this.showMap) this.$nextTick(() => this.map && this.map.invalidateSize());
            },
            renderMap(fit = false) {
                if (!this.map) return;
                this.mapLayer.clearLayers();
                const pts = [];
                if (this.boot.warehouse) {
                    L.marker([this.boot.warehouse[0], this.boot.warehouse[1]], {
                        icon: L.divIcon({ className: '', html: '<div style="background:#0f172a;color:#fff;border-radius:6px;padding:3px 6px;font:700 11px/1 system-ui">⌂</div>', iconSize: [22, 20], iconAnchor: [11, 10] }),
                    }).bindTooltip(esc(this.boot.warehouse[2])).addTo(this.mapLayer);
                }
                this.orders.forEach((o) => {
                    if (o.lat == null) return;
                    const vid = this.assigned[o.id];
                    const isAssigned = vid !== undefined;
                    const isChecked = this.checked.includes(o.id);
                    const m = L.circleMarker([o.lat, o.lng], {
                        radius: isChecked ? 9 : 7,
                        color: isChecked ? '#0f172a' : '#fff',
                        weight: isChecked ? 3 : 1.5,
                        fillColor: isAssigned ? (vid === NO_VEHICLE ? '#0f172a' : this.color(vid)) : '#94a3b8',
                        fillOpacity: isAssigned ? 0.95 : 0.75,
                        dashArray: o.type === 'return' ? '3' : null,
                    }).bindTooltip(`${esc(o.number)} · ${esc(o.customer)}<br>${fmt(o.kg, 1)} kq${isAssigned && vid !== NO_VEHICLE ? '<br>→ ' + esc(this.vehicle(vid)?.plate) : ''}`);
                    m.on('click', () => isAssigned ? this.unassign(o.id) : this.toggleCheck(o.id));
                    m.addTo(this.mapLayer);
                    pts.push([o.lat, o.lng]);
                });
                if (fit && pts.length) {
                    this.map.fitBounds(L.latLngBounds(pts).pad(0.1), { maxZoom: 14 });
                }
            },

            fmt,
        };
    };
})();
