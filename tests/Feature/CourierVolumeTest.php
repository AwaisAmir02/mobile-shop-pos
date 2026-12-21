<?php

namespace Tests\Feature;

use App\Actions\CodDeposits;
use App\Actions\Franchises;
use App\Actions\ShipperPayouts;
use App\Enums\ConsignmentStatus;
use App\Jobs\SendParcelMessage;
use App\Models\Consignment;
use App\Models\Franchise;
use App\Models\Sale;
use App\Models\ShipperPayout;
use App\Services\FranchiseStatementPdfService;
use App\Services\ParcelListCsvService;
use App\Services\ShipperPayoutPdfService;
use App\Services\ShipperStatementPdfService;
use App\Support\BatchExpiry;
use App\Support\MoneyFlow;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Livewire\Volt\Volt;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** Courier Network N4: what changes when a shipper, a franchise or a morning is thousands of parcels. */
class CourierVolumeTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    private const MANY = ParcelListCsvService::PDF_ROWS + 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        $this->setUpNetwork();
    }

    /** Copies of a finished parcel, so there are self::MANY of them, over two days. */
    private function many(Consignment $parcel): void
    {
        $row = (array) DB::table('consignments')->find($parcel->id);
        unset($row['id']);
        $at = fn (int $i) => $i % 2 ? now()->subDay()->toDateTimeString() : $row['delivered_at'];

        foreach (array_chunk(range(2, self::MANY), 100) as $some) {
            DB::table('consignments')->insert(array_map(fn (int $i) => ['tracking_number' => 'CP9'.str_pad((string) $i, 7, '0', STR_PAD_LEFT), 'api_reference' => null, 'delivered_at' => $at($i), 'charged_on' => substr($at($i), 0, 10)] + $row, $some));
        }
    }

    private function csv(StreamedResponse $response): array
    {
        ob_start();
        $response->sendContent();

        return array_values(array_filter(explode("\n", ob_get_clean())));
    }

    /** What a PDF was given, by the time $render ran. */
    private function given(string $view, \Closure $render): array
    {
        $data = [];
        View::composer($view, function ($page) use (&$data) {
            $data = $page->getData();
        });
        $this->assertStringStartsWith('%PDF', $render());

        return $data;
    }

    public function test_a_shipper_with_more_parcels_than_a_page_is_paid_for_all_of_them_and_can_be_undone(): void
    {
        $rider = $this->rider('Kashif');
        $parcel = $this->deliveredBy($rider, $this->book(['reference' => '=1+1']));
        CodDeposits::take($rider, [$parcel->id], ['counted' => '3000'], ['cash', null], null);
        $this->many($parcel->fresh());

        $screen = Volt::test('cod.pay', ['customer' => $this->shipper])->assertSee('The other 3 are in this payout too.')->assertCount('parcels', self::MANY);
        $screen->call('pay')->assertHasNoErrors();
        $payout = ShipperPayout::sole();
        $this->assertSame([self::MANY, self::MANY * 3000.0], [$payout->items()->count(), (float) $payout->cod_total]);
        $this->assertSame(self::MANY, Consignment::where('shipper_payout_id', $payout->id)->where('sale_id', $payout->sale_id)->count());
        $this->assertSame((float) $payout->charges, round((float) $payout->items()->sum('charge'), 2));
        $this->get(route('cod.payout', $payout))->assertOk()->assertSee('The first 500 of 503');

        // The statement adds them up by day, and says the same as the payout; the file has each one.
        $given = $this->given('pdf.shipper-payout', fn () => app(ShipperPayoutPdfService::class)->render($payout));
        $this->assertSame([0, 2, self::MANY, self::MANY], [$given['items']->count(), $given['days']->count(), (int) $given['days']->sum('parcels'), $given['codCount']]);
        $this->assertSame([(float) $payout->cod_total, (float) $payout->charges], [(float) $given['days']->sum('cod'), round((float) $given['days']->sum('charge'), 2)]);
        $lines = $this->csv(app(ParcelListCsvService::class)->payout($payout));
        $this->assertCount(self::MANY + 1, $lines);
        $this->assertStringContainsString("'=1+1", $lines[1], 'Nothing a shipper typed runs as a formula.');

        ShipperPayouts::cancel($payout, null);
        $this->assertSame([0, 0, self::MANY], [Consignment::whereNotNull('shipper_payout_id')->count(), Consignment::whereNotNull('sale_id')->count(), ShipperPayouts::waiting($this->shipper)->count()]);
    }

    public function test_a_monthly_invoice_and_a_franchise_account_do_the_same(): void
    {
        $this->terms(['billing' => 'monthly']);
        $franchise = Franchises::save($this->multan, ['owner_name' => 'Imran', 'booking_percent' => '10', 'delivery_percent' => '10', 'delivery_fee' => '0', 'started_on' => now()->subDays(5)->toDateString()]);
        $parcel = $this->toMultan();
        \App\Actions\ParcelHubs::arrive($parcel, $this->multan->id, null);
        $parcel = $this->deliveredBy($this->rider('Multani', ['branch_id' => $this->multan->id]), $parcel->fresh());
        $this->many($parcel);
        Volt::test('shipper-invoices.index')->set('upTo', BatchExpiry::today())->call('create', $this->shipper->id);
        $sale = Sale::sole();

        $given = $this->given('pdf.shipper-statement', fn () => app(ShipperStatementPdfService::class)->render($sale));
        $this->assertSame([0, self::MANY, (float) $sale->total], [$given['parcels']->count(), (int) $given['days']->sum('parcels'), $given['charges']]);
        $this->assertCount(self::MANY + 1, $this->csv($this->get(route('shipper-invoices.statement', [$sale, 'as' => 'csv']))->assertOk()->baseResponse));

        $entry = (array) DB::table('franchise_entries')->sole();
        unset($entry['id']);
        DB::table('franchise_entries')->insert(array_fill(0, self::MANY - 1, $entry));
        Franchises::adjust($franchise, ['amount' => '-50', 'date' => BatchExpiry::today(), 'note' => 'Late bag'], null);
        [$from, $to] = [now()->subDays(5)->toDateString(), BatchExpiry::today()];
        $given = $this->given('pdf.franchise-statement', fn () => app(FranchiseStatementPdfService::class)->render($franchise, $from, $to));
        $this->assertSame([1, 1, self::MANY], [$given['entries']->count(), $given['days']->count(), (int) $given['days']->sum('parcels')]);
        $this->assertSame([Franchise::sole()->balance(), round(self::MANY * (float) $entry['amount'] - 50, 2)], [$given['closing'], $given['closing']]);
        $this->assertCount(self::MANY + 2, $this->csv(app(ParcelListCsvService::class)->franchise($franchise, $from, $to)));
    }

    public function test_a_whole_number_finds_one_parcel_and_part_of_one_finds_every_match(): void
    {
        $parcel = $this->book(['receiver_phone' => '0333 7654321', 'receiver_name' => 'Zubair']);
        $this->book();
        $screen = Volt::test('parcels.index')->set('search', strtolower($parcel->tracking_number));
        $this->assertSame([$parcel->id], $screen->viewData('parcels')->pluck('id')->all());

        foreach (['+92 333 7654321', '7654321', 'zubai', substr($parcel->tracking_number, -5)] as $typed) {
            $this->assertSame([$parcel->id], $screen->set('search', $typed)->viewData('parcels')->pluck('id')->all(), $typed);
        }
    }

    public function test_balances_added_up_by_the_database_match_every_payment_added_up_one_by_one(): void
    {
        foreach ([0, 0, 1] as $days) {
            $this->travel($days)->days();
            $this->book(['customer_id' => null, 'sender_name' => 'Walk-in', 'cod_amount' => '']);
        }

        $flow = new MoneyFlow($this->shop->id);
        $oneByOne = $flow->movements()->groupBy('bucket')->map(fn ($rows) => round($rows->sum('amount'), 2));
        $this->assertCount(3, $flow->movements()->where('source', 'sale'));
        $this->assertGreaterThan(0, $oneByOne->sum());
        $this->assertEquals($oneByOne->all(), $flow->balances()->map(fn (array $row) => $row['balance'])->filter()->all());
    }

    public function test_parcel_messages_wait_behind_everything_else(): void
    {
        $this->assertSame('parcels', (new SendParcelMessage(1, ConsignmentStatus::Delivered->value))->queue);
        $workers = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'queue:work'));
        $this->assertCount(1, $workers);
        $this->assertStringContainsString('--queue=default,'.SendParcelMessage::QUEUE.' ', $workers->first()->command);
    }
}
