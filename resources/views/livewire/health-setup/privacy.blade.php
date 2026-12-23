<?php

use App\Actions\HealthSetup;
use App\Enums\BusinessCategory;
use App\Enums\ShopScreen;
use App\Livewire\Concerns\Toasts;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\TwoFactor;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * Health Setup › Privacy & alerts (owner only): whether the owner sees
 * clinical records (on for a clinic, off for a hospital until switched),
 * patient WhatsApp alerts, each clinical user's two-step sign-in (with a
 * reset for a lost phone), and the log of these changes.
 */
new class extends Component
{
    use Toasts;

    public function mount(): void
    {
        abort_unless(Auth::user()->is_owner, 403);
    }

    public function setOwnerAccess(bool $on): void
    {
        HealthSetup::setOwnerClinicalAccess(Auth::user()->shop, $on, Auth::user());
        $this->toastSuccess($on ? 'You can now open clinical records.' : 'Clinical records are now for clinical staff only.');
        $this->redirectRoute('health-setup.index', ['tab' => 'privacy'], navigate: true);
    }

    public function setAlerts(bool $on): void
    {
        Auth::user()->shop->update(['health_alerts_enabled' => $on]);
        $this->toastSuccess($on ? 'Patient reminders are on.' : 'Patient reminders are off.');
    }

    public function resetTwoFactor(int $userId): void
    {
        $user = User::query()->where('shop_id', Auth::user()->shop_id)->findOrFail($userId);
        TwoFactor::reset($user);
        AuditTrail::recordSetting(Auth::user()->shop, 'Two-step sign-in reset for '.$user->name, Auth::user());
        $this->toastSuccess($user->name.' sets up their authenticator again at their next sign-in.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;

        return [
            'shop' => $shop,
            'ownerSees' => $shop->ownerSeesClinical(),
            'isHospital' => $shop->business_category === BusinessCategory::Hospital,
            'clinicalUsers' => User::query()->where('shop_id', $shop->id)->orderBy('name')->get()->filter(fn (User $u) => $u->hasAccessTo(ShopScreen::HealthClinical)),
            'changes' => AuditTrail::settings($shop)->limit(30)->get(),
        ];
    }
}; ?>

<div class="space-y-6">
    <x-ui.card class="p-5" data-owner-access>
        <h3 class="mb-2 font-semibold text-ink">Your access to clinical records</h3>
        <p class="text-sm text-ink-muted">
            {{ $ownerSees ? 'You can open visit notes, diagnoses, prescriptions and results.' : 'You see patients, tokens and bills, but not visit notes, diagnoses, prescriptions or results.' }}
            {{ $isHospital ? 'A hospital starts with this off: records are for the doctors and nurses treating the patient.' : 'A clinic starts with this on: the owner is usually the doctor.' }}
            Every change is logged below, and opening a record with it on is logged on the patient.
        </p>
        <div class="mt-3">
            @if ($ownerSees)
                <x-ui.button variant="secondary" wire:click="setOwnerAccess(false)">Turn off my access</x-ui.button>
            @else
                <x-ui.button variant="secondary" wire:click="setOwnerAccess(true)" wire:confirm="See every patient's clinical records? This is logged, and you'll set up two-step sign-in.">Let me see clinical records</x-ui.button>
            @endif
        </div>
    </x-ui.card>

    <x-ui.card class="p-5">
        <h3 class="mb-2 font-semibold text-ink">Patient reminders on WhatsApp</h3>
        <p class="text-sm text-ink-muted">Appointment reminders and "your record is ready" messages to the patient's own phone. They name the clinic and the time only: never a diagnosis, a medicine, a test or a result. There are no marketing messages to patients.</p>
        <label class="mt-3 flex items-center gap-2 text-sm"><input type="checkbox" @checked($shop->health_alerts_enabled) wire:click="setAlerts({{ $shop->health_alerts_enabled ? 'false' : 'true' }})" class="rounded border-line-strong"> Send them</label>
    </x-ui.card>

    <x-ui.card class="p-5" data-two-factor-users>
        <h3 class="mb-2 font-semibold text-ink">Two-step sign-in</h3>
        <p class="mb-3 text-sm text-ink-muted">Everyone who can open clinical records signs in with a code from an authenticator app too, and is signed out after 15 minutes without use.</p>
        @foreach ($clinicalUsers as $u)
            <div class="flex items-center justify-between border-b border-line py-2 text-sm last:border-0" wire:key="u-{{ $u->id }}">
                <span>{{ $u->name }} <span class="text-ink-faint">{{ TwoFactor::isEnabled($u) ? '· set up' : '· not set up yet' }}</span></span>
                @if (TwoFactor::isEnabled($u) && $u->id !== auth()->id())
                    <x-ui.button size="sm" variant="ghost" wire:click="resetTwoFactor({{ $u->id }})" wire:confirm="Reset {{ $u->name }}'s two-step sign-in? Only for a lost or changed phone.">Reset</x-ui.button>
                @endif
            </div>
        @endforeach
    </x-ui.card>

    @if ($changes->isNotEmpty())
        <x-ui.card class="p-5">
            <h3 class="mb-2 font-semibold text-ink">Changes to access</h3>
            @foreach ($changes as $line)
                <p class="text-sm" wire:key="ch-{{ $line->id }}">{{ $line->created_at->timezone('Asia/Karachi')->format('d M Y g:i A') }} · {{ $line->actor }} · {{ $line->detail }}</p>
            @endforeach
        </x-ui.card>
    @endif
</div>
