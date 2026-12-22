<?php

namespace App\Http\Controllers;

use App\Actions\DeliveryProofs;
use App\Enums\DeliveryProofKind;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A sales order's delivery photo or signature, from the private disk, for whoever may open the order. */
class DeliveryProofController extends Controller
{
    public function __invoke(SalesOrder $order, string $kind): StreamedResponse
    {
        $kind = DeliveryProofKind::from($kind);
        abort_unless(DeliveryProofs::has($order, $kind), 404);

        return Storage::disk(DeliveryProofs::DISK)->response($order->{$kind->column()}, null, ['Cache-Control' => 'private, max-age=3600']);
    }
}
