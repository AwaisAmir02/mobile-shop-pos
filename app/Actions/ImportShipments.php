<?php

namespace App\Actions;

use App\Models\PurchaseOrder;
use App\Models\ImportShipment;
use App\Models\StockIn;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An importer's shipments (Company group P2): one purchase order can arrive
 * in several, each with its letter of credit, bill of lading, vessel and
 * dates. Goods receipts are made against a shipment, and its landed charges
 * are spread over the batches those receipts made (LandedCosts).
 */
class ImportShipments
{
    public const FIELDS = ['reference', 'lc_number', 'lc_bank', 'lc_date', 'bl_number', 'vessel', 'containers', 'port', 'shipped_on', 'expected_on', 'arrived_on', 'cleared_on', 'allocation_basis', 'note'];

    public static function create(PurchaseOrder $order, array $fields, ?int $userId): ImportShipment
    {
        $values = self::checked($fields);

        return DB::transaction(function () use ($order, $values, $userId) {
            $number = (int) ImportShipment::withoutGlobalScopes()->where('shop_id', $order->shop_id)->lockForUpdate()->max('number') + 1;

            return ImportShipment::create($values + ['shop_id' => $order->shop_id, 'purchase_order_id' => $order->id, 'number' => $number, 'user_id' => $userId]);
        });
    }

    public static function update(ImportShipment $shipment, array $fields): ImportShipment
    {
        if ($shipment->cancelled_at !== null) {
            throw ValidationException::withMessages(['shipment' => 'This shipment is cancelled.']);
        }

        $values = self::checked($fields);

        // The basis can't change once a charge has been spread by it.
        if ($values['allocation_basis'] !== $shipment->allocation_basis && $shipment->charges()->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['allocation_basis' => 'Charges have already been spread by '.$shipment->allocation_basis.'. Cancel them first to change how they are spread.']);
        }

        $shipment->update($values);

        return $shipment;
    }

    /** A shipment entered by mistake: only while nothing was received on it. */
    public static function cancel(ImportShipment $shipment): void
    {
        if ($shipment->grns()->exists() || $shipment->charges()->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['shipment' => 'Goods or charges are recorded on this shipment, so it can\'t be cancelled.']);
        }

        $shipment->update(['cancelled_at' => now()]);
    }

    /** The batches its receipts made, still standing. */
    public static function batches(ImportShipment $shipment): Collection
    {
        return StockIn::withoutGlobalScopes()
            ->whereIn('grn_line_id', DB::table('grn_lines')->join('grns', 'grns.id', '=', 'grn_lines.grn_id')->where('grns.import_shipment_id', $shipment->id)->where('grns.status', '!=', 'cancelled')->select('grn_lines.id'))
            ->where('status', '!=', 'cancelled')
            ->orderBy('id')
            ->get();
    }

    protected static function checked(array $fields): array
    {
        $values = [];

        foreach (self::FIELDS as $field) {
            $value = trim((string) ($fields[$field] ?? ''));
            $values[$field] = $value === '' ? null : $value;
        }

        foreach (['lc_date', 'shipped_on', 'expected_on', 'arrived_on', 'cleared_on'] as $date) {
            if ($values[$date] !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $values[$date])) {
                throw ValidationException::withMessages([$date => 'Enter a date.']);
            }
        }

        foreach (['reference' => 60, 'lc_number' => 60, 'lc_bank' => 100, 'bl_number' => 60, 'vessel' => 100, 'containers' => 255, 'port' => 100, 'note' => 500] as $field => $max) {
            if ($values[$field] !== null && mb_strlen($values[$field]) > $max) {
                throw ValidationException::withMessages([$field => "Keep it to $max characters."]);
            }
        }

        if ($values['arrived_on'] !== null && $values['shipped_on'] !== null && $values['arrived_on'] < $values['shipped_on']) {
            throw ValidationException::withMessages(['arrived_on' => 'It can\'t arrive before it was shipped.']);
        }

        if ($values['cleared_on'] !== null && $values['arrived_on'] !== null && $values['cleared_on'] < $values['arrived_on']) {
            throw ValidationException::withMessages(['cleared_on' => 'It can\'t be cleared before it arrived.']);
        }

        $values['allocation_basis'] = in_array($values['allocation_basis'], ['value', 'quantity'], true) ? $values['allocation_basis'] : 'value';

        return $values;
    }
}
