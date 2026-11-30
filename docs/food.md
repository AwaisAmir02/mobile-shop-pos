# Food group (P1)

This covers restaurants (with or without dine-in), home kitchens, and bakeries and sweet shops. Catering and table reservations are P2.

## Sub-types and tools

| Sub-type | `BusinessCategory` | Tools (`FoodTool`) |
|---|---|---|
| Restaurant, café or fast food | `restaurant` | orders, menu, kitchen, riders, tables |
| Home kitchen | `home_kitchen` | orders, menu, kitchen, riders |
| Bakery & sweets | `bakery` (the old value, back in signup) | orders, menu, riders, production, cake orders |

- Fast food is a cuisine, not a type. A counter, juice corner, thela or stall is a restaurant with dine-in switched off on Food Setup (`Shop::servesDineIn()`), or a home kitchen.
- A restaurant can also run a bakery counter (`business_addons`), and it then gets both tool lists.
- All three sub-types start with:
  - expiry tracking on;
  - weighed quantities on;
  - one "Kitchen" station.
- Staff attendance and the fingerprint device are reused as they are.

## Sales tax: the shop's own rates, nothing more

- The tax is set per shop on Food Setup:
  - a cash rate and a card/wallet rate;
  - whether prices include the tax or it is added on top;
  - a label printed on the bill.
- The bill's payment method picks the rate. The card rate applies when the bill is paid into one of the shop's accounts. Cash, unpaid, and rider cash-on-delivery bills use the cash rate.
- The tax is charged on the items after discount plus the service charge. Delivery charges are not taxed.
- One calculation does all of this: `App\Support\FoodCharges`. Both the billing preview and `CreateSale` use it.
- **There is no PRA / SRB / KPRA / FBR integration.** Nothing is sent to a tax authority, and receipts carry no authority invoice number or QR code.
  - The app and the site never claim compliance or e-invoicing. `FoodScreensTest` checks for those words.
  - Integration is a separate track. It starts only once the owner registers as an integrator and gets the API spec.
- Ledger: the tax sits in **2300 Sales Tax Collected on Bills**, a liability.
  - Paying it over to the authority is not modelled yet. Recording that payment as an expense would count the tax twice.
  - This is a question for the accountant.

## Ingredients: never block the bill

A retail sale is refused when stock is short (`CreateSale`). A kitchen bill is not, by the owner's decision (2026-11-28). The food has already been served, and kitchen stock records are rarely exact.

`App\Actions\Recipes` takes each menu line's recipe when the bill is made, not when the ticket prints:

- What stock holds is taken, batch by batch, in the shop's sell order. Expired batches are drawn too, and the report lists them.
- What stock doesn't hold is a **shortfall** row (`food_ingredient_uses.shortfall`), valued at the ingredient's last cost.
- A shortfall is never taken from stock and never posted. It only shows on Food Reports, as food cost and on the ingredients table.
- The bill's cost is what really left stock. It is held exactly in `sale_items.line_cost`, as the value of each batch before the draw less its value after.
- Because of that, Inventory in the ledger matches the batches to the paisa. The cost-of-sales health check, the gross profit report and the ledger all read `line_cost` when it is set.
- Cancelling the bill puts back what it took, to the same batches.

Bakery production (`ProductionRuns`) follows the same rule:

- The finished goods come in as their own batch: a `stock_ins` row with `production_run_id` and no vendor, at what the ingredients cost, with their own expiry date.
- A production batch has no payable, so `StockInBuilder` skips it. `ProductionRunBuilder` posts only the paisa that rounding to a per-unit cost leaves over.
- The batch can't be edited or cancelled from Stock In. It is undone from Production, which gives the ingredients back.

## Bills, splits, voids

- An order (`FoodOrder`) is not a sale. Each share of it becomes its own Sale when it is billed (`FoodOrders::bill`), with `source = food_order`. A bill with no split is one share.
- Each share has its own payment method, and so its own tax rate.
- A split is by item: a line can be shared out by whole pieces. Equal splits are not built.
- A line already sent to the kitchen can only be voided, with a reason, and only by someone with `sales-edit-cancel`.
- A food bill can't be edited or returned. Cancelling it gives the ingredients back and opens the order again, so it can be billed afresh.
- Food bills don't count towards `SalesPerMonth`.

