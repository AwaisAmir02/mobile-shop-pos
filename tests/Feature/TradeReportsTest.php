<?php

namespace Tests\Feature;

use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Enums\AppointmentStatus;
use App\Enums\CateringStatus;
use App\Enums\JobCardStatus;
use App\Enums\JobLineKind;
use App\Enums\WriteOffReason;
use App\Models\Appointment;
use App\Models\CateringEvent;
use App\Models\CheckIn;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JobCard;
use App\Models\JobCardLine;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\Promotion;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockWriteOff;
use App\Models\StockWriteOffItem;
use App\Models\User;
use App\ReportQueries\AppointmentReport;
use App\ReportQueries\CateringReport;
use App\ReportQueries\ClientVisitsSummary;
use App\ReportQueries\JobCardReport;
use App\ReportQueries\ProductionReport;
use App\ReportQueries\PromotionReport;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\TestCase;

/**
 * The trade reports the hub links to: Promotions, Client Visits,
 * Appointments, Job Cards, Production and Catering Events. Each one's
 * figures, its screen and export, and that it is behind its trade's tool.
 */
class TradeReportsTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures;

    protected function owner(string $category): User
    {
        $shop = Shop::create(['name' => 'Shop '.$category, 'business_category' => $category]);
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        $this->actingAs($owner);

        return $owner;
    }

    protected function assertScreenWorks(string $route, string $component, string $see): void
    {
        $this->get(route($route))->assertOk()->assertSee($see);
        Volt::test($component)->call('exportExcel')->assertFileDownloaded()->call('exportPdf')->assertFileDownloaded();
    }

    public function test_promotions_report_what_each_promotion_gave(): void
    {
        Carbon::setTestNow('2026-11-20 08:00:00');
        $owner = $this->owner('clothing');
        $kurta = Product::create(['shop_id' => $owner->shop_id, 'type' => 'accessory', 'name' => 'Kurta', 'price' => 2000, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        CreateStockIn::handle([['product_id' => $kurta->id, 'quantity' => 10, 'cost_price' => 1000, 'selling_price' => 2000]], null, 'paid', null, '2026-11-01', null, $owner->id);
        $sale = CreateSale::handle(lines: [['product_id' => $kurta->id, 'quantity' => 2, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $owner->id, saleDate: '2026-11-15', amountPaid: 4000, paymentMethod: 'cash');
        // As the register freezes a promotion on the line.
        SaleItem::where('sale_id', $sale->id)->update(['promotion_name' => 'Winter 10%', 'promotion_discount' => 400]);

        $rows = (new PromotionReport('2026-11-01', '2026-11-30'))->rows();
        $this->assertSame([['name' => 'Winter 10%', 'invoices' => 1, 'lines' => 1, 'sales' => 4000.0, 'discount' => 400.0]], $rows);
        $this->assertSame([], (new PromotionReport('2026-10-01', '2026-10-31'))->rows());

        $this->assertScreenWorks('reports.promotions', 'reports.promotions', 'Winter 10%');
    }

    public function test_client_visits_count_days_with_services_or_check_ins(): void
    {
        $this->openServiceShop('gym');
        $today = now()->toDateString();
        $this->bill([$this->serviceLine($this->haircut, $this->ali)], date: $today);
        $this->bill([$this->serviceLine($this->facial)], date: $today); // same day: one visit
        CheckIn::create(['shop_id' => $this->shop->id, 'customer_id' => $this->client->id, 'checked_in_at' => now()->subDay(), 'source' => \App\Enums\CheckInSource::Desk, 'standing' => \App\Enums\MemberStanding::None]);
        $other = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Zara', 'phone' => '03009998887']);
        $this->bill([$this->serviceLine($this->haircut)], [], $other, date: $today);

        $rows = (new ClientVisitsSummary(now()->subDays(5)->toDateString(), $today))->rows();
        $this->assertSame(['Hina', 'Zara'], array_column($rows, 'name'));
        $this->assertSame(2, $rows[0]['visits']);
        $this->assertSame(2, $rows[0]['services']);
        $this->assertSame(1, $rows[0]['checkIns']);
        $this->assertSame(3300.0, $rows[0]['spend']);
        $this->assertSame($today, $rows[0]['lastVisit']);

        $this->assertScreenWorks('reports.client-visits', 'reports.client-visits', 'Hina');
    }

    public function test_appointments_by_staff_with_the_no_show_rate(): void
    {
        $this->openServiceShop('salon');
        $base = ['shop_id' => $this->shop->id, 'appointment_date' => now()->toDateString(), 'starts_at' => now(), 'customer_id' => $this->client->id];
        Appointment::create($base + ['employee_id' => $this->ali->id, 'status' => AppointmentStatus::Completed]);
        Appointment::create($base + ['employee_id' => $this->ali->id, 'status' => AppointmentStatus::NoShow]);
        Appointment::create($base + ['employee_id' => $this->ali->id, 'status' => AppointmentStatus::Booked]);
        Appointment::create($base + ['employee_id' => $this->sara->id, 'status' => AppointmentStatus::Cancelled, 'walk_in' => true]);

        $report = new AppointmentReport(now()->toDateString(), now()->toDateString());
        $this->assertSame(['total' => 4, 'walkIns' => 1, 'completed' => 1, 'noShow' => 1, 'cancelled' => 1, 'open' => 1, 'noShowRate' => 33.3], $report->totals());
        $this->assertSame(['Ali', 'Sara'], array_column($report->byStaff(), 'name'));
        $this->assertSame(50.0, $report->byStaff()[0]['noShowRate']);

        $this->assertScreenWorks('reports.appointments', 'reports.appointments', 'Ali');
    }

    public function test_job_cards_open_overdue_delivered_with_parts_and_labour(): void
    {
        $this->openServiceShop('repair_workshop');
        $base = ['shop_id' => $this->shop->id, 'customer_id' => $this->client->id, 'received_on' => '2026-11-01'];
        $late = JobCard::create($base + ['status' => JobCardStatus::InProgress, 'promised_on' => '2026-11-05']);
        JobCardLine::create(['shop_id' => $this->shop->id, 'job_card_id' => $late->id, 'kind' => JobLineKind::Part, 'description' => 'Compressor', 'quantity' => 1, 'unit_price' => 9000]);
        JobCardLine::create(['shop_id' => $this->shop->id, 'job_card_id' => $late->id, 'kind' => JobLineKind::Labour, 'description' => 'Fitting', 'quantity' => 1, 'unit_price' => 1500]);
        JobCard::create($base + ['status' => JobCardStatus::Delivered, 'delivered_at' => Carbon::parse('2026-11-04 10:00', 'Asia/Karachi'), 'visit_charge' => 500]);
        JobCard::create($base + ['status' => JobCardStatus::Cancelled]);

        $totals = (new JobCardReport('2026-11-01', '2026-11-30'))->totals();
        $this->assertSame(3, $totals['received']);
        $this->assertSame(1, $totals['open']);
        $this->assertSame(1, $totals['overdue']);
        $this->assertSame(1, $totals['delivered']);
        $this->assertSame(9000.0, $totals['parts']);
        $this->assertSame(2000.0, $totals['labour']);
        $this->assertSame(3.0, $totals['avgDays']);

        $this->assertScreenWorks('reports.job-cards', 'reports.job-cards', $late->number());
    }

    public function test_production_shows_what_was_made_and_where_it_went(): void
    {
        Carbon::setTestNow('2026-11-20 08:00:00');
        $owner = $this->owner('bakery');
        $cake = Product::create(['shop_id' => $owner->shop_id, 'type' => 'accessory', 'name' => 'Cake', 'price' => 1500, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        $run = ProductionRun::create(['shop_id' => $owner->shop_id, 'product_id' => $cake->id, 'quantity' => 10, 'made_on' => '2026-11-18', 'total_cost' => 6000, 'shortfall_cost' => 300]);
        $batch = StockIn::create(['shop_id' => $owner->shop_id, 'product_id' => $cake->id, 'product_name' => 'Cake', 'quantity' => 10, 'quantity_remaining' => 4, 'cost_price' => 600, 'total_cost' => 6000, 'stock_date' => '2026-11-18', 'payment_status' => 'paid', 'amount_paid' => 6000, 'production_run_id' => $run->id]);
        $writeOff = StockWriteOff::create(['shop_id' => $owner->shop_id, 'product_id' => $cake->id, 'product_name' => 'Cake', 'quantity' => 1, 'reason' => WriteOffReason::Wastage, 'written_off_on' => '2026-11-19', 'total_cost' => 600]);
        StockWriteOffItem::create(['shop_id' => $owner->shop_id, 'stock_write_off_id' => $writeOff->id, 'product_id' => $cake->id, 'stock_in_id' => $batch->id, 'product_name' => 'Cake', 'quantity' => 1, 'cost_price' => 600]);

        $row = (new ProductionReport('2026-11-01', '2026-11-30'))->rows()[0];
        $this->assertSame(['Cake', 1, 10, 6000.0, 300.0, 600.0, 4, 1, 5], [$row['name'], $row['runs'], $row['made'], $row['cost'], $row['shortfall'], $row['unitCost'], $row['onShelf'], $row['writtenOff'], $row['sold']]);

        $this->assertScreenWorks('reports.production', 'reports.production', 'Cake');
    }

    public function test_catering_events_show_billed_food_cost_and_profit_per_head(): void
    {
        Carbon::setTestNow('2026-11-20 08:00:00');
        $owner = $this->owner('catering');
        $customer = Customer::create(['shop_id' => $owner->shop_id, 'name' => 'Rana', 'phone' => '03001112223']);
        $sale = CreateSale::handle(lines: [], invoiceDiscount: 0, customerId: $customer->id, userId: $owner->id, saleDate: '2026-11-15', amountPaid: 0, services: [['kind' => 'service', 'name' => 'Menu A x 100', 'unit_price' => 100000, 'quantity' => 1, 'discount' => 0]]);
        SaleItem::where('sale_id', $sale->id)->update(['line_cost' => 60000, 'cost_price' => 600]);
        CateringEvent::create(['shop_id' => $owner->shop_id, 'number' => 1, 'customer_id' => $customer->id, 'title' => 'Walima', 'event_date' => '2026-11-15', 'guests_expected' => 100, 'guests_final' => 100, 'status' => CateringStatus::Billed, 'sale_id' => $sale->id]);
        CateringEvent::create(['shop_id' => $owner->shop_id, 'number' => 2, 'customer_id' => $customer->id, 'title' => 'Mehndi', 'event_date' => '2026-11-25', 'guests_expected' => 50, 'status' => CateringStatus::Confirmed]);
        CateringEvent::create(['shop_id' => $owner->shop_id, 'number' => 3, 'customer_id' => $customer->id, 'title' => 'Called off', 'event_date' => '2026-11-26', 'guests_expected' => 50, 'status' => CateringStatus::Cancelled]);

        $report = new CateringReport('2026-11-01', '2026-11-30');
        $this->assertSame(['Walima', 'Mehndi'], array_column($report->rows(), 'title'));
        $walima = $report->rows()[0];
        $this->assertSame([100000.0, 60000.0, 40000.0, 400.0], [$walima['billed'], $walima['foodCost'], $walima['profit'], $walima['perHead']]);
        $this->assertNull($report->rows()[1]['profit']);
        $this->assertSame(['events' => 2, 'billedEvents' => 1, 'billed' => 100000.0, 'foodCost' => 60000.0, 'profit' => 40000.0, 'deposits' => 0.0], $report->totals());

        $this->assertScreenWorks('reports.catering', 'reports.catering', 'Walima');
    }

    public function test_each_trade_report_is_behind_its_tool(): void
    {
        $this->owner('mobile_electronics');

        // A tool the trade doesn't use is "not found", as for its other screens (shop.tool).
        foreach (['reports.client-visits', 'reports.appointments', 'reports.job-cards', 'reports.production', 'reports.catering'] as $route) {
            $this->get(route($route))->assertNotFound();
        }
        $this->get(route('reports.promotions'))->assertOk();
    }
}
