<?php

namespace App\Models;

use App\Enums\PrinterConnection;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A thermal printer the shop's print agent prints to: on the network by IP, or installed in Windows (USB) by name. */
class Printer extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'connection', 'address', 'paper_mm', 'kitchen_station_id', 'prints_tickets', 'prints_receipts', 'is_active'];

    protected $attributes = ['paper_mm' => 80, 'prints_tickets' => true, 'prints_receipts' => false, 'is_active' => true];

    protected function casts(): array
    {
        return ['connection' => PrinterConnection::class, 'paper_mm' => 'integer', 'prints_tickets' => 'boolean', 'prints_receipts' => 'boolean', 'is_active' => 'boolean'];
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'kitchen_station_id');
    }

    /** Characters per line on its paper (font A). */
    public function columns(): int
    {
        return $this->paper_mm <= 58 ? 32 : 48;
    }
}
