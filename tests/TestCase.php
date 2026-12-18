<?php

namespace Tests;

use App\Actions\StartLedger;
use App\Ledger\LedgerPoster;
use App\Models\LedgerOutbox;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    /**
     * LEDGER_FORCE_ON=1 runs any test with the ledger started on every shop, then
     * posts everything and checks it balanced. Proves the ledger doesn't change
     * what a test sees, and pushes every test's data through the builders.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->restoreLegacyPlans();

        if (env('LEDGER_FORCE_ON')) {
            Shop::created(function (Shop $shop) {
                $shop->forceFill(['ledger_enabled' => true])->saveQuietly();
                StartLedger::handle($shop);
                $shop->refresh();
            });
        }
    }

    /**
     * The Starter, Growth and Commerce plans the early migrations seeded, as
     * they stood after every migration before 2027_01_01_090000 deleted them
     * (every plan now belongs to one business group, owner 2026-12-18). Put
     * back with no group for the billing tests that use them by name: a plan
     * with no group gets every feature and limit, and the app never shows one.
     * Rows from tests/Fixtures/legacy-plans.json, inside the test's transaction.
     */
    protected function restoreLegacyPlans(): void
    {
        if (! in_array(RefreshDatabase::class, class_uses_recursive($this), true)) {
            return;
        }

        static $rows = null;
        $rows ??= json_decode((string) file_get_contents(__DIR__.'/Fixtures/legacy-plans.json'), true, flags: JSON_THROW_ON_ERROR);

        if (! DB::table('plans')->whereIn('id', array_column($rows, 'id'))->exists()) {
            DB::table('plans')->insert($rows);
        }
    }

    /**
     * A legacy fixture plan (Starter, Growth or Commerce) sold to one group:
     * a copy with that group, made once. Signup offers only a group's own
     * plans, so signup tests sign up on these.
     */
    protected function groupPlan(string $name = 'Growth', \App\Enums\BusinessGroup $group = \App\Enums\BusinessGroup::Retail): \App\Models\Plan
    {
        $existing = \App\Models\Plan::where('business_group', $group->value)->where('name', $name)->first();

        if ($existing !== null) {
            return $existing;
        }

        $copy = \App\Models\Plan::whereNull('business_group')->where('name', $name)->firstOrFail()->replicate();
        $copy->business_group = $group;
        $copy->save();

        return $copy->fresh();
    }

    protected function tearDown(): void
    {
        if (env('LEDGER_FORCE_ON') && Schema::hasTable('ledger_outbox')) {
            auth()->logout();
            app(LedgerPoster::class)->drain(limit: 100000);

            $problem = LedgerOutbox::whereNotNull('last_error')->value('last_error');
            $this->assertNull($problem, "Ledger posting failed: {$problem}");
            $this->assertSame(0, (int) DB::table('ledger_lines')->sum('amount_paise'), 'The ledger does not balance.');
        }

        parent::tearDown();
    }
}
