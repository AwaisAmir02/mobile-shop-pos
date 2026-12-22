<?php

namespace App\Support;

use App\Models;
use App\Services\Billing\Entitlements;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * What a countable plan row counts (PlanRow::countable): its records, either
 * made this month (Asia/Karachi, cancelled ones left out) or held now (active
 * ones). A row not listed here has nothing sensible to count, so the Plan
 * editor gives it no number. A feature paired with a LimitKey is counted by
 * Entitlements::usage instead and isn't listed.
 *
 * A row with 'bytes' counts storage, not records: that column added up, in
 * whole GB (a part of one shows as one; the limit itself is kept to the byte).
 *
 * The limit is enforced when one of these records is created
 * (PlanLimitGuard), so every screen, action, import and API path is covered
 * without a check of its own.
 */
final class PlanCounters
{
    /**
     * @return array<string, array{model: class-string<\Illuminate\Database\Eloquent\Model>, monthly: bool, unit: string, units: string, bytes?: string}>
     */
    public static function all(): array
    {
        $m = fn (string $model, string $unit, ?string $units = null) => ['model' => $model, 'monthly' => true, 'unit' => $unit, 'units' => $units ?? $unit.'s'];
        $held = fn (string $model, string $unit, ?string $units = null) => ['model' => $model, 'monthly' => false, 'unit' => $unit, 'units' => $units ?? $unit.'s'];

        return [
            // Education
            'tool:students' => $held(Models\Student::class, 'student'),
            'tool:fees' => $m(Models\FeeVoucher::class, 'fee voucher'),
            'tool:exams' => $m(Models\Exam::class, 'exam'),
            'tool:transport' => $held(Models\TransportRoute::class, 'transport route'),
            // Food
            'tool:food_orders' => $m(Models\FoodOrder::class, 'food order'),
            'tool:tables' => $held(Models\DiningTable::class, 'table'),
            'tool:kitchen' => $held(Models\KitchenStation::class, 'kitchen station'),
            'tool:menu' => $held(Models\MenuItem::class, 'menu item'),
            'tool:production' => $m(Models\ProductionRun::class, 'production run'),
            'tool:cake_orders' => $m(Models\CakeOrder::class, 'cake order'),
            'tool:catering' => $m(Models\CateringEvent::class, 'catering event'),
            'tool:reservations' => $m(Models\TableReservation::class, 'reservation'),
            // Salon, gym & repair
            'tool:job_cards' => $m(Models\JobCard::class, 'job card'),
            'tool:service_menu' => $held(Models\ServiceItem::class, 'service'),
            'tool:appointments' => $m(Models\Appointment::class, 'appointment'),
            'tool:memberships' => $m(Models\Membership::class, 'membership'),
            'tool:vouchers' => $m(Models\GiftVoucher::class, 'gift voucher'),
            'tool:check_ins' => $m(Models\CheckIn::class, 'check-in'),
            'tool:biometric' => $held(Models\BiometricDevice::class, 'fingerprint device'),
            'tool:broadcasts' => $m(Models\Broadcast::class, 'broadcast'),
            // Wholesale & companies
            'tool:cheques' => $m(Models\Cheque::class, 'cheque'),
            'tool:returns' => $m(Models\PurchaseReturn::class, 'purchase return'),
            'tool:orders' => $m(Models\SalesOrder::class, 'sales order'),
            'tool:routes' => $held(Models\DeliveryRoute::class, 'delivery route'),
            'tool:schemes' => $held(Models\Scheme::class, 'scheme'),
            'tool:manufacturing' => $m(Models\WorkOrder::class, 'work order'),
            'tool:quotations' => $m(Models\Quotation::class, 'quotation'),
            'tool:proposals' => $m(Models\Proposal::class, 'proposal'),
            'tool:deliverables' => $held(Models\DeliverableVersion::class, 'GB of project files', 'GB of project files') + ['bytes' => 'file_size'],
            'tool:projects' => $m(Models\Project::class, 'project'),
            'tool:retainers' => $held(Models\Retainer::class, 'retainer'),
            'tool:imports' => $m(Models\ImportShipment::class, 'import shipment'),
            'tool:enquiries' => $m(Models\Enquiry::class, 'enquiry', 'enquiries'),
            // Courier & Logistics
            'tool:parcels' => $m(Models\Consignment::class, 'parcel'),
            'tool:pickups' => $m(Models\Pickup::class, 'pickup'),
            'tool:cod_payouts' => $m(Models\ShipperPayout::class, 'shipper payout'),
            'tool:parcel_forwarding' => $m(Models\ConsignmentForward::class, 'forwarded parcel'),
            'tool:courier_riders' => $held(Models\CourierRider::class, 'rider'),
            // Online
            'tool:settlements' => $m(Models\CourierSettlement::class, 'courier payout'),
            'tool:marketplace' => $m(Models\MarketplaceImport::class, 'Daraz import'),
            'tool:paylinks' => $m(Models\SalePaymentLink::class, 'payment link'),
            'tool:storefronts' => $held(Models\StoreConnection::class, 'connected store'),
            // Retail counter modules
            'module:repairs' => $m(Models\Repair::class, 'repair'),
            'module:sim-sales' => $m(Models\SimSale::class, 'SIM sale'),
            'module:balance-loads' => $m(Models\BalanceLoad::class, 'balance load'),
            'module:wallet-loads' => $m(Models\WalletLoad::class, 'wallet load'),
            'module:bills' => $m(Models\BillPayment::class, 'bill payment'),
            'module:nadra-verifications' => $m(Models\NadraVerification::class, 'NADRA verification'),
            'module:buybacks' => $m(Models\Buyback::class, 'buyback'),
            // Plan features with no LimitKey of their own
            'purchase_orders' => $m(Models\PurchaseOrder::class, 'purchase order'),
            'payroll' => $held(Models\Employee::class, 'employee'),
            'couriers' => $m(Models\Shipment::class, 'booked parcel'),
            'ads' => $m(Models\MetaAdCampaign::class, 'ad'),
            'services' => $held(Models\ServiceItem::class, 'service'),
        ];
    }

