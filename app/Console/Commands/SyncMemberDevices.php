<?php

namespace App\Console\Commands;

use App\Actions\BiometricDevices;
use App\Models\BiometricDevice;
use Illuminate\Console\Command;

class SyncMemberDevices extends Command
{
    protected $signature = 'members:sync-devices';

    protected $description = 'Take members whose membership ended off fingerprint devices set to remove them, and put renewed members back';

    public function handle(): int
    {
        $removed = 0;
        $restored = 0;

        // A closed shop's devices are left as they are (App\Enums\ShopStatus).
        BiometricDevice::withoutGlobalScopes()->where('is_active', true)->where('remove_expired', true)->whereNotIn('shop_id', \App\Models\Shop::closed()->select('id'))->each(function (BiometricDevice $device) use (&$removed, &$restored) {
            // A device its shop's plan no longer sells (fingerprint check-in or memberships) is left alone.
            $shop = \App\Models\Shop::find($device->shop_id);

            if (! $shop?->planAllowsRow(\App\Support\PlanCatalogue::toolKey(\App\Enums\ServiceTradeTool::Biometric))
                || ! $shop->planAllowsRow(\App\Support\PlanCatalogue::toolKey(\App\Enums\ServiceTradeTool::Memberships))) {
                return;
            }

            $result = BiometricDevices::syncStanding($device);
            $removed += $result['removed'];
            $restored += $result['restored'];
        });

        $this->info("Queued {$removed} removal(s) and {$restored} restore(s).");

        return self::SUCCESS;
    }
}
