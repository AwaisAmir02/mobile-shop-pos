<?php

namespace App\Enums;

/**
 * Why a product's stock moved (stock_movements.kind). Every change to
 * products.stock_quantity writes a row of one of these (App\Actions\StockMovements).
 * A cancellation is its own kind, a reversing row, never an edit of the first.
 */
enum StockMovementKind: string
{
    case Opening = 'opening';
    case StockIn = 'stock_in';
    case StockInEdit = 'stock_in_edit';
    case StockInCancelled = 'stock_in_cancelled';
    case Sale = 'sale';
    case SaleEdit = 'sale_edit';
    case SaleCancelled = 'sale_cancelled';
    case SaleReturn = 'sale_return';
    case SaleReturnCancelled = 'sale_return_cancelled';
    case PurchaseReturn = 'purchase_return';
    case PurchaseReturnCancelled = 'purchase_return_cancelled';
    case WriteOff = 'write_off';
    case WriteOffCancelled = 'write_off_cancelled';
    case Production = 'production';
    case ProductionCancelled = 'production_cancelled';
    case RecipeUse = 'recipe_use';
    case RecipeReturned = 'recipe_returned';
    case Adjustment = 'adjustment';
    /** Materials issued to a factory work order, or sent out to its job worker (Company group P2). */
    case MaterialIssued = 'material_issued';
    /** Unused materials back from a work order, or the whole issue undone when it is cancelled. */
    case MaterialReturned = 'material_returned';
    /**
     * Round B: a branch's batch stock of the product when per-branch tracking began.
     * Moves nothing (quantity 0); it is where branch_balance_after counts from.
     */
    case BranchOpening = 'branch_opening';
    /** Round B, B2: sent to another branch; on its way it sits in no branch's stock. */
    case TransferOut = 'transfer_out';
    /** Received from another branch. */
    case TransferIn = 'transfer_in';
    /** A sent transfer cancelled: the stock back in the sender's own batches. */
    case TransferCancelled = 'transfer_cancelled';
    /** A spare part used on a machine (App\Actions\MaintenanceJobs). */
    case MaintenanceUse = 'maintenance_use';
    /** A spare part's use undone, or its job cancelled. */
    case MaintenanceReturned = 'maintenance_returned';
    /** A product a service used up when it was billed (hair colour, AC gas). */
    case ServiceUse = 'service_use';
    /** A service's products back, its bill cancelled. */
    case ServiceUseReturned = 'service_use_returned';

    public function label(): string
    {
        return match ($this) {
            self::Opening => 'Opening stock',
            self::StockIn => 'Stock in',
            self::StockInEdit => 'Stock in edited',
            self::StockInCancelled => 'Stock in cancelled',
            self::Sale => 'Sale',
            self::SaleEdit => 'Sale edited',
            self::SaleCancelled => 'Sale cancelled',
            self::SaleReturn => 'Sales return',
            self::SaleReturnCancelled => 'Sales return cancelled',
            self::PurchaseReturn => 'Returned to vendor',
            self::PurchaseReturnCancelled => 'Return to vendor cancelled',
            self::WriteOff => 'Write-off',
            self::WriteOffCancelled => 'Write-off cancelled',
            self::Production => 'Made in-house',
            self::ProductionCancelled => 'Production cancelled',
            self::RecipeUse => 'Used in a recipe',
            self::RecipeReturned => 'Recipe use undone',
            self::Adjustment => 'Stock adjustment',
            self::MaterialIssued => 'Issued to a work order',
            self::MaterialReturned => 'Back from a work order',
            self::BranchOpening => 'Branch stock carried in',
            self::TransferOut => 'Sent to another branch',
            self::TransferIn => 'Received from another branch',
            self::TransferCancelled => 'Transfer cancelled',
            self::MaintenanceUse => 'Used on a machine',
            self::MaintenanceReturned => 'Back from a machine job',
            self::ServiceUse => 'Used on a service',
            self::ServiceUseReturned => 'Service use undone',
        };
    }
}
