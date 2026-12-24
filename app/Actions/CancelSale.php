<?php

namespace App\Actions;

use App\Enums\RecordStatus;
use App\Enums\SalePaymentMethod;
use App\Enums\SaleRevisionAction;
use App\Enums\SaleStatus;
use App\Models\Buyback;
use App\Models\Sale;
use App\Models\SaleRevision;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CancelSale
{
    /**
     * @return array{restocked: array<int, string>, skipped: array<int, string>}
     */
    /**
     * @param  bool  $fromExchange  only when the exchange's own return is being cancelled, which undoes both
     */
    public static function handle(Sale $sale, ?int $userId, ?string $reason = null, bool $fromExchange = false): array
    {
        return DB::transaction(function () use ($sale, $userId, $reason, $fromExchange) {
            $sale = Sale::withoutGlobalScopes()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->isCancelled()) {
                throw new \RuntimeException('This sale has already been cancelled.');
            }

            $sale->loadMissing(['items', 'payments']);

            SaleReturns::assertNoReturns($sale, 'cancelReason', 'cancelled');

            // Paid for by an exchange: undone with that return, never on its own.
            if (! $fromExchange && ($exchange = SaleReturns::exchangeFor($sale)) !== null) {
                throw ValidationException::withMessages(['cancelReason' => 'This sale was paid for by exchange '.$exchange->number().' on '.$exchange->sale?->invoiceNumber().'. Cancel that return to undo the whole exchange.']);
            }

            // Cash a courier paid out on it (O4): undone with that payout, never by cancelling the sale.
            if (round((float) $sale->payments->where('payment_method', SalePaymentMethod::Courier)->sum('amount'), 2) > 0) {
                throw ValidationException::withMessages(['cancelReason' => 'A courier payout paid this sale. Cancel that payout under Courier Payouts first.']);
            }

            // Store credit it was paid with goes back to the customer.
            StoreCredit::cancelSpendsFor($sale, $userId);

            // Memberships sold on it end; a booking or job card it billed opens again (Services group).
            ServiceLines::cancelWith($sale);

            // Company group: the quotation this bill came from is open again, to be billed again or declined.
            Quotations::billCancelled($sale);
            // ...and the project milestone it billed can be billed again. (A retainer month stays recorded,
            // so the daily run never bills it on its own; Retainers shows "Bill again".)
            Projects::billCancelled($sale);
            // Hours it billed, on a project or over a retainer's allowance, can be billed again.
            ProjectHours::billCancelled($sale);
            Retainers::billCancelled($sale);

            $snapshot = [
                'subtotal' => (float) $sale->subtotal,
                'discount_amount' => (float) $sale->discount_amount,
                'total' => (float) $sale->total,
                'customer_id' => $sale->customer_id,
                'items' => $sale->items->map(fn ($item) => [
                    'product_id' => $item->product_id,
                    'stock_in_id' => $item->stock_in_id,
                    'product_name' => $item->product_name,
                    'product_type' => $item->product_type,
                    'unit_price' => (float) $item->unit_price,
                    'list_price' => $item->list_price !== null ? (float) $item->list_price : null,
                    'cost_price' => $item->cost_price !== null ? (float) $item->cost_price : null,
                    'quantity' => $item->quantity,
                    'unit' => $item->unit->value,
                    'discount_amount' => (float) $item->discount_amount,
                    'line_total' => (float) $item->line_total,
                ])->all(),
            ];

            // A traded-in phone goes back to the customer with the sale. Once it has been
            // sold on it can't, so the sale stays: nothing is cancelled half-way.
            foreach (Buyback::withoutGlobalScopes()->where('sale_id', $sale->id)->where('status', RecordStatus::Active->value)->get() as $tradeIn) {
                try {
                    Buybacks::cancel($tradeIn, $userId, 'Sale '.$sale->invoiceNumber().' cancelled: phone handed back', fromSale: true);
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['cancelReason' => 'The phone traded in on this sale ('.$tradeIn->phoneName().') has already been sold on, so this sale can\'t be cancelled. Cancel that later sale first, or leave this one as it is.']);
                }
            }

            // Only goods go back into stock; a service line has no product to restock.
            $skipped = RestoreStockFifo::handle($sale->items->filter(fn ($item) => $item->line_kind === null || $item->line_kind->isProduct()), \App\Enums\StockMovementKind::SaleCancelled, $sale, \App\Support\BatchExpiry::today(), $userId);
            $skippedNames = array_unique($skipped);

            $restocked = $sale->items
                ->filter(fn ($item) => $item->product_id !== null && ! in_array($item->product_name, $skippedNames, true))
                ->pluck('product_name')
                ->unique()
                ->values()
                ->all();

            $sale->update([
                'status' => SaleStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancel_reason' => $reason !== '' ? $reason : null,
            ]);

            // Points it used go back; points it earned are taken back.
            LoyaltyPoints::cancelledWith($sale, $userId);

            // Reported to a tax authority: its reversal goes too.
            FiscalReporting::reverse($sale, $reason !== '' ? $reason : null);

            SaleRevision::create([
                'sale_id' => $sale->id,
                'action' => SaleRevisionAction::Cancelled,
                'user_id' => $userId,
                'reason' => $reason !== '' ? $reason : null,
                'snapshot' => $snapshot,
                'created_at' => now(),
            ]);

            return ['restocked' => $restocked, 'skipped' => $skippedNames];
        });
    }
}
