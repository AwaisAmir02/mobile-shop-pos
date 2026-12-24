<?php

use App\Actions\FiscalReporting;
use App\Actions\TaxAuthorityConnections;
use App\Enums\FbrActivity;
use App\Enums\FbrSector;
use App\Enums\FiscalEnvironment;
use App\Enums\FiscalStatus;
use App\Enums\KpRestaurantType;
use App\Enums\TaxAuthority;
use App\Fiscal\TaxRules;
use App\Livewire\Concerns\Toasts;
use App\Models\FiscalSubmission;
use App\Models\TaxAuthorityConnection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * Settings › Integrations › Tax authorities: the shop connects its own
 * FBR, PRA, SRB or KPRA credentials (App\Actions\TaxAuthorityConnections),
 * sees where its bills go and what was sent (App\Actions\FiscalReporting),
 * and can copy the suggested rates into its sales tax settings.
 * Secret fields are never sent back to the page.
 */
new class extends Component
{
    use Toasts;

    public ?string $editing = null;

    /** @var array<string, string> */
    public array $fields = [];

    public string $environment = 'sandbox';

    public string $activity = '';

    public string $sector = '';

    public string $restaurantType = '';

    public string $reportTo = '';

    public function boot(): void
    {
        abort_unless(Auth::user()->is_owner && Auth::user()->shop !== null && ! Auth::user()->shop->isEducation(), 403);
    }

    public function mount(): void
    {
        $this->reportTo = (string) Auth::user()->shop->fiscal_authority?->value;
        $this->restaurantType = (string) ($this->connection(TaxAuthority::Kpra)?->setting('restaurant_type') ?? KpRestaurantType::NonCorporate->value);
    }

    protected function connection(TaxAuthority $authority): ?TaxAuthorityConnection
    {
        return TaxAuthorityConnection::where('authority', $authority->value)->first();
    }

    protected function authority(string $value): TaxAuthority
    {
        $authority = TaxAuthority::tryFrom($value);
        abort_unless($authority !== null && in_array($authority, TaxRules::connectable(), true), 404);

        return $authority;
    }

    public function edit(string $value): void
    {
        $authority = $this->authority($value);
        $connection = $this->connection($authority);
        $shop = Auth::user()->shop;

        $this->editing = $authority->value;
        $this->fields = collect(TaxRules::provider($authority)->credentialFields())
            ->mapWithKeys(fn ($field) => [$field['key'] => $field['secret'] ? '' : (string) ($connection?->credential($field['key']) ?? '')])
            ->all();
        $this->environment = $connection?->environment()->value ?? FiscalEnvironment::Sandbox->value;
        $this->activity = (string) ($connection?->setting('activity') ?? TaxRules::defaultActivity($shop)->value);
        $this->sector = (string) ($connection?->setting('sector') ?? FbrSector::AllOther->value);
        $this->resetErrorBag();
    }

    public function cancelEdit(): void
    {
        $this->reset(['editing', 'fields']);
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $authority = $this->authority((string) $this->editing);

        TaxAuthorityConnections::save(Auth::user()->shop, $authority, $this->fields, [
            'environment' => $this->environment,
            'activity' => $this->activity,
            'sector' => $this->sector,
            'restaurant_type' => $this->restaurantType,
        ], Auth::id());

        $this->cancelEdit();
        $this->toastSuccess($authority->label().' saved. Your next bill with sales tax is sent to it.');
    }

    public function disconnect(string $value): void
    {
        $authority = $this->authority($value);
        TaxAuthorityConnections::disconnect($this->connection($authority) ?? abort(404));
        $this->toastSuccess($authority->label().' disconnected. Bills already reported keep their numbers.');
    }

    public function saveReportTo(): void
    {
        TaxAuthorityConnections::choose(Auth::user()->shop, $this->reportTo);
        $this->reportTo = (string) Auth::user()->shop->fresh()->fiscal_authority?->value;
        $this->toastSuccess('Saved.');
    }

    public function updatedRestaurantType(): void
    {
        $connection = $this->connection(TaxAuthority::Kpra);

        if ($connection && KpRestaurantType::tryFrom($this->restaurantType)) {
            $connection->update(['settings' => ['restaurant_type' => $this->restaurantType] + ($connection->settings ?? [])]);
        }
    }

    public function useRates(string $value): void
    {
        $authority = $this->authority($value);
        $rates = TaxAuthorityConnections::applyRates(Auth::user()->shop, $authority, KpRestaurantType::tryFrom($this->restaurantType));
        $this->toastSuccess('Sales tax set to '.$rates['rate'].'% ('.$rates['card_rate'].'% by card). Change it any time.');
    }

    public function checkFbr(): void
    {
        $result = TaxAuthorityConnections::checkFbr($this->connection(TaxAuthority::Fbr) ?? abort(404));

        $result->accepted
            ? $this->toastSuccess('FBR checked your latest bill and accepted it. Nothing was recorded.')
            : $this->toastError($result->error ?? 'FBR didn\'t accept it.');
    }

    public function resend(int $id): void
    {
        $submission = FiscalReporting::resend(FiscalSubmission::findOrFail($id));

        $submission->status === FiscalStatus::Accepted
            ? $this->toastSuccess('Sent. '.$submission->authority->label().' number '.$submission->fiscal_number.'.')
            : $this->toastError($submission->error ?? 'Not sent yet.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $connections = TaxAuthorityConnection::all()->keyBy(fn ($c) => $c->authority->value);
        $kpType = KpRestaurantType::tryFrom($this->restaurantType);

        return [
            'shop' => $shop,
            'authorities' => TaxRules::connectable(),
            'connections' => $connections,
            'suggested' => TaxRules::suggestedAuthority($shop),
            'reportsTo' => TaxRules::reportsTo($shop),
            'rates' => collect(TaxRules::connectable())->mapWithKeys(fn ($a) => [$a->value => TaxRules::suggestedRates($shop, $a, $kpType)])->all(),
            'scenarios' => TaxRules::fbrScenarios(
                FbrActivity::tryFrom((string) ($this->editing === 'fbr' ? $this->activity : $connections->get('fbr')?->setting('activity'))) ?? TaxRules::defaultActivity($shop),
                FbrSector::tryFrom((string) ($this->editing === 'fbr' ? $this->sector : $connections->get('fbr')?->setting('sector'))) ?? FbrSector::AllOther,
            ),
            'submissions' => FiscalSubmission::with('sale:id,shop_id,created_at')->latest('id')->limit(15)->get(),
        ];
    }
}; ?>

<div class="space-y-4" data-tax-authorities>
    <x-ui.card title="Tax authorities" description="Send each bill with sales tax to FBR or your province's tax authority as you make it, and print their invoice number and QR code on it. You register with the authority yourself; we only send your bills with the credentials it gives you.">
        <div class="space-y-4">
            @if (blank($shop->ntn) || $shop->province === null)
                <x-ui.alert variant="warning" data-tax-missing>
                    Add your NTN and province in
                    @if ($shop->isFood())
                        Food Setup &rsaquo; Bills.
                    @else
                        <a href="{{ route('settings.index', ['tab' => 'sales-tax']) }}" wire:navigate class="text-link hover:underline">Settings &rsaquo; Sales tax</a>.
                    @endif
                    Every authority needs them on each bill.
                </x-ui.alert>
            @endif

            @if (! $shop->sales_tax_enabled)
                <x-ui.alert variant="info" data-tax-off>Sales tax is off, so no bill is sent. Bills are sent only when they carry sales tax.</x-ui.alert>
            @endif

            <form wire:submit="saveReportTo" class="flex flex-wrap items-start gap-3" data-report-to>
                <x-ui.field label="Your bills go to" name="reportTo" for="reportTo" class="min-w-64"
                    :help="$suggested ? 'Suggested for your business and province: '.$suggested->label().'.' : 'Set your province in your sales tax settings for a suggestion.'">
                    <div wire:key="sel-report-to-{{ $reportTo }}">
                        <x-ui.select wire:model="reportTo" id="reportTo">
                            <option value="">{{ $suggested ? $suggested->label().' (suggested)' : 'Not set' }}</option>
                            @foreach ($authorities as $authority)
                                @if ($authority !== $suggested)
                                    <option value="{{ $authority->value }}">{{ $authority->label() }}</option>
                                @endif
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <div class="sm:pt-7"><x-ui.button type="submit" variant="secondary">Save</x-ui.button></div>
            </form>
            @if ($reportsTo === TaxAuthority::Bra || ($reportsTo === null && $shop->province !== null))
                <p class="text-sm text-ink-faint">There is no connection for your province's authority yet, so nothing is sent.</p>
            @endif
        </div>
    </x-ui.card>

    @foreach ($authorities as $authority)
        @include('livewire.settings.partials.tax-authority-card', ['connection' => $connections->get($authority->value), 'rate' => $rates[$authority->value] ?? null])
    @endforeach

    @include('livewire.settings.partials.fiscal-submissions')
</div>
