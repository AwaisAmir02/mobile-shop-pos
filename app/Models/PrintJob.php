<?php

namespace App\Models;

use App\Enums\PrintJobKind;
use App\Enums\PrintJobStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Bytes for one printer, waiting for the shop's print agent (App\Actions\PrintJobs). */
class PrintJob extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'printer_id', 'kind', 'reference', 'payload', 'status', 'attempts', 'print_agent_id', 'claimed_at', 'printed_at', 'error'];

    protected $attributes = ['status' => 'queued', 'attempts' => 0];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return ['kind' => PrintJobKind::class, 'status' => PrintJobStatus::class, 'attempts' => 'integer', 'claimed_at' => 'datetime', 'printed_at' => 'datetime'];
    }

    public function printer(): BelongsTo
    {
        return $this->belongsTo(Printer::class);
    }
}
