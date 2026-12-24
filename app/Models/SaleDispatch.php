<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How a sale's goods were sent by a transporter (WholesaleTool::Bilty): the
 * transporter, the bilty (goods receipt) number and date, the vehicle and the
 * packages. One per sale; printed on its invoice.
 */
class SaleDispatch extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'sale_id', 'transporter', 'bilty_no', 'bilty_date', 'vehicle_no', 'packages', 'user_id'];

    protected function casts(): array
    {
        return ['bilty_date' => 'date', 'packages' => 'integer'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** "Daewoo Cargo · Bilty 45821 (12 Jan) · LES-1234 · 6 packages" */
    public function summary(): string
    {
        return collect([
            $this->transporter,
            $this->bilty_no ? 'Bilty '.$this->bilty_no.($this->bilty_date ? ' ('.$this->bilty_date->format('d M Y').')' : '') : null,
            $this->vehicle_no,
            $this->packages ? $this->packages.' '.str('package')->plural($this->packages) : null,
        ])->filter()->implode(' · ');
    }
}
