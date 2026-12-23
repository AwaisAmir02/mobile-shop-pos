<?php

namespace Tests\Feature;

use App\Actions\AdmissionForm;
use App\Enums\EnquirySource;
use App\Enums\EnquiryStatus;
use App\Enums\Gender;
use App\Models\Enquiry;
use App\Support\PublicFormGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * The online admission form: off until the school turns it on, no login,
 * guarded like the booking page, and every application an ordinary enquiry
 * with the child's details, due today, that "Admit student" fills the
 * Students form from.
 */
class AdmissionFormTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
        $this->shop->update(['admission_form_enabled' => true]);
        $this->token = AdmissionForm::token($this->shop);
    }

    /** What the page sends: the form's fields with a signed time issued a minute ago. */
    protected function form(array $fields = []): array
    {
        $issued = now()->timestamp - 60;

        return $fields + [
            'parent_name' => 'Nadia Aslam', 'phone' => '0333 4445556', 'student_name' => 'Zara Aslam', 'student_dob' => '2019-03-02',
            'student_gender' => Gender::Female->value, 'school_class_id' => $this->class6->id, 'note' => 'Moving from Lahore',
            'company' => '', 'issued' => $issued, 'signature' => PublicFormGuard::sign('admission', $this->token, $issued),
        ];
    }

    public function test_an_application_is_an_open_enquiry_with_the_childs_details_due_today(): void
    {
        auth()->logout();
        $this->get(route('admission.show', $this->token))->assertOk()->assertSee('Class 6')->assertSee('Bright Future school');

        $this->postJson(route('admission.apply', $this->token), $this->form())->assertOk()->assertJson(['ok' => true]);

        $enquiry = Enquiry::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(['Nadia Aslam', 'Zara Aslam', '2019-03-02', Gender::Female, $this->class6->id, EnquirySource::Website, EnquiryStatus::Open],
            [$enquiry->name, $enquiry->student_name, $enquiry->student_dob->toDateString(), $enquiry->student_gender, $enquiry->school_class_id, $enquiry->source, $enquiry->status]);
        $this->assertSame('2026-11-10', $enquiry->next_follow_up_on->toDateString());
        $this->assertSame('Class 6 admission', $enquiry->interest);

        // The same parent and child again: their open enquiry, not a second one.
        $this->postJson(route('admission.apply', $this->token), $this->form())->assertOk()->assertJsonFragment(['ok' => true]);
        $this->assertSame(1, Enquiry::withoutGlobalScopes()->count());
    }

    public function test_bad_input_names_the_field_and_spam_is_refused(): void
    {
        $this->postJson(route('admission.apply', $this->token), $this->form(['parent_name' => '']))->assertStatus(422)->assertJson(['field' => 'parent_name']);
        $this->postJson(route('admission.apply', $this->token), $this->form(['phone' => '12']))->assertStatus(422)->assertJson(['field' => 'phone']);
        $this->postJson(route('admission.apply', $this->token), $this->form(['school_class_id' => 999999]))->assertStatus(422);
        $this->postJson(route('admission.apply', $this->token), $this->form(['company' => 'Spam Ltd']))->assertStatus(422);

        $issued = now()->timestamp;
        $this->postJson(route('admission.apply', $this->token), ['issued' => $issued, 'signature' => PublicFormGuard::sign('admission', $this->token, $issued)] + $this->form())
            ->assertStatus(422);
        $this->assertSame(0, Enquiry::withoutGlobalScopes()->count());
    }

    public function test_the_form_is_off_until_turned_on_and_a_new_link_stops_the_old_one(): void
    {
        $old = $this->token;
        $new = AdmissionForm::rotate($this->shop);
        $this->get(route('admission.show', $old))->assertNotFound();
        $this->get(route('admission.show', $new))->assertOk();

        $this->shop->update(['admission_form_enabled' => false]);
        $this->get(route('admission.show', $new))->assertNotFound();
    }

    public function test_the_switch_is_on_enquiries_and_admit_student_fills_the_child(): void
    {
        $this->shop->update(['admission_form_enabled' => false]);
        Livewire::test('enquiries.index')->assertSee('Online admission form: off')->call('toggleAdmissionForm');
        $this->assertTrue($this->shop->fresh()->admission_form_enabled);

        $this->postJson(route('admission.apply', AdmissionForm::token($this->shop->fresh())), $this->form())->assertOk();
        $enquiry = Enquiry::firstOrFail();

        Livewire::test('enquiries.index')->assertSee('Zara Aslam');
        Livewire::withQueryParams(['enquiry' => $enquiry->id])->test('students.index')
            ->assertSet('name', 'Zara Aslam')
            ->assertSet('dateOfBirth', '2019-03-02')
            ->assertSet('classSectionId', (string) $this->six->id);
    }
}
