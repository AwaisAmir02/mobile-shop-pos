<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="robots" content="noindex, nofollow">
        <title>{{ isset($title) ? $title.' — '.config('app.name') : config('app.name') }}</title>
        <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet" />
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        {{-- The rider's phone loses its connection in lifts and side streets. One step is held on the page and sent again
             until the server answers; every rider.* endpoint is safe to receive twice (App\Http\Controllers\RiderController). --}}
        <script>
            window.riderStep = (url) => ({
                busy: false,
                waiting: false,
                error: '',
                photo: null,
                preview: null,
                // A phone photo is 3 to 8 MB: shrunk here, so it goes through on mobile data.
                async pick(event) {
                    const file = event.target.files[0];
                    if (! file) return;
                    this.photo = await window.riderShrink(file);
                    if (this.preview) URL.revokeObjectURL(this.preview);
                    this.preview = URL.createObjectURL(this.photo);
                },
                async send(fields = {}) {
                    if (this.busy) return;
                    this.busy = true;
                    this.error = '';
                    const body = new FormData();
                    for (const [key, value] of Object.entries(fields)) {
                        (Array.isArray(value) ? value : [value]).forEach((v) => body.append(Array.isArray(value) ? key + '[]' : key, v ?? ''));
                    }
                    if (this.photo) body.append('photo', this.photo, 'photo.jpg');
                    window.riderSending = true;
                    for (;;) {
                        let response;
                        try {
                            response = await fetch(url, { method: 'POST', body, headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content } });
                            if (response.status === 429 || response.status >= 500) throw new Error('retry');
                        } catch (e) {
                            this.waiting = true;
                            await window.riderBackOnline();
                            continue;
                        }
                        this.waiting = false;
                        window.riderSending = false;
                        const reply = await response.json().catch(() => ({}));
                        if (response.ok) {
                            Alpine.store('toasts').push({ message: reply.message, type: 'success' });
                            await this.$wire.$refresh();
                        } else if (response.status === 401 || response.status === 419) {
                            this.error = 'You were signed out. Sign in again, then repeat this step.';
                        } else {
                            this.error = reply.message || 'This couldn\'t be saved. Call the office.';
                        }
                        break;
                    }
                    this.busy = false;
                },
            });
            window.riderBackOnline = () => new Promise((resolve) => {
                const done = () => { clearTimeout(timer); window.removeEventListener('online', done); resolve(); };
                const timer = setTimeout(done, 5000);
                window.addEventListener('online', done);
            });
            window.riderShrink = async (file) => {
                try {
                    const image = await createImageBitmap(file);
                    const scale = Math.min(1, 1280 / Math.max(image.width, image.height));
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.round(image.width * scale);
                    canvas.height = Math.round(image.height * scale);
                    canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
                    return await new Promise((resolve) => canvas.toBlob((blob) => resolve(blob || file), 'image/jpeg', 0.75));
                } catch (e) {
                    return file;
                }
            };
            window.addEventListener('beforeunload', (event) => { if (window.riderSending) event.preventDefault(); });
        </script>
    </head>
    <body data-app class="bg-page font-sans text-ink antialiased">
        {{ $slot }}
        <x-ui.toast-container />
    </body>
</html>
