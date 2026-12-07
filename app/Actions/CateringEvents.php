<?php

namespace App\Actions;

use App\Enums\CateringItemKind;
use App\Enums\CateringStatus;
use App\Enums\FoodOrderType;
use App\Enums\RecordStatus;
use App\Enums\SaleLineKind;
use App\Enums\SalePaymentMethod;
use App\Enums\SaleSource;
use App\Models\CateringEvent;
use App\Models\CateringOption;
use App\Models\CateringOptionItem;
use App\Models\Customer;
use App\Models\CustomerDeposit;
use App\Models\MenuItem;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\FoodCharges;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Catering (Food group P2). An enquiry gets one or more quote options (a
 * price per head, its dishes, fixed extras); the customer picks one, a
 * guaranteed headcount and a deposit confirm it; after the event it is
 * billed once, on the final headcount but never below the guaranteed one
 * (owner, 2026-11-28).
 *
 * Everything money-shaped is the existing machinery: the deposit is a
 * CustomerDeposit for the event, spent on the bill; the rest can go on
 * instalments (CreateSale); tax and service charge are FoodCharges with the
 * Catering order type; the dishes' recipes are taken from stock at billing on
 * the never-block rule (Recipes), per portion times the headcount. Cancelled
 * within the shop's cutoff (shops.catering_forfeit_days) before the event,
 * what the deposits hold is kept (CustomerDeposits::forfeit); earlier, it
 * stays the customer's, to refund.
 */
