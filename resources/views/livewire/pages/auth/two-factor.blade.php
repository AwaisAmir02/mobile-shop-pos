<?php

use App\Livewire\Actions\Logout;
use App\Services\Marketing\QrCodeService;
use App\Support\Totp;
use App\Support\TwoFactor;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * The second sign-in step for users who can open sensitive records
 * (TwoFactor::requiredFor): set up an authenticator app the first time, then
 * a code from it at each sign-in. Recovery codes are shown once, at setup.
 */
new #[Layout('layouts.guest')] class extends Component
{
    public string $code = '';

    public ?string $secret = null;

    /** @var list<string> */
    public array $recoveryCodes = [];

    public function mount(): void
    {
        $user = Auth::user();

        if (! TwoFactor::requiredFor($user) || TwoFactor::passed($user)) {
            $this->redirectRoute('dashboard', navigate: true);

            return;
        }

        if (! TwoFactor::isEnabled($user)) {
            $this->secret = TwoFactor::begin($user);
        }
    }

    public function confirm(): void
    {
        $this->validate(['code' => ['required', 'string', 'max:20']]);
        $user = Auth::user();

        if (TwoFactor::isEnabled($user)) {
            if (! TwoFactor::verify($user, $this->code)) {
                $this->addError('code', 'That code isn\'t right. Use the newest one in your app, or a recovery code.');

                return;
            }

            TwoFactor::markPassed($user);
            $this->redirectIntended(route('dashboard', absolute: false), navigate: true);

            return;
        }

        $codes = TwoFactor::confirm($user, $this->code);

        if ($codes === null) {
            $this->addError('code', 'That code isn\'t right. Check the time on your phone is set automatically, then try the newest code.');

            return;
        }

        TwoFactor::markPassed($user);
        $this->recoveryCodes = $codes;
        $this->secret = null;
        $this->code = '';
    }

    public function continue(): void
    {
        $this->redirectIntended(route('dashboard', absolute: false), navigate: true);
    }

    public function logout(Logout $logout): void
    {
        $logout();
        $this->redirect('/', navigate: true);
    }

    public function with(): array
    {
        $user = Auth::user();

        return [
            'qr' => $this->secret ? app(QrCodeService::class)->dataUri(Totp::uri($this->secret, (string) ($user->email ?? $user->phone), config('app.name')), 6) : null,
            'setup' => $this->secret !== null,
        ];
    }
}; ?>

<div data-two-factor>
    <div class="mb-6 text-center">
        <h1 class="text-2xl font-extrabold tracking-tight text-ink">{{ $recoveryCodes ? 'Keep these recovery codes' : ($setup ? 'Set up two-step sign-in' : 'Two-step sign-in') }}</h1>
        <p class="mt-1 text-sm text-ink-faint">You can open patient records, so signing in takes a code from your phone too.</p>
    </div>

    @if ($recoveryCodes)
        <p class="text-sm text-ink-muted">If you lose your phone, each of these opens your account once. Write them down and keep them somewhere safe. They won't be shown again.</p>
        <ul class="mt-4 grid grid-cols-2 gap-2 font-mono text-sm text-ink" data-recovery-codes>
            @foreach ($recoveryCodes as $recovery)
                <li class="rounded-lg border border-line bg-surface px-3 py-2 text-center">{{ $recovery }}</li>
            @endforeach
        </ul>
        <div class="mt-6 flex justify-end">
            <x-ui.button wire:click="continue">I've saved them, continue</x-ui.button>
        </div>
    @else
        @if ($setup)
            <ol class="list-decimal space-y-1 ps-5 text-sm text-ink-muted">
                <li>Install an authenticator app on your phone, such as Google Authenticator or Microsoft Authenticator.</li>
                <li>In the app, add an account and scan this code.</li>
                <li>Type the six-digit code the app shows.</li>
            </ol>
            <div class="mt-4 flex flex-col items-center gap-2">
                <img src="{{ $qr }}" alt="QR code for your authenticator app" class="h-44 w-44 rounded-lg border border-line bg-white p-2" data-two-factor-qr>
                <p class="text-xs text-ink-faint">Can't scan it? Enter this key: <span class="select-all font-mono text-ink">{{ trim(chunk_split($secret, 4, ' ')) }}</span></p>
            </div>
        @endif

        <form wire:submit="confirm" class="mt-5 space-y-4">
            <x-ui.field :label="$setup ? 'Code from the app' : 'Code from your authenticator app, or a recovery code'" name="code" for="code">
                <x-ui.input wire:model="code" id="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus />
            </x-ui.field>
            <div class="flex items-center justify-between gap-4">
                <button type="button" wire:click="logout" class="text-sm font-medium text-link hover:underline">Sign out</button>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="confirm">{{ $setup ? 'Turn on' : 'Continue' }}</x-ui.button>
            </div>
        </form>

        @unless ($setup)
            <p class="mt-6 border-t border-line pt-4 text-xs text-ink-faint">Lost your phone and your recovery codes? Ask the business owner to reset two-step sign-in for you from Team.</p>
        @endunless
    @endif
</div>
