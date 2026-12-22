<?php

namespace App\Models;

use App\Enums\SalePaymentMethod;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SalePayment extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'sale_id',
        'user_id',
        'amount',
        'payment_date',
        'payment_method',
        'shop_account_id',
        'note',
        'gift_voucher_id',
        'customer_deposit_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'payment_method' => SalePaymentMethod::class,
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shopAccount(): BelongsTo
    {
        return $this->belongsTo(ShopAccount::class);
    }

    /** The traded-in phone, for a Trade-in payment. */
    public function buyback(): HasOne
    {
        return $this->hasOne(Buyback::class, 'sale_payment_id')->withoutGlobalScopes();
    }

    /** How many points a Loyalty points payment used, or null for any other payment. */
    public function loyaltyPointsUsed(): ?int
    {
        if ($this->payment_method !== SalePaymentMethod::LoyaltyPoints) {
            return null;
        }

        $points = LoyaltyEntry::withoutGlobalScopes()->where('sale_payment_id', $this->id)->value('points');

        return $points !== null ? abs((int) $points) : null;
    }

    public function methodLabel(): string
    {
        if ($this->payment_method === SalePaymentMethod::TradeIn) {
            $buyback = $this->buyback;

            return $buyback ? 'Trade-in: '.$buyback->phoneName().($buyback->imei ? ' · IMEI '.$buyback->imei : '') : 'Trade-in';
        }

        return match ($this->payment_method) {
            SalePaymentMethod::Cash => 'Cash',
            SalePaymentMethod::StoreCredit => 'Store credit',
            SalePaymentMethod::LoyaltyPoints => 'Loyalty points'.(($used = $this->loyaltyPointsUsed()) ? ': '.$used.' points' : ''),
            SalePaymentMethod::Contra => 'Contra'.($this->note ? ': '.$this->note : ''),
            SalePaymentMethod::Courier => 'Courier payout'.($this->note ? ': '.$this->note : ''),
            SalePaymentMethod::TaxWithheld => 'Tax withheld by client'.($this->note ? ': '.$this->note : ''),
            SalePaymentMethod::Cod => 'Taken off COD'.($this->note ? ': '.$this->note : ''),
            SalePaymentMethod::Exchange => ($exchange = SaleReturn::withoutGlobalScopes()->where('exchange_sale_id', $this->sale_id)->latest('id')->first())
                ? 'Exchange: '.$exchange->number().' on INV-'.str_pad((string) $exchange->sale_id, 6, '0', STR_PAD_LEFT)
                : 'Exchange',
            SalePaymentMethod::Account => $this->shopAccount
                ? $this->shopAccount->name.' · '.$this->shopAccount->provider_type
                : 'Shop account (removed)',
            default => 'Not recorded',
        };
    }
}
