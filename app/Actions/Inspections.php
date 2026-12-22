<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\InspectionStage;
use App\Enums\InspectionStatus;
use App\Enums\RejectedGoodsStatus;
use App\Enums\RejectReason;
use App\Models\Grn;
use App\Models\ImportShipment;
use App\Models\Inspection;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\Shop;
use App\Models\StockIn;
use App\Support\BatchExpiry;
use App\Support\ForeignMoney;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inspections. Goods that arrive for a product inspected on arrival wait
 * outside stock, on their receipt, until they are inspected: what passes then
 * goes into stock as the batch it would have been, owed to the supplier like
 * any other; what fails never enters stock and is never owed, and waits to
 * be sent back. A product made with checks when made is inspected as it goes
 * into stock; its rejects stay the run's rejects, as before.
 */
final class Inspections
{
    /**
     * Holds a receipt line for inspection instead of putting it into stock.
     *
     * @param  array<string, mixed>  $receipt  the line as CreateStockIn would take it, plus currency details for a foreign one
     */
    public static function hold(Product $product, array $receipt, ?int $vendorId, ?int $branchId, ?int $grnLineId, string $receivedOn, ?int $userId): Inspection
    {
        $product->unit->assertQuantity($receipt['quantity'], 'quantity', $product->name);

        return Inspection::create([
            'shop_id' => $product->shop_id, 'number' => self::nextNumber((int) $product->shop_id), 'stage' => InspectionStage::Incoming,
            'status' => InspectionStatus::Awaiting, 'product_id' => $product->id, 'vendor_id' => $vendorId, 'branch_id' => $branchId,
            'grn_line_id' => $grnLineId, 'received_on' => $receivedOn, 'quantity' => Quantity::normalize($receipt['quantity']),
            'receipt' => $receipt, 'user_id' => $userId,
        ]);
    }

    /**
     * Records an inspection of goods that arrived: what passed goes into stock.
     *
     * @param  array<int|string, mixed>  $answers  check id => answer
     */
    public static function post(Inspection $inspection, mixed $accepted, mixed $reason, array $answers, ?string $note, ?int $userId): Inspection
    {
        return DB::transaction(function () use ($inspection, $accepted, $reason, $answers, $note, $userId) {
            $inspection = Inspection::withoutGlobalScopes()->with('product')->whereKey($inspection->id)->lockForUpdate()->firstOrFail();
            self::assertAwaiting($inspection);
            $product = $inspection->product;

            if (! is_numeric($accepted) || Quantity::compare($accepted, 0) < 0 || Quantity::compare($accepted, $inspection->quantity) > 0) {
                throw ValidationException::withMessages(['accepted' => 'Enter how many passed, from 0 to '.$product->unit->amount($inspection->quantity).'.']);
            }

            if (Quantity::compare($accepted, 0) > 0) {
                $product->unit->assertQuantity($accepted, 'accepted', $product->name);
            }

            $accepted = Quantity::normalize($accepted);
            $rejected = Quantity::subtract($inspection->quantity, $accepted);
            $reason = Quantity::compare($rejected, 0) > 0
                ? (RejectReason::tryFrom((string) $reason) ?? throw ValidationException::withMessages(['rejectReason' => 'Say why the rest failed.']))
                : null;
            $results = InspectionResults::check(InspectionPlans::checks($product, InspectionStage::Incoming), $answers);
            $today = BatchExpiry::today();
            $batch = Quantity::compare($accepted, 0) > 0 ? self::intoStock($inspection, $accepted, $today, $userId) : null;

            $inspection->update([
                'status' => InspectionStatus::Done, 'accepted' => $accepted, 'rejected' => $rejected, 'reject_reason' => $reason,
                'results' => $results, 'stock_in_id' => $batch?->id, 'note' => filled($note) ? mb_substr(trim($note), 0, 500) : null,
                'return_status' => $reason !== null ? RejectedGoodsStatus::AwaitingReturn : null,
                'inspected_by' => $userId, 'inspected_at' => now(),
            ]);

            return $inspection;
        });
    }

