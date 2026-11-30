<?php

namespace App\Actions;

use App\Enums\PrintJobKind;
use App\Enums\PrintJobStatus;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\PrintAgent;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\Sale;
use App\Printing\TicketRenderer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The print queue (Food group P2). A kitchen send and a food bill each make
 * jobs for the shop's printers (none when it has no printers, so nothing
 * changes for a shop that prints from the browser). The shop's print agent
 * (agent/windows) calls in, takes jobs for its shop, prints the bytes to
 * the printer and says how it went. We never call the agent, so nothing on
 * the shop's network has to be opened. A job not reported within a minute
 * goes back in the queue; three failed tries and it stops, for a person to
 * retry, and the browser print is always there.
 */
class PrintJobs
{
    public const STALE_SECONDS = 60;

    public const MAX_ATTEMPTS = 3;

    /** A kitchen ticket per station printer for one send (FoodOrders::send). */
    public static function forTicket(FoodOrder $order, int $kot): void
    {
        $printers = self::printers($order->shop_id)->where('prints_tickets', true);

        if ($printers->isEmpty()) {
            return;
        }

        $order->loadMissing(['diningTable', 'waiter']);
        $lines = FoodOrderItem::withoutGlobalScopes()->with('station')->where('food_order_id', $order->id)->where('kot_number', $kot)->whereNotNull('menu_item_id')->orderBy('id')->get();

        foreach ($lines->groupBy(fn (FoodOrderItem $line) => (int) $line->kitchen_station_id) as $stationId => $stationLines) {
            // The station's own printer, else one that prints every station.
            $printer = $printers->firstWhere('kitchen_station_id', $stationId ?: null) ?? $printers->firstWhere('kitchen_station_id', null);

            if ($printer !== null) {
                self::queue($printer, PrintJobKind::Kot, $order->label().' ticket '.$kot, TicketRenderer::ticket($order, $kot, $stationLines->first()->station?->name ?? 'Kitchen', $stationLines, $printer));
            }
        }
    }

    /** The customer's bill on each printer that prints bills (FoodOrders::bill). */
    public static function forReceipt(Sale $sale): void
    {
        foreach (self::printers($sale->shop_id)->where('prints_receipts', true) as $printer) {
            self::queue($printer, PrintJobKind::Receipt, $sale->invoiceNumber(), TicketRenderer::receipt($sale, $printer));
        }
    }

    public static function test(Printer $printer): PrintJob
    {
        return self::queue($printer, PrintJobKind::Test, 'Test print', TicketRenderer::test($printer));
    }

    /**
     * Jobs for the agent's shop, oldest first, marked as taken by it.
     *
     * @return Collection<int, PrintJob>
     */
    public static function claim(PrintAgent $agent, int $limit = 5): Collection
    {
        return DB::transaction(function () use ($agent, $limit) {
            $jobs = PrintJob::withoutGlobalScopes()->with(['printer' => fn ($q) => $q->withoutGlobalScopes()])
                ->where('shop_id', $agent->shop_id)
                ->where(fn ($q) => $q->where('status', PrintJobStatus::Queued->value)
                    ->orWhere(fn ($q) => $q->where('status', PrintJobStatus::Claimed->value)->where('claimed_at', '<', now()->subSeconds(self::STALE_SECONDS))))
                ->orderBy('id')->limit($limit)->lockForUpdate()->get();

            foreach ($jobs as $job) {
                $job->update(['status' => PrintJobStatus::Claimed, 'claimed_at' => now(), 'print_agent_id' => $agent->id, 'attempts' => $job->attempts + 1]);
            }

            return $jobs;
        });
    }

    /** The agent's word on a job: printed, or an error (tried again until MAX_ATTEMPTS). */
    public static function report(PrintAgent $agent, int $jobId, bool $printed, ?string $error): PrintJob
    {
        $job = PrintJob::withoutGlobalScopes()->where('shop_id', $agent->shop_id)->findOrFail($jobId);

        if ($printed) {
            $job->update(['status' => PrintJobStatus::Printed, 'printed_at' => now(), 'error' => null]);
        } else {
            $job->update(['status' => $job->attempts >= self::MAX_ATTEMPTS ? PrintJobStatus::Failed : PrintJobStatus::Queued, 'error' => mb_substr((string) ($error ?: 'The printer didn\'t answer.'), 0, 255)]);
        }

        return $job;
    }

    public static function retry(PrintJob $job): void
    {
        if ($job->status !== PrintJobStatus::Failed) {
            throw ValidationException::withMessages(['job' => 'Only a failed print can be tried again.']);
        }

        $job->update(['status' => PrintJobStatus::Queued, 'attempts' => 0, 'error' => null]);
    }

    protected static function queue(Printer $printer, PrintJobKind $kind, string $reference, string $bytes): PrintJob
    {
        return PrintJob::create([
            'shop_id' => $printer->shop_id,
            'printer_id' => $printer->id,
            'kind' => $kind,
            'reference' => mb_substr($reference, 0, 60),
            'payload' => base64_encode($bytes),
            'status' => PrintJobStatus::Queued,
        ]);
    }

    /** @return Collection<int, Printer> */
    protected static function printers(int $shopId): Collection
    {
        return Printer::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->orderBy('id')->get();
    }
}
