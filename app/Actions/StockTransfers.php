<?php

namespace App\Actions;

use App\Enums\PaymentStatus;
use App\Enums\StockInOrigin;
use App\Enums\StockMovementKind;
use App\Enums\StockTransferStatus;
use App\Ledger\LedgerGate;
use App\Models\Branch;
use App\Models\LedgerOutbox;
use App\Models\Product;
use App\Models\StockIn;
use App\Models\StockTransfer;
use App\Models\StockTransferLine;
use App\Models\StockTransferSlice;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\BranchStock;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock moved between branches (Round B, B2). The one writer of stock_transfers,
 * their lines and slices.
 *
 * - draft(): what to send and where. Nothing moves; each line is checked against
 *   the sending branch's own stock.
 * - send(): no approval step (decision Q2), sending is the commitment. Each line
 *   is taken out of the sending branch's batches by the same FIFO walk a sale uses,
 *   one slice per batch. On its way the stock is in no branch's batches and out of
 *   products.stock_quantity, so neither branch can sell it; the ledger holds its
 *   value in Stock in transit (decision Q6).
 * - receive(): each slice becomes a batch at the receiving branch, split off the
 *   one it left (decision Q5): same cost, price, expiry, batch number and stock
 *   date, so FIFO and expiry treat it as the stock it is. Stock that left opening
 *   stock goes into the receiving branch's opening stock. What didn't arrive is
 *   short: the ledger writes it off from Stock in transit.
 * - cancel(): a draft just stops; a sent transfer gives each slice back to the
 *   very batch it left. A received transfer can't be cancelled: send it back.
 *
 * Needs per-branch stock on (shops.branch_stock_enabled): with one pool there
 * is nothing to move. A user kept to one branch sends only from it and receives
 * only into it; the owner and anyone on "All branches" can do either.
 */
final class StockTransfers
{
    /**
     * A new draft, or $transfer's lines and branches replaced while still a draft.
     *
     * @param  array<int, array{product_id: int|string, quantity: int|float|string}>  $lines
     */
    public static function draft(int $shopId, int $fromBranchId, int $toBranchId, array $lines, ?string $note, ?int $userId, ?StockTransfer $transfer = null): StockTransfer
    {
        self::assertOn($shopId);
        self::assertBranches($shopId, $fromBranchId, $toBranchId);
        self::assertMaySend($fromBranchId);

        $lines = self::cleanLines($shopId, $lines, $fromBranchId);

        return DB::transaction(function () use ($shopId, $fromBranchId, $toBranchId, $lines, $note, $userId, $transfer) {
            if ($transfer !== null) {
                $transfer = self::lock($transfer);

                if (! $transfer->isDraft()) {
                    throw ValidationException::withMessages(['transfer' => 'Only a draft can be changed. This one is '.strtolower($transfer->status->label()).'.']);
                }

                $transfer->lines()->delete();
                $transfer->update(['from_branch_id' => $fromBranchId, 'to_branch_id' => $toBranchId, 'note' => self::text($note)]);
            } else {
                $number = (int) StockTransfer::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1;
                $transfer = StockTransfer::create([
                    'shop_id' => $shopId,
                    'number' => $number,
                    'from_branch_id' => $fromBranchId,
                    'to_branch_id' => $toBranchId,
                    'status' => StockTransferStatus::Draft,
                    'note' => self::text($note),
                    'user_id' => $userId,
                ]);
            }

            foreach ($lines as $line) {
                $transfer->lines()->create([
                    'shop_id' => $shopId,
                    'product_id' => $line['product']->id,
                    'product_name' => $line['product']->name,
                    'unit' => $line['product']->unit,
                    'quantity' => $line['quantity'],
                ]);
            }

            return $transfer->fresh('lines');
        });
    }

