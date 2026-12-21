<?php

namespace App\Livewire\Concerns;

use App\Actions\CodRemittances;
use App\Enums\RemittanceStatus;
use App\Models\Branch;
use App\Models\CodRemittance;
use App\Models\Scopes\CourierBranchScope;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** COD Cash's Branch cash tab (Courier Network N1): a branch sends what it holds, head office counts it in. */
trait MovesBranchCash
{
    /** @var list<string> deposits being sent */
    public array $sending = [];

    public string $otherCash = '';

    public ?int $remittanceId = null;

    public function openSend(): void
    {
        $this->sending = CodRemittances::waiting(Auth::user()->shop_id, $this->workingBranchId())->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->reset('otherCash', 'note');
        $this->date = BatchExpiry::today();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cash-send');
    }

    public function sendCash(): void
    {
        $sent = $this->attempt(fn () => CodRemittances::send(Auth::user()->shop_id, $this->workingBranchId(), $this->sending, ['other' => $this->otherCash, 'date' => $this->date, 'note' => $this->note], Auth::id()), 'cash-send');

        if ($sent !== null) {
            $this->toastSuccess($sent->number().' is on its way. It stays off your cash unless head office counts less.');
        }
    }

    public function openReceive(int $id): void
    {
        $remittance = $this->remittances()->findOrFail($id);
        $this->remittanceId = $remittance->id;
        $this->counted = '';
        $this->date = BatchExpiry::today();
        $this->paidFrom = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cash-receive');
    }

    public function receiveCash(): void
    {
        $received = $this->attempt(fn () => CodRemittances::receive($this->remittances()->findOrFail($this->remittanceId), ['counted' => $this->counted, 'date' => $this->date], $this->paidFromParts(), Auth::id()), 'cash-receive');

        if ($received !== null) {
            $this->toastSuccess($received->shortBy() > 0 ? 'Saved. '.$received->branch->name.' has Rs '.number_format($received->shortBy(), 2).' to explain: it is on their cash again.' : 'Received. Its shippers can be paid now.');
        }
    }

    public function cancelRemittance(int $id): void
    {
        $this->attempt(function () use ($id) {
            CodRemittances::cancel($this->remittances()->findOrFail($id), Auth::id());

            return true;
        });
    }

    /** A branch's own, or for head office every branch's, whether it is looking at all of them or at Main. */
    protected function remittances(): Builder
    {
        return CodRemittance::query()->when($this->atHeadOffice(), fn (Builder $q) => $q->withoutGlobalScope(CourierBranchScope::class));
    }

    protected function workingBranchId(): int
    {
        return BranchContext::current()->recordingBranchIdFor(Auth::user()->shop_id);
    }

    /** Is this the head office view: every branch's cash, and the shippers it is owed to? */
    protected function atHeadOffice(): bool
    {
        $shopId = Auth::user()->shop_id;

        return CourierNetwork::atHeadOffice($shopId) && (! CourierNetwork::usedBy($shopId) || $this->workingBranchId() === CourierNetwork::headOfficeId($shopId));
    }

    /** @return array<string, mixed> */
    protected function branchCash(int $shopId): array
    {
        $waiting = CodRemittances::waiting($shopId, $this->atHeadOffice() ? null : $this->workingBranchId())->with('rider.employee')->orderBy('id')->get();

        return [
            'waiting' => $waiting,
            'byBranch' => $waiting->groupBy('branch_id')->map(fn ($rows) => round((float) $rows->sum('counted'), 2)),
            'branchNames' => Branch::withoutGlobalScopes()->where('shop_id', $shopId)->pluck('name', 'id'),
            'remittances' => $this->remittances()->with(['branch', 'shopAccount'])->orderByRaw('status = ? desc', [RemittanceStatus::Sent->value])->latest('id')->paginate(30),
            'remittance' => $this->remittanceId ? $this->remittances()->with('branch')->find($this->remittanceId) : null,
            'officeAccounts' => CourierNetwork::officeAccounts($shopId),
        ];
    }
}
