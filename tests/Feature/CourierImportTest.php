<?php

namespace Tests\Feature;

use App\Enums\BusinessGroup;
use App\Models\Consignment;
use App\Models\Plan;
use App\Services\ParcelImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** A shipper's file of parcels: the good rows are booked, the rest are listed with why, and nothing is booked twice. */
class CourierImportTest extends TestCase
{
    use RefreshDatabase, RunsCourier;

    private const HEAD = "Name,Phone,Address,City,COD,Weight,Order No\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCourier();
    }

    private function file(string $csv): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('parcels.csv', $csv);
    }

    public function test_good_rows_are_booked_and_bad_ones_listed_with_the_reason(): void
    {
        $csv = self::HEAD
            ."Ayesha,03001234567,House 1,lahore,\"Rs 2,500\",0.5 kg,A1\n"
            ."Hamza,03001234568,House 2,Atlantis,100,1,A2\n"
            .",,,,,,\n"
            ."Sana,12,House 3,Lahore,100,1,A3\n"
            ."Omar,3001234569,House 4,Karachi,,2,A1\n"
            ."Zara,3001234569,House 5,Karachi,,2,A5\n";

        $screen = Volt::test('parcels.import')->set('customerId', (string) $this->shipper->id)->set('file', $this->file($csv))
            ->assertSet('ready', 2)->assertSet('cod', 2500.0)->assertSee('Atlantis');
        // Rows as the shipper's own spreadsheet numbers them, the blank one counted.
        $this->assertSame([3, 5, 6], array_column($screen->get('problems'), 'row'));
        $this->assertSame(0, Consignment::count(), 'Looking books nothing.');

        $screen->call('book')->assertCount('bookedIds', 2)->assertCount('problems', 3)->call('printLabels', 'a4')->assertFileDownloaded();
        $first = Consignment::orderBy('id')->first();
        $this->assertSame(['Ayesha', 2500.0, 500, 'Lahore', 'A1'], [$first->receiver_name, (float) $first->cod_amount, $first->weight_grams, $first->city_name, $first->reference]);

        // The corrected file again: what was booked is skipped by its order number.
        $fixed = str_replace(['Atlantis', 'Sana,12,', 'Karachi,,2,A1'], ['Lahore', 'Sana,03001234560,', 'Karachi,,2,A4'], $csv);
        Volt::test('parcels.import')->set('customerId', (string) $this->shipper->id)->set('file', $this->file($fixed))->assertSet('ready', 3)->call('book');
        $this->assertSame(5, Consignment::count());
        $this->assertSame(5, Consignment::distinct()->count('reference'));
    }

    public function test_a_file_that_cannot_be_used_says_why(): void
    {
        $error = function (string $csv) {
            $file = $this->file($csv);

            return (string) app(ParcelImportService::class)->analyze($file->getRealPath(), $this->shipper)['error'];
        };
        $this->assertStringContainsString('no column for: city, weight kg', $error("Name,Phone,Address\nA,B,C\n"));
        $this->assertStringContainsString('no parcels', $error(self::HEAD));
        $this->assertStringContainsString('Up to 500', $error(self::HEAD.str_repeat("A,03001234567,H,Lahore,1,1,\n", 501)));
        Volt::test('parcels.import')->set('customerId', (string) $this->shipper->id)->set('file', UploadedFile::fake()->create('x.pdf', 5, 'application/pdf'))->assertHasErrors('file');
    }

    public function test_the_template_is_a_file_that_books(): void
    {
        ob_start();
        app(ParcelImportService::class)->template()->sendContent();
        $file = $this->file(ob_get_clean());
        $result = app(ParcelImportService::class)->analyze($file->getRealPath(), $this->shipper);
        $this->assertNull($result['error']);
        $this->assertNull($result['rows'][0]['error']);
    }

    public function test_the_plans_limit_stops_partway_and_keeps_what_was_booked(): void
    {
        $plan = Plan::create(['business_group' => BusinessGroup::Courier, 'name' => 'Small', 'price' => 1, 'billing_interval' => 'monthly', 'features' => [], 'limits' => ['tool:parcels' => 2], 'feature_flags' => ['tool:parcels' => true], 'trial_days' => 0, 'is_active' => true]);
        $this->shop->update(['plan_id' => $plan->id]);
        Volt::test('parcels.import')->set('customerId', (string) $this->shipper->id)->set('file', $this->file(self::HEAD.str_repeat("A,03001234567,H,Lahore,1,1,\n", 4)))
            ->call('book')->assertCount('bookedIds', 2)->assertSee('2 parcels a month');
        $this->assertSame(2, Consignment::count());
    }
}
