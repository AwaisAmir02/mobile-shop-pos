<?php

namespace Tests\Feature;

use App\Actions\LabOrders;
use App\Actions\PatientPrescriptions;
use App\Actions\Patients;
use App\Actions\Visits;
use App\Enums\AccessAction;
use App\Models\AccessLog;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Models\VerificationCode;
use App\Support\CustomerDuesStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/**
 * A payer's link (/k/…): bills open to the link, each patient's own records
 * only behind a code to that patient's phone, never a private visit's.
 */
class HealthPatientLinkTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected string $sentCode = '';

    protected PatientPrescription $rx;

    protected PatientPrescription $privateRx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic();
        config(['verification.whatsapp.phone_number_id' => '555', 'verification.whatsapp.access_token' => 'wa-token', 'verification.whatsapp.template' => 'hok_login_code']);
        Http::fake(function ($request) {
            $this->sentCode = (string) ($request->data()['template']['components'][0]['parameters'][0]['text'] ?? '');

            return Http::response(['messages' => [['id' => 'wamid.otp']]], 200);
        });

        $this->rx = $this->signedPrescription($this->asad, 'Paracetamol 500mg');
        $this->privateRx = $this->signedPrescription($this->asad, 'Sertraline 50mg', private: true);
        $test = LabTest::where('name', 'Blood Sugar (Random)')->firstOrFail();
        $order = LabOrders::order($this->asad, $test, null, null, null, $this->owner);
        LabOrders::enter($order, [$order->results()->first()->id => '110'], null, $this->owner);
        LabOrders::sign($order, $this->owner);
        Visits::bill($this->rx->visit, [], 0, 0, null, null, $this->owner);
    }

    public function test_records_open_only_with_the_patients_own_code_and_private_visits_never_show(): void
    {
        $url = $this->asad->payer->ledgerUrl();
        $token = $this->asad->payer->fresh()->ledger_token;
        auth()->logout();

        // The bill is on the link, by a neutral name; the records aren't.
        $this->get($url)->assertOk()->assertSee('Prescriptions &amp; reports', false)->assertSee('Bill')
            ->assertSee('+92 300 ••••567')->assertDontSee('Paracetamol')->assertDontSee('Blood Sugar')->assertDontSee('Consultation');

        $this->post(route('customer-ledger.patient-code', [$token, $this->asad->id]))->assertRedirect($url.'#patients');
        $this->assertSame('923001234567', VerificationCode::latest('id')->first()->destination);
        $this->post(route('customer-ledger.patient-verify', [$token, $this->asad->id]), ['code' => $this->sentCode === '111111' ? '222222' : '111111'])
            ->assertSessionHasErrors('patient_code');

        $this->post(route('customer-ledger.patient-verify', [$token, $this->asad->id]), ['code' => $this->sentCode])->assertRedirect($url.'#patients');
        $page = $this->get($url)->assertOk()->assertSee('Blood Sugar (Random)')
            ->assertSee(route('customer-ledger.patient-prescription', [$token, $this->asad->id, $this->rx->id]), false)
            ->assertDontSee(route('customer-ledger.patient-prescription', [$token, $this->asad->id, $this->privateRx->id]), false);
        $page->assertDontSee('Sertraline');

        $this->get(route('customer-ledger.patient-prescription', [$token, $this->asad->id, $this->rx->id]))->assertOk();
        $this->get(route('customer-ledger.patient-prescription', [$token, $this->asad->id, $this->privateRx->id]))->assertNotFound();
        $line = AccessLog::latest('id')->first();
        $this->assertSame(AccessAction::OpenedOnline, $line->action);
        $this->assertSame('Patient (own link)', $line->actor);
        $this->assertNull($line->user_id);

        // Bilal's records are his own: Asad's code doesn't open them.
        $this->get(route('customer-ledger.patient-prescription', [$token, $this->bilal->id, $this->rx->id]))->assertForbidden();
    }

    public function test_an_adults_code_goes_to_their_own_phone_and_a_minors_to_the_guardian(): void
    {
        $sana = Patients::register($this->shop->id, ['name' => 'Sana Asad', 'phone' => '03221234567', 'gender' => 'female', 'age' => 35, 'relation' => 'Wife'],
            ['customer_id' => $this->asad->customer_id]);
        $zara = Patients::register($this->shop->id, ['name' => 'Zara Asad', 'gender' => 'female', 'age' => 20, 'relation' => 'Daughter'],
            ['customer_id' => $this->asad->customer_id]);
        $this->asad->payer->ledgerUrl();
        $token = $this->asad->payer->fresh()->ledger_token;
        auth()->logout();

        $this->post(route('customer-ledger.patient-code', [$token, $sana->id]));
        $this->assertSame('923221234567', VerificationCode::latest('id')->first()->destination);
        $this->post(route('customer-ledger.patient-code', [$token, $this->bilal->id]));
        $this->assertSame('923001234567', VerificationCode::latest('id')->first()->destination);

        // An adult with no phone of their own can't be opened through the payer's phone.
        $this->post(route('customer-ledger.patient-code', [$token, $zara->id]))->assertSessionHasErrors('patient_code');
        $this->get($this->asad->payer->ledgerUrl())->assertSee('These records are private. Please ask');

        // A patient on another account is not on this link.
        $other = Patients::register($this->shop->id, ['name' => 'Hamid', 'phone' => '03339999999', 'gender' => 'male', 'age' => 50]);
        $this->post(route('customer-ledger.patient-code', [$token, $other->id]))->assertNotFound();
    }

    public function test_a_clinic_bill_is_never_described_by_what_was_on_it(): void
    {
        $items = CustomerDuesStatement::for($this->asad->payer)->items();

        $this->assertNotEmpty($items);
        $this->assertSame(['Bill'], $items->pluck('label')->unique()->values()->all());
    }

    protected function signedPrescription(Patient $patient, string $medicine, bool $private = false): PatientPrescription
    {
        $visit = Visits::start($patient, $this->ayesha->employee_id, null, $this->owner);
        Visits::save($visit, ['complaint' => 'Review', 'diagnosis' => 'Follow-up'], $this->owner);
        Visits::sign($visit, $this->owner);
        if ($private) {
            Visits::setPrivate($visit->fresh(), true, $this->owner);
        }
        $rx = PatientPrescriptions::create($visit->fresh(), $this->owner);
        PatientPrescriptions::save($rx, [['medicine' => $medicine, 'dose' => '1 tablet', 'frequency' => 'od', 'days' => 5, 'timing' => 'after_meal']], null, $this->owner);
        PatientPrescriptions::sign($rx, $this->owner);

        return $rx->fresh();
    }
}
