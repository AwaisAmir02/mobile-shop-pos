<?php

namespace App\Http\Controllers;

use App\Actions\OrderConfirmations;
use App\Models\OrderConfirmation;
use App\Models\Shop;
use App\Models\StoreOrder;
use App\Support\ApiShopContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The buyer's Confirm / Cancel page for an online or social order
 * (App\Actions\OrderConfirmations). Token-only, like the parcel feedback page:
 * it shows the order number, the items and the amount, and nothing else.
 */
class OrderConfirmationController extends Controller
{
    protected function confirmation(string $token): OrderConfirmation
    {
        abort_unless(strlen($token) === 40 && ctype_alnum($token), 404);

        $confirmation = OrderConfirmation::withoutGlobalScopes()->where('token', $token)->firstOrFail();

        Shop::abortIfClosed($confirmation->shop_id);

        return $confirmation;
    }

    public function show(string $token): View
    {
        $confirmation = $this->confirmation($token);

        return ApiShopContext::current()->run($confirmation->shop_id, function () use ($confirmation) {
            $order = OrderConfirmations::orderOf($confirmation);
            abort_if($order === null, 404);

            return view('order-confirmation.show', [
                'confirmation' => $confirmation,
                'shop' => Shop::findOrFail($confirmation->shop_id),
                'number' => OrderConfirmations::number($order),
                'amount' => OrderConfirmations::amount($order),
                'items' => $order instanceof StoreOrder
                    ? $order->items()->where('removed', false)->get()
                    : $order->items()->get(),
                'closed' => OrderConfirmations::closed($confirmation),
            ]);
        });
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $confirmation = $this->confirmation($token);
        $data = $request->validate(['answer' => ['required', 'in:confirm,cancel']]);

        ApiShopContext::current()->run($confirmation->shop_id, fn () => OrderConfirmations::answer($confirmation, $data['answer'] === 'confirm'));

        return redirect()->route('order-confirmation.show', $token);
    }
}
