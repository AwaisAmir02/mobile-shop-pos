<?php

namespace Tests\Feature;

use App\Actions\ClassAttendance;
use App\Actions\FeeVouchers;
use App\Actions\SchoolAlerts;
use App\Enums\AttendanceStatus;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\NotificationType;
use App\Models\CustomerNotification;
use App\Models\ShopChannelConnection;
use App\Models\StudentAttendance;
use App\Services\WhatsApp\CustomerNotifications;
use App\Services\WhatsApp\TemplateLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\Concerns\WhatsAppFixtures;
use Tests\TestCase;

/** Daily attendance per class, marked by the teacher, and the automatic WhatsApp messages to parents. */
class StudentAttendanceTest extends TestCase
{
    use EducationFixtures, RefreshDatabase, WhatsAppFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool('school', ['whatsapp_messaging_enabled' => true]);
    }

    protected function connect(): void
    {
        $connection = ShopChannelConnection::create(['shop_id' => $this->shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100200300', 'waba_id' => '900',
            'display_name' => 'School WA', 'access_token' => 'token', 'status' => ConnectionStatus::Connected, 'connected_at' => now()]);
        $this->approveTemplates($connection);
        $this->fakeGraph();
    }

    protected function send(): array
    {
        return SchoolAlerts::sendDue(app(CustomerNotifications::class));
    }

    public function test_everyone_is_present_unless_marked_and_a_second_save_changes_the_marks(): void
    {
        $zara = $this->admit('Zara', $this->fiveA, ['name' => 'Ahmed', 'phone' => '03009998887']);
        $absent = ClassAttendance::save($this->fiveA, '2026-11-10', [$zara->id => 'absent'], $this->owner);

        $this->assertSame([$zara->id], $absent->pluck('student_id')->all());
        $this->assertSame(AttendanceStatus::Present, StudentAttendance::where('student_id', $this->ali->id)->first()->status);

        ClassAttendance::save($this->fiveA, '2026-11-10', [$zara->id => 'late'], $this->owner);
        $this->assertSame(2, StudentAttendance::count());
        $this->assertSame(['present' => 0, 'absent' => 0, 'late' => 1, 'leave' => 0, 'absences' => []], ClassAttendance::summary($zara, '2026-11-01', '2026-11-30'));

        $this->expectException(ValidationException::class);
        ClassAttendance::save($this->fiveA, '2026-11-11', [], $this->owner);
    }

    public function test_a_teacher_marks_only_their_own_classes(): void
    {
        $teacher = $this->teacher(['student-attendance'], [$this->fiveA]);
        $this->actingAs($teacher);

        Livewire::test('student-attendance.index')
            ->assertSet('section', (string) $this->fiveA->id)
            ->assertSee('Ali')->assertDontSee('Hamza')
            ->call('mark', $this->ali->id, 'absent')
            ->call('save')
            ->assertSee('Tell the parent');
        $this->assertSame(AttendanceStatus::Absent, StudentAttendance::where('student_id', $this->ali->id)->first()->status);

        $this->get(route('student-attendance.index', ['section' => $this->fiveB->id]))->assertForbidden();
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        ClassAttendance::save($this->fiveB, '2026-11-10', [], $teacher);
    }

    public function test_the_month_register(): void
    {
        ClassAttendance::save($this->fiveA, '2026-11-09', [$this->ali->id => 'absent'], $this->owner);
        ClassAttendance::save($this->fiveA, '2026-11-10', [], $this->owner);

        $month = ClassAttendance::month($this->fiveA, '2026-11');
        $this->assertCount(30, $month['days']);
        $this->assertSame(['present' => 1, 'absent' => 1], array_intersect_key($month['rows']->first(), ['present' => 0, 'absent' => 0]));
        $this->get(route('student-attendance.index', ['view' => 'month']))->assertOk()->assertSee('Ali');
    }

    public function test_the_templates_are_defined_like_the_others(): void
    {
        foreach (['absence_alert', 'fee_voucher'] as $key) {
            $payload = TemplateLibrary::createPayload($key, 'ur');
            $this->assertSame('hok_'.$key.'_v1', $payload['name']);
            $this->assertSame('UTILITY', $payload['category']);
            preg_match_all('/\{\{\d\}\}/', TemplateLibrary::definition($key)['body']['en'], $m);
            $this->assertCount(count(TemplateLibrary::definition($key)['examples']), array_unique($m[0]));
        }
    }

    public function test_absences_today_go_to_the_parent_once_by_template(): void
    {
        $this->connect();
        ClassAttendance::save($this->fiveA, '2026-11-09', [$this->ali->id => 'absent'], $this->owner);
        ClassAttendance::save($this->fiveA, '2026-11-10', [$this->ali->id => 'absent'], $this->owner);

        $this->assertSame(['absences' => 1, 'vouchers' => 0, 'reminders' => 0, 'results' => 0], $this->send());
        $this->assertSame(['absences' => 0, 'vouchers' => 0, 'reminders' => 0, 'results' => 0], $this->send());

        $sent = collect($this->sentBodies())->last();
        $this->assertSame('hok_absence_alert_v1', $sent['template']['name']);
        $this->assertSame(NotificationType::AbsenceAlert, CustomerNotification::latest('id')->first()->type);
        $this->assertNotNull(StudentAttendance::whereDate('date', '2026-11-10')->first()->alerted_at);
    }

    public function test_new_vouchers_and_due_reminders_go_once_each_and_not_for_paid_ones(): void
    {
        $this->connect();
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        \App\Actions\CustomerPayments::receiveAtCounter($this->butt, 3000, 'cash', null, $this->owner->id);

        $this->assertSame(['absences' => 0, 'vouchers' => 1, 'reminders' => 0, 'results' => 0], $this->send());
        $this->assertSame('hok_fee_voucher_v1', collect($this->sentBodies())->last()['template']['name']);

        $this->travelTo(now()->addDays(9));
        $this->assertSame(['absences' => 0, 'vouchers' => 0, 'reminders' => 1, 'results' => 0], $this->send());
        $this->assertSame(['absences' => 0, 'vouchers' => 0, 'reminders' => 0, 'results' => 0], $this->send());
    }

    public function test_alerts_stay_off_when_switched_off_or_for_other_businesses(): void
    {
        $this->connect();
        ClassAttendance::save($this->fiveA, '2026-11-10', [$this->ali->id => 'absent'], $this->owner);

        Livewire::test('whatsapp-messages.index')->assertSee('Automatic messages to parents')->call('toggleSchoolAlerts');
        $this->assertFalse($this->shop->fresh()->school_alerts_enabled);
        $this->assertSame(['absences' => 0, 'vouchers' => 0, 'reminders' => 0, 'results' => 0], $this->send());

        $this->shop->update(['school_alerts_enabled' => true, 'business_category' => 'salon']);
        $this->assertSame(['absences' => 0, 'vouchers' => 0, 'reminders' => 0, 'results' => 0], $this->send());
    }
}
