<?php

namespace App\Livewire\Concerns;

use App\Actions\AmcContracts;
use App\Enums\AmcStanding;
use App\Enums\ServiceTradeTool;
use App\Models\AmcContract;
use App\Models\Sale;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

/**
 * The register selling a maintenance contract (?amc=ID): its customer is
 * chosen and its price goes on the bill as one service line; once the bill is
 * made the contract is billed and starts covering jobs. Part of SellsServices.
 */
trait SellsAmcContracts
{
    #[Locked]
    public ?int $amcContractId = null;

    protected function billAmcContract(int $id): void
    {
        if (! Auth::user()->shop?->usesTool(ServiceTradeTool::Contracts)) {
            return;
        }
        $contract = AmcContract::find($id);
        if ($contract === null || $contract->standing() !== AmcStanding::NotBilled) {
            return;
        }

        $this->amcContractId = $contract->id;
        $this->customerId = (string) $contract->customer_id;
        $line = AmcContracts::billLine($contract);
        $this->serviceLines[(string) Str::ulid()] = $this->newServiceLine('service', $line['name'], $line['unit_price']);
    }

    protected function afterAmcSale(Sale $sale): void
    {
        if ($this->amcContractId !== null && ($contract = AmcContract::find($this->amcContractId))) {
            AmcContracts::billed($contract, $sale);
        }
    }
}
