<?php

namespace App\Support;

use App\Enums\HealthTool;
use App\Enums\ShopScreen;
use App\Models\Patient;
use App\Models\User;

/**
 * The one check every inpatient chart and hospital register makes before it
 * shows or changes anything about a patient: the clinical permission, the
 * tool on the shop's plan, and a doctor limited to their own patients
 * (PatientScope). Livewire calls skip the route's middleware after the
 * first load, so components ask again on every action, not only in mount.
 * Out of scope is a 404, as on the other clinical screens.
 */
final class ChartAccess
{
    public static function allows(?User $user, Patient $patient, HealthTool $tool): bool
    {
        return $user !== null
            && $user->shop_id === $patient->shop_id
            && $user->shop?->usesTool($tool)
            && $user->hasAccessTo(ShopScreen::HealthClinical)
            && PatientScope::allows($user, $patient);
    }

    public static function authorize(?User $user, Patient $patient, HealthTool $tool): void
    {
        abort_unless($user !== null && $user->hasAccessTo(ShopScreen::HealthClinical), 403);
        abort_unless(self::allows($user, $patient, $tool), 404);
    }
}
