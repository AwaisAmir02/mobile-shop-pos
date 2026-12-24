<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('whatsapp:sweep')->everyMinute()->withoutOverlapping();
Schedule::command('ledger:post')->everyMinute()->withoutOverlapping();
Schedule::command('store:refresh-stock')->dailyAt('00:10')->timezone('Asia/Karachi')->withoutOverlapping();
// Parcel messages (SendParcelMessage::QUEUE) only when nothing else is waiting.
Schedule::command('queue:work --queue=default,parcels --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping();
Schedule::command('whatsapp:follow-ups')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('whatsapp:sync-templates')->dailyAt('03:10')->withoutOverlapping();
Schedule::command('marketing:publish-due')->everyMinute()->withoutOverlapping();
Schedule::command('marketing:sync-insights --stories-only')->hourly()->withoutOverlapping();
Schedule::command('marketing:sync-insights')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('marketing:sync-ads')->everyThreeHours()->withoutOverlapping();
Schedule::command('billing:expire-addons')->hourly()->withoutOverlapping();
Schedule::command('billing:renewal-reminders')->hourly()->withoutOverlapping();
Schedule::command('backup:run')->dailyAt('03:30')->timezone('Asia/Karachi')->withoutOverlapping(120);
Schedule::command('backup:monitor')->hourly()->withoutOverlapping();
Schedule::command('couriers:refresh')->everyThirtyMinutes()->withoutOverlapping(25);
Schedule::command('fiscal:send')->everyMinute()->withoutOverlapping(10);
Schedule::command('credits:expire')->dailyAt('00:20')->timezone('Asia/Karachi')->withoutOverlapping();
// Retail: loyalty points past the expiry the shop set.
Schedule::command('loyalty:expire')->dailyAt('00:25')->timezone('Asia/Karachi')->withoutOverlapping();
// Company group: retainers that bill themselves each month (App\Actions\Retainers).
Schedule::command('retainers:bill')->dailyAt('00:40')->timezone('Asia/Karachi')->withoutOverlapping();
// Food group: tiffin plans and standing orders billed each period (App\Actions\MealPlanBilling).
Schedule::command('meal-plans:bill')->dailyAt('00:45')->timezone('Asia/Karachi')->withoutOverlapping();
Schedule::command('members:sync-devices')->dailyAt('00:30')->timezone('Asia/Karachi')->withoutOverlapping();
Schedule::command('services:reminders')->everyFifteenMinutes()->withoutOverlapping();
// Salon / gym booking page: a lapsed waitlist offer passes to the next person waiting.
Schedule::command('bookings:waitlist')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('school:alerts')->everyTenMinutes()->withoutOverlapping();
Schedule::command('health:alerts')->everyTenMinutes()->withoutOverlapping();
Schedule::command('food:reminders')->everyFifteenMinutes()->withoutOverlapping();
// Courier group: delivery photos are kept for six months.
Schedule::command('parcels:clean-photos')->dailyAt('00:50')->timezone('Asia/Karachi')->withoutOverlapping();
// Project files are kept twelve months after the project closes, with a warning first.
Schedule::command('deliverables:clean')->dailyAt('01:00')->timezone('Asia/Karachi')->withoutOverlapping();
// Factories: one email per maintenance task due now or within a week.
Schedule::command('maintenance:reminders')->dailyAt('08:00')->timezone('Asia/Karachi')->withoutOverlapping();

// Last on purpose: schedule:run does these one at a time, and a slow store can take
// about a minute here. Nothing after it means it can't hold up anything else.
Schedule::command('store:push')->everyMinute()->withoutOverlapping(10);
