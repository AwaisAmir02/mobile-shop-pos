<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone working a catering event (App\Actions\CateringCrew): one of the
 * staff, or a name for someone hired for the day. cost is what they are paid
 * for it, shown on the event only: it is not posted as an expense.
 */
class CateringEventStaff extends Model
{
    use BelongsToShop;

    protected $table = 'catering_event_staff';

    protected $fillable = ['shop_id', 'catering_event_id', 'employee_id', 'name', 'role', 'arrive_at', 'cost'];

    protected function casts(): array
    {
        return ['cost' => 'decimal:2'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
