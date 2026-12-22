<?php

namespace App\Actions;

use App\Enums\DeliveryProofKind;
use App\Models\Sale;
use App\Models\SalesOrder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Proof that a booked order reached its customer: who took it, a photo and
 * a signature drawn on the phone, kept on the order (SalesOrders::deliver
 * does the delivering). Files sit on the private disk under the shop's own
 * folder, opened only through sales-orders.proof, and go with the shop when
 * it is deleted (DeleteShop). They are kept as long as the order is: a
 * proof matters most when a credit customer disputes a bill months later.
 */
class DeliveryProofs
{
    public const DISK = 'local';

    /** A signature is a small line drawing; anything bigger isn't one. */
    public const MAX_SIGNATURE_BYTES = 300 * 1024;

    public static function folder(int $shopId): string
    {
        return 'delivery-proofs/'.$shopId;
    }

    /**
     * Delivers the order with its proof. $required: on the rep's phone a
     * photo or a signature has to come with it; the office may record a
     * delivery it was told about without either.
     *
     * @param  array<int, mixed>  $delivered  as SalesOrders::deliver
     */
    public static function deliver(
        SalesOrder $order,
        array $delivered,
        float $collected,
        ?string $paymentMethod,
        ?int $shopAccountId,
        ?int $userId,
        bool $applySchemes,
        ?string $receivedBy,
        ?UploadedFile $photo,
        ?string $signature,
        bool $required,
    ): Sale {
        $name = mb_substr(trim((string) $receivedBy), 0, 120);
        $signatureBytes = filled($signature) ? self::decodeSignature($signature) : null;

        if ($required && $photo === null && $signatureBytes === null) {
            throw ValidationException::withMessages(['proof' => 'Take a photo of the goods handed over, or ask the customer to sign.']);
        }

        $folder = self::folder((int) $order->shop_id);
        $paths = [];

        try {
            if ($photo !== null) {
                $paths[DeliveryProofKind::Photo->value] = $photo->store($folder, self::DISK) ?: null;
            }

            if ($signatureBytes !== null) {
                $path = $folder.'/signature-'.$order->id.'-'.Str::random(12).'.png';
                Storage::disk(self::DISK)->put($path, $signatureBytes);
                $paths[DeliveryProofKind::Signature->value] = $path;
            }

            return DB::transaction(function () use ($order, $delivered, $collected, $paymentMethod, $shopAccountId, $userId, $applySchemes, $name, $paths) {
                $sale = SalesOrders::deliver($order, $delivered, $collected, $paymentMethod, $shopAccountId, $userId, $applySchemes);

                SalesOrder::whereKey($order->id)->update([
                    'received_by' => $name !== '' ? $name : null,
                    DeliveryProofKind::Photo->column() => $paths[DeliveryProofKind::Photo->value] ?? null,
                    DeliveryProofKind::Signature->column() => $paths[DeliveryProofKind::Signature->value] ?? null,
                ]);

                return $sale;
            });
        } catch (\Throwable $e) {
            Storage::disk(self::DISK)->delete(array_values(array_filter($paths)));

            throw $e;
        }
    }

    /** Whether the order has this proof kept, with its file still there. */
    public static function has(SalesOrder $order, DeliveryProofKind $kind): bool
    {
        $path = $order->{$kind->column()};

        return $path !== null && Storage::disk(self::DISK)->exists($path);
    }

    /** The PNG a signature pad sends ("data:image/png;base64,…"), or a refusal when it isn't one. */
    protected static function decodeSignature(string $dataUrl): string
    {
        $prefix = 'data:image/png;base64,';
        $bytes = str_starts_with($dataUrl, $prefix) ? base64_decode(substr($dataUrl, strlen($prefix)), true) : false;

        if ($bytes === false || ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n") || strlen($bytes) > self::MAX_SIGNATURE_BYTES) {
            throw ValidationException::withMessages(['signature' => 'The signature didn\'t come through. Clear it and ask them to sign again.']);
        }

        return $bytes;
    }
}
