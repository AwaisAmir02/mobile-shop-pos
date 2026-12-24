<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Enums\DeliveryFailure;
use App\Enums\RunOutcome;
use App\Jobs\SendParcelMessage;
use App\Models\Consignment;
use App\Models\RunSheetItem;
use App\Support\BatchExpiry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * What happens at the door (Courier group C2): delivered with a name and a
 * photo, not delivered with a reason, or handed back to the shipper. A
 * shipper's parcel is charged here, on delivery or return (owner,
 * 2026-12-21); a walk-in already paid.
 *
 * The rider's phone can send the same thing twice when its connection drops
 * after the server saved it, so repeating a finished step is a success and
 * changes nothing.
 */
class ParcelDeliveries
{
    /** Proof photos show people's doors: private disk, opened only through parcels.photo, dropped after this many months. */
    public const PHOTO_DISK = 'local';

    public const PHOTO_MONTHS = 6;

    /** Wrong codes before the rider has to ask the office. */
    public const CODE_TRIES = 5;

    /**
     * @param  bool  $byRider  on the rider's phone: the photo, and the code where the shipper asks for one, are needed. The office
     *     records what a rider without a phone tells it, so there they are not, and the history says who recorded it.
     */
    public static function deliver(Consignment $parcel, ?string $receivedBy, ?UploadedFile $photo, ?string $code, ?int $userId, bool $byRider): Consignment
    {
        if ($parcel->status === ConsignmentStatus::Delivered) {
            return $parcel;
        }

        self::assertOut($parcel, ConsignmentStatus::OutForDelivery);
        $name = mb_substr(trim((string) $receivedBy), 0, 120);
        $errors = array_filter([
            'received_by' => $name === '' ? 'Who took it? Type their name.' : null,
            'photo' => $byRider && $photo === null && ! $parcel->codeStandsInForPhoto() ? 'Take a photo of the parcel being handed over.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($byRider && $parcel->otp_required) {
            self::checkCode($parcel, $code);
        }

        $path = $photo?->store('parcel-proofs/'.$parcel->shop_id, self::PHOTO_DISK) ?: null;

        try {
            return DB::transaction(function () use ($parcel, $name, $path, $userId, $byRider) {
                $sheetId = $parcel->run_sheet_id;
                $parcel = Consignments::move($parcel, ConsignmentStatus::Delivered, 'Received by '.$name.($byRider ? '' : ', recorded at the office'), $userId, [
                    'received_by' => $name, 'delivery_photo_path' => $path, 'delivered_at' => now(), 'run_sheet_id' => null, 'delivery_code' => null,
                ] + self::charge($parcel, $parcel->deliveredCharge()));
                RunSheets::finish($parcel, $sheetId, RunOutcome::Delivered, null);
                Franchises::earn($parcel, $userId);
                self::message($parcel);

                return $parcel;
            });
        } catch (\Throwable $e) {
            if ($path !== null) {
                Storage::disk(self::PHOTO_DISK)->delete($path);
            }

            throw $e;
        }
    }

    /**
     * The receiver came to the office for it: delivered there, with its cash
     * going straight into $into (a method and account), no rider in between.
     *
     * @param  array{0: ?string, 1: ?int}  $into
     */
    public static function collect(Consignment $parcel, ?string $receivedBy, array $into, ?int $userId): Consignment
    {
        self::assertOut($parcel, ConsignmentStatus::AtOffice);
        ParcelHubs::assertHere($parcel, 'received_by');
        $name = mb_substr(trim((string) $receivedBy), 0, 120);

        if ($name === '') {
            throw ValidationException::withMessages(['received_by' => 'Who took it? Type their name.']);
        }

        return DB::transaction(function () use ($parcel, $name, $into, $userId) {
            $parcel = Consignments::move($parcel, ConsignmentStatus::Delivered, 'Collected at the office by '.$name, $userId, [
                'received_by' => $name, 'delivered_at' => now(), 'delivery_code' => null,
            ] + self::charge($parcel, $parcel->deliveredCharge()));
            CodDeposits::atOffice($parcel, $into, $userId);
            Franchises::earn($parcel, $userId);
            self::message($parcel);

            return $parcel;
        });
    }

    /**
     * A partner courier delivered it (ParcelForwards). Charged as any
     * delivery; its cash is with them until they pay it (CodDeposits::fromPartner).
     */
    public static function byPartner(Consignment $parcel, ?string $receivedBy, ?int $userId): Consignment
    {
        self::assertOut($parcel, ConsignmentStatus::Forwarded);

        return DB::transaction(function () use ($parcel, $receivedBy, $userId) {
            $name = mb_substr(trim((string) $receivedBy), 0, 120);
            $parcel = Consignments::move($parcel, ConsignmentStatus::Delivered, 'Delivered by '.$parcel->forwarded_to?->label().($userId === null ? '' : ', recorded at the office'), $userId, [
                'received_by' => $name !== '' ? $name : null, 'delivered_at' => now(), 'delivery_code' => null,
            ] + self::charge($parcel, $parcel->deliveredCharge()));
            Franchises::earn($parcel, $userId);
            self::message($parcel);

            return $parcel;
        });
    }

    /** Tried and not delivered, or a return the shipper didn't take. */
    public static function fail(Consignment $parcel, ?string $reason, ?string $note, ?int $userId): Consignment
    {
        if ($parcel->status === ConsignmentStatus::Attempted) {
            return $parcel;
        }

        $why = DeliveryFailure::tryFrom((string) $reason) ?? throw ValidationException::withMessages(['reason' => 'Choose why.']);

        if ($why === DeliveryFailure::Other && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Say what happened.']);
        }

        $text = $why === DeliveryFailure::Other ? trim($note) : $why->label().(filled($note) ? ': '.trim($note) : '');

        return DB::transaction(function () use ($parcel, $text, $userId, $why) {
            $sheetId = $parcel->run_sheet_id;

            if ($parcel->status === ConsignmentStatus::Returning && $sheetId !== null) {
                $parcel = Consignments::locked($parcel);
                $parcel->update(['run_sheet_id' => null]);
                Consignments::log($parcel, 'Shipper didn\'t take it back. '.$text, $userId);
            } else {
                self::assertOut($parcel, ConsignmentStatus::OutForDelivery);
                $parcel = Consignments::move($parcel, ConsignmentStatus::Attempted, $text, $userId, [
                    'attempts' => min(255, $parcel->attempts + 1), 'run_sheet_id' => null,
                    'refusals' => $why === DeliveryFailure::Refused ? min(255, $parcel->refusals + 1) : $parcel->refusals,
                ]);
                self::message($parcel, $text);
            }

            RunSheets::finish($parcel, $sheetId, RunOutcome::Failed, $text);

            return $parcel;
        });
    }

    /** Decided at the office: no more tries, it goes back to its shipper. Its return charge is due once they have it. */
    public static function sendBack(Consignment $parcel, ?string $reason, ?int $userId): Consignment
    {
        if (! in_array($parcel->status, [ConsignmentStatus::Attempted, ConsignmentStatus::AtOffice], true)) {
            throw ValidationException::withMessages(['returnReason' => 'This parcel is '.mb_strtolower($parcel->status->label()).'.']);
        }

        ParcelHubs::assertHere($parcel, 'returnReason', anyBranch: true);
        $parcel = Consignments::move($parcel, ConsignmentStatus::Returning, $reason, $userId, ['run_sheet_id' => null]);
        self::message($parcel);

        return $parcel;
    }

    /** Back in the shipper's hands: from a rider, or collected at the office. */
    public static function handBack(Consignment $parcel, ?string $receivedBy, ?int $userId): Consignment
    {
        if ($parcel->status === ConsignmentStatus::Returned) {
            return $parcel;
        }

        self::assertOut($parcel, ConsignmentStatus::Returning);

        if ($parcel->run_sheet_id === null) {
            ParcelHubs::assertHere($parcel, 'received_by');
        }

        $name = mb_substr(trim((string) $receivedBy), 0, 120);

        if ($name === '') {
            throw ValidationException::withMessages(['received_by' => 'Who took it back? Type their name.']);
        }

        return DB::transaction(function () use ($parcel, $name, $userId) {
            $sheetId = $parcel->run_sheet_id;
            $parcel = Consignments::move($parcel, ConsignmentStatus::Returned, 'Taken back by '.$name, $userId, ['received_by' => $name, 'returned_at' => now(), 'run_sheet_id' => null] + self::charge($parcel, (float) $parcel->return_charge));
            RunSheets::finish($parcel, $sheetId, RunOutcome::Returned, null);
            Franchises::earn($parcel, $userId);

            return $parcel;
        });
    }

    /** Marked delivered or returned by mistake: it is at the office again and nothing is charged. Not once its money has moved on. */
    public static function undo(Consignment $parcel, ?string $reason, ?int $userId): Consignment
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['undoReason' => 'Say why.']);
        }

        return DB::transaction(function () use ($parcel, $reason, $userId) {
            $parcel = Consignments::locked($parcel);

            if (($problem = self::undoProblem($parcel)) !== null) {
                throw ValidationException::withMessages(['undoReason' => $problem]);
            }

            // Paid at the counter: that cash goes back with it.
            if ($parcel->codDeposit !== null) {
                CodDeposits::release($parcel->codDeposit, $userId);
                $parcel = $parcel->fresh();
            }

            $photo = $parcel->delivery_photo_path;
            $was = mb_strtolower($parcel->status->label());
            $parcel = Consignments::move($parcel, ConsignmentStatus::AtOffice, 'Was not '.$was.' after all: '.trim($reason), $userId, [
                'delivered_at' => null, 'returned_at' => null, 'received_by' => null, 'delivery_photo_path' => null, 'forwarded_to' => null,
            ] + ($parcel->isWalkIn() ? [] : ['charged_amount' => null, 'charged_on' => null]));

            Franchises::takeBack($parcel, $userId);
            RunSheetItem::withoutGlobalScopes()->where('consignment_id', $parcel->id)->latest('done_at')->limit(1)->update(['outcome' => RunOutcome::NotTried->value, 'reason' => 'Recorded by mistake']);

            if ($photo !== null) {
                DB::afterCommit(fn () => Storage::disk(self::PHOTO_DISK)->delete($photo));
            }

            return $parcel;
        });
    }

    /** Why a finished parcel can't be reopened, or null. */
    public static function undoProblem(Consignment $parcel): ?string
    {
        return match (true) {
            ! in_array($parcel->status, [ConsignmentStatus::Delivered, ConsignmentStatus::Returned], true) => 'Only a delivered or returned parcel can be reopened.',
            $parcel->shipper_payout_id !== null => 'Its COD was already paid to the shipper. Cancel that payout first.',
            ! $parcel->isWalkIn() && $parcel->sale_id !== null => 'Its charge is on a bill already. Cancel that bill, or the payout it came off, first.',
            $parcel->codDeposit !== null && ! $parcel->codDeposit->isAtOffice() => 'Its cash was already handed in. Cancel that deposit under COD Cash first.',
            default => null,
        };
    }

    /** The code its receiver gives the rider, made the first time it goes out. @return array<string, mixed> */
    public static function codeFor(Consignment $parcel): array
    {
        return $parcel->otp_required && $parcel->delivery_code === null ? ['delivery_code' => str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT), 'delivery_code_tries' => 0] : [];
    }

    /** Asked for again at the door, at most once a minute. */
    public static function resendCode(Consignment $parcel): void
    {
        self::assertOut($parcel, ConsignmentStatus::OutForDelivery);

        if (! $parcel->otp_required || $parcel->delivery_code === null) {
            throw ValidationException::withMessages(['code' => 'This parcel doesn\'t need a code.']);
        }

        if ($parcel->delivery_code_sent_at?->gt(now()->subMinute())) {
            throw ValidationException::withMessages(['code' => 'The code was sent just now. Wait a minute before sending it again.']);
        }

        if (! SendParcelMessage::code($parcel)) {
            throw ValidationException::withMessages(['code' => 'The code couldn\'t be sent. Call the office: they can see it.']);
        }
    }

    /** @param  list<int>  $parcelIds  just handed to a rider */
    public static function messageOut(array $parcelIds): void
    {
        foreach ($parcelIds as $id) {
            SendParcelMessage::dispatch($id, ConsignmentStatus::OutForDelivery->value)->afterCommit();
        }
    }

    protected static function message(Consignment $parcel, ?string $reason = null): void
    {
        SendParcelMessage::dispatch($parcel->id, $parcel->status->value, $reason)->afterCommit();
    }

    /** Counted outside any transaction, so a wrong try still counts when the delivery is refused. */
    protected static function checkCode(Consignment $parcel, ?string $code): void
    {
        if ($parcel->delivery_code_tries >= self::CODE_TRIES) {
            throw ValidationException::withMessages(['code' => 'Too many wrong codes. Call the office: they can record the delivery.']);
        }

        if (! hash_equals((string) $parcel->delivery_code, (string) preg_replace('/\D/', '', (string) $code))) {
            Consignment::withoutGlobalScopes()->whereKey($parcel->id)->increment('delivery_code_tries');

            throw ValidationException::withMessages(['code' => blank($code) ? 'Ask the receiver for the code we sent them.' : 'That isn\'t the code. Ask the receiver to read it again.']);
        }
    }

    /** @return array<string, mixed> */
    protected static function charge(Consignment $parcel, float $amount): array
    {
        return $parcel->isWalkIn() ? [] : ['charged_amount' => $amount, 'charged_on' => BatchExpiry::today()];
    }

    protected static function assertOut(Consignment $parcel, ConsignmentStatus $status): void
    {
        if ($parcel->status !== $status) {
            throw ValidationException::withMessages(['parcel' => $parcel->tracking_number.' is '.mb_strtolower($parcel->status->label()).'.']);
        }
    }
}
