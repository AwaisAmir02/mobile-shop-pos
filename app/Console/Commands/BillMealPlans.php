<?php

namespace App\Console\Commands;

use App\Actions\MealPlanBilling;
use Illuminate\Console\Command;

class BillMealPlans extends Command
{
    protected $signature = 'meal-plans:bill';

    protected $description = 'Bill every tiffin plan and standing order period that is due and not billed yet (Food group)';

    public function handle(): int
    {
        $count = MealPlanBilling::billDue();

        $this->info("Made {$count} meal plan bill(s).");

        return self::SUCCESS;
    }
}
