<?php

namespace App\Models;

use App\Enums\TimetableSchedule;
use App\Models\Concerns\BelongsToShop;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/** A period of the school day (1st, 2nd, Break...) on the weekday or the Friday bell schedule. */
class TimetablePeriod extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'schedule', 'number', 'starts_at', 'ends_at', 'is_break'];

    protected $attributes = ['schedule' => 'weekday', 'is_break' => false];

    protected function casts(): array
    {
        return ['schedule' => TimetableSchedule::class, 'number' => 'integer', 'is_break' => 'boolean'];
    }

    /** "8:00–8:40" */
    public function timeLabel(): string
    {
        return Carbon::parse($this->starts_at)->format('g:i').'–'.Carbon::parse($this->ends_at)->format('g:i');
    }
}
