<?php

namespace App\Support;

use App\Actions\Franchises;
use App\Enums\BusinessCategory;
use App\Enums\CourierTool;
use App\Models\CourierSetting;
use App\Models\Shop;
use App\Models\ShopAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Whether a courier runs as a network of branches (Courier Network N1), and
 * which of them is head office: the Main branch. A local courier, or a
 * network whose plan has no Hubs row, works exactly as a single office does.
 */
class CourierNetwork
{
    public static function usedBy(int|Shop|null $shop): bool
    {
        $shop = is_int($shop) ? Shop::find($shop) : $shop;

        return $shop?->business_category === BusinessCategory::CourierNetwork && $shop->usesTool(CourierTool::Hubs);
    }

    /** The branch parcel screens and lists narrow to right now, or null for all of them. Main is a branch like the others here: working there doesn't show anyone the rest (owner, 2026-12-21). */
    public static function viewingBranchId(): ?int
    {
        $branchId = BranchContext::current()->scopeBranchId();

        return $branchId !== null && self::usedBy(Auth::user()?->shop) ? $branchId : null;
    }

    public static function headOfficeId(int $shopId): int
    {
        return BranchContext::current()->mainBranchIdFor($shopId);
    }

    /** Money for shippers and franchises is the whole company's: only for the owner and staff given every branch. Working at Main isn't enough. */
    public static function atHeadOffice(int $shopId): bool
    {
        return BranchContext::current()->restrictedBranchId() === null || ! self::usedBy($shopId);
    }

    /** Where Leopards and PostEx pay their COD: the branch chosen in Courier Setup, or head office while none is, it is archived or a franchise runs it. */
    public static function partnerCodBranchId(int $shopId): int
    {
        $chosen = CourierSetting::of($shopId)->partner_cod_branch_id;

        return $chosen !== null && BranchContext::current()->branchesFor($shopId)->contains('id', $chosen) && Franchises::runningAt($shopId, $chosen) === null ? (int) $chosen : self::headOfficeId($shopId);
    }

    /** Head office, or whoever is working at the branch that receives it. */
    public static function takesPartnerCod(int $shopId): bool
    {
        return self::atHeadOffice($shopId) || BranchContext::current()->restrictedBranchId() === self::partnerCodBranchId($shopId);
    }

    /** Money that belongs at head office can't go into another branch's own account. */
    public static function assertOfficeAccount(int $shopId, ?int $accountId): void
    {
        $owner = $accountId === null ? null : ShopAccount::withoutGlobalScopes()->whereKey($accountId)->value('branch_id');

        if ($owner !== null && $owner !== self::headOfficeId($shopId)) {
            throw ValidationException::withMessages(['paidFrom' => 'COD goes into the branch\'s cash, or one of head office\'s accounts.']);
        }
    }

    /** Accounts COD and franchise payments can use: the whole business's, and head office's own. @return Collection<int, ShopAccount> */
    public static function officeAccounts(int $shopId): Collection
    {
        return ShopAccount::withoutGlobalScopes()->where('shop_id', $shopId)->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', self::headOfficeId($shopId)))->orderBy('name')->get(['id', 'name']);
    }

    public static function assertHeadOffice(int $shopId, string $field = 'branch'): void
    {
        if (! self::atHeadOffice($shopId)) {
            throw ValidationException::withMessages([$field => 'Only head office can do this: the owner, or staff who can see all branches.']);
        }
    }
}
