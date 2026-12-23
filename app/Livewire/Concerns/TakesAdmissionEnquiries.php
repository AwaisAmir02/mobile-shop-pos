<?php

namespace App\Livewire\Concerns;

use App\Actions\AdmissionForm;
use App\Enums\EducationTool;
use App\Models\Enquiry;
use App\Models\SchoolClass;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * A school's side of Enquiries (enquiries.index), kept out of the screen so
 * it stays small: the child an admission enquiry is for (name, date of birth,
 * gender, class applied for) and the online admission form's switch and link.
 *
 * Guards: the screen's route (customers + the enquiries tool); the child's
 * fields only for shops with Students (Enquiries::rules refuses them
 * otherwise); the form's switch and link need Settings as well.
 */
trait TakesAdmissionEnquiries
{
    public string $studentName = '';
    public string $studentDob = '';
    public string $studentGender = '';
    public string $schoolClassId = '';

    public function toggleAdmissionForm(): void
    {
        $shop = $this->admissionShop();
        $shop->forceFill(['admission_form_enabled' => ! $shop->admission_form_enabled])->save();

        if ($shop->admission_form_enabled) {
            AdmissionForm::token($shop);
        }

        $this->toastSuccess($shop->admission_form_enabled ? 'Your online admission form is on.' : 'Your online admission form is off.');
    }

    public function newAdmissionLink(): void
    {
        AdmissionForm::rotate($this->admissionShop());
        $this->toastSuccess('New link made. The old link no longer works.');
    }

    protected function fillStudent(?Enquiry $enquiry): void
    {
        $this->studentName = (string) $enquiry?->student_name;
        $this->studentDob = (string) $enquiry?->student_dob?->toDateString();
        $this->studentGender = (string) $enquiry?->student_gender?->value;
        $this->schoolClassId = (string) $enquiry?->school_class_id;
    }

    /** @return array<string, ?string> the child's fields for Enquiries::save, none for other businesses */
    protected function studentFields(Shop $shop): array
    {
        if (! $shop->usesTool(EducationTool::Students)) {
            return [];
        }

        return ['student_name' => $this->studentName, 'student_dob' => $this->studentDob, 'student_gender' => $this->studentGender, 'school_class_id' => $this->schoolClassId];
    }

    /** @return array{admitting: bool, classes: Collection, admissionForm: ?array{on: bool, url: ?string, canChange: bool}} */
    protected function admissionData(Shop $shop, User $user): array
    {
        $admitting = $shop->usesTool(EducationTool::Students);

        return [
            'admitting' => $admitting,
            'classes' => $admitting ? SchoolClass::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']) : collect(),
            'admissionForm' => $admitting ? [
                'on' => (bool) $shop->admission_form_enabled,
                'url' => $shop->admission_form_enabled ? AdmissionForm::url($shop) : null,
                'canChange' => $user->hasAccessTo('settings'),
            ] : null,
        ];
    }

    private function admissionShop(): Shop
    {
        $shop = Auth::user()->shop;
        abort_unless($shop->usesTool(EducationTool::Students) && Auth::user()->hasAccessTo('settings'), 403);

        return $shop;
    }
}
