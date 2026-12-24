<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Enums\PickupStatus;
use App\Enums\RecordStatus;
use App\Enums\SaleLineKind;
use App\Enums\SaleSource;
use App\Models\Consignment;
use App\Models\ConsignmentEvent;
use App\Models\Pickup;
use App\Models\CourierCity;
use App\Models\Customer;
use App\Models\RateCard;
use App\Models\Sale;
use App\Models\ShipperAccount;
use App\Models\ShipperPayout;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\CourierCharges;
use App\Support\CourierNetwork;
use App\Support\PhoneNumber;
use App\Support\SalesTax;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A courier's parcels (Courier group C1): booking, changing, receiving at the
 * office, cancelling. Every change of status goes through move(), which locks
 * the parcel and writes its history line, so the two can't disagree.
 *
 * A shipper with an account pays on delivery or return, by their terms
 * (ShipperBilling). A walk-in has no account to charge later or to pay COD
 * to: they pay at booking and can't send COD.
 */
class Consignments
{
    private const DUPLICATE_KEY = 1062;

    /** The most COD, weight and pieces one parcel can have: above these it's almost always a slip of the finger. */
    public const MAX_COD = 1000000;

    public const MAX_GRAMS = 1000000;

    /**
     * @param  array<string, mixed>  $data  customer_id (null: walk-in), sender_name, sender_phone, receiver_name, receiver_phone, receiver_address,
     *     city_id, reference, api_reference (ShipperBookings: unique per shipper), contents, pieces, weight_kg, length_cm, width_cm, height_cm, cod_amount, special_instructions
     * @param  array{0: ?string, 1: ?int}  $payment  how a walk-in paid: SalePaymentMethod value and shop account id
     */
    public static function book(Shop $shop, array $data, ?int $userId, array $payment = [null, null]): Consignment
    {
        $fields = self::check($shop, $data);
        $codes = ShipperAccounts::codesFor($shop, $fields['customer_id'], $data);

        return DB::transaction(function () use ($shop, $data, $fields, $codes, $userId, $payment) {
            $parcel = self::createNumbered($shop, $fields + $codes + self::branches($shop, $fields) + [
                'api_reference' => $data['api_reference'] ?? null, 'is_reverse' => (bool) ($data['is_reverse'] ?? false), 'user_id' => $userId,
            ]);
            self::log($parcel, null, $userId);

            if ($parcel->isWalkIn()) {
                self::takeWalkInPayment($shop, $parcel, $userId, $payment);
            }

            return $parcel;
        });
    }

    /** Before anyone sets out with it. The price is worked out again; a walk-in's is already paid, so it can't change. */
    public static function update(Consignment $parcel, array $data): Consignment
    {
        return DB::transaction(function () use ($parcel, $data) {
            $parcel = self::locked($parcel);

            if (! $parcel->isStillOurs()) {
                throw ValidationException::withMessages(['receiver_name' => 'This parcel has already gone out, so its details can\'t be changed.']);
            }

            $fields = self::check(Shop::findOrFail($parcel->shop_id), ['customer_id' => $parcel->customer_id] + $data, $parcel);

            if ($parcel->isWalkIn() && round($fields['delivery_charge'] + $fields['fuel_charge'], 2) !== round((float) $parcel->charged_amount, 2)) {
                throw ValidationException::withMessages(['weight_kg' => 'This would change the price, and the sender has already paid. Cancel this booking and book it again.']);
            }

            unset($fields['customer_id'], $fields['status']);
            $parcel->update($fields + (CourierNetwork::usedBy($parcel->shop_id) ? ['destination_branch_id' => self::deliveringBranch($parcel->shop_id, $fields['courier_city_id'])] : []));

            return $parcel;
        });
    }

