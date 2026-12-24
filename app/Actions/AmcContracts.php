<?php

namespace App\Actions;

use App\Enums\AmcCover;
use App\Enums\AmcStanding;
use App\Enums\JobCardStatus;
use App\Enums\JobItemKind;
use App\Enums\RecordStatus;
use App\Models\AmcContract;
use App\Models\JobCard;
use App\Models\Sale;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Annual maintenance contracts (AMC). A contract is sold on an ordinary bill
 * through the register (paid now or on credit), and all of its price is income
 * on that bill. Job cards raised under it bill what it covers (labour, the site
 * visit charge, parts) at nothing, as a full discount on those lines, and
 * anything else as usual. A job counts as one of its visits once billed.
 */
class AmcContracts
{
    /** Creates a contract, or corrects one. Its price can't change once it is billed. */
    public static function save(array $input, int $shopId, ?AmcContract $contract = null): AmcContract
    {
        $kind = JobItemKind::tryFrom((string) ($input['unit_kind'] ?? ''));
        $data = Validator::make($input, [
            'customer_id' => ['required', 'integer', Rule::exists('customers', 'id')->where('shop_id', $shopId)],
            'unit_kind' => ['required', Rule::enum(JobItemKind::class)],
            'unit_label' => ['required', 'string', 'max:150'],
            'unit_details' => ['nullable', 'array'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after:starts_on'],
            'visits_included' => ['nullable', 'integer', 'min:1', 'max:365'],
            'covers' => ['required', 'array', 'min:1'],
            'covers.*' => [Rule::enum(AmcCover::class)],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], ['covers.required' => 'Tick what the contract covers.', 'ends_on.after' => 'The end date must be after the start.'], [
            'customer_id' => 'customer', 'unit_label' => 'unit', 'starts_on' => 'start date', 'ends_on' => 'end date', 'visits_included' => 'visits',
        ])->validate();

        $attributes = [
            'customer_id' => (int) $data['customer_id'],
            'unit_kind' => $kind,
            'unit_label' => trim($data['unit_label']),
            'unit_details' => collect($kind->fields())->mapWithKeys(fn ($l, $k) => [$k => mb_substr(trim((string) ($data['unit_details'][$k] ?? '')), 0, 100)])
                ->filter(fn ($v) => $v !== '')->all() ?: null,
            'starts_on' => Carbon::parse($data['starts_on'])->toDateString(),
            'ends_on' => Carbon::parse($data['ends_on'])->toDateString(),
            'visits_included' => isset($data['visits_included']) ? (int) $data['visits_included'] : null,
            'covers' => array_values(array_unique($data['covers'])),
            'price' => round((float) $data['price'], 2),
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
        ];

        if ($contract === null) {
            return AmcContract::create($attributes + ['shop_id' => $shopId, 'user_id' => Auth::id(), 'status' => RecordStatus::Active]);
        }

        if ($contract->status === RecordStatus::Cancelled) {
            throw ValidationException::withMessages(['unit_label' => 'This contract is cancelled.']);
        }
        if ($contract->sale_id !== null) {
            if (round((float) $contract->price, 2) !== $attributes['price'] || $contract->customer_id !== $attributes['customer_id']) {
                throw ValidationException::withMessages(['price' => 'It is billed already. Cancel its bill to change the price or the customer.']);
            }
        }
        $contract->update($attributes);

        return $contract;
    }

    /** Ends a contract that was never billed. A billed one ends by cancelling its bill. */
    public static function cancel(AmcContract $contract): void
    {
        if ($contract->sale_id !== null) {
            throw ValidationException::withMessages(['contract' => 'It is billed. Cancel its bill on '.$contract->sale?->invoiceNumber().' to cancel it.']);
        }
        if (JobCard::where('amc_contract_id', $contract->id)->whereNotIn('status', [JobCardStatus::Cancelled->value])->exists()) {
            throw ValidationException::withMessages(['contract' => 'Job cards are open under it. Take them off the contract first.']);
        }
        $contract->update(['status' => RecordStatus::Cancelled, 'cancelled_at' => now()]);
    }

    /** The service line the register puts on its bill. */
    public static function billLine(AmcContract $contract): array
    {
        $period = $contract->starts_on->format('d M Y').' to '.$contract->ends_on->format('d M Y');

        return ['name' => mb_substr("Maintenance contract {$contract->number()}: {$contract->unitLine()}, {$period}", 0, 190), 'unit_price' => (string) (float) $contract->price];
    }

    /**
     * The register made its bill. Runs after the sale is saved, so a contract
     * billed meanwhile on another register keeps its first bill.
     */
    public static function billed(AmcContract $contract, Sale $sale): void
    {
        AmcContract::withoutGlobalScopes()->whereKey($contract->id)->whereNull('sale_id')
            ->where('status', RecordStatus::Active->value)->update(['sale_id' => $sale->id]);
    }

    /**
     * Before its bill is cancelled: refused if jobs were billed under it (they
     * got free work), otherwise it goes back to not billed.
     */
    public static function billCancelled(Sale $sale): void
    {
        foreach (AmcContract::withoutGlobalScopes()->where('sale_id', $sale->id)->get() as $contract) {
            $used = JobCard::withoutGlobalScopes()->where('amc_contract_id', $contract->id)->where('status', JobCardStatus::Delivered->value)->count();
            if ($used > 0) {
                throw ValidationException::withMessages([
                    'cancelReason' => "{$used} job(s) were billed under {$contract->number()} on this bill. Cancel those bills first, or let the contract run out.",
                ]);
            }
            $contract->update(['sale_id' => null]);
        }
    }

    /** Contracts a new job for this customer can be raised under (any not cancelled, newest first). */
    public static function forCustomer(int $customerId): Collection
    {
        return AmcContract::query()->where('customer_id', $customerId)->where('status', RecordStatus::Active->value)
            ->orderByDesc('ends_on')->get();
    }

    /** Checks a contract chosen on a job card: the same customer's, and not cancelled. */
    public static function assertUsable(?int $contractId, int $customerId, int $shopId): ?int
    {
        if ($contractId === null) {
            return null;
        }
        $ok = AmcContract::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey($contractId)
            ->where('customer_id', $customerId)->where('status', RecordStatus::Active->value)->exists();
        if (! $ok) {
            throw ValidationException::withMessages(['amcContractId' => 'Choose one of this customer\'s contracts.']);
        }

        return $contractId;
    }

    /** The contract that pays for this job when billed today, or null (none, or not active). */
    public static function coverFor(JobCard $job): ?AmcContract
    {
        $contract = $job->amc_contract_id ? AmcContract::find($job->amc_contract_id) : null;

        return $contract?->standing() === AmcStanding::Active ? $contract : null;
    }

    /**
     * The job's bill lines with what the contract covers discounted in full.
     *
     * @param  array{products: list<array>, services: list<array>}  $lines  from JobCards::billLines
     * @return array{products: list<array>, services: list<array>}
     */
    public static function applyCover(JobCard $job, array $lines): array
    {
        if (($contract = self::coverFor($job)) === null) {
            return $lines;
        }
        foreach ($lines['products'] as $i => $line) {
            if ($contract->coversPart(AmcCover::Parts)) {
                $lines['products'][$i]['discount'] = round($line['unit_price'] * (float) $line['quantity'], 2);
            }
        }
        foreach ($lines['services'] as $i => $line) {
            if ($contract->coversPart($line['covered_as'])) {
                $lines['services'][$i]['discount'] = (string) round((float) $line['unit_price'] * max(1, (int) $line['quantity']), 2);
                $lines['services'][$i]['name'] = mb_substr($line['name'].' (covered, '.$contract->number().')', 0, 190);
            }
        }

        return $lines;
    }
}
