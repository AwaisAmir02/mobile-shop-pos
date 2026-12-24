<?php

namespace App\Actions;

use App\Enums\AlterationStatus;
use App\Enums\SaleLineKind;
use App\Models\Alteration;
use App\Models\Customer;
use App\Models\Sale;
use App\Support\BatchExpiry;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clothing alterations (RetailTool::Alterations): a garment comes in with what
 * to do, a charge and a pickup date; it's marked ready (and the customer told
 * from the shop's own WhatsApp); it's collected by billing the charge as one
 * line on an ordinary sale, so what isn't paid then is a due like any other.
 * Cancelling that sale makes the alteration ready again, to bill afresh.
 */
class Alterations
{
    public static function create(Customer $customer, string $description, float $charge, string $receivedOn, ?string $pickupOn, ?int $userId): Alteration
    {
        $description = trim($description);

        if ($description === '') {
            throw ValidationException::withMessages(['description' => 'Say what needs altering.']);
        }

        if ($charge < 0) {
            throw ValidationException::withMessages(['charge' => 'The charge can\'t be below zero.']);
        }

        if ($pickupOn !== null && $pickupOn < $receivedOn) {
            throw ValidationException::withMessages(['pickupOn' => 'Pickup can\'t be before the day it came in.']);
        }

        return Alteration::create([
            'shop_id' => $customer->shop_id,
            'customer_id' => $customer->id,
            'description' => mb_substr($description, 0, 255),
            'charge' => round($charge, 2),
            'received_on' => $receivedOn,
            'pickup_on' => $pickupOn,
            'status' => AlterationStatus::Received,
            'user_id' => $userId,
        ]);
    }

    public static function markReady(Alteration $alteration): Alteration
    {
        return DB::transaction(function () use ($alteration) {
            $alteration = self::lockOpen($alteration);
            $alteration->update(['status' => AlterationStatus::Ready, 'ready_at' => now()]);

            return $alteration;
        });
    }

    /**
     * Handed over: the charge billed to the customer as one line. Paid now in
     * full, in part or not at all (the rest is on their account).
     */
    public static function collect(Alteration $alteration, float $amountPaid, ?string $method, ?int $shopAccountId, ?int $userId): Sale
    {
        return DB::transaction(function () use ($alteration, $amountPaid, $method, $shopAccountId, $userId) {
            $alteration = self::lockOpen($alteration);
            $charge = round((float) $alteration->charge, 2);
            $paid = $method === null ? 0.0 : round($amountPaid, 2);

            if ($paid < 0 || $paid > $charge + 0.009) {
                throw ValidationException::withMessages(['amountPaid' => 'The charge is Rs '.number_format($charge, 2).'.']);
            }

            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: 0,
                customerId: $alteration->customer_id,
                userId: $userId,
                saleDate: BatchExpiry::today(),
                amountPaid: $paid,
                shopId: $alteration->shop_id,
                attributes: ['branch_id' => $alteration->branch_id],
                paymentMethod: $paid > 0 ? $method : null,
                shopAccountId: $paid > 0 ? $shopAccountId : null,
                services: [[
                    'kind' => SaleLineKind::Custom->value,
                    'name' => mb_substr('Alteration ('.$alteration->reference().'): '.$alteration->description, 0, 255),
                    'unit_price' => (string) $charge,
                    'quantity' => 1,
                    'discount' => '0',
                ]],
            );

            $alteration->update(['status' => AlterationStatus::Collected, 'collected_at' => now(), 'sale_id' => $sale->id]);

            return $sale;
        });
    }

    public static function cancel(Alteration $alteration): void
    {
        DB::transaction(function () use ($alteration) {
            self::lockOpen($alteration)->update(['status' => AlterationStatus::Cancelled, 'cancelled_at' => now()]);
        });
    }

    /** CancelSale on an alteration's bill (ServiceLines::cancelWith): ready again, to bill afresh. */
    public static function billCancelled(Sale $sale): void
    {
        Alteration::withoutGlobalScopes()->where('sale_id', $sale->id)->update([
            'status' => AlterationStatus::Ready->value,
            'sale_id' => null,
            'collected_at' => null,
        ]);
    }

    /** "Your alteration is ready", from the shop's own WhatsApp; null for a number that can't take one. */
    public static function readyLink(Alteration $alteration, string $shopName): ?string
    {
        $number = PhoneNumber::normalize((string) $alteration->customer?->phone);

        if ($number === null) {
            return null;
        }

        $text = 'Assalam o Alaikum '.$alteration->customer->name.', your alteration ('.$alteration->reference().') at '.$shopName.' is ready for pickup.'
            .((float) $alteration->charge > 0 ? ' The charge is Rs '.number_format((float) $alteration->charge, 0).'.' : '').' Thank you!';

        return 'https://wa.me/'.$number.'?text='.rawurlencode($text);
    }

    protected static function lockOpen(Alteration $alteration): Alteration
    {
        $alteration = Alteration::withoutGlobalScopes()->whereKey($alteration->id)->lockForUpdate()->firstOrFail();

        if (! $alteration->status->isOpen()) {
            throw ValidationException::withMessages(['alteration' => 'This alteration is '.mb_strtolower($alteration->status->label()).'.']);
        }

        return $alteration;
    }
}
