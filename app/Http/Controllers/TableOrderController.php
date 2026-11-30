<?php

namespace App\Http\Controllers;

use App\Actions\GuestOrders;
use App\Models\MenuItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The guest's ordering page behind a table's QR code (Food group P2): no
 * login, throttled, scoped by the code to one table of one shop
 * (GuestOrders). A code that is unknown, replaced, or for a shop without QR
 * ordering is not found.
 */
class TableOrderController extends Controller
{
    public function show(string $token)
    {
        $table = GuestOrders::tableFor($token) ?? abort(404);
        $menu = GuestOrders::menu($table);

        return view('table-order.show', [
            'table' => $table,
            'shop' => $table->shop,
            'token' => $token,
            'open' => GuestOrders::openOrder($table) !== null,
            'categories' => $menu->groupBy(fn (MenuItem $item) => $item->category?->name ?? 'Menu'),
            'menuJson' => $menu->map(fn (MenuItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'price' => (float) $item->price,
                'allergen_note' => $item->allergen_note,
                'groups' => $item->modifierGroups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'min' => $g->min_choices, 'max' => $g->max_choices, 'options' => $g->options->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'price' => (float) $o->price])->values()])->values(),
            ])->values(),
            'needsApproval' => (bool) $table->shop->qr_orders_need_approval,
        ]);
    }

    public function order(Request $request, string $token): JsonResponse
    {
        $table = GuestOrders::tableFor($token) ?? abort(404);

        try {
            $placed = GuestOrders::place($table, (array) $request->input('items', []));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        }

        return response()->json(['ok' => true, 'message' => $placed['waiting'] ? 'Sent! A waiter will confirm your order in a moment.' : 'Sent to the kitchen!']);
    }
}
