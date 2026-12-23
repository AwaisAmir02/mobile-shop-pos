<?php

namespace App\Models;

use App\Enums\TheatreStatus;
use App\Models\Concerns\BelongsToShop;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A slot in an operation theatre: the patient, the surgeon (and anaesthetist), the procedure or package and its price. */
class TheatreBooking extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'operation_theatre_id', 'patient_id', 'admission_id', 'employee_id', 'anaesthetist_id', 'service_item_id', 'procedure_name',
        'price', 'starts_at', 'duration_minutes', 'user_id'];

    protected $attributes = ['status' => 'booked', 'duration_minutes' => 60, 'price' => 0];

    protected function casts(): array
    {
        return ['status' => TheatreStatus::class, 'starts_at' => 'datetime', 'duration_minutes' => 'integer', 'price' => 'decimal:2'];
    }

    public function theatre(): BelongsTo
    {
        return $this->belongsTo(OperationTheatre::class, 'operation_theatre_id')->withoutGlobalScopes();
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withoutGlobalScopes();
    }

    public function endsAt(): CarbonInterface
    {
        return $this->starts_at->copy()->addMinutes($this->duration_minutes);
    }
}