class CateringEvents
{
    /** @param  array{customer_id?: mixed, new_name?: ?string, new_phone?: ?string, title?: ?string, event_date?: ?string, event_time?: ?string, venue?: ?string, guests_expected?: mixed, note?: ?string}  $data */
    public static function save(Shop $shop, array $data, ?int $userId, ?CateringEvent $event = null): CateringEvent
    {
        if ($event !== null && ! $event->status->isOpen()) {
            throw ValidationException::withMessages(['event' => 'This event is '.mb_strtolower($event->status->label()).'.']);
        }

        $customer = filled($data['customer_id'] ?? null)
            ? Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) $data['customer_id'])
            : (filled($data['new_name'] ?? null) ? CreateCustomer::handle(trim((string) $data['new_name']), filled($data['new_phone'] ?? null) ? trim((string) $data['new_phone']) : null) : null);

        if ($customer === null) {
            throw ValidationException::withMessages(['customerId' => 'Choose the customer, or type their name.']);
        }

        $title = trim((string) ($data['title'] ?? ''));
        $date = (string) ($data['event_date'] ?? '');
        $guests = (int) ($data['guests_expected'] ?? 0);

        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'Say what the event is, like Walima or Office lunch.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw ValidationException::withMessages(['eventDate' => 'Enter the event\'s date.']);
        }

        if ($guests < 1 || $guests > 20000) {
            throw ValidationException::withMessages(['guestsExpected' => 'Enter how many guests are expected.']);
        }

        $attributes = [
            'customer_id' => $customer->id,
            'title' => mb_substr($title, 0, 120),
            'event_date' => $date,
            'event_time' => filled($data['event_time'] ?? null) ? $data['event_time'] : null,
            'venue' => filled($data['venue'] ?? null) ? mb_substr(trim((string) $data['venue']), 0, 255) : null,
            'guests_expected' => $guests,
            'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 500) : null,
        ];

        if ($event !== null) {
            $event->update($attributes);

            return $event;
        }

        return DB::transaction(function () use ($shop, $attributes, $userId) {
            $number = (int) CateringEvent::withoutGlobalScopes()->where('shop_id', $shop->id)->lockForUpdate()->max('number') + 1;

            return CateringEvent::create($attributes + ['shop_id' => $shop->id, 'number' => $number, 'status' => CateringStatus::Enquiry, 'user_id' => $userId]);
        });
    }

    /**
     * @param  list<array{kind?: ?string, menu_item_id?: mixed, name?: ?string, portions_per_head?: mixed, amount?: mixed}>  $items
     */
    public static function saveOption(CateringEvent $event, string $name, mixed $perHead, array $items, ?CateringOption $option = null): CateringOption
    {
        self::assertQuotable($event);
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['optionName' => 'Name the option, like Menu A.']);
        }

        if (! is_numeric($perHead) || (float) $perHead < 0) {
            throw ValidationException::withMessages(['perHead' => 'Enter the price per head.']);
        }

        $rows = [];

        foreach (array_values($items) as $i => $row) {
            $kind = CateringItemKind::tryFrom((string) ($row['kind'] ?? ''));
            $menuItem = filled($row['menu_item_id'] ?? null) ? MenuItem::withoutGlobalScopes()->where('shop_id', $event->shop_id)->find((int) $row['menu_item_id']) : null;
            $label = trim((string) ($row['name'] ?? '')) ?: (string) $menuItem?->name;

            if ($kind === null || $label === '') {
                continue;
            }

            if ($kind === CateringItemKind::Extra && (! is_numeric($row['amount'] ?? null) || (float) $row['amount'] < 0)) {
                throw ValidationException::withMessages(["optionItems.{$i}.amount" => 'Enter what '.$label.' costs.']);
            }

            $portions = $kind === CateringItemKind::Dish ? (is_numeric($row['portions_per_head'] ?? null) ? (float) $row['portions_per_head'] : 1.0) : null;

            if ($portions !== null && ($portions <= 0 || ! Quantity::fitsScale($portions))) {
                throw ValidationException::withMessages(["optionItems.{$i}.portions_per_head" => 'Portions per head: above zero, up to 3 decimals.']);
            }

            $rows[] = ['kind' => $kind, 'menu_item_id' => $menuItem?->id, 'name' => mb_substr($label, 0, 120), 'portions_per_head' => $portions, 'amount' => $kind === CateringItemKind::Extra ? round((float) $row['amount'], 2) : null, 'sort_order' => $i];
        }

        return DB::transaction(function () use ($event, $name, $perHead, $rows, $option) {
            $attributes = ['shop_id' => $event->shop_id, 'catering_event_id' => $event->id, 'name' => mb_substr($name, 0, 120), 'per_head_price' => round((float) $perHead, 2)];
            $option = $option ? tap($option)->update($attributes) : CateringOption::create($attributes + ['sort_order' => (int) $event->options()->count()]);
            CateringOptionItem::withoutGlobalScopes()->where('catering_option_id', $option->id)->delete();

            foreach ($rows as $row) {
                CateringOptionItem::create($row + ['shop_id' => $event->shop_id, 'catering_option_id' => $option->id]);
            }

            return $option->fresh('items');
        });
    }

    public static function removeOption(CateringOption $option): void
    {
        self::assertQuotable($option->event);
        $option->delete();
    }

    /** The quote has been sent (PDF or WhatsApp). */
    public static function markQuoted(CateringEvent $event): void
    {
        if ($event->options()->doesntExist()) {
            throw ValidationException::withMessages(['options' => 'Add at least one option to quote.']);
        }

        if ($event->status === CateringStatus::Enquiry) {
            $event->update(['status' => CateringStatus::Quoted]);
        }
    }

    /** The customer picks an option and a guaranteed headcount, usually with a deposit. */
    public static function confirm(CateringEvent $event, int $optionId, int $guaranteed, float $deposit, ?string $method, ?int $shopAccountId, ?int $userId): CateringEvent
    {
        self::assertQuotable($event);
        $option = CateringOption::withoutGlobalScopes()->where('catering_event_id', $event->id)->find($optionId)
            ?? throw ValidationException::withMessages(['optionId' => 'Choose the option the customer picked.']);

        if ($guaranteed < 1) {
            throw ValidationException::withMessages(['guaranteed' => 'Enter the headcount the customer guarantees.']);
        }

        return DB::transaction(function () use ($event, $option, $guaranteed, $deposit, $method, $shopAccountId, $userId) {
            $event->update(['chosen_option_id' => $option->id, 'guests_guaranteed' => $guaranteed, 'status' => CateringStatus::Confirmed, 'confirmed_at' => now()]);

            if ($deposit > 0) {
                self::addDeposit($event, $deposit, $method, $shopAccountId, $userId);
            }

            return $event;
        });
    }

    public static function addDeposit(CateringEvent $event, float $amount, ?string $method, ?int $shopAccountId, ?int $userId): CustomerDeposit
    {
        if (! $event->status->isOpen()) {
            throw ValidationException::withMessages(['depositAmount' => 'This event is '.mb_strtolower($event->status->label()).'.']);
        }

        return CustomerDeposits::receive($event->customer, $amount, BatchExpiry::today(), $method, $shopAccountId, $userId, note: 'Catering '.$event->reference(), cateringEvent: $event);
    }

    /**
     * What the bill would come to for a headcount, the same FoodCharges sum
     * CreateSale makes: per head times the billed guests, plus extras, less a
     * discount, plus service charge and tax.
     *
     * @return array{guests: int, items: float, discount: float, service_charge: float, tax_amount: float, total: float, deposits: float, balance: float}
     */
    public static function preview(CateringEvent $event, ?int $finalGuests, float $discount, ?string $method, ?int $shopAccountId): array
    {
        $option = $event->chosenOption ?? throw ValidationException::withMessages(['event' => 'Confirm an option first.']);
        $guests = $event->billedGuests($finalGuests);
        $items = $option->totalFor($guests);
        $discount = round(min(max(0.0, $discount), $items), 2);
        $charges = FoodCharges::compute($event->shop, FoodOrderType::Catering, $items - $discount, $method, $shopAccountId);
        $total = round($items - $discount + $charges['added'], 2);
        $deposits = min($event->depositsLeft(), $total);

        return ['guests' => $guests, 'items' => $items, 'discount' => $discount, 'service_charge' => $charges['service_charge'], 'tax_amount' => $charges['tax_amount'], 'total' => $total, 'deposits' => $deposits, 'balance' => round($total - $deposits, 2)];
    }

    /**
     * The one bill, after the event. The deposits pay first; $amountPaid now
     * (by $method), and anything left either on instalments or on the
     * customer's account.
     *
     * @param  list<array{due_date: string, amount: mixed}>  $installments
     */
    public static function bill(CateringEvent $event, ?int $finalGuests, float $discount, float $amountPaid, ?string $method, ?int $shopAccountId, array $installments, ?int $userId): Sale
    {
        if ($event->status !== CateringStatus::Confirmed) {
            throw ValidationException::withMessages(['event' => 'Only a confirmed event can be billed.']);
        }

        if ($finalGuests !== null && $finalGuests < 1) {
            throw ValidationException::withMessages(['finalGuests' => 'Enter how many guests were served.']);
        }

        return DB::transaction(function () use ($event, $finalGuests, $discount, $amountPaid, $method, $shopAccountId, $installments, $userId) {
            $event = CateringEvent::withoutGlobalScopes()->with('chosenOption.items')->lockForUpdate()->findOrFail($event->id);
            $option = $event->chosenOption;
            $guests = $event->billedGuests($finalGuests);
            $figures = self::preview($event, $finalGuests, $discount, $method, $shopAccountId);
            $paid = $method === null ? 0.0 : round($amountPaid, 2);

            if ($paid < 0 || $paid > $figures['balance'] + 0.009) {
                throw ValidationException::withMessages(['amountPaid' => 'Rs '.number_format($figures['balance'], 2).' is left after the deposits.']);
            }

            $lines = [[
                'kind' => SaleLineKind::Menu->value,
                'name' => mb_substr($option->name.' per head ('.$event->reference().')', 0, 255),
                'unit_price' => (string) (float) $option->per_head_price,
                'quantity' => $guests,
                'discount' => '0',
            ]];

            foreach ($option->items->filter(fn (CateringOptionItem $i) => $i->kind === CateringItemKind::Extra && (float) $i->amount > 0) as $extra) {
                $lines[] = ['kind' => SaleLineKind::Menu->value, 'name' => $extra->name, 'unit_price' => (string) (float) $extra->amount, 'quantity' => 1, 'discount' => '0'];
            }

            $prepaid = CustomerDeposit::withoutGlobalScopes()->where('catering_event_id', $event->id)->where('status', RecordStatus::Active->value)->orderBy('id')->get()
                ->map(fn (CustomerDeposit $d) => ['method' => SalePaymentMethod::Deposit->value, 'id' => $d->id, 'amount' => $d->remaining()])
                ->filter(fn (array $part) => $part['amount'] > 0)->values()->all();
            $left = $figures['deposits'];

            foreach ($prepaid as $i => $part) {
                $prepaid[$i]['amount'] = round(min($part['amount'], $left), 2);
                $left = round($left - $prepaid[$i]['amount'], 2);
            }

            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: $figures['discount'],
                customerId: $event->customer_id,
                userId: $userId,
                saleDate: BatchExpiry::today(),
                amountPaid: $paid,
                shopId: $event->shop_id,
                attributes: ['source' => SaleSource::FoodOrder, 'branch_id' => $event->branch_id],
                paymentMethod: $method,
                shopAccountId: $shopAccountId,
                installments: $installments,
                services: $lines,
                prepaid: array_values(array_filter($prepaid, fn (array $part) => $part['amount'] > 0)),
                food: ['order_type' => FoodOrderType::Catering, 'tip' => 0, 'tip_employee_id' => null, 'food_order_id' => null],
            );

            self::takeIngredients($event, $option, $guests, $sale);
            $event->update(['status' => CateringStatus::Billed, 'guests_final' => $finalGuests ?? $event->guests_final, 'sale_id' => $sale->id]);

            return $sale;
        });
    }

    /**
     * Cancelled. Within the cutoff before a confirmed event the shop keeps
     * what the deposits hold; otherwise they stay the customer's.
     *
     * @return bool whether the deposits were kept
     */
    public static function cancel(CateringEvent $event, ?string $reason): bool
    {
        if (! $event->status->isOpen()) {
            throw ValidationException::withMessages(['event' => 'This event is '.mb_strtolower($event->status->label()).'.']);
        }

        return DB::transaction(function () use ($event, $reason) {
            $today = BatchExpiry::today();
            $daysLeft = Carbon::parse($today)->diffInDays(Carbon::parse($event->event_date->toDateString()), false);
            $keep = $event->status === CateringStatus::Confirmed && $daysLeft <= (int) $event->shop->catering_forfeit_days;

            if ($keep) {
                foreach (CustomerDeposit::withoutGlobalScopes()->where('catering_event_id', $event->id)->where('status', RecordStatus::Active->value)->get() as $deposit) {
                    if ($deposit->remaining() > 0) {
                        CustomerDeposits::forfeit($deposit, $today);
                    }
                }
            }

            $event->update(['status' => CateringStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null]);

            return $keep;
        });
    }

    /** CancelSale on an event's bill (ServiceLines::cancelWith): confirmed again, to bill afresh. */
    public static function billCancelled(Sale $sale): void
    {
        CateringEvent::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['status' => CateringStatus::Confirmed->value, 'sale_id' => null]);
    }

    /**
     * What the chosen (or a given) option's dishes take from stock for a headcount: the prep list.
     *
     * @return array<int, int|float> product id => quantity
     */
    public static function ingredients(CateringEvent $event, ?CateringOption $option = null, ?int $guests = null): array
    {
        $option ??= $event->chosenOption ?? $event->options()->first();
        $needs = [];

        foreach ($option?->items ?? [] as $item) {
            if ($item->kind !== CateringItemKind::Dish || $item->menu_item_id === null) {
                continue;
            }

            $menuItem = MenuItem::withoutGlobalScopes()->find($item->menu_item_id);
            $portions = Quantity::normalize((float) $item->portions_per_head * ($guests ?? $event->billedGuests()));

            foreach (Recipes::needsFor($menuItem, [], $portions) as $productId => $quantity) {
                $needs[$productId] = Quantity::add($needs[$productId] ?? 0, $quantity);
            }
        }

        return $needs;
    }

    /** The quote as a WhatsApp message the shop sends from its own phone. */
    public static function quoteText(CateringEvent $event): string
    {
        $event->loadMissing(['options.items', 'customer']);
        $lines = ['Assalam o Alaikum '.$event->customer->name.', your catering quote from '.$event->shop->invoiceDisplayName().' for '.$event->title.' on '.$event->event_date->format('d M Y').' ('.$event->guests_expected.' guests):'];

        foreach ($event->options as $option) {
            $dishes = $option->items->filter(fn ($i) => $i->kind === CateringItemKind::Dish)->pluck('name')->implode(', ');
            $lines[] = '- '.$option->name.': Rs '.number_format((float) $option->per_head_price, 0).' per head'.($dishes !== '' ? ' ('.$dishes.')' : '').', about Rs '.number_format($option->totalFor($event->guests_expected), 0).' in all';
        }

        $lines[] = 'Prices before any tax. Reply to confirm your menu and guest count.';

        return implode("\n", $lines);
    }

    /** The dishes' recipes, per portion times the headcount, off stock on the bill's per-head line. */
    protected static function takeIngredients(CateringEvent $event, CateringOption $option, int $guests, Sale $sale): void
    {
        $line = SaleItem::withoutGlobalScopes()->where('sale_id', $sale->id)->where('line_kind', SaleLineKind::Menu->value)->orderBy('id')->first();

        if ($line === null) {
            return;
        }

        $cost = (float) $line->line_cost;
        $date = Carbon::parse($sale->created_at)->toDateString();

        foreach (self::ingredients($event, $option, $guests) as $productId => $quantity) {
            $cost += Recipes::take((int) $productId, $quantity, $event->shop_id, $date, ['sale_id' => $sale->id, 'sale_item_id' => $line->id]);
        }

        $cost = round($cost, 2);
        $line->forceFill(['line_cost' => $cost, 'cost_price' => $guests > 0 ? round($cost / $guests, 2) : 0])->save();
    }

    protected static function assertQuotable(CateringEvent $event): void
    {
        if (! in_array($event->status, [CateringStatus::Enquiry, CateringStatus::Quoted], true)) {
            throw ValidationException::withMessages(['event' => 'This event is '.mb_strtolower($event->status->label()).': its options are fixed.']);
        }
    }
}