    /** Takes every line out of the sending branch's batches: from now on the stock is on its way. */
    public static function send(StockTransfer $transfer, ?int $userId): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $userId) {
            $transfer = self::lock($transfer);

            if (! $transfer->isDraft()) {
                throw ValidationException::withMessages(['transfer' => 'This transfer was already '.strtolower($transfer->status->label()).'.']);
            }

            self::assertOn($transfer->shop_id);
            self::assertBranches($transfer->shop_id, $transfer->from_branch_id, $transfer->to_branch_id);
            self::assertMaySend($transfer->from_branch_id);

            return app(\App\Services\LowStockAlerts::class)->quietly(fn () => self::dispatch($transfer, $userId));
        });
    }

    /**
     * Round B, B4 (decision Q4): switching stock per branch on gathers the
     * shop's stock at Main. Everything $fromBranchId's batches hold goes there on
     * one transfer, sent and received at once, so it is split off its batches
     * keeping their dates and cost, logged and posted like any transfer, and
     * shows on the Transfers list. Archived branches too: before the switch a
     * branch could be archived holding stock. Null when it holds nothing.
     */
    public static function gatherAtMain(int $shopId, int $fromBranchId, int $mainId, ?int $userId, string $note): ?StockTransfer
    {
        self::assertOn($shopId);

        return DB::transaction(function () use ($shopId, $fromBranchId, $mainId, $userId, $note) {
            $held = StockIn::withoutGlobalScopes()
                ->where('shop_id', $shopId)
                ->where('branch_id', $fromBranchId)
                ->where('status', '!=', \App\Enums\RecordStatus::Cancelled->value)
                ->where('quantity_remaining', '>', 0)
                ->groupBy('product_id')
                ->orderBy('product_id')
                ->selectRaw('product_id, SUM(quantity_remaining) as held')
                ->pluck('held', 'product_id');

            if ($held->isEmpty()) {
                return null;
            }

            $number = (int) StockTransfer::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1;
            $transfer = StockTransfer::withoutGlobalScopes()->create([
                'shop_id' => $shopId,
                'number' => $number,
                'from_branch_id' => $fromBranchId,
                'to_branch_id' => $mainId,
                'status' => StockTransferStatus::Draft,
                'note' => self::text($note),
                'user_id' => $userId,
            ]);

            foreach (Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', $held->keys())->orderBy('id')->get() as $product) {
                $transfer->lines()->create([
                    'shop_id' => $shopId,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'unit' => $product->unit,
                    'quantity' => Quantity::normalize($held[$product->id]),
                ]);
            }

            app(\App\Services\LowStockAlerts::class)->quietly(fn () => self::dispatch(self::lock($transfer), $userId));

            return self::receive($transfer, [], null, $userId);
        });
    }

    /** send() past its checks: each line out of the sending branch's batches. Inside a transaction, $transfer locked. */
    private static function dispatch(StockTransfer $transfer, ?int $userId): StockTransfer
    {
        if ($transfer->lines->isEmpty()) {
            throw ValidationException::withMessages(['lines' => 'Add what to send first.']);
        }

        // On its way from the first line taken (StockTransfers::inTransit), for anything reading it meanwhile.
        $transfer->update(['status' => StockTransferStatus::Sent]);

        $today = BatchExpiry::today();
        $to = self::branchName($transfer->to_branch_id);
        $touched = [];

        // Products locked in id order, the same order every writer locks them in.
        foreach ($transfer->lines->sortBy('product_id') as $line) {
            $product = Product::whereKey($line->product_id)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(["lines.{$line->id}" => "{$line->product_name} no longer exists. Take it off the transfer."]);

            BranchStock::assertCovers($product, $line->quantity, $transfer->from_branch_id, "lines.{$line->id}");
            $allocations = ConsumeStockFifo::handle($product, $line->quantity, $transfer->from_branch_id);
            $movement = [];

            foreach ($allocations as $allocation) {
                $slice = $line->slices()->create([
                    'shop_id' => $transfer->shop_id,
                    'stock_in_id' => $allocation['stock_in_id'],
                    'quantity' => $allocation['quantity'],
                    'cost_price' => $allocation['cost_price'],
                ]);
                $movement[] = ['quantity' => Quantity::subtract(0, $slice->quantity), 'stock_in_id' => $slice->stock_in_id, 'cost_price' => $slice->cost_price, 'line_id' => $line->id, 'branch_id' => $transfer->from_branch_id];
            }

            StockMovements::move($product, Quantity::subtract(0, $line->quantity), StockMovementKind::TransferOut, $transfer, $today, $userId, $movement, $transfer->reference().' to '.$to);
            $touched[] = $product;
        }

        $transfer->update(['status' => StockTransferStatus::Sent, 'sent_on' => $today, 'sent_by' => $userId]);
        self::markStockValuation($transfer, $touched);

        return $transfer->fresh(['lines.slices']);
    }

    /**
     * Puts what arrived into the receiving branch. $received is line id =>
     * quantity that arrived; a line left out arrived in full. Anything short
     * needs a word on what happened ($shortNote), kept on each short line.
     *
     * @param  array<int|string, int|float|string|null>  $received
     */
    public static function receive(StockTransfer $transfer, array $received, ?string $shortNote, ?int $userId): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $received, $shortNote, $userId) {
            $transfer = self::lock($transfer);

            if (! $transfer->isSent()) {
                throw ValidationException::withMessages(['transfer' => $transfer->isDraft() ? 'Send this transfer before receiving it.' : 'This transfer is already '.strtolower($transfer->status->label()).'.']);
            }

            self::assertMayReceive($transfer->to_branch_id);
            $arrived = self::arrivedQuantities($transfer, $received);

            if (collect($arrived)->contains(fn ($quantity, $lineId) => Quantity::compare($quantity, $transfer->lines->firstWhere('id', $lineId)->quantity) < 0) && blank($shortNote)) {
                throw ValidationException::withMessages(['shortNote' => 'Some of it didn\'t arrive. Say what happened, so the shortage can be written off.']);
            }

            $today = BatchExpiry::today();
            $from = self::branchName($transfer->from_branch_id);
            $touched = [];

            foreach ($transfer->lines->sortBy('product_id') as $line) {
                $product = Product::whereKey($line->product_id)->lockForUpdate()->first();
                $left = $arrived[$line->id];
                $movement = [];

                foreach ($line->slices as $slice) {
                    $got = Quantity::compare($left, $slice->quantity) < 0 ? $left : Quantity::normalize($slice->quantity);
                    $left = Quantity::subtract($left, $got);
                    $batch = Quantity::compare($got, 0) > 0 && $product !== null ? self::landSlice($transfer, $line, $slice, $product, $got, $userId) : null;

                    $slice->update(['quantity_received' => $got, 'received_stock_in_id' => $batch?->id]);

                    if ($batch !== null) {
                        $movement[] = ['quantity' => $got, 'stock_in_id' => $batch->id, 'cost_price' => $slice->cost_price, 'line_id' => $line->id, 'branch_id' => $transfer->to_branch_id];
                    }
                }

                $short = Quantity::subtract($line->quantity, $arrived[$line->id]);
                $line->update([
                    'quantity_received' => $arrived[$line->id],
                    'note' => Quantity::compare($short, 0) > 0 ? mb_substr('Short '.$line->unit->amount($short).': '.trim((string) $shortNote), 0, 255) : null,
                ]);

                if ($product !== null && $movement !== []) {
                    StockMovements::move($product, $arrived[$line->id], StockMovementKind::TransferIn, $transfer, $today, $userId, $movement, $transfer->reference().' from '.$from);
                    $touched[] = $product;
                }
            }

            $transfer->update(['status' => StockTransferStatus::Received, 'received_on' => $today, 'received_by' => $userId]);
            self::markStockValuation($transfer, $touched);

            return $transfer->fresh(['lines.slices']);
        });
    }

    /** A draft stops; a sent transfer's stock goes back into the very batches it left. Never once received. */
    public static function cancel(StockTransfer $transfer, ?string $reason, ?int $userId): StockTransfer
    {
        return DB::transaction(function () use ($transfer, $reason, $userId) {
            $transfer = self::lock($transfer);

            if (! $transfer->status->canBeCancelled()) {
                throw ValidationException::withMessages(['cancelReason' => $transfer->isReceived()
                    ? 'This transfer has been received, so it can\'t be cancelled. To move the stock back, send it back on a new transfer.'
                    : 'This transfer is already cancelled.']);
            }

            self::assertMaySend($transfer->from_branch_id);

            if ($transfer->isSent() && blank($reason)) {
                throw ValidationException::withMessages(['cancelReason' => 'Say why it\'s being cancelled. Its stock goes back to '.self::branchName($transfer->from_branch_id).'.']);
            }

            $touched = [];

            if ($transfer->isSent()) {
                $today = BatchExpiry::today();

                foreach ($transfer->lines->sortBy('product_id') as $line) {
                    $product = Product::whereKey($line->product_id)->lockForUpdate()->first();
                    $movement = [];

                    foreach ($line->slices as $slice) {
                        $batch = StockIn::withoutGlobalScopes()->whereKey($slice->stock_in_id)->lockForUpdate()->firstOrFail();
                        $batch->increment('quantity_remaining', Quantity::normalize($slice->quantity));
                        $movement[] = ['quantity' => $slice->quantity, 'stock_in_id' => $batch->id, 'cost_price' => $slice->cost_price, 'line_id' => $line->id, 'branch_id' => $transfer->from_branch_id];
                    }

                    if ($product !== null && $movement !== []) {
                        StockMovements::move($product, $line->quantity, StockMovementKind::TransferCancelled, $transfer, $today, $userId, $movement, $transfer->reference().' cancelled'.(filled($reason) ? ': '.trim($reason) : ''));
                        $touched[] = $product;
                    }
                }
            }

            $transfer->update(['status' => StockTransferStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => self::text($reason)]);
            self::markStockValuation($transfer, $touched);

            return $transfer->fresh(['lines.slices']);
        });
    }

    /**
     * The transfer that split $batch, sent and not cancelled: its cost, stock
     * date and expiry now live on in another branch's batch too, so they are
     * fixed (UpdateStockIn, vendor invoices, import charges).
     */
    public static function splitting(StockIn $batch): ?StockTransfer
    {
        $lineIds = StockTransferSlice::withoutGlobalScopes()->where('stock_in_id', $batch->id)->select('stock_transfer_line_id');

        return StockTransfer::withoutGlobalScopes()
            ->whereIn('id', StockTransferLine::withoutGlobalScopes()->whereIn('id', $lineIds)->select('stock_transfer_id'))
            ->whereIn('status', [StockTransferStatus::Sent->value, StockTransferStatus::Received->value])
            ->orderBy('id')
            ->first();
    }

    /**
     * How much of $product is on its way between branches: on transfers sent
     * and not yet received. Out of every branch's stock and out of
     * products.stock_quantity, but still the shop's (LowStockAlerts).
     */
    public static function inTransit(Product $product): int|float
    {
        return Quantity::normalize(StockTransferLine::withoutGlobalScopes()
            ->where('product_id', $product->id)
            ->whereIn('stock_transfer_id', StockTransfer::withoutGlobalScopes()->where('shop_id', $product->shop_id)->where('status', StockTransferStatus::Sent->value)->select('id'))
            ->sum('quantity'));
    }

    /** The open transfer out of or into $branchId, if any: it has to be received or cancelled first. */
    public static function openFor(int $branchId): ?StockTransfer
    {
        return StockTransfer::withoutGlobalScopes()->touching($branchId)->where('status', StockTransferStatus::Sent->value)->orderBy('id')->first();
    }

    // ── Internals ─────────────────────────────────────────────────────

    /**
     * One slice arriving: a batch split off the one it left, or, from opening
     * stock, the receiving branch's own opening stock.
     */
    private static function landSlice(StockTransfer $transfer, StockTransferLine $line, StockTransferSlice $slice, Product $product, int|float $quantity, ?int $userId): StockIn
    {
        $source = StockIn::withoutGlobalScopes()->whereKey($slice->stock_in_id)->firstOrFail();

        if ($source->isOpening()) {
            return OpeningStock::add($product, $quantity, $transfer->to_branch_id);
        }

        return StockIn::withoutGlobalScopes()->create([
            'shop_id' => $transfer->shop_id,
            'branch_id' => $transfer->to_branch_id,
            'product_id' => $product->id,
            'product_name' => $source->product_name,
            'user_id' => $userId,
            'quantity' => $quantity,
            'unit' => $source->unit,
            'cost_price' => $slice->cost_price,
            'selling_price' => $source->selling_price,
            'quantity_remaining' => $quantity,
            'total_cost' => $slice->cost_price !== null ? Quantity::money($slice->cost_price, $quantity) : null,
            // Nothing was bought, so nothing is owed: the transfer posts its value (StockTransferBuilder).
            'payment_status' => PaymentStatus::Paid,
            'amount_paid' => 0,
            'stock_date' => $source->stock_date->toDateString(),
            'expiry_date' => $source->expiry_date?->toDateString(),
            'batch_number' => $source->batch_number,
            'note' => 'From '.self::branchName($transfer->from_branch_id).' on '.$transfer->reference(),
            'origin' => StockInOrigin::Transfer,
            'parent_stock_in_id' => $source->id,
            'stock_transfer_line_id' => $line->id,
        ]);
    }

    /**
     * @param  array<int|string, int|float|string|null>  $received
     * @return array<int, int|float> line id => what arrived
     */
    private static function arrivedQuantities(StockTransfer $transfer, array $received): array
    {
        $arrived = [];

        foreach ($transfer->lines as $line) {
            $value = $received[$line->id] ?? null;

            if ($value === null || $value === '') {
                $arrived[$line->id] = Quantity::normalize($line->quantity);

                continue;
            }

            if (! is_numeric($value) || (float) $value < 0) {
                throw ValidationException::withMessages(["received.{$line->id}" => "Enter how much of {$line->product_name} arrived."]);
            }

            if (Quantity::compare($value, 0) > 0) {
                $line->unit->assertQuantity($value, "received.{$line->id}", $line->product_name);
            }

            if (Quantity::compare($value, $line->quantity) > 0) {
                throw ValidationException::withMessages(["received.{$line->id}" => 'Only '.$line->quantityLabel()." of {$line->product_name} was sent."]);
            }

            $arrived[$line->id] = Quantity::normalize($value);
        }

        return $arrived;
    }

    /**
     * @return list<array{product: Product, quantity: int|float}>
     */
    private static function cleanLines(int $shopId, array $lines, int $fromBranchId): array
    {
        $merged = [];

        foreach ($lines as $index => $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $quantity = $line['quantity'] ?? null;

            if ($productId === 0 || $quantity === null || $quantity === '') {
                continue;
            }

            $product = Product::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey($productId)->first()
                ?? throw ValidationException::withMessages(["lines.{$index}" => 'That product isn\'t part of this shop.']);

            if (! is_numeric($quantity) || Quantity::compare($quantity, 0) <= 0) {
                throw ValidationException::withMessages(["lines.{$index}" => "Enter how much {$product->name} to send."]);
            }

            $product->unit->assertQuantity($quantity, "lines.{$index}", $product->name);
            $merged[$productId] ??= ['product' => $product, 'quantity' => 0, 'index' => $index];
            $merged[$productId]['quantity'] = Quantity::add($merged[$productId]['quantity'], $quantity);
        }

        if ($merged === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one product to send.']);
        }

        foreach ($merged as $line) {
            BranchStock::assertCovers($line['product'], $line['quantity'], $fromBranchId, 'lines.'.$line['index']);
        }

        return array_values(array_map(fn (array $line) => ['product' => $line['product'], 'quantity' => $line['quantity']], $merged));
    }

    private static function assertOn(int $shopId): void
    {
        if (! BranchStock::isOn($shopId)) {
            throw ValidationException::withMessages(['transfer' => 'This shop keeps one stock for all its branches, so there is nothing to transfer. Stock per branch has to be switched on first.']);
        }
    }

    private static function assertBranches(int $shopId, int $fromBranchId, int $toBranchId): void
    {
        $active = BranchContext::current()->branchesFor($shopId)->pluck('id')->map(fn ($id) => (int) $id);

        if (! $active->contains($fromBranchId)) {
            throw ValidationException::withMessages(['fromBranchId' => 'Choose an active branch to send from.']);
        }

        if (! $active->contains($toBranchId)) {
            throw ValidationException::withMessages(['toBranchId' => 'Choose an active branch to send to.']);
        }

        if ($fromBranchId === $toBranchId) {
            throw ValidationException::withMessages(['toBranchId' => 'Send it to a different branch from the one it leaves.']);
        }
    }

    /** Someone kept to one branch sends (and cancels) only that branch's stock. */
    private static function assertMaySend(int $fromBranchId): void
    {
        $own = BranchContext::current()->restrictedBranchId();

        if ($own !== null && $own !== $fromBranchId) {
            throw ValidationException::withMessages(['fromBranchId' => 'You can only send stock from your own branch, '.self::branchName($own).'.']);
        }
    }

    /** Someone kept to one branch receives only into it. */
    private static function assertMayReceive(int $toBranchId): void
    {
        $own = BranchContext::current()->restrictedBranchId();

        if ($own !== null && $own !== $toBranchId) {
            throw ValidationException::withMessages(['transfer' => 'Only '.self::branchName($toBranchId).' can receive this transfer.']);
        }
    }

    private static function lock(StockTransfer $transfer): StockTransfer
    {
        return StockTransfer::withoutGlobalScopes()->whereKey($transfer->id)->lockForUpdate()->firstOrFail()->load('lines.slices');
    }

    private static function branchName(int $branchId): string
    {
        return Branch::withoutGlobalScopes()->whereKey($branchId)->value('name') ?? 'another branch';
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 500);
    }

    /**
     * Stock that left or came back to opening stock changes what the ledger's
     * ProductStockBuilder counts, and the stock moved here without the product
     * being saved: re-post it. With the ledger off this writes nothing.
     *
     * @param  list<Product>  $products
     */
    private static function markStockValuation(StockTransfer $transfer, array $products): void
    {
        if ($products === [] || ! app(LedgerGate::class)->isPosting($transfer->shop_id)) {
            return;
        }

        $transfer->load('lines.slices');
        $openingIds = StockIn::withoutGlobalScopes()->whereIn('product_id', array_map(fn (Product $product) => $product->id, $products))->opening()->pluck('id');
        $fromOpening = $transfer->lines->filter(fn (StockTransferLine $line) => $line->slices->whereIn('stock_in_id', $openingIds->all())->isNotEmpty());

        foreach ($fromOpening->pluck('product_id')->unique() as $productId) {
            LedgerOutbox::mark($transfer->shop_id, 'product_stock', (int) $productId);
        }
    }
}
