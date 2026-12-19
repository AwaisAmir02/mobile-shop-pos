<?php

use App\Actions\CreateShopWithOwner;
use App\Livewire\Concerns\PicksBusinessType;
use App\Livewire\Concerns\Toasts;
use App\Mail\ShopCreatedMail;
use App\Models\User;
use App\Services\Billing\SubscriptionPaymentService;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * A Super Admin creating a shop for a business, the same way it would sign
 * itself up (signup/form): kind of business, then one of the plans sold to
 * it, then the owner's login by email or mobile number. Billing is a
 * signup's (SubscriptionPaymentService::register): the plan's free trial,
 * automatic billing and a first invoice. No code is sent to confirm the
 * email or number, since HisabOKitab is setting it up; the owner gets the
 * login by email instead, when there is one (ShopCreatedMail).
 */
new #[Layout('layouts.app')] #[Title('Create shop')] class extends Component
{
    use PicksBusinessType, Toasts;

    public string $planId = '';
    public string $businessCategory = '';
    public string $shopName = '';
    public string $ownerName = '';
    public string $phone = '';
    public string $method = 'email';
    public string $email = '';
    public string $password = '';
    public string $password_confirmation = '';
    public bool $sendLoginDetails = true;

    public function mount(): void
    {
        $this->startFrom(null, null);
    }

    public function save(SubscriptionPaymentService $payments): void
    {
        abort_unless(auth()->user()?->is_super_admin, 403);

        $this->shopName = trim($this->shopName);
        $this->ownerName = trim($this->ownerName);
        $this->email = mb_strtolower(trim($this->email));

        $byPhone = $this->method === 'phone';

        $this->validate([
            'planId' => $this->planRules(),
            'method' => ['required', 'in:email,phone'],
            'shopName' => ['required', 'string', 'min:2', 'max:120'],
            'businessCategory' => $this->businessCategoryRules(),
            'ownerName' => ['required', 'string', 'min:2', 'max:120'],
            'phone' => ['required', 'string', 'max:20', function ($attribute, $value, $fail) use ($byPhone) {
                if (! PhoneNumber::isPakistaniMobile($value)) {
                    $fail('Enter a Pakistani mobile number, e.g. 0300 1234567.');
                } elseif ($byPhone && User::where('phone', PhoneNumber::normalize($value))->exists()) {
                    $fail('An account already uses this mobile number.');
                }
            }],
            'email' => [$byPhone ? 'nullable' : 'required', 'email:rfc,strict', 'max:255', 'unique:users,email'],
            'password' => CreateShopWithOwner::ownerRules()['password'],
        ], [
            'businessCategory.required' => $this->businessGroup === '' ? 'Choose what kind of business this is.' : 'Choose the type of business that fits best.',
            'planId.required' => 'Choose a plan.',
        ], [
            'shopName' => 'shop name',
            'businessCategory' => 'kind of business',
            'ownerName' => 'owner’s name',
            'phone' => 'mobile number',
        ]);

        $phone = PhoneNumber::normalize($this->phone);

        [$shop, $owner] = $payments->register(
            $this->planOnOfferFor((int) $this->planId, $this->businessCategory),
            ['name' => $this->shopName, 'phone' => '+'.$phone, 'email' => $this->email !== '' ? $this->email : null, 'business_category' => $this->businessCategory, 'business_addons' => $this->chosenBusinessAddons()],
            [
                'name' => $this->ownerName,
                'email' => $this->email !== '' ? $this->email : null,
                'phone' => $byPhone ? $phone : null,
                // Entered by HisabOKitab for the owner, so taken as theirs without a code.
                'phone_verified' => $byPhone,
                'password' => $this->password,
            ],
            emailVerified: true,
            admin: auth()->user(),
        );

        $this->toastSuccess($shop->name.' created. '.$this->deliverLogin($shop, $owner));
        $this->reset(['password', 'password_confirmation']);
        $this->redirectRoute('admin.shops.show', $shop, navigate: true);
    }

    /** Emails the owner their login, when asked and they have an email; says what happened, for the toast. */
    protected function deliverLogin($shop, User $owner): string
    {
        $login = $owner->phone ? PhoneNumber::display($owner->phone) : $owner->email;

        if (! $this->sendLoginDetails || blank($owner->email)) {
            return 'Give the owner their login yourself: '.$login.' and the password you set.';
        }

        try {
            // Sent now, not queued: it carries the password (ShopCreatedMail).
            Mail::to($owner->email)->send(new ShopCreatedMail($shop->fresh(), $owner, $this->password));
        } catch (\Throwable $e) {
            Log::warning('Shop created, but its login email could not be sent.', ['shop' => $shop->id, 'error' => $e->getMessage()]);

            return 'The login email could not be sent, so give the owner their login yourself: '.$login.'.';
        }

        return 'Login details emailed to '.$owner->email.'.';
    }

    public function with(): array
    {
        $plan = $this->plansOnOffer()->firstWhere('id', (int) $this->planId);
        $trialDays = (int) ($plan?->trial_days ?? 0);

        return [
            'plans' => $this->plansOnOffer(),
            'plan' => $plan,
            'pickedGroup' => $this->pickedGroup(),
            'steps' => [
                match (true) {
                    $plan === null => 'The shop starts on its plan’s free trial, with automatic billing on, as if it had signed up.',
                    $trialDays > 0 => 'The shop starts on the plan’s '.$trialDays.'-day free trial, with automatic billing on, as if it had signed up.',
                    default => 'This plan has no free trial: the shop is billed straight away and locked until the first payment is confirmed.',
                },
                'The owner gets their login by email, if you give one. With only a mobile number, pass it on yourself.',
                'Change limits, custom price or automatic billing on the shop’s page afterwards.',
            ],
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('admin.dashboard') }}" back-label="Shops">Create shop</x-ui.page-header>
    </x-slot>

    <div class="mx-auto grid max-w-6xl grid-cols-1 gap-6 lg:grid-cols-5">
        <form wire:submit="save" class="space-y-6 lg:col-span-3" novalidate data-create-shop>
            <x-ui.card title="1. Kind of business">
                <x-signup.business-picker :group="$businessGroup" :category="$businessCategory" :addons="$businessAddons" ask="What kind of business is it?" fit="Which one fits it best?" also="Does it also run…" hint="This sets the screens the shop starts with and which plans it can be on. You can change the type later on the shop’s page." />
            </x-ui.card>

            <x-ui.card title="2. Plan">
                @if ($businessGroup === '')
                    <p class="text-sm text-ink-muted" data-plans-waiting>Choose the kind of business above to see its plans.</p>
                @elseif ($plans->isEmpty())
                    <x-ui.alert variant="warning" data-no-plans>No plan is on sale to {{ $pickedGroup?->label() }} yet, so a shop can’t be created for it. <a href="{{ route('admin.plans') }}" wire:navigate class="font-semibold underline">Add or switch on a plan</a> first.</x-ui.alert>
                @else
                    <x-signup.plan-picker :plans="$plans" :selected="$planId" legend="Plans sold to this kind of business" />
                @endif
            </x-ui.card>

            <x-ui.card title="3. Shop">
                <div class="space-y-4">
                    <x-ui.field label="Shop name" name="shopName" for="shopName">
                        <x-ui.input wire:model="shopName" id="shopName" autocomplete="off" maxlength="120" required />
                    </x-ui.field>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <x-ui.field label="Owner’s name" name="ownerName" for="ownerName">
                            <x-ui.input wire:model="ownerName" id="ownerName" autocomplete="off" maxlength="120" required />
                        </x-ui.field>
                        <x-ui.field label="Mobile number" name="phone" for="phone" help="Pakistani mobile, e.g. 0300 1234567">
                            <x-ui.input wire:model="phone" id="phone" type="tel" inputmode="tel" autocomplete="off" maxlength="20" required />
                        </x-ui.field>
                    </div>
                </div>
            </x-ui.card>

            <x-ui.card title="4. Owner’s login" description="This becomes the shop’s owner account, with full access. The owner can add staff logins afterwards.">
                <div class="space-y-4">
                    <x-ui.segmented name="method" wire:model.live="method" :options="['email' => 'Email', 'phone' => 'Mobile number']" label="Logs in with" class="max-w-sm" />
                    <p class="text-xs text-ink-faint">{{ $method === 'phone' ? 'The owner logs in with the mobile number above. An email is optional, and is where the login details are sent.' : 'The owner logs in with this email, and the login details are sent to it.' }}</p>

                    <x-ui.field :label="$method === 'phone' ? 'Email (optional)' : 'Email'" name="email" for="email">
                        <x-ui.input wire:model="email" id="email" type="email" autocomplete="off" maxlength="255" />
                    </x-ui.field>

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <x-ui.field label="Password" name="password" for="password" help="At least 8 characters">
                            <x-ui.password-input wire:model="password" id="password" autocomplete="new-password" required />
                        </x-ui.field>
                        <x-ui.field label="Confirm password" name="password_confirmation" for="password_confirmation">
                            <x-ui.password-input wire:model="password_confirmation" id="password_confirmation" autocomplete="new-password" required />
                        </x-ui.field>
                    </div>

                    <x-ui.checkbox wire:model="sendLoginDetails" label="Email the login details to the owner (needs an email)" data-send-login />
                </div>
            </x-ui.card>

            <div class="flex justify-end gap-3">
                <x-ui.button href="{{ route('admin.dashboard') }}" wire:navigate type="button" variant="secondary">Cancel</x-ui.button>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save" :disabled="$businessGroup !== '' && $plans->isEmpty()">Create shop</x-ui.button>
            </div>
        </form>

        <x-signup.plan-summary :plan="$plan" :group="$pickedGroup" title="Plan" :steps="$steps" />
    </div>
</div>