    /** @return array{model: class-string<\Illuminate\Database\Eloquent\Model>, monthly: bool, unit: string, units: string, bytes?: string}|null */
    public static function for(string $key): ?array
    {
        static $all = null;
        $all ??= self::all();

        return $all[$key] ?? null;
    }

    /** How many $key counts for the shop now. */
    public static function usage(int $shopId, string $key): int
    {
        $counter = self::for($key) ?? throw new \InvalidArgumentException("Plan row {$key} isn't counted.");

        return isset($counter['bytes'])
            ? (int) ceil(self::bytes($shopId, $key) / self::GB)
            : self::query($counter['model'], $shopId, $counter['monthly'])->count();
    }

    public const GB = 1024 ** 3;

    /** What a storage row's files take, in bytes. */
    public static function bytes(int $shopId, string $key): int
    {
        $counter = self::for($key);

        return (int) self::query($counter['model'], $shopId, $counter['monthly'])->sum($counter['bytes']);
    }

    /** Whether making $record would take the shop past $limit on row $key. */
    public static function wouldExceed(Model $record, int $shopId, string $key, int $limit): bool
    {
        $column = self::for($key)['bytes'] ?? null;

        if ($column === null) {
            return self::usage($shopId, $key) + 1 > $limit;
        }

        // A record that stores nothing (a link) always fits.
        $adding = (int) $record->getAttribute($column);

        return $adding > 0 && self::bytes($shopId, $key) + $adding > $limit * self::GB;
    }

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    protected static function query(string $model, int $shopId, bool $monthly): Builder
    {
        $instance = new $model;
        $columns = self::columns($instance->getTable());
        $query = $model::withoutGlobalScopes()->where('shop_id', $shopId);

        if ($monthly) {
            $query->whereBetween('created_at', app(Entitlements::class)->monthRange());

            if (in_array('cancelled_at', $columns, true)) {
                $query->whereNull('cancelled_at');
            }

            return $query;
        }

        return match (true) {
            in_array('is_active', $columns, true) => $query->where('is_active', true),
            // Students who left, and retainers paused or ended, don't count.
            in_array('status', $columns, true) && in_array($model, [Models\Student::class, Models\Retainer::class], true) => $query->where('status', 'active'),
            default => $query,
        };
    }

    /** @return list<string> */
    protected static function columns(string $table): array
    {
        static $columns = [];

        return $columns[$table] ??= Schema::getColumnListing($table);
    }
}
