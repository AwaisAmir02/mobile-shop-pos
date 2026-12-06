<?php

namespace App\Models;

use App\Enums\Currency;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The rupees a payment in a foreign currency moved over or under what it
 * settled at the bill's booked rate (Company group P2, App\Actions\ForeignPayments).
 * Beside a client's payment (sale_payment_id) more rupees in is a gain; beside a
 * payment to a vendor (stock_in_payment_id) more rupees out is a loss.
 */
class ExchangeDifference extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'sale_payment_id', 'stock_in_payment_id', 'currency', 'foreign_amount', 'booked_rate', 'paid_rate', 'amount', 'payment_method', 'shop_account_id', 'moved_on'];

    protected function casts(): array
    {
        return [
            'currency' => Currency::class,
            'foreign_amount' => 'decimal:2',
            'booked_rate' => 'decimal:4',
            'paid_rate' => 'decimal:4',
            'amount' => 'decimal:2',
            'moved_on' => 'date',
        ];
    }

    public function salePayment(): BelongsTo
    {
        return $this->belongsTo(SalePayment::class)->withoutGlobalScopes();
    }

    public function stockInPayment(): BelongsTo
    {
        return $this->belongsTo(StockInPayment::class)->withoutGlobalScopes();
    }

    /** The gain (+) or loss (-) to the shop. */
    public function gain(): float
    {
        $amount = (float) $this->amount;

        return round($this->sale_payment_id !== null ? $amount : -$amount, 2);
    }
}