## Service charge and tips

- **Service charge:** a % of the items after discount, only for the order types the shop ticks. It is income (4480).
- **Tips:**
  - A tip goes to whoever took the order (`food_orders.waiter_id`). There is no pool.
  - It is held in **2310 Tips Owed to Staff** and paid on that person's payslip, on a "Tips" line, through `App\Support\Tips`. This is the same lock and carry-forward pattern as commission and fee share.
  - `payslips.tips_paid` makes the payslip debit 2310 instead of salaries.
  - If a bill is cancelled after its payslip is paid, the tip comes off the next payslip.

## Riders

A rider is one of the shop's staff. Their deliveries use the courier cash-on-delivery path, with no separate settlement model:

- A delivery bill becomes a parcel with `courier = own_rider`, `rider_id` set and `cod_tracked` on. While it is out, the money is not in the customer's dues.
- When the rider hands the cash in, it is settled through `CourierSettlements::record`, with no deductions.
- MoneyFlow shows it as "Rider cash handed in".

## Printing

- Kitchen tickets and the 80mm bill are browser-print pages (`App\Services\FoodPrintService`, views `pdf/food-kot` and `pdf/food-receipt`).
- The kitchen display (`kitchen.index`) works in any browser, so a cheap Android tablet or TV works.
- Silent printing to several printers (QZ Tray or a Windows agent) is P2.

## Allergen notes

A menu item's allergen note is the shop's own text. It is always shown as theirs and is never presented as checked. Nothing in the app shows a food-safety, licence or certification badge.

## P2 (2026-11-28)

### Catering
- **The sub-type.** `catering` is the fourth signup type. It can run together with Restaurant.
- **The quote.**
  - A `CateringEvent` holds one or more `CateringOption`s. Each option has a price per head, its dishes and fixed extras.
  - The quote goes out as `CateringQuotePdfService`, and as a WhatsApp message the shop sends from its own phone (a `wa.me` link, no template).
- **Confirming.** The customer picks an option and a guaranteed headcount, and pays a `CustomerDeposit` (`catering_event_id`).
- **The bill.** There is one bill, made after the event, through `CateringEvents::bill` → `CreateSale`.
  - It is for the final headcount, but never fewer guests than the guaranteed number.
  - Extras are lines of their own.
  - The deposits pay first. The rest is paid now, put on `CreateSale` instalments, or left on the customer's account.
  - Tax and service charge use `FoodOrderType::Catering`.
- **Stock.** The dishes' recipes are taken per portion × headcount, under the never-block rule. The cost goes on the per-head line's `line_cost`. A prep list shows the same quantities before the event.
- **Cancelling.**
  - Within `shops.catering_forfeit_days` (default 7) of a confirmed event, the shop keeps what the deposits hold (`CustomerDeposits::forfeit`, 4470).
  - Earlier than that, the deposit stays the customer's.
  - Cancelling the bill puts the event back to confirmed.

### Reservations
- **Booking.** Staff enter `TableReservation`s.
  - A booking holds its table for `reservation_minutes` (default 90).
  - Two bookings can't overlap on one table. This is the Appointments clash check, keyed to the table, under a lock.
  - With no table chosen, the smallest free table that fits is given.
- **Seating.** "Seat" opens the table's food order.
- **Deposits.** They are off by default (`reservation_deposits`). A no-show keeps the deposit; a cancellation leaves it the customer's.
- **Reminders.**
  - Sent by `food:reminders` (every 15 minutes) on the approved `appointment_reminder` template as it stands ("…for a table for 4"), with `NotificationType::AppointmentReminder`.
  - They are gated like the service reminders. Nothing new is submitted to Meta.

