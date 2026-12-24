<?php

namespace App\Models;

use App\Enums\FiscalEnvironment;
use App\Enums\FiscalKind;
use App\Enums\FiscalStatus;
use App\Enums\TaxAuthority;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bill, or its cancellation, reported to a tax authority: what was sent
 * (never the credentials), the answer, and the number it gave the bill.
 */
class FiscalSubmission extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'sale_id', 'authority', 'kind', 'environment', 'status', 'attempts', 'payload', 'response',
        'fiscal_number', 'qr_text', 'error', 'next_attempt_at', 'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'authority' => TaxAuthority::class,
            'kind' => FiscalKind::class,
            'environment' => FiscalEnvironment::class,
            'status' => FiscalStatus::class,
            'payload' => 'array',
            'response' => 'array',
            'next_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
