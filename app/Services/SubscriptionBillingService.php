<?php

namespace App\Services;

use App\Enums\SubscriptionInvoiceStatus;
use App\Models\Shop;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class SubscriptionBillingService
{
    /**
     * plan_id and plan_type are given only for a plan-change invoice, whose
     * billing interval is the new plan's rather than the shop's current one.
     *
     * items is the itemised list (see SubscriptionInvoice::lines()); left
     * out, the invoice is one line for the whole amount.
     *
     * @param  array{period_start: string, months: int, amount: float|string, discount?: float|string|null, notes?: ?string, plan_id?: ?int, plan_type?: ?string, items?: ?array}  $data
     */
    public function create(Shop $shop, array $data, ?int $userId, ?string $paidAt = null): SubscriptionInvoice
    {
        return DB::transaction(function () use ($shop, $data, $userId, $paidAt) {
            $start = Carbon::parse($data['period_start'])->startOfDay();
            $months = (int) $data['months'];
            $amount = (float) $data['amount'];
            $discount = (float) ($data['discount'] ?? 0);
            $paid = $paidAt !== null;

            $invoice = SubscriptionInvoice::create([
                'shop_id' => $shop->id,
                'plan_id' => $data['plan_id'] ?? null,
                'invoice_number' => $this->nextInvoiceNumber(),
                'plan_type' => $data['plan_type'] ?? $shop->plan_type?->value ?? 'monthly',
                'period_start' => $start->toDateString(),
                'months' => $months,
                'period_end' => SubscriptionInvoice::periodEndFor($start, $months)->toDateString(),
                'amount' => $amount,
                'discount' => $discount,
                'total' => SubscriptionInvoice::totalFor($amount, $discount),
                'items' => $data['items'] ?? null,
                'status' => $paid ? SubscriptionInvoiceStatus::Paid : SubscriptionInvoiceStatus::Unpaid,
                'paid_at' => $paid ? Carbon::parse($paidAt)->toDateString() : null,
                'notes' => $this->nullable($data['notes'] ?? null),
                'created_by' => $userId,
            ]);

            return $invoice;
        });
    }

    /**
     * Keeps what is printed and what is asked for in step with the amount:
     * - items given replace the invoice's lines;
     * - otherwise an itemised invoice of one line has that line set to the new
     *   amount; with several lines there is no one right line to change, so
     *   they are left and SubscriptionInvoice::linesDisagree() tells the caller;
     * - an open payment for the invoice (not yet confirmed) asks for the new total.
     *
     * @param  array{period_start: string, months: int, amount: float|string, discount?: float|string|null, notes?: ?string, items?: array}  $data
     */
    public function update(SubscriptionInvoice $invoice, array $data): SubscriptionInvoice
    {
        if ($invoice->isCancelled()) {
            throw new \RuntimeException('A cancelled invoice cannot be edited.');
        }

        $start = Carbon::parse($data['period_start'])->startOfDay();
        $months = (int) $data['months'];
        $amount = round((float) $data['amount'], 2);
        $discount = (float) ($data['discount'] ?? 0);
        $total = SubscriptionInvoice::totalFor($amount, $discount);

        $items = $data['items'] ?? $invoice->items;

        if (! array_key_exists('items', $data) && is_array($items) && count($items) === 1) {
            $items[0]['amount'] = $amount;
        }

        return DB::transaction(function () use ($invoice, $start, $months, $amount, $discount, $total, $items, $data) {
            $invoice->update([
                'period_start' => $start->toDateString(),
                'months' => $months,
                'period_end' => SubscriptionInvoice::periodEndFor($start, $months)->toDateString(),
                'amount' => $amount,
                'discount' => $discount,
                'total' => $total,
                'items' => $items,
                'notes' => $this->nullable($data['notes'] ?? null),
            ]);

            SubscriptionPayment::where('subscription_invoice_id', $invoice->id)->open()->update(['amount' => $total]);

            return $invoice->fresh();
        });
    }

    public function markPaid(SubscriptionInvoice $invoice, ?string $paidAt = null): SubscriptionInvoice
    {
        $this->guardNotCancelled($invoice);

        $invoice->update([
            'status' => SubscriptionInvoiceStatus::Paid,
            'paid_at' => Carbon::parse($paidAt ?? now())->toDateString(),
        ]);

        return $invoice->fresh();
    }

    public function markUnpaid(SubscriptionInvoice $invoice): SubscriptionInvoice
    {
        $this->guardNotCancelled($invoice);

        $invoice->update([
            'status' => SubscriptionInvoiceStatus::Unpaid,
            'paid_at' => null,
        ]);

        return $invoice->fresh();
    }

    public function cancel(SubscriptionInvoice $invoice, string $reason): SubscriptionInvoice
    {
        $this->guardNotCancelled($invoice);

        $invoice->update([
            'status' => SubscriptionInvoiceStatus::Cancelled,
            'cancelled_at' => now(),
            'cancel_reason' => $reason,
        ]);

        return $invoice->fresh();
    }

    /**
     * A counter row per calendar year, incremented under a row lock inside
     * the caller's transaction. Numbers are only ever moved forward, so a
     * cancelled invoice keeps its number and a rolled-back create leaves no gap
     * behind a number that was issued.
     */
    protected function nextInvoiceNumber(): string
    {
        $year = (int) now()->format('Y');

        DB::table('billing_number_sequences')->insertOrIgnore(['year' => $year, 'last_number' => 0]);

        $current = DB::table('billing_number_sequences')->where('year', $year)->lockForUpdate()->value('last_number');
        $next = (int) $current + 1;

        DB::table('billing_number_sequences')->where('year', $year)->update(['last_number' => $next]);

        return sprintf('%s-%d-%04d', config('branding.invoice_prefix'), $year, $next);
    }

    protected function guardNotCancelled(SubscriptionInvoice $invoice): void
    {
        if ($invoice->isCancelled()) {
            throw new \RuntimeException('A cancelled invoice cannot change status.');
        }
    }

    protected function nullable(?string $value): ?string
    {
        $trimmed = $value !== null ? trim($value) : '';

        return $trimmed !== '' ? $trimmed : null;
    }
}
