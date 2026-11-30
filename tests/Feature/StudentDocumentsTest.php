<?php

namespace Tests\Feature;

use App\Actions\FeeVouchers;
use App\Actions\StudentCertificates;
use App\Actions\StudentCheckIns;
use App\Actions\Students;
use App\Enums\CertificateKind;
use App\Models\StudentCertificate;
use App\Services\StudentCardPdfService;
use App\Services\StudentCertificatePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * ID cards and leaving / character certificates (Education P2): PDFs from
 * App\Services, numbered per school, a leaving certificate only once Left
 * (warned, not stopped, when fees are owed), no B-Form or CNIC, and the ID
 * card's parent phone and address only by the school's choice.
 */
class StudentDocumentsTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
    }

    public function test_a_leaving_certificate_needs_the_student_to_have_left_and_only_warns_about_dues(): void
    {
        try {
            StudentCertificates::issue($this->ali, CertificateKind::Leaving, '2026-11-10', null, $this->owner->id);
            $this->fail('Issued for a student still studying.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Mark the student as left first', $e->errors()['certificate'][0]);
        }

        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        Students::markLeft($this->ali, '2026-11-30', 'Moved to Karachi');
        $this->assertSame('The family still owes Rs 6,500.00. You can still issue the certificate.', StudentCertificates::duesWarning($this->ali->fresh()));

        $first = StudentCertificates::issue($this->ali->fresh(), CertificateKind::Leaving, '2026-11-30', 'Good conduct.', $this->owner->id);
        $second = StudentCertificates::issue($this->ali->fresh(), CertificateKind::Leaving, '2026-12-01', null, $this->owner->id);
        $this->assertSame(['LC-0001', 'LC-0002'], [$first->number, $second->number]);
        $this->assertSame(['Class 5 - A', '2026-11-30', 'Moved to Karachi', 'Imran Khan'], [$first->details['class'], $first->details['left_on'], $first->details['left_reason'], $first->details['guardian']]);

        $this->assertStringStartsWith('%PDF', app(StudentCertificatePdfService::class)->render($first));
    }

    public function test_a_character_certificate_needs_the_schools_words_and_keeps_what_it_said(): void
    {
        $this->expectExceptionMessage('Write what the school says');
        try {
            StudentCertificates::issue($this->sara, CertificateKind::Character, '2026-11-10', ' ', $this->owner->id);
        } finally {
            $cert = StudentCertificates::issue($this->sara, CertificateKind::Character, '2026-11-10', 'Sara is honest and hard-working.', $this->owner->id);
            $this->assertSame('CC-0001', $cert->number);
            $this->sara->update(['name' => 'Sara Khan']);
            $this->assertSame('Sara', $cert->fresh()->details['name'], 'A reprint matches the original');
        }
    }

    public function test_the_id_card_shows_the_parent_phone_and_address_only_by_choice(): void
    {
        $this->ali->forceFill(['home_address' => 'House 12, Gulberg'])->save();
        $cards = new class(app(\App\Services\Marketing\QrCodeService::class)) extends StudentCardPdfService
        {
            public function cardFor($student, $shop): array
            {
                return $this->card($student, $shop);
            }
        };

        $card = $cards->cardFor($this->ali->fresh(), $this->shop->fresh());
        $this->assertSame([null, null, 'ADM-0001', 'Class 5 - A'], [$card['parent_phone'], $card['address'], $card['admission_no'], $card['class']]);
        $this->assertStringStartsWith(StudentCheckIns::PREFIX, StudentCheckIns::code($this->ali->fresh()));

        $this->shop->update(['id_card_show_phone' => true]);
        $this->ali->forceFill(['card_show_address' => true])->save();
        $card = $cards->cardFor($this->ali->fresh(), $this->shop->fresh());
        $this->assertSame(['03001234567', 'House 12, Gulberg'], [$card['parent_phone'], $card['address']]);

        $this->sara->forceFill(['card_show_phone' => false])->save();
        $this->assertNull($cards->cardFor($this->sara->fresh(), $this->shop->fresh())['parent_phone'], 'A student can be left out of the school setting');

        $this->assertStringStartsWith('%PDF', $cards->render(collect([$this->ali->fresh(), $this->sara->fresh()])));
    }

    public function test_the_student_page_issues_certificates_and_erasing_clears_the_p2_details(): void
    {
        Livewire::test('students.show', ['student' => $this->ali])
            ->assertSee('Private details')
            ->set('homeAddress', 'House 12, Gulberg')->call('saveDetails')
            ->set('certificateKind', 'character')->set('conduct', 'Polite and punctual.')->call('issueCertificate')->assertHasNoErrors()
            ->assertSee('CC-0001');
        $this->assertSame('House 12, Gulberg', $this->ali->fresh()->home_address);
        StudentCheckIns::code($this->ali->fresh());
        StudentCheckIns::consent($this->ali->fresh(), 'Imran Khan', $this->owner->id);

        Students::markLeft($this->ali->fresh(), '2026-11-30', null);
        Students::erase($this->ali->fresh());
        $ali = $this->ali->fresh();
        $this->assertSame([null, null, null], [$ali->home_address, $ali->badge_token, $ali->biometric_consent_at]);
        $this->assertSame(1, StudentCertificate::where('student_id', $ali->id)->count(), 'Issued certificates stay as the school\'s record');

        $this->expectException(ValidationException::class);
        StudentCertificates::issue($ali, CertificateKind::Leaving, '2026-12-01', null, $this->owner->id);
    }

    public function test_a_teacher_limited_to_their_class_sees_the_page_but_cant_change_it(): void
    {
        $teacher = $this->teacher(['students'], [$this->fiveA]);
        $this->actingAs($teacher);

        $this->get(route('students.show', $this->ali))->assertOk()->assertDontSee('data-certificate-form', false);
        $this->get(route('students.show', $this->hamza))->assertNotFound();
        Livewire::test('students.show', ['student' => $this->ali])->call('saveDetails')->assertForbidden();
    }
}
