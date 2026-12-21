<?php

namespace App\Console\Commands;

use App\Actions\ParcelDeliveries;
use App\Models\Consignment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Drops delivery photos once they are six months old (owner, 2026-12-21). The parcel keeps who took it and when. */
class CleanParcelPhotos extends Command
{
    protected $signature = 'parcels:clean-photos';

    protected $description = 'Delete proof-of-delivery photos older than six months';

    public function handle(): int
    {
        $removed = 0;

        Consignment::withoutGlobalScopes()->whereNotNull('delivery_photo_path')->where('delivered_at', '<', now()->subMonthsNoOverflow(ParcelDeliveries::PHOTO_MONTHS))
            ->chunkById(200, function ($parcels) use (&$removed) {
                foreach ($parcels as $parcel) {
                    Storage::disk(ParcelDeliveries::PHOTO_DISK)->delete($parcel->delivery_photo_path);
                    $parcel->update(['delivery_photo_path' => null, 'photo_removed_at' => now()]);
                    $removed++;
                }
            });

        $this->info($removed === 1 ? '1 photo removed.' : $removed.' photos removed.');

        return self::SUCCESS;
    }
}
