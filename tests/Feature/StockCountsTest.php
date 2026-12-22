<?php

namespace Tests\Feature;

use App\Actions\Bins;
use App\Actions\StockAdjustments;
use App\Actions\StockCounts;
use App\Enums\StockCountStatus;
use App\Enums\WriteOffReason;
use App\Models\BinStock;
use App\Models\Branch;
use App\Models\Role;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockLocation;
use App\Models\StockWriteOff;
use App\Models\User;
use App\Support\BranchContext;
use App\Support\BranchStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Stock counts: one line per product for No bin and one for each of its
 * bins, counted (blind if chosen), then posted as Count corrections through
 * Adjust stock against the stock at posting, with the bins set to what was
 * found in them.
 *
 * Steel sheet 100 kg at Rs 300: 30 in bin A-01, 70 in no bin. Paint 20 litre
 * at Rs 1,500 and cartons 50, in no bin.
 */
class StockCountsTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    private StockLocation $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        $this->a = Bins::saveLocation($this->shop->id, Bins::workingBranchId($this->shop->id), null, 'A-01', null);
        Bins::putAway($this->a, $this->steel, 30);
    }

    private function start(?array $productIds = null, bool $blind = false): StockCount
    {
        return StockCounts::start($this->shop->id, Bins::workingBranchId($this->shop->id), $blind, $productIds, null, $this->owner->id);
    }

    private function line(StockCount $count, string $product, ?string $bin = null): StockCountLine
    {
        return $count->lines()->with(['product', 'location'])->get()
            ->first(fn (StockCountLine $line) => $line->product->name === $product && $line->location?->code === $bin);
    }

    private function refusal(callable $act): string
    {
        try {
            $act();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        $this->fail('Expected a refusal.');
    }

    public function test_a_count_lists_no_bin_and_each_bin_with_what_was_expected(): void
    {
        $count = $this->start();

        $this->assertSame('SC-0001', $count->reference());
        $this->assertCount(4, $count->lines);
        $this->assertEquals(70, $this->line($count, 'Steel sheet')->expected);
        $this->assertEquals(30, $this->line($count, 'Steel sheet', 'A-01')->expected);
        $second = $this->start([$this->paint->id]);
        $this->assertSame('SC-0002', $second->reference());
        $this->assertCount(1, $second->lines);
    }

    public function test_posting_sets_stock_and_bins_to_what_was_counted(): void
    {
        $count = $this->start();
        StockCounts::record($count, [
            $this->line($count, 'Steel sheet')->id => '68',
            $this->line($count, 'Steel sheet', 'A-01')->id => '28',
            $this->line($count, 'Paint')->id => '23',
            $this->line($count, 'Carton')->id => '50',
        ]);

        $changes = collect(StockCounts::changes($count))->mapWithKeys(fn (array $row) => [$row['product']->name => (float) $row['change']])->all();
        $this->assertSame(['Carton' => 0.0, 'Paint' => 3.0, 'Steel sheet' => -4.0], collect($changes)->sortKeys()->all());

        StockCounts::post($count, $this->owner->id);

        $this->assertSame(StockCountStatus::Posted, $count->fresh()->status);
        $this->assertEquals(96, $this->steel->fresh()->stock_quantity);
        $this->assertEquals(23, $this->paint->fresh()->stock_quantity);
        $this->assertEquals(28, BinStock::where('stock_location_id', $this->a->id)->where('product_id', $this->steel->id)->value('quantity'));
        $writeOff = StockWriteOff::sole();
        $this->assertSame(WriteOffReason::CountCorrection, $writeOff->reason);
        $this->assertStringContainsString('SC-0001', (string) $writeOff->note);
        $this->assertStringContainsString('already posted', $this->refusal(fn () => StockCounts::post($count->fresh(), $this->owner->id)));
    }

    public function test_a_product_counted_in_part_or_not_at_all_is_handled_safely(): void
    {
        $count = $this->start();
        $this->assertStringContainsString('Nothing has been counted', $this->refusal(fn () => StockCounts::post($count, $this->owner->id)));

        StockCounts::record($count, [$this->line($count, 'Steel sheet')->id => '70']);
        $this->assertStringContainsString('Count every bin of Steel sheet', $this->refusal(fn () => StockCounts::post($count, $this->owner->id)));
        $this->assertStringContainsString('Enter 0 or more', $this->refusal(fn () => StockCounts::record($count, [$this->line($count, 'Paint')->id => '-1'])));

        StockCounts::record($count, [$this->line($count, 'Steel sheet')->id => '', $this->line($count, 'Paint')->id => '20']);
        StockCounts::post($count, $this->owner->id);
        $this->assertEquals(100, $this->steel->fresh()->stock_quantity, 'Uncounted products are left alone');
        $this->assertSame(0, StockWriteOff::count());
    }

    public function test_posting_measures_against_the_stock_at_posting_and_warns_it_moved(): void
    {
        $count = $this->start([$this->paint->id]);
        $this->assertFalse(StockCounts::movedSince($count));
        StockAdjustments::adjust($this->paint->fresh(), -5, WriteOffReason::Damaged, null, null, $this->owner->id);
        $this->assertTrue(StockCounts::movedSince($count));

        StockCounts::record($count, [$this->line($count, 'Paint')->id => '18']);
        StockCounts::post($count, $this->owner->id);
        $this->assertEquals(18, $this->paint->fresh()->stock_quantity);
    }

    public function test_a_cancelled_count_changes_nothing(): void
    {
        $count = $this->start();
        StockCounts::record($count, [$this->line($count, 'Paint')->id => '1']);
        StockCounts::cancel($count);

        $this->assertSame(StockCountStatus::Cancelled, $count->fresh()->status);
        $this->assertEquals(20, $this->paint->fresh()->stock_quantity);
        $this->assertStringContainsString('already cancelled', $this->refusal(fn () => StockCounts::record($count->fresh(), [])));
    }

    public function test_a_count_is_posted_only_from_its_own_branch_stock(): void
    {
        $this->openCompany('manufacturer', ['branch_stock_enabled' => true]);
        $mall = Branch::create(['shop_id' => $this->shop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();
        $count = StockCounts::start($this->shop->id, $mall->id, false, [$this->paint->id], null, $this->owner->id);
        StockCounts::record($count, [$count->lines()->sole()->id => '2']);

        $this->assertStringContainsString('Switch to that branch', $this->refusal(fn () => StockCounts::post($count, $this->owner->id)));
        $this->assertEquals(0, BranchStock::held($this->paint, $mall->id));
    }

    public function test_the_screens_and_who_may_post(): void
    {
        $count = $this->start(null, true);
        $paint = $this->line($count, 'Paint')->id;
        StockCounts::record($count, [$paint => '19']);
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Storekeeper', 'permissions' => ['warehouse']]);
        $keeper = User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id]);

        $this->get(route('warehouse.counts'))->assertOk()->assertSee('SC-0001');
        $this->get(route('warehouse.count', $count))->assertOk()->assertSee('data-count-changes', false)->assertSee('data-post-count', false);
        $this->actingAs($keeper);
        $this->get(route('warehouse.count', $count))->assertOk()->assertSee('Steel sheet')->assertDontSee('data-label="Records say"', false)
            ->assertDontSee('data-count-changes', false)->assertDontSee('data-post-count', false);

        Volt::test('warehouse.count', ['count' => $count])->set('counted.'.$paint, '18')->call('save')->assertHasNoErrors()->call('post')->assertForbidden();
        $this->assertEquals(18, $this->line($count, 'Paint')->counted);
        $this->assertEquals(20, $this->paint->fresh()->stock_quantity);

        $this->actingAs($this->owner);
        Volt::test('warehouse.counts')->set('blind', true)->call('start')->assertHasNoErrors();
        $this->assertTrue(StockCount::latest('id')->first()->blind);
    }
}
