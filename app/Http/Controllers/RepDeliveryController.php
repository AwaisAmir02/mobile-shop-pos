<?php

namespace App\Http\Controllers;

use App\Actions\DeliveryProofs;
use App\Enums\SalePaymentMethod;
use App\Enums\SalesOrderStatus;
use App\Enums\WholesaleTool;
use App\Models\ShopAccount;
use App\Support\FieldRep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A van stop delivered from the rep's phone (My Route). A plain post rather
 * than a Livewire action, so the page can hold it and send it again when the
 * connection comes back (window.riderStep); a second copy of a delivery
 * already saved is answered as done and changes nothing. Only the stops on
 * this person's own vans: anyone else's is a 404.
 */
class RepDeliveryController extends Controller
{
    public function __invoke(Request $request, int $order): JsonResponse
    {
        $user = $request->user();
        $order = FieldRep::stop($user, $order) ?? abort(404);

        if ($order->status === SalesOrderStatus::Delivered) {
            return response()->json(['message' => 'Delivered.']);
        }

        $request->validate([
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
            'signature' => ['nullable', 'string', 'max:420000'],
            'received_by' => ['nullable', 'string', 'max:120'],
            'collected' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'delivered' => ['nullable', 'array'],
            'delivered.*' => ['nullable', 'numeric', 'min:0'],
        ], ['photo.*' => 'This photo can\'t be used. Take it again.']);

        [$method, $accountId] = $this->paidInto((string) $request->input('paid_from', SalePaymentMethod::Cash->value));

        DeliveryProofs::deliver(
            $order,
            (array) $request->input('delivered', []),
            (float) $request->input('collected', 0),
            $method,
            $accountId,
            $user->id,
            (bool) $user->shop?->usesTool(WholesaleTool::Schemes),
            $request->string('received_by')->value(),
            $request->file('photo'),
            $request->string('signature')->value() ?: null,
            required: true,
        );

        return response()->json(['message' => 'Delivered.']);
    }

    /** @return array{0: ?string, 1: ?int} cash, or one of the shop's accounts (anything else is not recorded) */
    protected function paidInto(string $paidFrom): array
    {
        if ($paidFrom === SalePaymentMethod::Cash->value) {
            return [SalePaymentMethod::Cash->value, null];
        }

        $account = ctype_digit($paidFrom) ? ShopAccount::query()->find((int) $paidFrom) : null;

        return $account ? [SalePaymentMethod::Account->value, $account->id] : [null, null];
    }
}
