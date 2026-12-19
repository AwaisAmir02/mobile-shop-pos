<?php

namespace Tests\Feature;

use App\Actions\ShopLifecycle;
use App\Actions\StoreConnections;
use App\Enums\ShopStatus;
use App\Enums\SubscriptionInvoiceStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Mail\RenewalReminderMail;
use App\Models\Addon;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Services\SubscriptionBillingService;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use RuntimeException;
use Tests\Concerns\WhatsAppFixtures;
use Tests\TestCase;

/**
 * A shop's account status (App\Enums\ShopStatus): HisabOKitab making it
 * inactive (no sign-in) or closing it (no sign-in, no pages, no connections,
 * no messages, open bills cancelled), and undoing either.
 */
class ShopLifecycleTest extends TestCase
{
    use RefreshDatabase, WhatsAppFixtures;

    protected function admin(): User
    {
        return User::factory()->create(['is_super_admin' => true, 'shop_id' => null]);
    }

    /** @return array{0: Shop, 1: User} */
    protected function business(string $name = 'Ali Mobiles', array $attributes = []): array
    {
        $shop = Shop::create($attributes + ['name' => $name]);
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);

        return [$shop, $owner];
    }

    protected function bill(Shop $shop)
    {
        return app(SubscriptionBillingService::class)->create($shop, ['period_start' => now()->toDateString(), 'months' => 1, 'amount' => 2500, 'notes' => null], null);
    }

    // ── Transitions ───────────────────────────────────────────────────

    public function test_inactive_and_closed_are_separate_and_reopen_restores_what_it_was(): void
    {
        [$shop] = $this->business();
        $admin = $this->admin();

        $this->assertSame(ShopStatus::Active, $shop->status());

        ShopLifecycle::deactivate($shop, $admin);
        $this->assertSame(ShopStatus::Inactive, $shop->fresh()->status());
        $this->assertTrue($shop->fresh()->blocksSignIn());
        $this->assertFalse($shop->fresh()->isClosed());

        ShopLifecycle::close($shop->fresh(), $admin, 'Owner asked to stop');
        $closed = $shop->fresh();
        $this->assertSame(ShopStatus::Closed, $closed->status(), 'closed wins over inactive');
        $this->assertSame('Owner asked to stop', $closed->close_reason);
        $this->assertSame($admin->id, $closed->closed_by);
        $this->assertSame(1, Shop::closed()->count());
        $this->assertSame(0, Shop::open()->count());

        ShopLifecycle::reopen($closed, $admin);
        $this->assertSame(ShopStatus::Inactive, $shop->fresh()->status(), 'it was inactive before closing, so it still is');
        $this->assertNull($shop->fresh()->close_reason);

        ShopLifecycle::activate($shop->fresh(), $admin);
        $this->assertSame(ShopStatus::Active, $shop->fresh()->status());
        $this->assertFalse($shop->fresh()->blocksSignIn());
    }

    public function test_only_a_super_admin_can_change_it_and_nonsense_moves_are_refused(): void
    {
        [$shop, $owner] = $this->business();

        foreach ([
            fn () => ShopLifecycle::deactivate($shop, $owner),
            fn () => ShopLifecycle::close($shop, $owner),
            fn () => ShopLifecycle::reopen($shop, $this->admin()),
        ] as $refused) {
            try {
                $refused();
                $this->fail('Expected a refusal.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $closed = ShopLifecycle::close($shop, $this->admin());

        foreach ([fn () => ShopLifecycle::close($closed, $this->admin()), fn () => ShopLifecycle::deactivate($closed, $this->admin())] as $refused) {
            try {
                $refused();
                $this->fail('Expected a refusal.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(ShopStatus::Closed, $shop->fresh()->status());
    }

    // ── Signing in ────────────────────────────────────────────────────

    public function test_nobody_at_an_inactive_or_closed_shop_can_sign_in(): void
    {
        [$shop, $owner] = $this->business();

        foreach (['deactivate' => 'paused', 'close' => 'closed'] as $change => $words) {
            ShopLifecycle::activate($shop->fresh(), $this->admin());
            if ($shop->fresh()->isClosed()) {
                ShopLifecycle::reopen($shop->fresh(), $this->admin());
            }
            ShopLifecycle::{$change}($shop->fresh(), $this->admin());

            Volt::test('pages.auth.login')
                ->set('form.email', $owner->email)
                ->set('form.password', 'password')
                ->call('login')
                ->assertHasErrors('form.email')
                ->assertSee($words)
                ->assertNoRedirect();

            $this->assertGuest();
        }

        ShopLifecycle::reopen($shop->fresh(), $this->admin());
        ShopLifecycle::activate($shop->fresh(), $this->admin());

        Volt::test('pages.auth.login')
            ->set('form.email', $owner->email)
            ->set('form.password', 'password')
            ->call('login')
            ->assertHasNoErrors();

        $this->assertAuthenticated();
    }

    public function test_someone_already_signed_in_is_signed_out_and_their_sessions_end(): void
    {
        [$shop, $owner] = $this->business();
        [$other, $otherOwner] = $this->business('Other Shop');
        DB::table('sessions')->insert([
            ['id' => 'sess-ali', 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'sess-other', 'user_id' => $otherOwner->id, 'payload' => '', 'last_activity' => time()],
        ]);

        ShopLifecycle::deactivate($shop, $this->admin());

        $this->assertSame(0, DB::table('sessions')->where('id', 'sess-ali')->count());
        $this->assertSame(1, DB::table('sessions')->where('id', 'sess-other')->count());

        // A remember-me cookie or a session from another server still gets through the door: the middleware catches it.
        $this->actingAs($owner->fresh())->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($owner->fresh())->withHeader('X-Livewire', 'true')->get(route('dashboard'))->assertForbidden();

        $this->actingAs($otherOwner->fresh())->get(route('dashboard'))->assertOk();
    }

    public function test_a_super_admin_is_never_signed_out_by_it(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk();
    }

    // ── Bills ─────────────────────────────────────────────────────────

    public function test_closing_cancels_unpaid_bills_but_leaves_one_with_a_payment_awaiting_review(): void
    {
        [$shop] = $this->business();
        $plain = $this->bill($shop);
        $unsent = SubscriptionPayment::create(['shop_id' => $shop->id, 'subscription_invoice_id' => $plain->id, 'gateway' => 'bank_transfer', 'status' => 'pending', 'amount' => 2500]);
        $sent = $this->bill($shop);
        $awaiting = SubscriptionPayment::create(['shop_id' => $shop->id, 'subscription_invoice_id' => $sent->id, 'gateway' => 'bank_transfer', 'status' => 'pending', 'amount' => 2500, 'submitted_at' => now()]);
        $paid = app(SubscriptionBillingService::class)->create($shop, ['period_start' => now()->subMonth()->toDateString(), 'months' => 1, 'amount' => 2500, 'notes' => null], null, now()->subMonth()->toDateString());

        ShopLifecycle::close($shop, $this->admin());

        $this->assertSame(SubscriptionInvoiceStatus::Cancelled, $plain->fresh()->status);
        $this->assertSame(ShopLifecycle::CLOSE_INVOICE_REASON, $plain->fresh()->cancel_reason);
        $this->assertSame(SubscriptionPaymentStatus::Cancelled, $unsent->fresh()->status);
        $this->assertFalse(SubscriptionPayment::whereKey($unsent->id)->open()->exists(), 'a cancelled payment is no longer open');

        $this->assertSame(SubscriptionInvoiceStatus::Unpaid, $sent->fresh()->status, 'money may have been sent: the admin decides');
        $this->assertSame(SubscriptionPaymentStatus::Pending, $awaiting->fresh()->status);
        $this->assertSame(SubscriptionInvoiceStatus::Paid, $paid->fresh()->status);
    }

    // ── What stops ────────────────────────────────────────────────────

    public function test_a_closed_shop_uses_no_tools_and_its_store_connections_pause_until_it_reopens(): void
    {
        $shop = Shop::create(['name' => 'Ali Mobiles', 'online_store_enabled' => true]);
        $created = StoreConnections::create($shop->id, 'myshop.pk', null);
        $api = fn (string $path) => $this->withHeader('Authorization', 'Bearer '.$created['token'])->getJson('/api/channel/v1/'.$path);

        $api('products')->assertOk();

        ShopLifecycle::close($shop, $this->admin());

        $this->assertFalse($created['connection']->fresh()->isLive());
        $api('products')->assertStatus(403)->assertJsonPath('error.code', 'connection_paused');

        ShopLifecycle::reopen($shop->fresh(), $this->admin());

        $this->assertTrue($created['connection']->fresh()->isLive());
        $api('products')->assertOk();
    }

    public function test_an_inactive_shop_keeps_its_connections_running(): void
    {
        $shop = Shop::create(['name' => 'Ali Mobiles', 'online_store_enabled' => true]);
        $created = StoreConnections::create($shop->id, 'myshop.pk', null);

        ShopLifecycle::deactivate($shop, $this->admin());

        $this->assertTrue($created['connection']->fresh()->isLive());
    }

    public function test_no_whatsapp_message_leaves_a_closed_shop(): void
    {
        Http::fake();
        [$shop, , $connection] = $this->whatsappShop();

        ShopLifecycle::close($shop, $this->admin());

        try {
            WhatsAppClient::for($connection->fresh())->send('923001234567', ['type' => 'text', 'text' => ['body' => 'Hi']]);
            $this->fail('Expected the send to be refused.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('closed', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_a_closed_shops_customer_links_are_not_found(): void
    {
        [$shop] = $this->business();
        $customer = Customer::create(['shop_id' => $shop->id, 'name' => 'Imran Khan', 'phone' => '03001234567']);
        $url = $customer->ledgerUrl();

        $this->get($url)->assertOk();

        ShopLifecycle::deactivate($shop, $this->admin());
        $this->get($url)->assertOk(); // inactive only stops sign-in

        ShopLifecycle::close($shop->fresh(), $this->admin());
        $this->get($url)->assertNotFound();

        ShopLifecycle::reopen($shop->fresh(), $this->admin());
        $this->get($url)->assertOk();
    }

    public function test_renewal_emails_skip_inactive_and_closed_shops(): void
    {
        Mail::fake();
        Addon::query()->delete();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-11 10:00:00'));
        $plan = Plan::create(['name' => 'Pro', 'price' => 3000, 'billing_interval' => 'monthly', 'features' => [], 'limits' => [], 'feature_flags' => [], 'trial_days' => 15, 'is_active' => true]);
        $due = ['plan_id' => $plan->id, 'plan_type' => 'monthly', 'subscription_status' => 'active', 'subscription_start_date' => '2026-10-13', 'auto_billing' => true];

        [$inactive] = $this->business('Inactive Shop', $due);
        [$closed] = $this->business('Closed Shop', $due);
        [$open, $openOwner] = $this->business('Open Shop', $due);
        ShopLifecycle::deactivate($inactive, $this->admin());
        ShopLifecycle::close($closed, $this->admin());

        $this->artisan('billing:renewal-reminders')->assertSuccessful();

        Mail::assertQueuedCount(1);
        Mail::assertQueued(RenewalReminderMail::class, fn (RenewalReminderMail $mail) => $mail->hasTo($openOwner->email));
    }

    // ── Admin screens ─────────────────────────────────────────────────

    public function test_the_shops_list_hides_closed_shops_until_asked_and_toggles_active(): void
    {
        [$active] = $this->business('Active Shop');
        [$inactive] = $this->business('Sleepy Shop');
        [$closed] = $this->business('Gone Shop');
        ShopLifecycle::deactivate($inactive, $this->admin());
        ShopLifecycle::close($closed, $this->admin());

        $this->actingAs($this->admin());

        Livewire::test('admin.dashboard')
            ->assertSee('Active Shop')->assertSee('Sleepy Shop')->assertDontSee('Gone Shop')
            ->assertSee('Account inactive')
            ->set('show', 'closed')
            ->assertSee('Gone Shop')->assertDontSee('Active Shop')
            ->set('show', 'inactive')
            ->assertSee('Sleepy Shop')->assertDontSee('Active Shop')
            ->set('show', 'open')
            ->call('toggleActive', $active->id)
            ->call('toggleActive', $inactive->id);

        $this->assertSame(ShopStatus::Inactive, $active->fresh()->status());
        $this->assertSame(ShopStatus::Active, $inactive->fresh()->status());
    }

    public function test_the_shop_page_closes_and_reopens_and_makes_inactive(): void
    {
        [$shop] = $this->business();

        $this->actingAs($this->admin());

        $page = Livewire::test('admin.shops.show', ['shop' => $shop])
            ->assertSeeHtml('data-active-toggle')
            ->assertSeeHtml('data-close-shop')
            ->assertDontSeeHtml('data-danger-zone')
            ->call('makeInactive');
        $this->assertSame(ShopStatus::Inactive, $shop->fresh()->status());

        $page->call('makeActive')
            ->set('closeReason', 'Stopped trading')
            ->call('closeShop')
            ->assertSeeHtml('data-closed-note')
            ->assertSeeHtml('data-danger-zone')
            ->assertSee('Stopped trading');
        $this->assertSame(ShopStatus::Closed, $shop->fresh()->status());

        $page->call('reopenShop')->assertDontSeeHtml('data-danger-zone');
        $this->assertSame(ShopStatus::Active, $shop->fresh()->status());
    }
}
