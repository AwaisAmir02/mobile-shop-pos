<?php

namespace App\Livewire\Concerns;

use App\Actions\LoyaltyPoints;
use App\Models\Shop;
use Illuminate\Support\Facades\Auth;

/**
 * Loyalty points on the register (App\Actions\LoyaltyPoints): the chosen
 * customer's points, used after any trade-in, exchange, store credit and
 * prepaid parts, worth the shop's value per point. Only while the shop gives
 * points, and never in an exchange, which is settled on the spot.
 *
 * Hooks: toPay() and completeSale() subtract loyaltyValue(); CreateSale gets
 * loyaltyPointsUsed(); updatedCustomerId() calls resetLoyalty().
 */
trait RedeemsLoyaltyPoints
{
    public bool $usePoints = false;
    public string $pointsToUse = '';

    protected ?bool $loyaltyActive = null;

    protected function loyaltyShop(): ?Shop
    {
        return Auth::user()->shop;
    }

    public function loyaltyOn(): bool
    {
        return $this->loyaltyActive ??= LoyaltyPoints::activeFor($this->loyaltyShop());
    }

    protected function resetLoyalty(): void
    {
        $this->usePoints = false;
        $this->pointsToUse = '';
    }

    /** The chosen customer's points that can be used today. */
    public function pointsAvailable(): int
    {
        if (! $this->loyaltyOn() || $this->exchangeSaleId !== null || ! ctype_digit($this->customerId)) {
            return 0;
        }

        return LoyaltyPoints::spendable((int) $this->customerId);
    }

    /** The fewest points used at a time. */
    public function pointsMinimum(): int
    {
        return max(1, (int) $this->loyaltyShop()?->loyalty_min_redeem);
    }

    /**
     * Points being used: as many as asked for (all of them when blank), no
     * more than are held or than the bill has room for after everything else.
     */
    public function loyaltyPointsUsed(): int
    {
        $available = $this->pointsAvailable();

        if (! $this->usePoints || $available < $this->pointsMinimum()) {
            return 0;
        }

        $pointValue = (float) $this->loyaltyShop()->loyalty_point_value;
        $room = round(max(0.0, $this->total() - $this->tradeInValue() - $this->exchangeValue() - $this->creditValue() - $this->servicePrepaidValue()), 2);
        $wanted = ctype_digit($this->pointsToUse) ? (int) $this->pointsToUse : $available;
        $points = min($wanted, $available, (int) floor($room / $pointValue + 1e-9));

        return $points >= $this->pointsMinimum() ? $points : 0;
    }

    /** What the points pay on this bill. */
    public function loyaltyValue(): float
    {
        $points = $this->loyaltyPointsUsed();

        return $points > 0 ? LoyaltyPoints::valueOf($this->loyaltyShop(), $points) : 0.0;
    }
}
