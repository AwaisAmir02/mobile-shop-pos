<?php

use App\Enums\BusinessCategory;
use App\Enums\TypeModule;
use App\Support\TypeProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modules an owner switched on themselves (TypeProfile's optional ones).
 *
 * hidden_screens used to be filled at signup with every mobile-shop module, so
 * it couldn't tell "not for this trade" from "the owner hid it". The type
 * decides the first now; hidden_screens keeps only the second. For a shop that
 * isn't a mobile shop: an optional module it had left out of that list was
 * switched on by its owner, and the rest of the seeded list goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('shops', 'enabled_modules')) {
            Schema::table('shops', function (Blueprint $table) {
                $table->json('enabled_modules')->nullable()->after('hidden_screens');
            });
        }

        $seeded = collect(TypeModule::cases())
            ->reject(fn (TypeModule $m) => in_array($m, [TypeModule::Sales, TypeModule::Stock, TypeModule::Promotions, TypeModule::Brands, TypeModule::Buybacks], true))
            ->flatMap(fn (TypeModule $m) => $m->hiddenKeys())
            ->push('settings-percentage');

        DB::table('shops')->whereNotNull('business_category')->where('business_category', '!=', BusinessCategory::MobileElectronics->value)
            ->whereNotNull('hidden_screens')->orderBy('id')->each(function ($shop) use ($seeded) {
                $type = BusinessCategory::tryFrom($shop->business_category);
                $hidden = json_decode((string) $shop->hidden_screens, true);

                if ($type === null || ! is_array($hidden)) {
                    return;
                }

                $on = collect(TypeProfile::for($type)->optional)
                    ->filter(fn (TypeModule $m) => $seeded->contains($m->hiddenKeys()[0]) && ! in_array($m->hiddenKeys()[0], $hidden, true))
                    ->map(fn (TypeModule $m) => $m->value)->values();
                $left = collect($hidden)->diff($seeded)->values();

                DB::table('shops')->where('id', $shop->id)->update([
                    'enabled_modules' => $on->isEmpty() ? null : $on->toJson(),
                    'hidden_screens' => $left->isEmpty() ? null : $left->toJson(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('enabled_modules'));
    }
};
