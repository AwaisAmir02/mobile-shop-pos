<?php

namespace App\Services;

use App\Enums\BusinessCategory;
use App\Models\MainCategory;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;

/**
 * The records a new shop starts with for its kind of business. What it sees
 * is not set here: TypeProfile decides that each time a page opens.
 */
class BusinessCategories
{
    public function applyDefaults(Shop $shop): void
    {
        // Starter records come with the shop, whatever its plan's limits (PlanLimitGuard).
        \App\Support\PlanLimitGuard::withoutChecks(fn () => $this->applyStarterDefaults($shop));
    }

    protected function applyStarterDefaults(Shop $shop): void
    {
        $category = $shop->business_category;

        if ($category === null) {
            return;
        }

        MainCategory::addStarters($shop->id, $category->starterCategories());

        if ($category->tracksExpiryByDefault() && ! $shop->expiry_tracking_enabled) {
            $shop->update(['expiry_tracking_enabled' => true]);
        }

        $this->createStarterServiceCategories($shop, $category);

        // A school starts with Tuition, Admission, Annual charges and Exam fee; amounts are the school's to fill in.
        if ($category->group() === \App\Enums\BusinessGroup::Education) {
            \App\Actions\FeeHeads::createStarters($shop->id);
            \App\Actions\GradingScales::createStarter($shop->id);

            if ($category !== \App\Enums\BusinessCategory::Academy) {
                \App\Actions\Subjects::createStarters($shop->id);
            }
        }

        // A kitchen starts with one station, and with weighed quantities on: ingredients go by the kg and litre.
        if ($category->group() === \App\Enums\BusinessGroup::Food) {
            \App\Actions\FoodSetup::createStarters($shop->id);

            if (! $shop->measured_units_enabled) {
                $shop->update(['measured_units_enabled' => true]);
            }
        }

        // A courier starts with three zones and the big cities, marked as forwarded until it says where its riders go.
        if ($category->group() === \App\Enums\BusinessGroup::Courier) {
            \App\Actions\CourierAreas::createStarters($shop->id);
        }

        // A clinic or hospital starts with a few common tests (no ranges: each lab has its own), Sehat Card, and a hospital with a General department.
        if ($category->group() === \App\Enums\BusinessGroup::Health) {
            \App\Actions\HealthSetup::createStarters($shop);
        }

        // A factory or importer buys materials by the kg, litre and metre.
        if (in_array($category, [BusinessCategory::Manufacturer, BusinessCategory::TradingCompany], true) && ! $shop->measured_units_enabled) {
            $shop->update(['measured_units_enabled' => true]);
        }
    }

    /** A service business starts with categories for its service menu (Hair, Skin… or Labour, Site visits). */
    protected function createStarterServiceCategories(Shop $shop, BusinessCategory $category): void
    {
        foreach ($category->starterServiceCategories() as $name) {
            \App\Models\ServiceCategory::withoutGlobalScope(ShopScope::class)->firstOrCreate(['shop_id' => $shop->id, 'name' => $name]);
        }
    }
}
