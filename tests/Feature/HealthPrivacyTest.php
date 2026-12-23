<?php

namespace Tests\Feature;

use App\Actions\Broadcasts;
use App\Actions\HealthAlerts;
use App\Actions\LabOrders;
use App\Actions\Opd;
use App\Actions\Patients;
use App\Actions\Visits;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\NotificationType;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\LabTest;
use App\Models\ShopChannelConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\HealthFixtures;
use Tests\Concerns\WhatsAppFixtures;
use Tests\TestCase;

/** What reaches a patient's phone: two neutral alerts to their own number, and never a broadcast. */
class HealthPrivacyTest extends TestCase
{
    use HealthFixtures, RefreshDatabase, WhatsAppFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic('clinic', ['whatsapp_messaging_enabled' => true]);
        $connection = ShopChannelConnection::create(['shop_id' => $this->shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100200300',
            'waba_id' => '900', 'display_name' => 'Clinic WA', 'access_token' => 'token', 'status' => ConnectionStatus::Connected, 'connected_at' => now()]);
        $this->approveTemplates($connection);
        $this->fakeGraph();
    }

    public function test_alerts_name_only_the_clinic_and_time_and_go_to_the_patients_own_phone(): void
    {
        $sana = Patients::register($this->shop->id, ['name' => 'Sana Asad', 'phone' => '03221234567', 'gender' => 'female', 'age' => 35, 'relation' => 'Wife'],
            ['customer_id' => $this->asad->customer_id]);
        Opd::book($sana, $this->ayesha->employee_id, '2026-11-10', '15:00', null, $this->owner->id);
        $order = LabOrders::order($this->bilal, LabTest::where('name', 'Urine Routine Examination')->firstOrFail(), null, null, null, $this->owner);
        LabOrders::enter($order, [$order->results()->first()->id => 'Clear'], null, $this->owner);
        LabOrders::sign($order, $this->owner);

        $this->assertSame(['reminders' => 1, 'ready' => 1], HealthAlerts::sendDue());
        $this->assertSame(['reminders' => 0, 'ready' => 0], HealthAlerts::sendDue(), 'Once each');

        [$reminder, $ready] = $this->sentBodies();
        $this->assertSame('923221234567', $reminder['to'], "An adult's reminder goes to her own phone, not the payer's");
        $this->assertSame('923001234567', $ready['to'], "A child's goes to the guardian");
        $this->assertSame('hok_health_appointment_reminder_v1', $reminder['template']['name']);
        $this->assertSame('hok_health_record_ready_v1', $ready['template']['name']);

        $all = json_encode($this->sentBodies());
        foreach (['Ayesha', 'Urine', 'Clear', 'Consultation'] as $word) {
            $this->assertStringNotContainsString($word, $all);
        }
        $this->assertSame([NotificationType::PatientReminder, NotificationType::RecordReady], CustomerNotification::orderBy('id')->get()->pluck('type')->all());
    }

    public function test_nothing_is_sent_when_patient_messages_are_off_or_the_visit_is_private(): void
    {
        $visit = Visits::start($this->asad, $this->ayesha->employee_id, null, $this->owner);
        Visits::setPrivate($visit, true, $this->owner);
        $order = LabOrders::order($this->asad, LabTest::where('name', 'Urine Routine Examination')->firstOrFail(), $visit, null, null, $this->owner);
        LabOrders::enter($order, [$order->results()->first()->id => 'Clear'], null, $this->owner);
        LabOrders::sign($order, $this->owner);
        $this->assertSame(0, HealthAlerts::sendDue()['ready'], 'A private visit\'s report isn\'t announced');

        $this->shop->update(['health_alerts_enabled' => false]);
        Opd::book($this->asad, $this->ayesha->employee_id, '2026-11-10', '15:00', null, $this->owner->id);
        $this->assertSame(0, HealthAlerts::sendDue()['reminders']);
    }

    public function test_a_patients_account_is_never_a_broadcast_audience(): void
    {
        $walkIn = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Counter customer', 'phone' => '03450000000']);

        $this->assertSame([$walkIn->id], Broadcasts::recipients($this->shop->id, 'all_customers')->pluck('id')->all());
        $this->assertSame([], Broadcasts::recipients($this->shop->id, 'picked', [$this->asad->customer_id])->pluck('id')->all());
    }
}