    /** Scanned in at the office: from a pickup, a shipper who dropped it off, or a rider who brought it back. */
    public static function receive(Consignment $parcel, ?int $userId): Consignment
    {
        // A network's branch takes in whatever turns up at its door, from another branch too.
        if (CourierNetwork::usedBy($parcel->shop_id)) {
            return ParcelHubs::arrive($parcel, BranchContext::current()->recordingBranchIdFor($parcel->shop_id), $userId);
        }

        if (! in_array($parcel->status, [ConsignmentStatus::Booked, ConsignmentStatus::PickedUp, ConsignmentStatus::Attempted], true)) {
            throw ValidationException::withMessages(['scan' => $parcel->tracking_number.' is '.mb_strtolower($parcel->status->label()).'.']);
        }

        return self::move($parcel, ConsignmentStatus::AtOffice, null, $userId);
    }

    /** Only while it's still with the courier. A walk-in's payment is cancelled with it: hand the money back. */
    public static function cancel(Consignment $parcel, ?int $userId, ?string $reason): Consignment
    {
        return DB::transaction(function () use ($parcel, $userId, $reason) {
            $parcel = self::locked($parcel);

            if (! $parcel->isStillOurs()) {
                throw ValidationException::withMessages(['cancel' => 'Only a parcel that hasn\'t gone out yet can be cancelled. Send this one back to the shipper instead.']);
            }

            $parcel = self::move($parcel, ConsignmentStatus::Cancelled, $reason, $userId, ['cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => filled($reason) ? mb_substr($reason, 0, 255) : null, 'api_reference' => null, 'charged_amount' => null, 'charged_on' => null]);
            // A reverse pickup's call at the buyer's door goes with it.
            Pickup::withoutGlobalScopes()->where('consignment_id', $parcel->id)->where('status', PickupStatus::Scheduled->value)
                ->update(['status' => PickupStatus::Cancelled->value, 'cancelled_at' => now()]);

            if ($parcel->sale_id !== null && ($sale = Sale::withoutGlobalScopes()->find($parcel->sale_id)) !== null && ! $sale->isCancelled()) {
                CancelSale::handle($sale, $userId, 'Parcel '.$parcel->tracking_number.' cancelled');
            }

            return $parcel;
        });
    }

    /** Lost or damaged beyond delivering: no charge, no COD. What the courier pays the shipper for it is their own arrangement (an expense). */
    public static function markLost(Consignment $parcel, ?int $userId, ?string $note): Consignment
    {
        if (blank($note)) {
            throw ValidationException::withMessages(['note' => 'Say what happened to it.']);
        }

        if ($parcel->status->isFinal() || $parcel->run_sheet_id !== null || $parcel->status === ConsignmentStatus::OutForDelivery) {
            throw ValidationException::withMessages(['note' => 'This parcel is '.mb_strtolower($parcel->status->label()).'. A rider\'s parcel is closed on their run sheet first.']);
        }

        if ($parcel->missing_since === null && ($parcel->courier_bag_id !== null || $parcel->courier_manifest_id !== null)) {
            throw ValidationException::withMessages(['note' => 'This parcel is travelling between your branches. Close its trip, or open its bag, first.']);
        }

        return self::move($parcel, ConsignmentStatus::Lost, $note, $userId, ['courier_bag_id' => null, 'courier_manifest_id' => null, 'missing_since' => null]);
    }

    /**
     * The one way a parcel's status changes: locked, with its history line.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function move(Consignment $parcel, ConsignmentStatus $to, ?string $note, ?int $userId, array $attributes = []): Consignment
    {
        return DB::transaction(function () use ($parcel, $to, $note, $userId, $attributes) {
            $from = $parcel->status;
            $parcel = self::locked($parcel);

            // Someone else moved it between this screen loading and the button: never applied twice.
            if ($parcel->status !== $from) {
                throw ValidationException::withMessages(['parcel' => $parcel->tracking_number.' is already '.mb_strtolower($parcel->status->label()).'.']);
            }

            $parcel->update($attributes + ['status' => $to]);
            self::log($parcel, $note, $userId);

            return $parcel;
        });
    }

    /**
     * move() for a bag or a whole trip at once (Courier Network), in three
     * queries however many parcels there are. One going back to its shipper
     * keeps that status. The caller has locked and checked them; the model
     * events this skips only post COD, which no parcel on the road has yet.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $attributes
     */
    public static function moveMany(array $ids, ConsignmentStatus $to, string $note, ?int $userId, array $attributes): void
    {
        foreach (array_chunk($ids, 1000) as $chunk) {
            Consignment::withoutGlobalScopes()->whereIn('id', $chunk)->where('status', '!=', ConsignmentStatus::Returning->value)->update(['status' => $to->value]);
            Consignment::withoutGlobalScopes()->whereIn('id', $chunk)->update($attributes);
            DB::table('consignment_events')->insertUsing(
                ['shop_id', 'consignment_id', 'status', 'note', 'user_id', 'created_at'],
                DB::table('consignments')->whereIn('id', $chunk)->orderBy('id')->selectRaw('shop_id, id, status, ?, ?, ?', [mb_substr($note, 0, 255), $userId, now()->toDateTimeString()]),
            );
        }
    }

    /** A line in its history that isn't a change of status. */
    public static function log(Consignment $parcel, ?string $note, ?int $userId): void
    {
        ConsignmentEvent::create(['shop_id' => $parcel->shop_id, 'consignment_id' => $parcel->id, 'status' => $parcel->status, 'note' => filled($note) ? mb_substr(trim($note), 0, 255) : null, 'user_id' => $userId]);
    }

    /**
     * Called by CancelSale (ServiceLines::cancelWith). A walk-in's receipt goes only with its parcel and a payout's bill
     * only with the payout; a monthly invoice's parcels wait to be billed again.
     */
    public static function billCancelled(Sale $sale): void
    {
        if ($sale->source !== SaleSource::Courier) {
            return;
        }

        $payout = ShipperPayout::withoutGlobalScopes()->where('sale_id', $sale->id)->where('status', '!=', RecordStatus::Cancelled->value)->first();

        if ($payout !== null) {
            throw ValidationException::withMessages(['cancelReason' => 'These charges were taken off payout '.$payout->number().'. Cancel that payout under COD Cash instead.']);
        }

        $parcel = Consignment::withoutGlobalScopes()->where('sale_id', $sale->id)->whereNull('customer_id')->where('status', '!=', ConsignmentStatus::Cancelled->value)->first();

        if ($parcel !== null) {
            throw ValidationException::withMessages(['cancelReason' => 'This is the receipt for parcel '.$parcel->tracking_number.'. Cancel the parcel instead, while it is still at your office.']);
        }

        Consignment::withoutGlobalScopes()->where('sale_id', $sale->id)->whereNotNull('customer_id')->get()->each(fn (Consignment $parcel) => $parcel->update(['sale_id' => null]));
    }

    public static function find(int $shopId, string $trackingNumber): ?Consignment
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $trackingNumber));

