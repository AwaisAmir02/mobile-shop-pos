<?php

namespace App\Models;

use App\Enums\ParcelUpdate;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** One row of settings per courier company (App\Actions\CourierSettings). */
class CourierSetting extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'tracking_prefix', 'portal_code', 'volumetric_divisor', 'cod_tax_enabled', 'cod_tax_rate', 'partner_cod_branch_id', 'updates'];

    protected $attributes = ['volumetric_divisor' => 5000];

    protected function casts(): array
    {
        return ['volumetric_divisor' => 'integer', 'cod_tax_enabled' => 'boolean', 'cod_tax_rate' => 'decimal:2', 'updates' => 'array'];
    }

    /** The percent withheld from the gross COD of each parcel, or null: off, or no rate given. */
    public function codTaxRate(): ?float
    {
        return $this->cod_tax_enabled && (float) $this->cod_tax_rate > 0 ? (float) $this->cod_tax_rate : null;
    }

    /** @return list<ParcelUpdate> the WhatsApp messages switched on */
    public function parcelUpdates(): array
    {
        return array_values(array_filter(array_map(fn ($value) => ParcelUpdate::tryFrom((string) $value), $this->updates ?? [])));
    }

    /** The shop's settings, or the defaults (not saved) before it has set any. */
    public static function of(int $shopId): self
    {
        return self::withoutGlobalScopes()->firstOrNew(['shop_id' => $shopId]);
    }
}
