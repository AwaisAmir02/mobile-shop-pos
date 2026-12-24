<?php

namespace App\Actions;

use App\Enums\ConnectionStatus;
use App\Enums\FbrActivity;
use App\Enums\FbrSector;
use App\Enums\FiscalEnvironment;
use App\Enums\KpRestaurantType;
use App\Enums\TaxAuthority;
use App\Fiscal\FiscalBill;
use App\Fiscal\FiscalException;
use App\Fiscal\FiscalResult;
use App\Fiscal\Providers\FbrDigitalInvoicing;
use App\Fiscal\TaxRules;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\TaxAuthorityConnection;
use Illuminate\Validation\ValidationException;

/**
 * Settings > Integrations > Tax authorities: a shop saves the credentials
 * an authority (or, for FBR, its licensed integrator) gave it, chooses
 * sandbox or production, copies the suggested rates into its own sales
 * tax settings, and can choose which authority its bills go to.
 *
 * Credentials are the shop's own, kept encrypted on its own connection.
 * A secret left blank keeps the one saved. None of the authorities offers
 * a way to check credentials without a bill, so a connection is confirmed
 * by its first accepted bill (or, for FBR, by "Check with FBR").
 */
class TaxAuthorityConnections
{
    /**
     * @param  array<string, mixed>  $fields  the provider's credential fields
     * @param  array<string, mixed>  $settings  environment; FBR activity and sector; KPRA restaurant type
     */
    public static function save(Shop $shop, TaxAuthority $authority, array $fields, array $settings, ?int $userId): TaxAuthorityConnection
    {
        $provider = TaxRules::provider($authority) ?? throw ValidationException::withMessages(['fields' => 'This authority can\'t be connected yet.']);
        $existing = TaxAuthorityConnection::withoutGlobalScopes()->where('shop_id', $shop->id)->where('authority', $authority->value)->first();
        $credentials = [];

        foreach ($provider->credentialFields() as $field) {
            $value = trim((string) ($fields[$field['key']] ?? ''));

            if ($value === '' && $field['secret']) {
                $value = (string) ($existing?->credential($field['key']) ?? '');
            }

            if ($value === '') {
                throw ValidationException::withMessages(['fields.'.$field['key'] => 'Enter the '.strtolower($field['label']).'.']);
            }

            if (($field['numeric'] ?? false) && ! ctype_digit($value)) {
                throw ValidationException::withMessages(['fields.'.$field['key'] => 'The '.$field['label'].' is a number.']);
            }

            if (mb_strlen($value) > 500) {
                throw ValidationException::withMessages(['fields.'.$field['key'] => 'That is too long.']);
            }

            $credentials[$field['key']] = $value;
        }

        $clean = ['environment' => $provider->hasSandbox()
            ? (FiscalEnvironment::tryFrom((string) ($settings['environment'] ?? '')) ?? FiscalEnvironment::Sandbox)->value
            : FiscalEnvironment::Production->value];

        if ($authority === TaxAuthority::Fbr) {
            $clean['activity'] = (FbrActivity::tryFrom((string) ($settings['activity'] ?? '')) ?? TaxRules::defaultActivity($shop))->value;
            $clean['sector'] = (FbrSector::tryFrom((string) ($settings['sector'] ?? '')) ?? FbrSector::AllOther)->value;
        }

        if ($authority === TaxAuthority::Kpra) {
            $clean['restaurant_type'] = (KpRestaurantType::tryFrom((string) ($settings['restaurant_type'] ?? '')) ?? KpRestaurantType::NonCorporate)->value;
        }

        $changed = $existing === null || $existing->credentials !== $credentials || $existing->setting('environment') !== $clean['environment'];

        $connection = $existing ?? new TaxAuthorityConnection(['shop_id' => $shop->id, 'authority' => $authority]);
        $connection->forceFill([
            'shop_id' => $shop->id,
            'credentials' => $credentials,
            'settings' => $clean,
            'status' => ConnectionStatus::Connected,
            'last_error' => null,
            'verified_at' => $changed ? null : $existing?->verified_at,
            'connected_by' => $userId,
        ])->save();

        return $connection;
    }

    /** The credentials are removed; what was already reported stays on the bills. */
    public static function disconnect(TaxAuthorityConnection $connection): void
    {
        $connection->delete();
    }

    /** null: report to the authority the shop's business type and province point to. */
    public static function choose(Shop $shop, ?string $authority): void
    {
        $choice = filled($authority) ? TaxAuthority::tryFrom($authority) : null;

        if (filled($authority) && ($choice === null || ! in_array($choice, TaxRules::connectable(), true))) {
            throw ValidationException::withMessages(['reportTo' => 'Choose one of the authorities listed.']);
        }

        $shop->forceFill(['fiscal_authority' => $choice === TaxRules::suggestedAuthority($shop) ? null : $choice])->save();
    }

    /** Copies the suggested rates into the shop's own sales tax settings, switching sales tax on. */
    public static function applyRates(Shop $shop, TaxAuthority $authority, ?KpRestaurantType $kpType = null): array
    {
        $rates = TaxRules::suggestedRates($shop, $authority, $kpType)
            ?? throw ValidationException::withMessages(['rates' => 'There are no suggested rates for '.$authority->label().'.']);

        $shop->update(SalesTaxSettings::columns([
            'enabled' => true,
            'rate' => $rates['rate'],
            'card_rate' => $rates['card_rate'],
            'inclusive' => $shop->sales_tax_inclusive,
            'authority' => $authority->label(),
        ]));

        return $rates;
    }

    /**
     * FBR's validateinvoicedata on the shop's latest taxed bill: checks the
     * token and the bill's data without recording anything.
     */
    public static function checkFbr(TaxAuthorityConnection $connection): FiscalResult
    {
        $sale = Sale::withoutGlobalScopes()->where('shop_id', $connection->shop_id)->where('tax_amount', '>', 0)->latest('id')->first();

        if ($sale === null) {
            return FiscalResult::rejected('Make one bill with sales tax first: FBR checks a real invoice.');
        }

        $provider = app(FbrDigitalInvoicing::class);

        try {
            $payload = $provider->invoicePayload(FiscalBill::of($sale), $connection);
        } catch (FiscalException $e) {
            return FiscalResult::rejected($e->getMessage());
        }

        $result = $provider->validate($connection, $payload);

        $connection->forceFill($result->accepted
            ? ['status' => ConnectionStatus::Connected, 'verified_at' => now(), 'last_error' => null]
            : ($result->credentialsRefused ? ['status' => ConnectionStatus::Error, 'last_error' => $result->error] : []))->save();

        return $result;
    }
}