        return $clean === '' ? null : Consignment::withoutGlobalScopes()->where('shop_id', $shopId)->where('tracking_number', $clean)->first();
    }

    /**
     * The numbers in a scan box: one, or many pasted from a list. A tracking
     * number someone typed with spaces in it is still one.
     *
     * @return list<string>
     */
    public static function numbers(string $typed): array
    {
        $parts = preg_split('/[\s,;]+/', trim($typed), -1, PREG_SPLIT_NO_EMPTY);
        $whole = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $typed));

        return count($parts) > 1 && preg_match('/^[A-Z]{2,4}\d{8,9}$/', $whole) === 1 ? [$whole] : array_slice(array_values(array_unique($parts)), 0, 300);
    }

    public static function locked(Consignment $parcel): Consignment
    {
        return Consignment::withoutGlobalScopes()->whereKey($parcel->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Validates a booking and works out its price. Also what the CSV import's
     * preview asks, so a row it passes is a row that books.
     *
     * @return array<string, mixed> the parcel's columns
     */
    public static function check(Shop $shop, array $data, ?Consignment $parcel = null): array
    {
        $errors = [];
        $text = fn (string $key, int $max) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, $max) : null;
        $customer = filled($data['customer_id'] ?? null) ? Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) $data['customer_id']) : null;

        if (filled($data['customer_id'] ?? null) && $customer === null) {
            $errors['customer_id'] = 'Choose one of your shippers.';
        }

        $senderName = $text('sender_name', 120) ?? ($customer === null ? null : ($customer->business_name ?: $customer->name));
        $senderPhone = $text('sender_phone', 50) ?? $customer?->phone;

        if ($senderName === null) {
            $errors['sender_name'] = 'Who is sending it?';
        }

        foreach (['receiver_name' => 'Who is it for?', 'receiver_address' => 'Enter the address to deliver to.'] as $key => $message) {
            if ($text($key, 500) === null) {
                $errors[$key] = $message;
            }
        }

        if (PhoneNumber::normalize($text('receiver_phone', 50)) === null) {
            $errors['receiver_phone'] = 'Enter the receiver\'s phone number: the rider calls it.';
        }

        $city = filled($data['city_id'] ?? null) ? CourierCity::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_active', true)->find((int) $data['city_id']) : null;

        // A city switched off after booking stays good for the parcel already going there.
        if ($city === null && $parcel !== null && (int) ($data['city_id'] ?? 0) === $parcel->courier_city_id) {
            $city = $parcel->city;
        }

        if ($city === null) {
            $errors['city_id'] = 'Choose a city you deliver to.';
        }

        $pieces = $data['pieces'] ?? 1;
        $pieces = $pieces === '' || $pieces === null ? 1 : $pieces;

        if (! ctype_digit((string) $pieces) || (int) $pieces < 1 || (int) $pieces > 999) {
            $errors['pieces'] = 'Pieces: 1 to 999.';
        }

        $weight = $data['weight_kg'] ?? null;

        if (! is_numeric($weight) || (float) $weight <= 0 || (float) $weight * 1000 > self::MAX_GRAMS) {
            $errors['weight_kg'] = 'Enter the weight in kg, like 0.5.';
        }

        $sides = [];

        foreach (['length_cm', 'width_cm', 'height_cm'] as $key) {
            $value = $data[$key] ?? null;
            $sides[$key] = $value === null || $value === '' ? null : $value;

            if ($sides[$key] !== null && (! is_numeric($value) || (float) $value <= 0 || (float) $value > 1000)) {
                $errors[$key] = 'Enter centimetres.';
            }
        }

        if (count(array_filter($sides, fn ($side) => $side !== null)) % 3 !== 0) {
            $errors['length_cm'] = 'Give all three sizes, or none.';
        }

        $cod = $data['cod_amount'] ?? 0;
        $cod = $cod === '' || $cod === null ? 0 : $cod;

        if (! is_numeric($cod) || (float) $cod < 0 || (float) $cod > self::MAX_COD) {
            $errors['cod_amount'] = 'Enter the cash to collect, or 0.';
        } elseif ((float) $cod > 0 && $customer === null) {
            $errors['cod_amount'] = 'A walk-in can\'t send COD: there\'s no account to pay it to. Add them as a shipper first.';
        }

        $card = RateCards::for($shop->id, $customer?->id);

        if ($card === null) {
            $errors['city_id'] ??= 'Make a rate card under Courier Setup first.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $grams = (int) round((float) $weight * 1000);
        $quote = CourierCharges::quote($card, $city->courier_zone_id, $grams, $sides['length_cm'], $sides['width_cm'], $sides['height_cm'], (float) $cod);

        if ($quote === null) {
            throw ValidationException::withMessages(['city_id' => 'The '.$card->name.' rate card has no price for '.$city->zone?->name.'. Add it under Courier Setup.']);
        }

        unset($quote['total']);

        return $quote + $sides + [
            'shop_id' => $shop->id,
            'customer_id' => $customer?->id,
            'sender_name' => $senderName,
            'sender_phone' => $senderPhone,
            'receiver_name' => $text('receiver_name', 120),
            'receiver_phone' => $text('receiver_phone', 50),
            'receiver_address' => $text('receiver_address', 500),
            'courier_city_id' => $city->id,
            'courier_zone_id' => $city->courier_zone_id,
            'city_name' => $city->name,
            'reference' => $text('reference', 60),
            'contents' => $text('contents', 255),
            'pieces' => (int) $pieces,
            'weight_grams' => $grams,
            'cod_amount' => round((float) $cod, 2),
            'rate_card_id' => $card->id,
            'special_instructions' => $text('special_instructions', 255),
        ];
    }

    /**
     * What a walk-in pays: delivery and fuel, plus the shop's sales tax if it charges any.
     *
     * @param  array<string, mixed>  $fields  check()'s
     * @return array{charge: float, tax: float, total: float}
     */
    public static function walkInTotal(Shop $shop, array $fields, ?string $method, ?int $accountId): array
    {
        $charge = round((float) $fields['delivery_charge'] + (float) $fields['fuel_charge'], 2);
        $added = SalesTax::compute($shop, $charge, $method, $accountId)['added'];

        return ['charge' => $charge, 'tax' => $added, 'total' => round($charge + $added, 2)];
    }

    /**
     * The branch booking it, and in a network the one that delivers it. A
     * shipper's own booking (no staff signed in) is for the branch that looks
     * after them.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, ?int>
     */
    protected static function branches(Shop $shop, array $fields): array
    {
        $branchId = BranchContext::current()->recordingBranchIdFor($shop->id);

        if (! CourierNetwork::usedBy($shop)) {
            return ['branch_id' => $branchId];
        }

        if ((int) Auth::user()?->shop_id !== $shop->id && $fields['customer_id'] !== null) {
            $branchId = ShipperAccount::withoutGlobalScopes()->where('customer_id', $fields['customer_id'])->value('branch_id') ?? $branchId;
        }

        return ['branch_id' => $branchId, 'destination_branch_id' => self::deliveringBranch($shop->id, $fields['courier_city_id'])];
    }

    /** The branch whose riders take this city: the main one until the courier says otherwise, or if that branch has closed. */
    protected static function deliveringBranch(int $shopId, int $cityId): int
    {
        $branchId = CourierCity::withoutGlobalScopes()->whereKey($cityId)->value('branch_id');

        return BranchContext::current()->branchesFor($shopId)->contains('id', $branchId) ? $branchId : CourierNetwork::headOfficeId($shopId);
    }

    /** The unique index is the guard: a number someone else just took is drawn again. */
    protected static function createNumbered(Shop $shop, array $fields): Consignment
    {
        $prefix = CourierSettings::prefixFor($shop);

        for ($attempt = 1; ; $attempt++) {
            try {
                // Random, so a receiver can't read other people's parcels by counting up.
                return DB::transaction(fn () => Consignment::create($fields + ['tracking_number' => $prefix.random_int(100000000, 999999999)]));
            } catch (QueryException $e) {
                if (($e->errorInfo[1] ?? null) !== self::DUPLICATE_KEY || str_contains($e->getMessage(), 'api_reference') || $attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    /** @param  array{0: ?string, 1: ?int}  $payment */
    protected static function takeWalkInPayment(Shop $shop, Consignment $parcel, ?int $userId, array $payment): void
    {
        $bill = self::walkInTotal($shop, $parcel->getAttributes(), ...$payment);
        $today = BatchExpiry::today();

        if ($bill['total'] > 0) {
            $sale = CreateSale::handle(
                lines: [], invoiceDiscount: 0.0, customerId: null, userId: $userId, saleDate: $today, amountPaid: $bill['total'], shopId: $shop->id,
                attributes: ['source' => SaleSource::Courier, 'branch_id' => $parcel->branch_id],
                paymentMethod: $payment[0], shopAccountId: $payment[1],
                services: [['kind' => SaleLineKind::Custom->value, 'name' => 'Courier charges, parcel '.$parcel->tracking_number.' to '.$parcel->city_name, 'unit_price' => $bill['charge'], 'quantity' => 1]],
                salesTax: true,
            );
        }

        $parcel->update(['sale_id' => $sale->id ?? null, 'charged_amount' => $bill['charge'], 'charged_on' => $today]);
    }
}
