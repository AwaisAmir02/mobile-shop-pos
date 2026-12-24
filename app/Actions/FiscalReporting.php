<?php

namespace App\Actions;

use App\Enums\ConnectionStatus;
use App\Enums\FiscalKind;
use App\Enums\FiscalStatus;
use App\Fiscal\FiscalBill;
use App\Fiscal\FiscalException;
use App\Fiscal\FiscalResult;
use App\Fiscal\TaxRules;
use App\Models\FiscalSubmission;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\TaxAuthorityConnection;
use Illuminate\Support\Facades\DB;

/**
 * Reports a shop's sales tax invoices to the authority it is connected to
 * (TaxRules::reportsTo, through its own TaxAuthorityConnection).
 *
 * A taxed bill is queued with the sale and sent the moment the sale is
 * saved, so the receipt can print the authority's number and QR code.
 * When the authority can't be reached it waits and is sent again by
 * fiscal:send (every minute); when the authority, or a check here, turns
 * it down, it waits for the shop to fix what it says and send it again.
 * Cancelling a reported bill sends its reversal.
 *
 * A shop with no connection keeps working on its own sales tax settings
 * alone: nothing is queued.
 */
class FiscalReporting
{
    /** Minutes to wait before sending again, by how many tries have failed. */
    public const BACKOFF = [1, 5, 15, 60];

    public static function connectionFor(Shop $shop): ?TaxAuthorityConnection
    {
        $authority = TaxRules::reportsTo($shop);

        if ($authority === null || TaxRules::provider($authority) === null) {
            return null;
        }

        $connection = TaxAuthorityConnection::withoutGlobalScopes()->where('shop_id', $shop->id)->where('authority', $authority->value)->first();

        return $connection?->isActive() ? $connection : null;
    }

    /** Called with the sale, inside its transaction: queue the bill and send it once the sale is saved. */
    public static function record(Sale $sale): void
    {
        if ((float) $sale->tax_amount <= 0 || ($connection = self::connectionFor($sale->shop ?? Shop::findOrFail($sale->shop_id))) === null) {
            return;
        }

        $submission = FiscalSubmission::create([
            'shop_id' => $sale->shop_id,
            'sale_id' => $sale->id,
            'authority' => $connection->authority,
            'kind' => FiscalKind::Invoice,
            'environment' => $connection->environment(),
            'status' => FiscalStatus::Pending,
        ]);

        DB::afterCommit(fn () => self::attempt($submission->id));
    }

    /** Called with the cancellation, inside its transaction. */
    public static function reverse(Sale $sale, ?string $reason): void
    {
        $invoice = FiscalSubmission::withoutGlobalScopes()->where('sale_id', $sale->id)->where('kind', FiscalKind::Invoice->value)->first();

        if ($invoice === null) {
            return;
        }

        // Never reported: there is nothing at the authority to reverse.
        if ($invoice->status !== FiscalStatus::Accepted) {
            $invoice->delete();

            return;
        }

        $reversal = FiscalSubmission::withoutGlobalScopes()->firstOrCreate(
            ['sale_id' => $sale->id, 'kind' => FiscalKind::Reversal->value],
            ['shop_id' => $sale->shop_id, 'authority' => $invoice->authority, 'environment' => $invoice->environment, 'status' => FiscalStatus::Pending,
                'payload' => ['reason' => $reason]],
        );

        DB::afterCommit(fn () => self::attempt($reversal->id));
    }

    /** The shop fixed what was wrong (or the authority is back): send it again now. */
    public static function resend(FiscalSubmission $submission): FiscalSubmission
    {
        if ($submission->status === FiscalStatus::Rejected || $submission->status === FiscalStatus::Pending) {
            $submission->forceFill(['status' => FiscalStatus::Pending, 'next_attempt_at' => null])->save();
            self::attempt($submission->id);
        }

        return $submission->fresh();
    }

    /** fiscal:send: everything waiting whose time has come. Returns how many were tried. */
    public static function sendDue(int $limit = 50): int
    {
        $ids = FiscalSubmission::withoutGlobalScopes()->where('status', FiscalStatus::Pending->value)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit($limit)->pluck('id');

        $ids->each(fn (int $id) => self::attempt($id));

        return $ids->count();
    }

