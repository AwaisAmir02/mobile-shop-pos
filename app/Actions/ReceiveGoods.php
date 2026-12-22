<?php

namespace App\Actions;

use App\Enums\InspectionStage;
use App\Models\Grn;
use App\Models\ImportShipment;
use App\Models\PoLine;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Scopes\ExcludesCancelledScope;
use App\Support\ForeignMoney;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a delivery. Each line creates exactly one batch through
 * CreateStockIn, so stock, FIFO/FEFO order and the vendor's balance all come
 * from the same stock_ins rows as any other stock. Unpaid at this point:
 * payments are recorded against the batches on Stock In History, as always.
 *
 * Company group P2: an importer receives against one of the order's
 * shipments, so its landed charges can be spread over what arrived; and an
 * order in a foreign currency takes its costs in that currency, booked in
 * rupees at the rate given (the order's own if none), with the foreign total
 * kept on each batch for paying it in the currency (ForeignPayments).
 *
 * A product inspected on arrival (Quality) makes no batch yet: its line
 * waits outside stock, on this receipt, until Inspections::post() puts what
 * passed into stock.
 */
class ReceiveGoods
{
    /**
     * @param  array<int, array{po_line_id: int, quantity: int|float|string, cost_price: ?float, selling_price: float, expiry_date?: ?string, batch_number?: ?string}>  $lines  cost_price in the order's currency
     */
    public static function handle(PurchaseOrder $order, array $lines, string $receivedOn, ?int $branchId, ?string $note, ?int $userId, bool $confirmOverReceipt = false, ?int $importShipmentId = null, mixed $exchangeRate = null): Grn
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Enter a quantity for at least one line.']);
        }

        return DB::transaction(function () use ($order, $lines, $receivedOn, $branchId, $note, $userId, $confirmOverReceipt, $importShipmentId, $exchangeRate) {
            // Cancelled ones too, so they get the refusal below rather than a not-found.
            $order = PurchaseOrder::withoutGlobalScope(ExcludesCancelledScope::class)->whereKey($order->id)->lockForUpdate()->firstOrFail();

            SavePurchaseOrder::assertEnabled($order->shop_id);

            if (! $order->canReceive()) {
                throw ValidationException::withMessages(['lines' => 'This order is '.strtolower($order->status->label()).', so nothing more can be received against it.']);
            }

            $rate = $order->currency !== null ? ForeignMoney::rate(blank($exchangeRate) ? $order->exchange_rate : $exchangeRate) : null;
            $shipment = null;

            if ($importShipmentId !== null) {
                $shipment = ImportShipment::withoutGlobalScopes()->where('purchase_order_id', $order->id)->whereNull('cancelled_at')->find($importShipmentId)
                    ?? throw ValidationException::withMessages(['importShipmentId' => 'Choose one of the shipments on this order.']);
            }

            $poLines = $order->lines()->with('activeGrnLines')->get()->keyBy('id');
            $incoming = [];
            $over = [];

            foreach ($lines as $line) {
                /** @var PoLine|null $poLine */
                $poLine = $poLines->get($line['po_line_id']);

                if ($poLine === null) {
                    throw ValidationException::withMessages(['lines' => 'A line doesn\'t belong to this order.']);
                }

                if ($poLine->product_id === null) {
                    throw ValidationException::withMessages(['lines' => "{$poLine->product_name} has been deleted, so it can't be received."]);
                }

                $poLine->unit->assertQuantity($line['quantity'], 'lines', $poLine->product_name);
                $incoming[$poLine->id] = Quantity::add($incoming[$poLine->id] ?? 0, $line['quantity']);
            }

            foreach ($incoming as $poLineId => $quantity) {
                $poLine = $poLines->get($poLineId);
                $total = Quantity::add($poLine->receivedQuantity(), $quantity);

                if (Quantity::compare($total, $poLine->quantity) > 0) {
                    $over[] = $poLine->product_name.': '.$poLine->unit->amount($total).' against '.$poLine->unit->amount($poLine->quantity).' ordered';
                }
            }

            if ($over !== [] && ! $confirmOverReceipt) {
                throw ValidationException::withMessages(['overReceipt' => 'More than ordered: '.implode('; ', $over).'. Confirm if that\'s what arrived.']);
            }

            $grn = new Grn([
                'purchase_order_id' => $order->id,
                'user_id' => $userId,
                'received_on' => $receivedOn,
                'note' => filled($note) ? $note : null,
                'import_shipment_id' => $shipment?->id,
                'exchange_rate' => $rate,
            ]);
            $grn->shop_id = $order->shop_id;
            $grn->branch_id = SavePurchaseOrder::branchFor($order->shop_id, $branchId ?? $order->branch_id);
            $grn->save();

            $stockLines = [];
            $productIds = array_values(array_unique(array_map(fn (array $line) => (int) $poLines->get($line['po_line_id'])->product_id, $lines)));
            $inspected = InspectionPlans::inspected($order->shop, $productIds, InspectionStage::Incoming);

            foreach ($lines as $line) {
                $poLine = $poLines->get($line['po_line_id']);
                $product = Product::findOrFail($poLine->product_id);
                $foreign = $rate !== null && $line['cost_price'] !== null ? round((float) $line['cost_price'], 4) : null;
                $cost = $foreign !== null ? ForeignMoney::toRupees($foreign, $rate) : $line['cost_price'];

                $grnLine = $grn->lines()->create([
                    'shop_id' => $grn->shop_id,
                    'po_line_id' => $poLine->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => Quantity::normalize($line['quantity']),
                    'unit' => $product->unit,
                    'cost_price' => $cost,
                    'foreign_cost' => $foreign,
                    'selling_price' => $line['selling_price'],
                    'expiry_date' => $product->sellsByExpiry() ? ($line['expiry_date'] ?? null) : null,
                ]);

                $stockLine = [
                    'product_id' => $product->id,
                    'quantity' => $line['quantity'],
                    'cost_price' => $cost,
                    // A foreign line's rupee total is its foreign total at the rate, not the rounded unit times quantity.
                    ...($foreign !== null ? ['total_cost' => ForeignMoney::toRupees(Quantity::exactAmount($foreign, $line['quantity'])->toFloat(), $rate)] : []),
                    'selling_price' => $line['selling_price'],
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'batch_number' => $line['batch_number'] ?? null,
                    'grn_line_id' => $grnLine->id,
                ];

                if (in_array($product->id, $inspected, true)) {
                    $currency = $foreign !== null ? ['foreign_cost' => $foreign, 'exchange_rate' => $rate, 'currency' => $order->currency] : [];
                    $receipt = $stockLine + ['note' => $note] + $currency;
                    Inspections::hold($product, $receipt, $order->vendor_id, $grn->branch_id, $grnLine->id, $receivedOn, $userId);

                    continue;
                }

                $stockLines[] = $stockLine;
            }

            $batches = $stockLines !== [] ? CreateStockIn::handle($stockLines, $order->vendor_id, 'unpaid', null, $receivedOn, $note, $userId, $grn->branch_id) : collect();

            if ($rate !== null) {
                foreach ($batches as $i => $batch) {
                    $foreign = $grn->lines()->whereKey($stockLines[$i]['grn_line_id'])->value('foreign_cost');
                    $batch->update(['currency' => $order->currency, 'exchange_rate' => $rate, 'foreign_total' => $foreign !== null ? Quantity::money($foreign, $batch->quantity) : null]);
                }
            }

            $order->recomputeStatus();

            return $grn->fresh('lines');
        });
    }
}
