<?php

namespace App\Actions;

use App\Models\FeeVoucher;
use App\Models\Shop;
use Illuminate\Support\Facades\Validator;

/**
 * Bank challans on fee vouchers. Once a school gives its bank account (or a
 * 1Bill prefix), every voucher gets a fixed reference number: the prefix
 * followed by the voucher number, 8 digits. It is stored when first given, so
 * changing the prefix later never changes a number already printed. Payments
 * the bank receives are still marked paid by hand on the family's page.
 */
final class FeeChallans
{
    public static function enabled(Shop $shop): bool
    {
        return filled($shop->fee_bank_account_no) || filled($shop->fee_challan_prefix);
    }

    /** Saves the bank details and prefix (any may be blank; all blank turns challans off). */
    public static function saveSettings(Shop $shop, array $input): void
    {
        $data = Validator::make($input, [
            'fee_bank_name' => ['nullable', 'string', 'max:80'],
            'fee_bank_account_title' => ['nullable', 'string', 'max:100'],
            'fee_bank_account_no' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9 \-]+$/'],
            'fee_challan_prefix' => ['nullable', 'string', 'regex:/^\d{1,10}$/'],
        ], ['fee_challan_prefix.regex' => 'The prefix is digits only, up to 10.', 'fee_bank_account_no.regex' => 'Letters, digits, spaces and dashes only.'], [
            'fee_bank_name' => 'bank', 'fee_bank_account_title' => 'account title', 'fee_bank_account_no' => 'account or IBAN',
        ])->validate();

        $shop->update(collect($data)->map(fn ($v) => ($v = trim((string) $v)) !== '' ? $v : null)->all());
    }

    /** The voucher's challan number, given now if it has none yet; null while challans are off. */
    public static function numberFor(FeeVoucher $voucher, ?Shop $shop = null): ?string
    {
        if ($voucher->challan_no !== null) {
            return $voucher->challan_no;
        }
        $shop ??= Shop::find($voucher->shop_id);
        if ($shop === null || ! self::enabled($shop)) {
            return null;
        }
        $number = $shop->fee_challan_prefix.str_pad((string) $voucher->id, 8, '0', STR_PAD_LEFT);
        FeeVoucher::withoutGlobalScopes()->whereKey($voucher->id)->whereNull('challan_no')->update(['challan_no' => $number]);

        return $voucher->challan_no = FeeVoucher::withoutGlobalScopes()->whereKey($voucher->id)->value('challan_no');
    }
}