    public static function attempt(int $submissionId): void
    {
        // Claim it, so the sale's own request and fiscal:send never send the same bill twice.
        $claimed = FiscalSubmission::withoutGlobalScopes()->whereKey($submissionId)->where('status', FiscalStatus::Pending->value)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update(['next_attempt_at' => now()->addMinutes(2)]);

        if ($claimed === 0) {
            return;
        }

        $submission = FiscalSubmission::withoutGlobalScopes()->find($submissionId);
        $sale = $submission ? Sale::withoutGlobalScopes()->find($submission->sale_id) : null;

        if ($submission === null || $sale === null) {
            return;
        }

        $connection = TaxAuthorityConnection::withoutGlobalScopes()->where('shop_id', $submission->shop_id)
            ->where('authority', $submission->authority->value)->first();

        if ($connection === null || ! $connection->isActive()) {
            $submission->forceFill(['status' => FiscalStatus::Rejected, 'error' => 'The '.$submission->authority->label().' connection was removed. Connect it again to send this bill.'])->save();

            return;
        }

        $provider = TaxRules::provider($submission->authority);
        $reversal = $submission->kind === FiscalKind::Reversal;

        try {
            $bill = FiscalBill::of($sale);
            $payload = $reversal
                ? $provider->reversalPayload($bill, $connection, (string) $sale->fiscal_invoice_no, $submission->payload['reason'] ?? $sale->cancel_reason)
                : $provider->invoicePayload($bill, $connection);
        } catch (FiscalException $e) {
            $submission->forceFill(['status' => FiscalStatus::Rejected, 'error' => $e->getMessage()])->save();

            return;
        }

        if ($payload === null) {
            $submission->forceFill(['status' => FiscalStatus::Manual, 'error' => $submission->authority->label().'\'s system has no way to cancel a reported bill. '
                .'Record the cancellation of '.$sale->fiscal_invoice_no.' through your licensed integrator or IRIS.'])->save();

            return;
        }

        self::settle($submission, $sale, $connection, $payload, $provider->send($connection, $payload, $reversal));
    }

    /** @param  array<string, mixed>  $payload  as sent, without the credentials */
    protected static function settle(FiscalSubmission $submission, Sale $sale, TaxAuthorityConnection $connection, array $payload, FiscalResult $result): void
    {
        $attempts = $submission->attempts + 1;
        $base = ['payload' => $payload, 'response' => $result->response, 'attempts' => $attempts];

        if ($result->accepted) {
            $submission->forceFill($base + ['status' => FiscalStatus::Accepted, 'fiscal_number' => $result->number, 'qr_text' => $result->qr,
                'error' => null, 'sent_at' => now(), 'next_attempt_at' => null])->save();
            $connection->forceFill(['status' => ConnectionStatus::Connected, 'verified_at' => now(), 'last_error' => null])->save();

            if ($submission->kind === FiscalKind::Invoice) {
                $sale->forceFill(['fiscal_invoice_no' => $result->number, 'fiscal_authority' => $submission->authority, 'fiscal_qr' => $result->qr])->save();

                // Cancelled while it was on its way: the authority now holds it, so reverse it.
                if ($sale->isCancelled()) {
                    self::reverse($sale, $sale->cancel_reason);
                }
            }

            return;
        }

        if ($result->retry) {
            $wait = self::BACKOFF[min($attempts, count(self::BACKOFF)) - 1];
            $submission->forceFill($base + ['status' => FiscalStatus::Pending, 'error' => $result->error, 'next_attempt_at' => now()->addMinutes($wait)])->save();

            return;
        }

        $submission->forceFill($base + ['status' => FiscalStatus::Rejected, 'error' => $result->error, 'next_attempt_at' => null])->save();

        if ($result->credentialsRefused) {
            $connection->forceFill(['status' => ConnectionStatus::Error, 'last_error' => $result->error])->save();
        }
    }
}
