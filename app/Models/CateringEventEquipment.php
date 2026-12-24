<?php

namespace App\Models;

use App\Enums\CateringEquipmentSource;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * Equipment a catering event takes (App\Actions\CateringCrew): chafing
 * dishes, chairs, a generator; the caterer's own or rented, with whom from
 * and what it costs, and whether it has come back.
 */
class CateringEventEquipment extends Model
{
    use BelongsToShop;

    protected $table = 'catering_event_equipment';

    protected $fillable = ['shop_id', 'catering_event_id', 'item', 'quantity', 'source', 'supplier', 'cost', 'returned_at'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'source' => CateringEquipmentSource::class, 'cost' => 'decimal:2', 'returned_at' => 'datetime'];
    }
}
