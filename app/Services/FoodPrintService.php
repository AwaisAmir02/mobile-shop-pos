<?php

namespace App\Services;

use App\Fiscal\FiscalPrint;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\Sale;
use Illuminate\Contracts\View\View;

/**
 * The two food documents printed from the browser (Food group P1), the
 * *PdfService pattern without a PDF: a thermal printer prints the page as
 * it is, so no file is made. Data is loaded here, the shop comes from the
 * document, and there is no silent printing: the browser's print dialog
 * opens (a print agent for several printers at once is P2).
 */
class FoodPrintService
{
    /** A kitchen ticket: the lines of one send, one block per station. */
    public function kot(FoodOrder $order, int $kot): View
    {
        $order->loadMissing(['diningTable', 'waiter']);
        $lines = FoodOrderItem::with('station')->where('food_order_id', $order->id)->where('kot_number', $kot)->orderBy('id')->get();
        abort_if($lines->isEmpty(), 404);

        return view('pdf.food-kot', [
            'order' => $order,
            'kot' => $kot,
            'stations' => $lines->groupBy(fn (FoodOrderItem $line) => $line->station?->name ?? 'Kitchen'),
        ]);
    }

    /** The customer's bill, 80mm. */
    public function receipt(Sale $sale): View
    {
        $sale->loadMissing(['items', 'payments']);

        return view('pdf.food-receipt', [
            'sale' => $sale,
            'shop' => $sale->shop,
            'order' => $sale->food_order_id !== null ? FoodOrder::with(['diningTable', 'waiter'])->find($sale->food_order_id) : null,
            'fiscal' => FiscalPrint::for($sale),
        ]);
    }
}
