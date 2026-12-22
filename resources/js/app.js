import './bootstrap';

document.addEventListener('alpine:init', () => {
    Alpine.store('toasts', {
        items: [],

        push(toast) {
            const id = `${Date.now()}-${Math.random()}`;

            this.items.push({
                id,
                type: toast.type ?? 'success',
                message: toast.message ?? '',
            });

            setTimeout(() => this.remove(id), 4000);
        },

        remove(id) {
            this.items = this.items.filter((item) => item.id !== id);
        },
    });

    // The styled confirmation that replaces wire:confirm (x-ui.confirm-dialog,
    // App\Support\ConfirmAction). ask() resolves true or false.
    Alpine.store('confirm', {
        open: false,
        title: '',
        message: '',
        confirmLabel: 'Confirm',
        danger: false,
        resolver: null,

        ask({ title = 'Are you sure?', message = '', confirmLabel = 'Confirm', danger = false } = {}) {
            // A second ask while one is open answers the first with "no".
            this.settle(false);
            Object.assign(this, { title, message, confirmLabel, danger, open: true });

            return new Promise((resolve) => {
                this.resolver = resolve;
            });
        },

        settle(answer) {
            const resolve = this.resolver;
            this.resolver = null;
            this.open = false;
            if (resolve) resolve(answer);
        },
    });

    // Quick date ranges over a screen's existing from/to properties
    // (x-ui.date-range). Dates are the browser's local calendar day, the same
    // day the date boxes show.
    Alpine.data('dateRange', (fromProperty, toProperty) => ({
        ymd(date) {
            const pad = (n) => String(n).padStart(2, '0');
            return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
        },

        ranges() {
            const today = new Date();
            const day = (offset) => new Date(today.getFullYear(), today.getMonth(), today.getDate() + offset);

            return {
                today: [this.ymd(today), this.ymd(today)],
                yesterday: [this.ymd(day(-1)), this.ymd(day(-1))],
                week: [this.ymd(day(-6)), this.ymd(today)],
                month: [this.ymd(new Date(today.getFullYear(), today.getMonth(), 1)), this.ymd(today)],
                lastMonth: [
                    this.ymd(new Date(today.getFullYear(), today.getMonth() - 1, 1)),
                    this.ymd(new Date(today.getFullYear(), today.getMonth(), 0)),
                ],
            };
        },

        get preset() {
            const from = this.$wire[fromProperty] || '';
            const to = this.$wire[toProperty] || '';
            if (! from && ! to) return 'all';
            const match = Object.entries(this.ranges()).find(([, [a, b]]) => a === from && b === to);

            return match ? match[0] : 'custom';
        },

        choose(key) {
            if (key === 'custom') return;
            const [from, to] = key === 'all' ? ['', ''] : this.ranges()[key];
            this.$wire.$set(fromProperty, from, false);
            this.$wire.$set(toProperty, to);
        },
    }));

    // A signature drawn with a finger (x-ui.signature-pad). value is a PNG
    // data URL, or '' while nothing is drawn; with a property name it is also
    // kept on the Livewire component. A 'signed' event carries it to a parent.
    Alpine.data('signaturePad', (property = null) => ({
        value: '',
        drawing: false,

        // Sized on the first stroke: the pad may start hidden (a modal, a closed form) with no width yet.
        fit() {
            const canvas = this.$refs.canvas;
            const ratio = window.devicePixelRatio || 1;
            if (canvas.width === Math.round(canvas.offsetWidth * ratio)) return;
            canvas.width = Math.round(canvas.offsetWidth * ratio);
            canvas.height = Math.round(canvas.offsetHeight * ratio);
            const pen = canvas.getContext('2d');
            pen.scale(ratio, ratio);
            pen.lineWidth = 2.5;
            pen.lineCap = 'round';
            pen.lineJoin = 'round';
            pen.strokeStyle = '#111827';
        },

        point(event) {
            const box = this.$refs.canvas.getBoundingClientRect();
            return [event.clientX - box.left, event.clientY - box.top];
        },

        start(event) {
            if (this.value === '') this.fit();
            this.drawing = true;
            this.$refs.canvas.setPointerCapture(event.pointerId);
            const pen = this.$refs.canvas.getContext('2d');
            pen.beginPath();
            pen.moveTo(...this.point(event));
        },

        move(event) {
            if (! this.drawing) return;
            const pen = this.$refs.canvas.getContext('2d');
            pen.lineTo(...this.point(event));
            pen.stroke();
        },

        end() {
            if (! this.drawing) return;
            this.drawing = false;
            this.keep(this.$refs.canvas.toDataURL('image/png'));
        },

        clear() {
            const canvas = this.$refs.canvas;
            canvas.getContext('2d').clearRect(0, 0, canvas.width, canvas.height);
            this.keep('');
        },

        keep(value) {
            this.value = value;
            this.$dispatch('signed', value);
            if (property) this.$wire.$set(property, value, false);
        },
    }));
});

document.addEventListener('livewire:init', () => {
    Livewire.on('toast', (payload) => {
        Alpine.store('toasts').push(Array.isArray(payload) ? payload[0] : payload);
    });
});
