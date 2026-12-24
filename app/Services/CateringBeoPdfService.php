<?php

namespace App\Services;

use App\Actions\CateringEvents;
use App\Models\CateringEvent;
use App\Models\Product;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A catering event's sheet for the team (BEO, banquet event order): when and
 * where, the headcount, the menu chosen (or the options while none is), the
 * prep list from the recipes, who works it and when they arrive, the
 * equipment going along, and the timings of the day. No prices: it is for
 * the kitchen and the floor, not the customer.
 */
class CateringBeoPdfService
{
    public function download(CateringEvent $event): StreamedResponse
    {
        $output = $this->render($event);

        return response()->streamDownload(fn () => print ($output), 'event-sheet-'.$event->reference().'.pdf');
    }

    public function render(CateringEvent $event): string
    {
        $event->loadMissing(['options.items', 'chosenOption.items', 'customer', 'staff', 'equipment']);

        return Pdf::loadView('pdf.catering-beo', [
            'event' => $event,
            'shop' => $event->shop,
            'options' => $event->chosenOption ? collect([$event->chosenOption]) : $event->options,
            'prep' => $this->prep($event),
        ])->setPaper('a4')->output();
    }

    /** The recipes' ingredients for the headcount, as on the event page. @return list<array{product: Product, quantity: int|float}> */
    protected function prep(CateringEvent $event): array
    {
        $needs = CateringEvents::ingredients($event);
        $products = Product::withoutGlobalScopes()->whereIn('id', array_keys($needs))->get()->keyBy('id');

        return collect($needs)->filter(fn ($qty, $id) => $products->has($id))
            ->map(fn ($qty, $id) => ['product' => $products[$id], 'quantity' => $qty])->values()->all();
    }
}