    /** Records goods rejected on arrival as sent back. Nothing was owed for them, so no money moves. */
    public static function sentBack(Inspection $inspection, string $returnedOn, ?string $note): void
    {
        if ($inspection->return_status !== RejectedGoodsStatus::AwaitingReturn) {
            throw ValidationException::withMessages(['returnedOn' => 'Nothing from this inspection is waiting to go back.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $returnedOn) || $returnedOn > BatchExpiry::today() || $returnedOn < $inspection->received_on->toDateString()) {
            throw ValidationException::withMessages(['returnedOn' => 'Enter the day they went back, between the day they arrived and today.']);
        }

        $inspection->update(['return_status' => RejectedGoodsStatus::Returned, 'returned_on' => $returnedOn, 'return_note' => filled($note) ? mb_substr(trim($note), 0, 255) : null]);
    }

    /** Drops goods held from a Stock In that turned out not to have arrived. A goods receipt's are dropped by cancelling the receipt. */
    public static function cancel(Inspection $inspection): void
    {
        self::assertAwaiting($inspection);

        if ($inspection->grn_line_id !== null) {
            throw ValidationException::withMessages(['cancel' => 'These came on a goods receipt. Cancel the receipt instead.']);
        }

        $inspection->update(['status' => InspectionStatus::Cancelled, 'cancelled_at' => now()]);
    }

    /** A cancelled goods receipt takes its inspections with it; the batches that passed are cancelled with the receipt. */
    public static function cancelForGrn(Grn $grn): void
    {
        Inspection::withoutGlobalScopes()->whereIn('grn_line_id', $grn->lines()->select('id'))->where('status', '!=', InspectionStatus::Cancelled->value)
            ->update(['status' => InspectionStatus::Cancelled->value, 'cancelled_at' => now(), 'return_status' => null]);
    }

    /** Whether any of a shipment's goods are still awaiting inspection, so a landed charge would miss them. */
    public static function awaitingOnShipment(ImportShipment $shipment): bool
    {
        return Inspection::withoutGlobalScopes()->where('status', InspectionStatus::Awaiting->value)
            ->whereIn('grn_line_id', DB::table('grn_lines')->join('grns', 'grns.id', '=', 'grn_lines.grn_id')->where('grns.import_shipment_id', $shipment->id)->select('grn_lines.id'))
            ->exists();
    }

    /**
     * Which of these goods receipt lines are awaiting inspection.
     *
     * @param  iterable<int>  $grnLineIds
     * @return list<int>
     */
    public static function awaitingLines(iterable $grnLineIds): array
    {
        $ids = collect($grnLineIds)->all();

        return $ids === [] ? [] : Inspection::withoutGlobalScopes()->where('status', InspectionStatus::Awaiting->value)->whereIn('grn_line_id', $ids)
            ->pluck('grn_line_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * What is awaiting inspection, product by product.
     *
     * @param  list<int>  $productIds
     * @return array<int, int|float>
     */
    public static function awaiting(int $shopId, array $productIds): array
    {
        return Inspection::withoutGlobalScopes()->where('shop_id', $shopId)->where('status', InspectionStatus::Awaiting->value)->whereIn('product_id', $productIds)
            ->selectRaw('product_id, SUM(quantity) as quantity')->groupBy('product_id')->pluck('quantity', 'product_id')
            ->map(fn ($quantity) => Quantity::normalize($quantity))->all();
    }

    /**
     * Records the checks on goods made, as they go into stock.
     *
     * @param  array<int|string, mixed>  $answers  check id => answer
     */
    public static function recordFinal(ProductionRun $run, array $answers, ?int $userId): ?Inspection
    {
        $product = Product::withoutGlobalScopes()->findOrFail($run->product_id);
        $checks = Shop::findOrFail($run->shop_id)->usesTool(CompanyTool::Quality) ? InspectionPlans::checks($product, InspectionStage::Final) : collect();

        if ($checks->isEmpty()) {
            return null;
        }

        $results = InspectionResults::check($checks, $answers);
        $rejected = Quantity::normalize($run->rejected_quantity ?? 0);

        return Inspection::create([
            'shop_id' => $run->shop_id, 'number' => self::nextNumber((int) $run->shop_id), 'stage' => InspectionStage::Final, 'status' => InspectionStatus::Done,
            'product_id' => $product->id, 'production_run_id' => $run->id, 'received_on' => $run->made_on,
            // A run's quantity is everything made, its rejects included.
            'quantity' => Quantity::normalize($run->quantity), 'accepted' => Quantity::subtract($run->quantity, $rejected), 'rejected' => $rejected,
            'results' => $results, 'user_id' => $userId, 'inspected_by' => $userId, 'inspected_at' => now(),
        ]);
    }

    /** The batch the passed goods make: the receipt line as it arrived, for what passed. */
    protected static function intoStock(Inspection $inspection, int|float $accepted, string $today, ?int $userId): StockIn
    {
        $receipt = $inspection->receipt ?? [];
        $whole = Quantity::compare($accepted, $inspection->quantity) === 0;
        $line = [
            'product_id' => $inspection->product_id, 'quantity' => $accepted, 'cost_price' => $receipt['cost_price'] ?? null,
            'selling_price' => (float) ($receipt['selling_price'] ?? 0), 'expiry_date' => $receipt['expiry_date'] ?? null,
            'batch_number' => $receipt['batch_number'] ?? null, 'grn_line_id' => $inspection->grn_line_id,
            // Packs and free pieces describe the whole delivery, so they stay only when all of it passed.
            ...($whole ? array_intersect_key($receipt, array_flip(['packs', 'pack_name', 'pack_size', 'free_quantity', 'total_cost'])) : []),
        ];
        $foreign = $receipt['foreign_cost'] ?? null;
        $rate = $receipt['exchange_rate'] ?? null;

        if ($foreign !== null && $rate !== null) {
            $line['total_cost'] = ForeignMoney::toRupees(Quantity::exactAmount($foreign, $accepted)->toFloat(), (float) $rate);
        }

        $batch = CreateStockIn::handle([$line], $inspection->vendor_id, 'unpaid', null, $today, $receipt['note'] ?? null, $userId, $inspection->branch_id)->first();

        if ($foreign !== null && $rate !== null) {
            $batch->update(['currency' => $receipt['currency'] ?? null, 'exchange_rate' => $rate, 'foreign_total' => Quantity::money($foreign, $batch->quantity)]);
        }

        return $batch;
    }

    protected static function assertAwaiting(Inspection $inspection): void
    {
        if ($inspection->status !== InspectionStatus::Awaiting) {
            throw ValidationException::withMessages(['accepted' => 'This inspection is already '.mb_strtolower($inspection->status->label()).'.']);
        }
    }

    protected static function nextNumber(int $shopId): int
    {
        return (int) Inspection::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1;
    }
}
