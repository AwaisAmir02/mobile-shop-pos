<?php

namespace Tests\Feature;

use App\Actions\FoodOrders;
use App\Actions\FoodSetup;
use App\Actions\PrintAgents;
use App\Actions\PrintJobs;
use App\Enums\PrintJobKind;
use App\Enums\PrintJobStatus;
use App\Models\PrintJob;
use App\Models\Shop;
use App\Printing\EscPos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/** The print queue, ESC/POS tickets and bills, and the print agent's two calls (Food P2). */
class PrintAgentTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant();
    }

    protected function sendZingerAndDrinkAndFries(): \App\Models\FoodOrder
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id, 'waiter_id' => $this->bilal->id], $this->owner->id);
        FoodOrders::addMenuItem($order, $this->zinger->id, 2, [$this->regular()], 'No mayo');
        FoodOrders::addMenuItem($order, $this->fries->id, 1);
        FoodOrders::send($order);

        return $order;
    }

    public function test_a_shop_without_printers_queues_nothing(): void
    {
        $this->sendZingerAndDrinkAndFries();

        $this->assertSame(0, PrintJob::count());
    }

    public function test_each_station_gets_its_ticket_on_its_own_printer_or_the_one_for_every_station(): void
    {
        $grill = \App\Models\KitchenStation::where('name', 'Grill')->sole();
        $fryer = FoodSetup::saveStation($this->shop->id, 'Fryer');
        $this->fries->update(['kitchen_station_id' => $fryer->id]);
        PrintAgents::savePrinter($this->shop->id, ['name' => 'Grill printer', 'connection' => 'network', 'address' => '192.168.1.50', 'kitchen_station_id' => $grill->id]);
        PrintAgents::savePrinter($this->shop->id, ['name' => 'Kitchen printer', 'connection' => 'windows', 'address' => 'XP-80C', 'paper_mm' => 58]);

        $this->sendZingerAndDrinkAndFries();

        $jobs = PrintJob::with('printer')->orderBy('id')->get();
        $this->assertSame(['Grill printer', 'Kitchen printer'], $jobs->pluck('printer.name')->all());
        $grillTicket = base64_decode($jobs[0]->payload);
        $this->assertStringStartsWith("\x1B\x40", $grillTicket);
        $this->assertStringContainsString('2 x Zinger burger', $grillTicket);
        $this->assertStringContainsString('** No mayo **', $grillTicket);
        $this->assertStringContainsString('GRILL', $grillTicket);
        $this->assertStringNotContainsString('Fries', $grillTicket);
        $this->assertStringEndsWith("\x1D\x56\x42\x03", $grillTicket);
        $this->assertStringContainsString('1 x Fries', base64_decode($jobs[1]->payload));
        $this->assertSame('192.168.1.50:9100', $jobs[0]->printer->address, 'Port 9100 assumed.');
    }

    public function test_a_bill_prints_on_the_printers_that_print_bills(): void
    {
        PrintAgents::savePrinter($this->shop->id, ['name' => 'Counter', 'connection' => 'network', 'address' => '10.0.0.9:9100', 'prints_tickets' => false, 'prints_receipts' => true]);
        $order = $this->sendZingerAndDrinkAndFries();
        $lines = $order->items()->pluck('quantity', 'id')->all();

        [$sale] = FoodOrders::bill($order->fresh(), [['quantities' => $lines, 'payment_method' => 'cash']], $this->owner->id);

        $job = PrintJob::sole();
        $this->assertSame(PrintJobKind::Receipt, $job->kind);
        $bill = base64_decode($job->payload);
        $this->assertStringContainsString($sale->invoiceNumber(), $bill);
        $this->assertStringContainsString('Rs 1,450.00', $bill);
    }

    public function test_the_agent_takes_its_shops_jobs_and_reports_them(): void
    {
        $printer = PrintAgents::savePrinter($this->shop->id, ['name' => 'Kitchen', 'connection' => 'network', 'address' => '192.168.1.50']);
        $job = PrintJobs::test($printer);
        ['token' => $token] = PrintAgents::create($this->shop->id, 'Kitchen PC', $this->owner->id);
        auth()->logout();

        $this->postJson('/print-agent/v1/claim', [], ['Authorization' => 'Bearer hpa_wrong'])->assertStatus(401);

        $claim = $this->postJson('/print-agent/v1/claim', ['version' => '1.0.0'], ['Authorization' => 'Bearer '.$token])->assertOk()->json('jobs');
        $this->assertSame([['id' => $job->id, 'connection' => 'network', 'address' => '192.168.1.50:9100', 'data' => $job->payload]], $claim);
        $this->assertSame(PrintJobStatus::Claimed, $job->fresh()->status);
        $this->assertSame([], $this->postJson('/print-agent/v1/claim', [], ['Authorization' => 'Bearer '.$token])->json('jobs'), 'Taken once.');

        $this->postJson('/print-agent/v1/jobs/'.$job->id.'/result', ['printed' => true], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJson(['status' => 'printed']);
        $this->assertNotNull($job->fresh()->printed_at);
    }

    public function test_a_failing_print_is_tried_three_times_then_waits_for_retry(): void
    {
        $printer = PrintAgents::savePrinter($this->shop->id, ['name' => 'Kitchen', 'connection' => 'network', 'address' => '192.168.1.50']);
        $job = PrintJobs::test($printer);
        ['agent' => $agent] = PrintAgents::create($this->shop->id, 'Kitchen PC', $this->owner->id);

        foreach ([PrintJobStatus::Queued, PrintJobStatus::Queued, PrintJobStatus::Failed] as $expected) {
            PrintJobs::claim($agent);
            $this->assertSame($expected, PrintJobs::report($agent, $job->id, false, 'No answer')->status);
        }

        PrintJobs::retry($job->fresh());
        $this->assertSame([PrintJobStatus::Queued, 0], [$job->fresh()->status, $job->fresh()->attempts]);
    }

    public function test_a_job_the_agent_never_reports_goes_back_in_the_queue(): void
    {
        $job = PrintJobs::test(PrintAgents::savePrinter($this->shop->id, ['name' => 'Kitchen', 'connection' => 'network', 'address' => '192.168.1.50']));
        ['agent' => $agent] = PrintAgents::create($this->shop->id, 'Kitchen PC', $this->owner->id);

        PrintJobs::claim($agent);
        $this->assertCount(0, PrintJobs::claim($agent));
        $this->travel(2)->minutes();
        $this->assertSame([$job->id], PrintJobs::claim($agent)->pluck('id')->all());
    }

    public function test_an_agent_sees_only_its_own_shops_jobs_and_a_switched_off_one_none(): void
    {
        PrintJobs::test(PrintAgents::savePrinter($this->shop->id, ['name' => 'Kitchen', 'connection' => 'network', 'address' => '192.168.1.50']));
        $other = Shop::create(['name' => 'Other grill', 'business_category' => 'restaurant']);
        ['agent' => $theirs] = PrintAgents::create($other->id, 'Their PC', null);
        ['agent' => $ours, 'token' => $token] = PrintAgents::create($this->shop->id, 'Kitchen PC', $this->owner->id);

        $this->assertCount(0, PrintJobs::claim($theirs));
        PrintAgents::revoke($ours);
        $this->assertNull(PrintAgents::authenticate($token));
    }

    public function test_printers_are_checked(): void
    {
        foreach ([['connection' => 'network', 'address' => 'not an ip!'], ['connection' => 'windows', 'address' => ''], ['connection' => 'bluetooth', 'address' => 'x']] as $bad) {
            try {
                PrintAgents::savePrinter($this->shop->id, $bad + ['name' => 'P']);
                $this->fail('A bad printer saved.');
            } catch (ValidationException) {
            }
        }

        $this->assertSame('Rs 1,000 - cafe x2 ?', EscPos::ascii('Rs 1,000 — café ×2 ٹ'));
    }

    public function test_the_printers_screen_shows_the_token_once_and_the_jobs(): void
    {
        \Livewire\Livewire::test('printers.index')
            ->set('agentName', 'Kitchen PC')->call('addAgent')
            ->assertSee('HisabPrintAgent setup')->assertSee('hpa_')
            ->call('editPrinter')->set('printerName', 'Grill')->set('printerAddress', '192.168.1.60')->call('savePrinter')->assertHasNoErrors()
            ->assertSee('192.168.1.60:9100');
    }
}
