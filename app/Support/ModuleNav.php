<?php

namespace App\Support;

use App\Enums\HealthTool;
use App\Enums\RetailTool;
use App\Enums\SharedTool;
use App\Enums\ShopScreen;
use App\Models\Payslip;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * The section tabs under a module's page header (x-ui.module-tabs), in one place
 * so every module's tabs look and behave the same (docs/design-system.md).
 *
 * Presentation only. Each tab repeats the visibility rule the link it replaced
 * already had; the screens behind them keep their own route and mount guards,
 * so hiding a tab is never the protection.
 */
class ModuleNav
{
    /**
     * @return list<array{label: string, route: string}>
     */
    public static function tabs(string $module, ?User $user = null): array
    {
        $user ??= Auth::user();

        if (! $user) {
            return [];
        }

        $shop = $user->shop;

        $tabs = match ($module) {
            'sales' => [
                ['label' => 'Register', 'route' => 'sales.index', 'show' => (bool) $shop?->showsModule(\App\Enums\TypeModule::Sales)],
                ['label' => 'History', 'route' => 'sales.history', 'show' => true],
                ['label' => 'Instalments', 'route' => 'sales.installments', 'show' => (bool) $shop?->sellsDevices()],
                ['label' => 'Warranty Check', 'route' => 'sales.warranty', 'show' => (bool) $shop?->sellsDevices()],
                ['label' => 'Orders', 'route' => 'sales-orders.index', 'show' => (bool) $shop?->usesTool(\App\Enums\WholesaleTool::SalesOrders)],
                ['label' => 'Load Sheets', 'route' => 'load-sheets.index', 'show' => (bool) $shop?->usesTool(\App\Enums\WholesaleTool::SalesOrders)],
                ['label' => 'My Shift', 'route' => 'cash-shifts.index', 'show' => (bool) $shop?->usesTool(RetailTool::CashShifts)],
            ],
            'stock' => [
                ['label' => 'Receipts', 'route' => 'stock-ins.history', 'show' => true],
                ['label' => 'Expiring & Expired', 'route' => 'stock-ins.expiry', 'show' => (bool) $shop?->expiry_tracking_enabled],
                ['label' => 'Write-offs', 'route' => 'stock-ins.write-offs', 'show' => true],
                ['label' => 'Purchase Returns', 'route' => 'purchase-returns.index', 'show' => (bool) $shop?->usesTool(\App\Enums\WholesaleTool::PurchaseReturns)],
                // Round B: only a shop keeping stock per branch, with more than one, moves it between them.
                ['label' => 'Transfers', 'route' => 'stock-transfers.index', 'show' => (bool) $shop?->branch_stock_enabled && $user->hasAccessTo('stock-transfers') && BranchContext::current()->hasMultipleBranches($user->shop_id)],
            ],
            'purchasing' => [
                ['label' => 'Orders', 'route' => 'purchase-orders.index', 'show' => true],
                ['label' => 'Goods Receipts', 'route' => 'purchase-orders.receipts', 'show' => $user->hasAccessTo('receive-goods')],
                ['label' => 'Vendor Invoices', 'route' => 'purchase-orders.invoices', 'show' => $user->hasAccessTo('vendor-invoices') || $user->hasAccessTo('vendor-invoices-approve')],
            ],
            'warehouse' => [
                ['label' => 'Bins', 'route' => 'warehouse.index', 'show' => true],
                ['label' => 'Stock Counts', 'route' => 'warehouse.counts', 'show' => true],
                ['label' => 'Branch Levels', 'route' => 'warehouse.levels', 'show' => (bool) $shop?->branch_stock_enabled && BranchContext::current()->hasMultipleBranches($user->shop_id)],
            ],
            'quality' => [
                ['label' => 'Inspections', 'route' => 'quality.index', 'show' => true],
                ['label' => 'Inspection Plans', 'route' => 'quality.plans', 'show' => true],
                ['label' => 'Problems', 'route' => 'quality.issues', 'show' => true],
                ['label' => 'Defect Rates', 'route' => 'quality.rates', 'show' => true],
            ],
            'library' => [
                ['label' => 'Issue & Return', 'route' => 'library.index', 'show' => $user->hasAccessTo('library')],
                ['label' => 'Books', 'route' => 'library.books', 'show' => $user->hasAccessTo('library')],
                ['label' => 'Rules & Fines', 'route' => 'library.rules', 'show' => $user->hasAccessTo('settings')],
            ],
            // Hospitals & Clinics: the desk's screens and the clinical ones, each only with its tool and permission.
            'health' => [
                ['label' => 'Patients', 'route' => 'patients.index', 'show' => (bool) $shop?->usesTool(HealthTool::Patients)],
                ['label' => 'OPD', 'route' => 'opd.index', 'show' => (bool) $shop?->usesTool(HealthTool::Opd)],
                ['label' => 'Lab', 'route' => 'lab.index', 'show' => $shop?->usesTool(HealthTool::LabOrders) && $user->hasAccessTo(ShopScreen::HealthClinical)],
                ['label' => 'Dispensary', 'route' => 'dispensary.index', 'show' => $shop?->usesTool(HealthTool::Dispensary) && $user->hasAccessTo(ShopScreen::HealthClinical)],
                ['label' => 'Beds', 'route' => 'wards.index', 'show' => $shop?->usesTool(HealthTool::Wards) && $user->hasAccessTo(ShopScreen::HealthDesk)],
                ['label' => 'Nursing', 'route' => 'nursing.index', 'show' => $shop?->usesTool(HealthTool::InpatientCharts) && $user->hasAccessTo(ShopScreen::HealthClinical)],
                ['label' => 'Emergency', 'route' => 'emergency.index', 'show' => (bool) $shop?->usesTool(HealthTool::Emergency)],
                ['label' => 'Theatre', 'route' => 'theatre.index', 'show' => $shop?->usesTool(HealthTool::Theatre) && $user->hasAccessTo(ShopScreen::HealthDesk)],
                ['label' => 'Panel Claims', 'route' => 'claims.index', 'show' => $shop?->usesTool(HealthTool::PanelBilling) && $user->hasAccessTo(ShopScreen::HealthDesk)],
            ],
            // The emergency room's register and the medico-legal register beside it (clinical only).
            'emergency' => [
                ['label' => 'ER Register', 'route' => 'emergency.index', 'show' => true],
                ['label' => 'MLC Register', 'route' => 'emergency.mlc', 'show' => $user->hasAccessTo(ShopScreen::HealthClinical)],
            ],
            // The blood bank (clinical only, like its route).
            'blood-bank' => [
                ['label' => 'Stock', 'route' => 'blood-bank.index', 'show' => true],
                ['label' => 'Requests', 'route' => 'blood-bank.requests', 'show' => true],
                ['label' => 'Donations', 'route' => 'blood-bank.donations', 'show' => true],
                ['label' => 'Donors', 'route' => 'blood-bank.donors', 'show' => true],
            ],
            'online-booking' => [
                ['label' => 'Waitlist', 'route' => 'online-booking.index', 'show' => $user->hasAccessTo('sales')],
                ['label' => 'Booking Page', 'route' => 'online-booking.setup', 'show' => $user->hasAccessTo('settings')],
            ],
            'capacity' => [
                ['label' => 'Load', 'route' => 'capacity.index', 'show' => true],
                ['label' => 'Work Centres', 'route' => 'work-centres.index', 'show' => true],
                ['label' => 'Routings', 'route' => 'capacity.routings', 'show' => true],
            ],
            'maintenance' => [
                ['label' => 'Due', 'route' => 'maintenance.index', 'show' => true],
                ['label' => 'Jobs', 'route' => 'maintenance.jobs', 'show' => true],
                ['label' => 'Work Centres', 'route' => 'work-centres.index', 'show' => true],
            ],
            'payroll' => [
                ['label' => 'Employees', 'route' => 'payroll.employees', 'show' => $user->hasAccessTo('payroll')],
                ['label' => 'Run Payroll', 'route' => 'payroll.run', 'show' => $user->hasAccessTo('payroll-run')],
                ['label' => 'Advances', 'route' => 'payroll.advances', 'show' => $user->hasAccessTo('payroll')],
                ['label' => 'History', 'route' => 'payroll.history', 'show' => $user->hasAccessTo('payroll')],
                ['label' => 'Deduction Types', 'route' => 'payroll.deduction-types', 'show' => $user->hasAccessTo('payroll')],
                ['label' => 'Leave', 'route' => 'leave.index', 'show' => $user->hasAccessTo('payroll') && (bool) $shop?->usesTool(SharedTool::StaffLeave)],
            ],
            'accounts' => [
                ['label' => 'Trial Balance', 'route' => 'ledger.trial-balance', 'show' => true],
                ['label' => 'Profit & Loss', 'route' => 'ledger.profit-and-loss', 'show' => true],
                ['label' => 'Balance Sheet', 'route' => 'ledger.balance-sheet', 'show' => true],
                ['label' => 'Cash Book', 'route' => 'ledger.cash-book', 'show' => true],
                ['label' => 'Branch Profit', 'route' => 'ledger.branch-profit', 'show' => $user->shop_id && BranchContext::current()->hasMultipleBranches($user->shop_id)],
                ['label' => 'Ledger Health', 'route' => 'ledger.health', 'show' => true],
                ['label' => 'Owner & Held Money', 'route' => 'ledger.owner-money', 'show' => (bool) $user->is_owner],
            ],
            'marketing' => [
                ['label' => 'Overview', 'route' => 'marketing.index', 'show' => $user->hasAccessTo('marketing-analytics')],
                ['label' => 'Posts & Share kit', 'route' => 'marketing.posts', 'show' => $user->hasAccessTo('marketing')],
                ['label' => 'Reviews', 'route' => 'marketing.reviews', 'show' => $user->hasAccessTo('marketing')],
                ['label' => 'QR codes', 'route' => 'marketing.qr', 'show' => $user->hasAccessTo('marketing')],
                ['label' => 'Ads', 'route' => 'marketing.ads', 'show' => $user->hasAccessTo('marketing-ads') && $shop?->ads_enabled],
            ],
            default => [],
        };

        return array_values(array_map(
            fn (array $tab) => ['label' => $tab['label'], 'route' => $tab['route']],
            array_filter($tabs, fn (array $tab) => $tab['show']),
        ));
    }

    /**
     * Payroll history stays reachable after payroll is switched off, as long as
     * payslips exist. Same rule the Reports screen used for its link.
     */
    public static function payrollHistoryVisible(?User $user = null): bool
    {
        $user ??= Auth::user();

        return (bool) $user?->hasAccessTo('payroll') && ($user->shop?->payroll_enabled || Payslip::query()->exists());
    }
}
