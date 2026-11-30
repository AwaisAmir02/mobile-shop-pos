<?php

namespace Tests\Feature;

use App\Actions\Broadcasts;
use App\Actions\ClassAttendance;
use App\Actions\FeeVouchers;
use App\Models\Customer;
use App\Models\VerificationCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * The parent's link: fees open to whoever has it, as for any customer, but a
 * child's attendance only after a code sent to the family's phone on file.
 * And the privacy guarantees around children.
 */
class ParentLinkTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected string $sentCode = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
        config([
            'verification.whatsapp.phone_number_id' => '555',
            'verification.whatsapp.access_token' => 'wa-token',
            'verification.whatsapp.template' => 'hok_login_code',
        ]);
        Http::fake(function ($request) {
            $this->sentCode = (string) ($request->data()['template']['components'][0]['parameters'][0]['text'] ?? '');

            return Http::response(['messages' => [['id' => 'wamid.otp']]], 200);
        });
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        ClassAttendance::save($this->fiveA, '2026-11-09', [$this->ali->id => 'absent'], $this->owner);
        ClassAttendance::save($this->fiveA, '2026-11-10', [], $this->owner);
    }

    public function test_fees_are_on_the_link_but_names_and_attendance_only_after_the_code(): void
    {
        $url = $this->khan->ledgerUrl();
        auth()->logout();

        $this->get($url)->assertOk()
            ->assertSee('Rs 6,500.00')
            ->assertSee('Tuition fee · Nov 2026')
            ->assertSee('Send me a code')
            ->assertSee('+92 300 ••••567')
            ->assertDontSee('Ali')->assertDontSee('Sara');

        $token = $this->khan->fresh()->ledger_token;
        $this->post(route('customer-ledger.parent-code', $token))->assertRedirect($url);
        $this->assertSame('923001234567', VerificationCode::latest('id')->first()->destination);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $this->sentCode);

        $this->post(route('customer-ledger.parent-verify', $token), ['code' => '000000'.($this->sentCode === '000000' ? '1' : '')])->assertSessionHasErrors('code');
        $this->get($url)->assertDontSee('Absent: Mon 09 Nov');

        $this->post(route('customer-ledger.parent-verify', $token), ['code' => $this->sentCode])->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Ali')->assertSee('Sara')->assertSee('Absent: Mon 09 Nov')->assertSee('1 present, 1 absent', false);

        // The same link opened somewhere else (forwarded) asks for the code again.
        $this->flushSession();
        $this->get($url)->assertSee('Send me a code')->assertDontSee('Absent: Mon 09 Nov');

        // Opening lasts half an hour.
        $this->post(route('customer-ledger.parent-code', $token));
        $this->travel(2)->minutes();
        $this->post(route('customer-ledger.parent-verify', $token), ['code' => $this->sentCode]);
        $this->travel(31)->minutes();
        $this->get($url)->assertDontSee('Absent: Mon 09 Nov')->assertDontSee('Sara');
    }

    public function test_without_a_phone_channel_the_parent_is_told_to_ask_the_school(): void
    {
        config(['verification.whatsapp.phone_number_id' => null, 'verification.plivo.auth_id' => null]);
        auth()->logout();

        $this->get($this->khan->ledgerUrl())->assertSee('Please ask Bright Future school')->assertDontSee('Send me a code');
    }

    public function test_an_ordinary_customers_link_is_unchanged(): void
    {
        $shopper = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Shopper', 'phone' => '03111111111']);
        auth()->logout();

        $this->get($shopper->ledgerUrl())->assertOk()->assertDontSee('data-parent-attendance', false);
    }

    public function test_children_are_never_customers_so_broadcasts_and_ads_cant_reach_them(): void
    {
        $recipients = Broadcasts::recipients($this->shop->id, 'all_customers');
        $this->assertEqualsCanonicalizing(['Imran Khan', 'Tariq Butt'], $recipients->pluck('name')->all());
        $this->assertFalse(Customer::whereIn('name', ['Ali', 'Sara', 'Hamza'])->exists());

        // Meta ads target places, ages and gender only, never a list of people, and never under 18.
        $spec = app(\App\Services\Marketing\MetaAdsManager::class)->targetingSpec([]);
        $this->assertSame(18, $spec['age_min']);
        $this->assertArrayNotHasKey('custom_audiences', $spec);
    }

    public function test_the_school_says_who_is_responsible_for_the_records(): void
    {
        $this->get(route('students.index'))->assertSee("Your school is responsible for its students' records (the data controller)", false);
        $this->assertFileExists(base_path('docs/student-data.md'));
    }
}