### QR ordering
- **The code.** It is `dining_tables.qr_token`, and the page is `/t/{token}`: no login, throttled.
- **When it takes orders.** Only while the table has an open order (staff seated it).
- **The cart.** It stays in the guest's browser until they send it.
- **Guest lines.**
  - They go through `FoodOrders::addMenuItem` (the same add-on rules and prices staff use) as `FoodItemStatus::Pending`.
  - Staff approve them (sent to the kitchen) or decline them, unless `qr_orders_need_approval` is off.
  - The bill is refused while any are pending.
- **Payment.** Pay later only.
- **The poster.** One poster per table (`TableQrPdfService`). "New code" kills the old one.

### Printing
- **Jobs.**
  - `PrintJobs` queues ESC/POS jobs (`App\Printing\TicketRenderer`): one per station printer on each kitchen send, and bills on the printers marked for bills.
  - A shop with no printers queues nothing.
- **The agent.**
  - The Windows agent (`agent/windows`) polls `POST /print-agent/v1/claim` with its token and reports back on `/jobs/{id}/result`.
  - A job not reported within 60 seconds is queued again. After 3 failed tries it stops and waits for Retry.
  - Browser printing stays as the fallback.
- **Signing and download.** See `agent/windows/README.md`. The owner buys an OV code-signing certificate. `PRINT_AGENT_DOWNLOAD_URL` points at the signed exe.

### Delivery platforms
- **The inbox.** Platform orders come through the existing store inbox. A food shop's Channel API v1 connection is made with `StoreConnections::createForKitchen` (`to_kitchen`).
- **Arriving.** `StoreOrders::receive` calls `PlatformOrders::received`, which:
  - matches items by their code (`store_menu_mappings`);
  - sets `accept_by` to `accept_minutes` from now (default 8);
  - auto-accepts if the connection is set to (`auto_accept`).
- **Accepting.** Accepting makes a delivery `FoodOrder` at the platform's prices and sends it to the kitchen. A plain `StoreOrders::accept` refuses such an order.
- **Pickup.** "Picked up" bills it as `StoreDriver::saleSource()`: Online for the API, Foodpanda for foodpanda.
  - A marketplace holds the money until its payout (`Shipments::recordMarketplace` → `CourierSettlements`).
  - A cash-on-delivery website order goes out with the shop's own riders.
  - A prepaid one is paid into the connection's account.
- **Telling the platform.** Every status goes through `App\Platforms\DeliveryPlatforms::push`.
  - Channel API v1 hears signed events: `order.accepted`, `order.prepared`, `order.picked_up`. Rejections already send `order.rejected`.
  - foodpanda hears nothing. There is no Delivery Hero partnership or credentials yet.
- **Plan limits.** Food shops are exempt from `OnlineOrdersPerMonth`.
- **Not done yet.** A platform's add-on choices aren't mapped: they arrive in the item's name and go to the kitchen as its note.

## Own website (2026-11-30)

A restaurant's own website connects like any shop's, in **Settings › Integrations › Online Store** (plan feature `online_store_enabled`). Platform Orders stays for delivery apps. See docs/channel-api-v1.md, "Your own website".

- **Menu on the website.** Every active item is on it, with deals and add-ons, unless **On website** is switched to Hidden on Menu. An item finished for today shows as unavailable. It's served by `GET /menu`, the public `menu.json` feed and the hosted order page (`App\Support\WebsiteMenu`).
- **Menu events.** `menu.updated` (several quick edits send one) and `menu_item.availability_changed` go to an own-website connection with a callback (`App\Support\MenuEvents`). The calls are made from MenuItems and ModifierGroups.
- **Orders.** Menu lines carry `menu_item_id` and `option_ids`, checked with staff's rules (`FoodOrders::chosenModifiers`) and priced from the menu (`WebsiteOrders::check`). Such an order is `to_kitchen` from the moment it arrives.
  - Staff use **Accept into the kitchen** on the Online Store order. That runs PlatformOrders::accept's own-website branch: the add-on choices become the food line's modifiers, not a note.
  - Then **Prepared** and **Out for delivery, bill it** (the shop's rider collects the cash), or **Collected, bill it** for a takeaway (paid in cash at the counter).
- **Not built:** kg items on the website (whole numbers in v1), online payment on the hosted page, customer accounts.
