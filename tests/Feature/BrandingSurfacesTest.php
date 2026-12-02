<?php

namespace Tests\Feature;

use App\Actions\CateringEvents;
use App\Actions\FoodOrders;
use App\Exports\TableExport;
use App\Models\Customer;
use App\Models\Printer;
use App\Models\Sale;
use App\Printing\TicketRenderer;
use App\Services\CateringQuotePdfService;
use App\Services\CheckInCardPdfService;
use App\Services\TableExportService;
use App\Services\TableQrPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * Branding on the outward surfaces that ignored it before: table exports
 * (PDF and Excel), the food bill (browser and ESC/POS), the catering quote,
 * the table QR poster, the education/check-in documents and the public
 * pages. A shop with Branding off sees exactly what it saw before, and the
 * "Powered by HisabOKitab.com" line is worded the same everywhere.
 */
class BrandingSurfacesTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->openRestaurant('restaurant', ['address' => 'Shop 4, Main Market']);
    }

    protected function brand(): void
    {
        $this->shop->update([
            'branding_enabled' => true,
            'invoice_display_name' => 'Grill House by Ahmed',
            'invoice_address' => '12 Food Street, Lahore',
            'logo_path' => UploadedFile::fake()->image('logo.png', 60, 60)->store('branding/'.$this->shop->id, 'public'),
        ]);
        $this->shop->refresh();
        $this->owner->unsetRelation('shop');
    }

    /** Runs $produce and returns $view as HTML, rendered from the data the real code gave it (the PDFs themselves are compressed). */
    protected function htmlOf(string $view, \Closure $produce): string
    {
        $data = null;
        View::composer($view, function ($v) use (&$data) {
            $data ??= $v->getData();
        });

        $produce();
        $this->assertNotNull($data, $view.' was never rendered.');

        return view($view, $data)->render();
    }

    /** A streamed export's PDF bytes, kept out of the test output. */
    protected function streamed(\Symfony\Component\HttpFoundation\StreamedResponse $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    /** Pages dompdf lays $view out on, at the card's own paper size. */
    protected function pageCount(string $view, array $data, array $paper): int
    {
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView($view, $data)->setPaper($paper);
        $pdf->output();

        return $pdf->getDomPDF()->getCanvas()->get_page_count();
    }

    protected function billedSale(): Sale
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->fries->id, 1, []);
        [$sale] = FoodOrders::bill($order->fresh(), [['quantities' => [$line->id => 1], 'payment_method' => 'cash']], $this->owner->id);

        return $sale;
    }

    // ── Table exports ──────────────────────────────────────────────────

    public function test_a_table_export_pdf_shows_the_plain_name_and_the_footer_when_branding_is_off(): void
    {
        $html = $this->htmlOf('pdf.table-export', fn () => $this->streamed(app(TableExportService::class)->toPdf('Sales History', $this->shop, 'All records', ['A'], [['1']])));

        $this->assertStringContainsString($this->shop->name, $html);
        $this->assertStringNotContainsString('data:image', $html);
        $this->assertStringContainsString('Powered by HisabOKitab.com', $html);
    }

    public function test_a_table_export_pdf_carries_the_logo_display_name_and_address_when_branded(): void
    {
        $this->brand();

        foreach (['pdf.table-export' => fn () => $this->streamed(app(TableExportService::class)->toPdf('Sales History', $this->shop, 'All records', ['A'], [['1']])),
            'pdf.multi-table-export' => fn () => $this->streamed(app(TableExportService::class)->toPdfSections('Sales Report', $this->shop, 'All records', [['title' => 'S', 'headers' => ['A'], 'rows' => [['1']]]]))] as $view => $produce) {
            $html = $this->htmlOf($view, $produce);

            $this->assertStringContainsString('Grill House by Ahmed', $html, $view);
            $this->assertStringContainsString('12 Food Street, Lahore', $html, $view);
            $this->assertStringContainsString('data:image/png;base64,', $html, $view);
            $this->assertStringNotContainsString($this->shop->name, $html, $view);
            $this->assertStringContainsString('Powered by HisabOKitab.com', $html, $view);
        }
    }

    public function test_an_excel_export_names_the_branded_shop_and_ends_with_the_footer_line(): void
    {
        $this->brand();
        Excel::fake();

        Livewire::test('sales.history')->call('exportExcel');

        Excel::matchByRegex();
        Excel::assertDownloaded('/^sales-history-.*\.xlsx$/', function (TableExport $export) {
            $rows = $export->array();

            return $rows[1] === ['Grill House by Ahmed'] && end($rows) === ['Powered by HisabOKitab.com'] && array_filter(prev($rows)) === [];
        });
    }

    public function test_an_unbranded_excel_export_keeps_the_plain_shop_name(): void
    {
        $this->shop->update(['invoice_display_name' => 'Stored But Off']);
        Excel::fake();

        Livewire::test('sales.history')->call('exportExcel');

        Excel::matchByRegex();
        Excel::assertDownloaded('/^sales-history-.*\.xlsx$/', fn (TableExport $export) => $export->array()[1] === [$this->shop->name]);
    }

    // ── Food bill, ESC/POS, catering quote, table QR ───────────────────

    public function test_the_food_bill_keeps_the_plain_name_and_address_when_branding_is_off(): void
    {
        $sale = $this->billedSale();

        $this->get(route('food-orders.receipt', $sale))->assertOk()->assertSee($this->shop->name)->assertSee('Shop 4, Main Market')->assertSee('Powered by HisabOKitab.com');
        $ticket = TicketRenderer::receipt($sale, new Printer(['paper_mm' => 80]));
        $this->assertStringContainsString('Shop 4, Main Market', $ticket);
        $this->assertStringContainsString("Thank you!
Powered by HisabOKitab.com
", $ticket, 'The footer closes the ticket, worded as on every document.');
        $this->assertStringContainsString('Powered by HisabOKitab.com', TicketRenderer::receipt($sale, new Printer(['paper_mm' => 58])), 'It fits a 58mm (32 column) roll on one line.');
    }

    public function test_the_food_bill_and_its_escpos_twin_use_the_branded_name_and_address(): void
    {
        $this->brand();
        $sale = $this->billedSale();

        $this->get(route('food-orders.receipt', $sale))->assertOk()
            ->assertSee('Grill House by Ahmed')->assertSee('12 Food Street, Lahore')->assertDontSee('Shop 4, Main Market');

        $ticket = TicketRenderer::receipt($sale->fresh(), new Printer(['paper_mm' => 80]));
        $this->assertStringContainsString('Grill House by Ahmed', $ticket);
        $this->assertStringContainsString('12 Food Street, Lahore', $ticket);
        $this->assertStringNotContainsString($this->shop->name, $ticket);
    }

    public function test_the_catering_quote_is_branded_and_has_the_footer(): void
    {
        $khan = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Imran Khan', 'phone' => '03001234567']);
        $event = CateringEvents::save($this->shop, ['customer_id' => $khan->id, 'title' => 'Walima', 'event_date' => '2026-11-20', 'venue' => 'Model Town', 'guests_expected' => 200], $this->owner->id);
        CateringEvents::saveOption($event, 'Menu A', 1200, [['kind' => 'dish', 'name' => 'Raita']]);

        $plain = $this->htmlOf('pdf.catering-quote', fn () => app(CateringQuotePdfService::class)->render($event->fresh()));
        $this->assertStringContainsString('Shop 4, Main Market', $plain, 'Off: the shop address shows as before.');
        $this->assertStringNotContainsString('data:image', $plain);
        $this->assertStringContainsString('Powered by HisabOKitab.com', $plain);

        $this->brand();
        $branded = $this->htmlOf('pdf.catering-quote', fn () => app(CateringQuotePdfService::class)->render($event->fresh()));
        $this->assertStringContainsString('Grill House by Ahmed', $branded);
        $this->assertStringContainsString('12 Food Street, Lahore', $branded);
        $this->assertStringContainsString('data:image/png;base64,', $branded);
    }

    public function test_the_table_qr_poster_has_the_footer(): void
    {
        $html = $this->htmlOf('pdf.table-qr', fn () => app(TableQrPdfService::class)->render($this->t1));

        $this->assertStringContainsString('Powered by HisabOKitab.com', $html);
    }

    // ── Education and check-in documents ───────────────────────────────

    public function test_the_education_and_check_in_documents_all_carry_the_footer_line(): void
    {
        foreach (['fee-voucher', 'report-card', 'student-card', 'student-certificate', 'checkin-card'] as $view) {
            $this->assertStringContainsString("{{ config('branding.powered_by') }}", file_get_contents(resource_path("views/pdf/{$view}.blade.php")), $view);
        }
    }

    public function test_a_fully_branded_check_in_card_fits_on_one_card(): void
    {
        $this->brand();

        $data = null;
        View::composer('pdf.checkin-card', function ($v) use (&$data) {
            $data ??= $v->getData();
        });
        app(CheckInCardPdfService::class)->render($this->bilal);
        $html = view('pdf.checkin-card', $data)->render();

        $this->assertStringContainsString('Grill House by Ahmed', $html);
        $this->assertStringContainsString('12 Food Street, Lahore', $html);
        $this->assertStringContainsString('Powered by HisabOKitab.com', $html);
        $this->assertSame(1, $this->pageCount('pdf.checkin-card', $data, [0, 0, 243, 153]), 'Logo, name, address, QR and the footer on one card.');
    }

    // ── Public pages ───────────────────────────────────────────────────

    public function test_the_ledger_link_shows_the_logo_only_when_branded_and_keeps_its_footer(): void
    {
        $customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Imran Khan', 'phone' => '03001234567']);

        $this->get($customer->ledgerUrl())->assertOk()
            ->assertDontSee('data-shop-logo', false)
            ->assertSee('Contact '.$this->shop->name.' on 0421112223. · Powered by HisabOKitab.com');

        $this->brand();

        $this->get($customer->fresh()->ledgerUrl())->assertOk()
            ->assertSee('data-shop-logo', false)
            ->assertSee(Storage::disk('public')->url($this->shop->logo_path), false)
            ->assertSee('Contact Grill House by Ahmed on 0421112223. · Powered by HisabOKitab.com', false);
    }

    public function test_all_five_public_pages_use_the_shared_logo_and_footer(): void
    {
        foreach (['customer-ledger', 'order-payment', 'parcel-review', 'table-order', 'website-order'] as $page) {
            $source = file_get_contents(resource_path("views/{$page}/show.blade.php"));
            $this->assertSame(1, substr_count($source, '<x-shop.logo :shop="$shop" />'), $page);
            $this->assertSame(1, substr_count($source, '<x-shop.public-footer :shop="$shop" />'), $page);
        }
    }

    public function test_the_logo_component_needs_branding_on_and_a_saved_logo(): void
    {
        $render = fn () => (string) $this->blade('<x-shop.logo :shop="$shop" />', ['shop' => $this->shop->fresh()]);

        $this->assertStringNotContainsString('<img', $render());

        $this->shop->update(['logo_path' => UploadedFile::fake()->image('logo.png')->store('branding', 'public')]);
        $this->assertStringNotContainsString('<img', $render(), 'A saved logo stays hidden while Branding is off.');

        $this->shop->update(['branding_enabled' => true]);
        $this->assertStringContainsString('<img', $render());
    }
}
