<?php

namespace App\Support;

use App\Enums\EducationTool;
use App\Enums\CourierTool;
use App\Enums\FoodTool;
use App\Enums\HealthTool;
use App\Enums\OnlineTool;
use App\Enums\ServiceTradeTool;
use App\Enums\ShopTerm;
use App\Enums\WholesaleTool;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StoreCreditEntry;
use App\Models\User;

/**
 * The Reports hub's cards, grouped the way an owner looks for them. Each card
 * shows under the same rule as the screen it opens (its permission, and the
 * tool or switch its route or sidebar link needs), plus whether the report
 * means anything for this kind of business:
 *
 * - Stock and purchasing cards need Shop::keepsStock() (not for schools,
 *   salons, spas, gyms or trainers unless they have received stock).
 * - Returns and store credit need it too: only goods are returned.
 * - Trade reports follow their tool (usesTool), as their sidebar links do.
 *
 * ReportsHubTest pins the exact card set for every business type.
 *
 * @phpstan-type Card array{title: string, text: string, route: string, params?: array<string, string>, icon: string}
 */
final class ReportCards
{
    /** @return array<string, list<array{title: string, text: string, route: string, params: array<string, string>, icon: string}>> group => cards, empty groups left out */
    public static function for(User $user): array
    {
        $shop = $user->shop;
        $can = fn (string ...$screens) => collect($screens)->contains(fn (string $screen) => $user->hasAccessTo($screen));
        $uses = fn ($tool) => (bool) $shop?->usesTool($tool);
        $stock = (bool) $shop?->keepsStock();
        // In a courier network these are head office's (courier.office).
        $headOffice = $shop !== null && CourierNetwork::atHeadOffice($shop->id);
        $devices = (bool) $shop?->sellsDevices();
        $ledger = $can('ledger-reports') && $shop?->ledger_enabled;
        $purchasing = $shop?->purchase_orders_enabled || PurchaseOrder::query()->exists();

        $groups = [
            'Sales & profit' => [
                ['Screen reports', 'Filter, total and export the records of any screen you use, all in one place.', 'reports.screens', 'table', true],
                ['Sales report', 'Sales by day or month, customer, cashier, payment method, category or product.', 'reports.sales', 'cart', $can('sales')],
                ['Gross profit', 'Revenue against the cost of goods sold, product by product.', 'profit.index', 'trend', $stock && $can('sales-view-cost-price')],
                ['Sales history', 'Every sale with its payment status, customer and invoice.', 'sales.history', 'cart', $can('sales')],
                ['Project profit', 'What each project billed against the staff time and expenses it took.', 'reports.project-profit', 'trend', $can('sales') && ProjectScope::seesCosts($user) && $uses(\App\Enums\CompanyTool::Projects)],
                ['Sales tax register', 'Every sales tax invoice line by line, with the buyer\'s numbers and HS codes, to file your return from.', 'reports.sales-tax',
                    'receipt', $can('sales') && ($shop?->sales_tax_enabled || Sale::query()->whereNotNull('tax_invoice_no')->exists())],
                ['Sales returns', 'Every return: how it was refunded and whether the goods went back to stock.', 'reports.sales-returns', 'receipt', $stock && $can('sales-returns')],
                ['Promotions', 'What each promotion sold and what it took off.', 'reports.promotions', 'coins', $stock && $can('promotions')],
                ['Sales by booker & route', 'Sales and gross profit by booker, route and brand.', 'sales-performance.index', 'trend', $uses(WholesaleTool::Routes)],
                ['Scheme claims', 'Free goods given under company schemes: claimed, waiting and received.', 'schemes.index', 'coins', $can('sales') && $uses(WholesaleTool::Schemes)],
                // Pharmacies, and any shop that has marked a medicine or has entries.
                ['Prescription register', 'Every sale of a Prescription only or Controlled medicine, with the prescriber or emergency reason.', 'prescriptions.index', 'table', $can('sales') && ((bool) $shop?->business_category?->usesMedicineFields()
                    || \App\Models\Product::query()->whereNotNull('rx_control')->exists() || \App\Models\SalePrescription::query()->exists())],
                ['Instalments', 'Phones and devices sold on instalments: what each customer still owes.', 'sales.installments', 'wallet', $devices && $can('sales')],
                ['Warranty check', 'Look up a phone or device by IMEI or serial: sold when, and under warranty or not.', 'sales.warranty', 'clock', $devices && $can('sales')],
                ['Used phone buyback', 'Phones bought from customers and traded in, and what they cost.', 'buybacks.index', 'box', $devices && $can('buybacks')],
            ],
            'Stock & purchasing' => [
                ['Stock in hand', 'Every product\'s stock today, its value at cost and selling price, by category.', 'reports.stock', 'box', $stock && $can('products')],
                ['Stock movements', 'Every change to stock: received, sold, returned, written off or adjusted, and by whom.', 'reports.stock-movements', 'table', $stock && $can('products')],
                ['Purchase report', 'What was bought, by vendor, product or receipt, with paid and owed for the period.', 'reports.purchases', 'receipt', $stock && $can('stock-ins')],
                ['Stock In receipts', 'Goods received, what they cost and what is still owed to vendors.', 'stock-ins.history', 'box', $stock && $can('stock-ins')],
                ['Expiring & expired stock', 'Batches past or near their expiry date, valued at cost.', 'stock-ins.expiry', 'clock', $stock && $can('stock-ins') && $shop?->expiry_tracking_enabled],
                ['Stock write-offs', 'Damaged, lost and expired stock taken off the shelf.', 'stock-ins.write-offs', 'minus', $stock && $can('stock-ins')],
                ['Purchase returns', 'Stock sent back to vendors, with each debit note.', 'purchase-returns.index', 'box', $stock && $can('stock-ins') && $uses(WholesaleTool::PurchaseReturns)],
                ['Goods receipts', 'What arrived against each purchase order.', 'purchase-orders.receipts', 'box', $purchasing && $can('receive-goods')],
                ['Vendor invoices', 'Vendor bills matched to goods received, and what is approved to pay.', 'purchase-orders.invoices', 'receipt', $purchasing && $can('vendor-invoices', 'vendor-invoices-approve')],
                ['Production', 'What was made, what it cost, and what was sold, wasted or is still on the shelf.', 'reports.production', 'box', $can('production') && ($uses(FoodTool::Production) || $uses(\App\Enums\CompanyTool::Manufacturing))],
                ['Production costs', 'Each product made: materials, labour and overhead, rejects and the cost of one good unit; and the materials used.', 'reports.manufacturing', 'scale', $can('production') && $uses(\App\Enums\CompanyTool::Manufacturing)],
            ],
            'Online' => [
                ['Courier payouts', 'Cash on delivery each courier holds for you and what it has paid out.', 'courier-settlements.index', 'wallet', $can('sales') && $uses(OnlineTool::CourierSettlements)],
            ],
            'Courier' => [
                ['Parcel report', 'Delivered and returned by day, shipper, city or rider, with COD collected and your charges.', 'reports.courier', 'trend', $can('parcels') && $uses(CourierTool::Parcels)],
                ['Network report', 'Each branch and route compared: days to deliver, delivered %, slow and missing parcels, and COD still at the branches.', 'reports.courier-network', 'table', $can('parcels') && $uses(CourierTool::Hubs) && $headOffice],
                ['COD cash', 'What each rider still holds, what each shipper is owed, and every deposit and payout.', 'cod.index', 'wallet', $can('cod-cash') && $uses(CourierTool::Cod)],
                ['Shipper invoices', 'Charges not billed yet, and what is still to be paid on each invoice.', 'shipper-invoices.index', 'receipt', $can('cod-cash') && $uses(CourierTool::ShipperInvoices) && $headOffice],
            ],
            'Services' => [
                ['Job cards', 'Units received, still in the workshop, overdue and delivered, with parts and labour.', 'reports.job-cards', 'table', $can('sales') && $uses(ServiceTradeTool::JobCards)],
                [ShopTerm::Appointments->for($shop), $uses(ServiceTradeTool::WalkIns) ? 'Bookings and walk-ins: served, no-shows and cancelled, by staff member.' : 'Bookings: served, no-shows and cancelled, by staff member.', 'reports.appointments', 'clock', $can('sales') && $uses(ServiceTradeTool::Appointments)],
                ['Client visits', 'How often each client came in, what they spent on services, and when they last came.', 'reports.client-visits', 'book', $can('customers') && $uses(ServiceTradeTool::ClientNotes)],
                ['Members', 'Every membership: active, expiring, frozen and lapsed.', 'memberships.index', 'book', $can('customers') && $uses(ServiceTradeTool::Memberships)],
                ['Staff earnings', 'Commission and earnings for each staff member, month by month.', 'staff-earnings.index', 'coins', $can('users') && $uses(ServiceTradeTool::StaffEarnings)],
            ],
            ShopTerm::SchoolSection->for($shop) => [
                ['Fee vouchers', 'Every voucher issued, collected and still due, month by month.', 'fee-vouchers.index', 'receipt', $can('fee-vouchers', 'fee-setup') && $uses(EducationTool::Fees)],
                ['Fee defaulters', 'Families with overdue fees, since when, and what they owe in all.', 'fee-vouchers.index', 'coins', $can('fee-vouchers', 'fee-setup') && $uses(EducationTool::Fees), ['tab' => 'defaulters']],
                ['Student attendance', 'Attendance by class, day by day or for the month.', 'student-attendance.index', 'clock', $can('student-attendance') && $uses(EducationTool::StudentAttendance)],
                ['Exam results', 'Marks, results and report cards for each exam.', 'exams.index', 'trend', $can('exams') && $uses(EducationTool::Exams)],
                ['Batches', 'Each batch\'s students and fees, and the teacher\'s share.', 'batches.index', 'book', $can('batches') && $uses(EducationTool::Batches)],
            ],
            'Food' => [
                ['Food reports', 'Items sold with their food cost, bills by order type, tax, tips and voids.', 'food-reports.index', 'trend', $uses(FoodTool::Orders)],
                ['Catering events', 'Each event\'s bill, food cost and profit, in all and per head.', 'reports.catering', 'trend', $can('catering') && $uses(FoodTool::Catering)],
            ],
            'Health' => [
                ['Health report', 'Takings from visits and admissions, by department and by doctor.', 'health-report.index', 'trend',
                    $can('reports') && $uses(HealthTool::Patients)],
            ],
            'People' => [
                ['Party ledger', 'A running statement for any customer or vendor.', 'party-ledger.index', 'book', $can('party-ledger')],
                [ShopTerm::Udhaar->for($shop), 'Who owes the shop, and how much.', 'udhaar.index', 'coins', $can('udhaar')],
                // Wholesale businesses: who owes, for how long, by area.
                ['Cheques', 'Post-dated cheques in hand and given out, and which have bounced.', 'cheques.index', 'wallet', $can('udhaar') && $uses(WholesaleTool::Cheques)],
                ['Dues aging', 'Unpaid bills and udhaar by age: 0-30, 31-60, 61-90 and over 90 days.', 'dues-aging.index', 'clock', $can('udhaar') && (bool) $shop?->billsBusinesses()],
                ['Store credit', 'Credit given on returns, what has been used and who still holds it.', 'store-credit.index', 'coins', $can('sales-returns') && ($stock || StoreCreditEntry::query()->exists())],
                ['Staff attendance', 'Who was in, late or absent, day by day and for the month.', 'staff-attendance.index', 'clock', $can('users') && $uses(ServiceTradeTool::StaffAttendance)],
                ['Payroll history', 'Payslips and salaries paid, month by month.', 'payroll.history', 'briefcase', ModuleNav::payrollHistoryVisible($user)],
                ['Staff utilisation', 'Hours each person could work against the hours logged, chargeable and idle, and their project load.', 'reports.staff-utilisation', 'clock',
                    $can('reports') && $can('projects') && ! ProjectScope::limited($user) && $uses(\App\Enums\CompanyTool::Projects)],
            ],
            'Accounts' => [
                ['Cash & balances', 'Cash in the drawer and every account\'s balance, with the day\'s money in and out.', 'cash-balances.index', 'wallet', $can('cash-balances')],
                ['Profit & loss', 'Income and expenses for any period, from the ledger.', 'ledger.profit-and-loss', 'trend', $ledger],
                ['Balance sheet', 'What the shop owns and owes on any date.', 'ledger.balance-sheet', 'scale', $ledger],
                ['Trial balance', 'Every ledger account and its balance.', 'ledger.trial-balance', 'table', $ledger],
                ['Cash book', 'Cash and bank movements, day by day.', 'ledger.cash-book', 'wallet', $ledger],
                ['Branch profit', 'Profit and loss for each branch side by side.', 'ledger.branch-profit', 'trend', $ledger && $user->shop_id && BranchContext::current()->hasMultipleBranches($user->shop_id)],
                ['Expenses', 'Rent, bills and running costs.', 'expenses.index', 'receipt', $can('expenses')],
            ],
        ];

        return collect($groups)
            ->map(fn (array $cards) => collect($cards)
                ->filter(fn (array $card) => (bool) $card[4])
                ->map(fn (array $card) => ['title' => ShopTerm::say($card[0], $shop), 'text' => ShopTerm::say($card[1], $shop), 'route' => $card[2], 'icon' => $card[3], 'params' => $card[5] ?? []])
                ->values()
                ->all())
            ->filter()
            ->all();
    }

    /** @return list<string> every visible card as "route" or "route?key=value", in hub order */
    public static function keys(User $user): array
    {
        return collect(self::for($user))->flatten(1)
            ->map(fn (array $card) => $card['params'] === [] ? $card['route'] : $card['route'].'?'.http_build_query($card['params']))
            ->values()
            ->all();
    }
}
