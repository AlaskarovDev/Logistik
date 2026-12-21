/*
 * Date range picker (Alpine): one field, quick presets and a two-month calendar.
 * Usage: x-data="qslDateRange({ from: () => f.date_from, to: () => f.date_to, set: (a, b) => { ... } })"
 * Dates go in and out as local YYYY-MM-DD strings ('' = no bound).
 */
(function () {
    const MONTHS = ['Yanvar', 'Fevral', 'Mart', 'Aprel', 'May', 'İyun', 'İyul', 'Avqust', 'Sentyabr', 'Oktyabr', 'Noyabr', 'Dekabr'];
    const SHORT = ['yan', 'fev', 'mar', 'apr', 'may', 'iyn', 'iyl', 'avq', 'sen', 'okt', 'noy', 'dek'];
    const WEEKDAYS = ['Be', 'Ça', 'Ç', 'Ca', 'C', 'Ş', 'B'];

    const pad = (n) => String(n).padStart(2, '0');
    const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    const parse = (s) => {
        const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || '');
        return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
    };
    const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
    const monday = (d) => addDays(d, -((d.getDay() + 6) % 7));

    function presets() {
        const t = new Date();
        const today = new Date(t.getFullYear(), t.getMonth(), t.getDate());
        const mon = monday(today);
        const first = new Date(today.getFullYear(), today.getMonth(), 1);
        return [
            { key: 'today', label: 'Bu gün', range: [today, today] },
            { key: 'tomorrow', label: 'Sabah', range: [addDays(today, 1), addDays(today, 1)] },
            { key: 'yesterday', label: 'Dünən', range: [addDays(today, -1), addDays(today, -1)] },
            { key: 'week', label: 'Bu həftə', range: [mon, addDays(mon, 6)] },
            { key: 'lastweek', label: 'Keçən həftə', range: [addDays(mon, -7), addDays(mon, -1)] },
            { key: 'last7', label: 'Son 7 gün', range: [addDays(today, -6), today] },
            { key: 'last30', label: 'Son 30 gün', range: [addDays(today, -29), today] },
            { key: 'month', label: 'Bu ay', range: [first, new Date(today.getFullYear(), today.getMonth() + 1, 0)] },
            { key: 'lastmonth', label: 'Keçən ay', range: [new Date(today.getFullYear(), today.getMonth() - 1, 1), addDays(first, -1)] },
        ].map((p) => ({ ...p, from: iso(p.range[0]), to: iso(p.range[1]) }));
    }

    function label(from, to) {
        const a = parse(from);
        const b = parse(to);
        const day = (d, withYear) => `${d.getDate()} ${SHORT[d.getMonth()]}${withYear ? ' ' + d.getFullYear() : ''}`;
        if (a && b) {
            if (from === to) return day(a, true);
            if (a.getFullYear() === b.getFullYear()) {
                return a.getMonth() === b.getMonth()
                    ? `${a.getDate()} – ${day(b, true)}`
                    : `${day(a, false)} – ${day(b, true)}`;
            }
            return `${day(a, true)} – ${day(b, true)}`;
        }
        if (a) return `${day(a, true)} – …`;
        if (b) return `… – ${day(b, true)}`;
        return '';
    }

    window.qslDateRange = function (opts) {
        return {
            open: false,
            from: '',
            to: '',
            hover: '',
            view: null, // first day of the left month
            today: iso(new Date()),
            weekdays: WEEKDAYS,
            presets: presets(),

            init() {
                this.sync();
            },
            sync() {
                this.from = opts.from() || '';
                this.to = opts.to() || '';
                const base = parse(this.from) || parse(this.to) || new Date();
                this.view = new Date(base.getFullYear(), base.getMonth(), 1);
            },
            get text() {
                return label(opts.from() || '', opts.to() || '');
            },
            get pickingEnd() {
                return this.from !== '' && this.to === '';
            },
            get draftText() {
                return label(this.from, this.to) || 'Başlanğıc tarixi seçin';
            },
            get activePreset() {
                const p = this.presets.find((x) => x.from === this.from && x.to === this.to);
                return p ? p.key : '';
            },
            toggle() {
                if (this.open) return this.close();
                this.presets = presets();
                this.today = iso(new Date());
                this.sync();
                this.open = true;
            },
            close() {
                this.open = false;
                this.hover = '';
            },
            shift(months) {
                this.view = new Date(this.view.getFullYear(), this.view.getMonth() + months, 1);
            },
            months() {
                return [0, 1].map((k) => {
                    const first = new Date(this.view.getFullYear(), this.view.getMonth() + k, 1);
                    const lead = (first.getDay() + 6) % 7;
                    const days = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
                    const cells = [];
                    for (let i = 0; i < lead; i++) cells.push(null);
                    for (let d = 1; d <= days; d++) cells.push(iso(new Date(first.getFullYear(), first.getMonth(), d)));
                    return { key: iso(first), title: `${MONTHS[first.getMonth()]} ${first.getFullYear()}`, cells };
                });
            },
            dayNum(s) {
                return +s.slice(8);
            },
            /** Visual state of a day: the end of an open range follows the mouse. */
            cls(s) {
                let a = this.from;
                let b = this.to || (this.pickingEnd ? this.hover : '');
                if (a && b && b < a) [a, b] = [b, a];
                return {
                    'is-today': s === this.today,
                    'is-start': s === a,
                    'is-end': s === (b || a),
                    'is-in': a && b && s > a && s < b,
                    'is-preview': this.pickingEnd && !!this.hover,
                };
            },
            pick(s) {
                if (!this.pickingEnd) {
                    this.from = s;
                    this.to = '';
                    return;
                }
                if (s < this.from) {
                    this.to = this.from;
                    this.from = s;
                } else {
                    this.to = s;
                }
                this.apply();
            },
            usePreset(p) {
                this.from = p.from;
                this.to = p.to;
                this.apply();
            },
            apply() {
                // A single picked day is a one-day range.
                if (this.from && !this.to) this.to = this.from;
                opts.set(this.from, this.to);
                this.close();
            },
            clear() {
                this.from = '';
                this.to = '';
                opts.set('', '');
                this.close();
            },
        };
    };
})();
