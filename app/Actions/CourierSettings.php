<?php

namespace App\Actions;

use App\Enums\ParcelUpdate;
use App\Models\CourierSetting;
use App\Models\Shop;
use App\Support\CourierNetwork;
use Illuminate\Validation\ValidationException;

/** A courier company's own settings (Courier Setup): the letters its tracking numbers start with and how it works out volumetric weight. */
class CourierSettings
{
    /** @param  array{tracking_prefix?: ?string, volumetric_divisor?: mixed}  $data */
    public static function save(Shop $shop, array $data): CourierSetting
    {
        $prefix = strtoupper(trim((string) ($data['tracking_prefix'] ?? '')));

        if ($prefix !== '' && ! preg_match('/^[A-Z]{2,4}$/', $prefix)) {
            throw ValidationException::withMessages(['tracking_prefix' => 'Use 2 to 4 letters.']);
        }

        $divisor = $data['volumetric_divisor'] ?? 5000;

        if (! is_numeric($divisor) || (int) $divisor < 1000 || (int) $divisor > 10000) {
            throw ValidationException::withMessages(['volumetric_divisor' => 'Enter 1,000 to 10,000. Most couriers use 5,000.']);
        }

        $settings = CourierSetting::of($shop->id);
        $settings->fill(['tracking_prefix' => $prefix !== '' ? $prefix : null, 'volumetric_divisor' => (int) $divisor])->save();

        return $settings;
    }

    /**
     * Tax withheld from shippers' COD (C3): the courier's own rate, like its
     * sales tax rate. Nothing suggests one or checks it, and payouts already
     * made keep theirs.
     */
    public static function saveCodTax(Shop $shop, bool $enabled, mixed $rate): CourierSetting
    {
        $rate = $rate === '' || $rate === null ? null : $rate;

        if ($rate !== null && (! is_numeric($rate) || (float) $rate < 0 || (float) $rate > 50)) {
            throw ValidationException::withMessages(['cod_tax_rate' => 'Enter a percent from 0 to 50.']);
        }

        if ($enabled && round((float) $rate, 2) <= 0) {
            throw ValidationException::withMessages(['cod_tax_rate' => 'Enter the rate to withhold first. Your tax adviser can tell you which applies to you.']);
        }

        $settings = CourierSetting::of($shop->id);
        $settings->fill(['cod_tax_enabled' => $enabled, 'cod_tax_rate' => $rate === null ? null : round((float) $rate, 2)])->save();

        return $settings;
    }

    /**
     * Which WhatsApp messages go out when a parcel moves (C4). Each is one
     * message Meta may charge the courier for, so none is on until chosen.
     *
     * @param  list<string>  $updates  ParcelUpdate values
     */
    public static function saveUpdates(Shop $shop, array $updates): CourierSetting
    {
        $on = array_values(array_intersect(array_column(ParcelUpdate::cases(), 'value'), $updates));

        if ($on !== [] && ! ShipperAccounts::canSendCodes($shop->id)) {
            throw ValidationException::withMessages(['updates' => 'Connect WhatsApp under Settings › Integrations first: these go out from your number.']);
        }

        $settings = CourierSetting::of($shop->id);
        $settings->fill(['updates' => $on === [] ? null : $on])->save();

        return $settings;
    }

    /** Which branch of a network Leopards and PostEx pay COD to (owner, 2026-12-21). Null: head office. Deposits already recorded stay where they are. */
    public static function savePartnerCodBranch(Shop $shop, ?int $branchId): CourierSetting
    {
        CourierNetwork::assertHeadOffice($shop->id, 'partner_cod_branch_id');

        if ($branchId === CourierNetwork::headOfficeId($shop->id)) {
            $branchId = null;
        }

        if ($branchId !== null) {
            $branch = ParcelHubs::branch($shop->id, $branchId, 'partner_cod_branch_id');

            if (Franchises::runningAt($shop->id, $branchId) !== null) {
                throw ValidationException::withMessages(['partner_cod_branch_id' => $branch->name.' is a franchise, and a franchise never holds COD. Choose one of your own branches.']);
            }
        }

        $settings = CourierSetting::of($shop->id);
        $settings->fill(['partner_cod_branch_id' => $branchId])->save();

        return $settings;
    }

    /** The shop's own letters, or the first letters of its name. */
    public static function prefixFor(Shop $shop): string
    {
        $own = CourierSetting::of($shop->id)->tracking_prefix;

        if (filled($own)) {
            return $own;
        }

        $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', $shop->name));

        return strlen($letters) >= 2 ? substr($letters, 0, 2) : 'PK';
    }
}
