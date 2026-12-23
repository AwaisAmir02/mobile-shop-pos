<?php

namespace App\Actions;

use App\Enums\EducationTool;
use App\Enums\EnquirySource;
use App\Enums\EnquiryStatus;
use App\Enums\SharedTool;
use App\Models\ClassSection;
use App\Models\Enquiry;
use App\Models\SchoolClass;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A school's online admission form (/admission/{token}): parents apply for
 * their child without an account, and each application is an enquiry like a
 * walk-in or a phone call (Enquiries::save, source Website), due for a
 * follow-up today and open to anyone at the school, so the front desk sees it
 * on Enquiries and its menu badge and admits the child from there.
 *
 * Off until the school switches it on (shops.admission_form_enabled). The
 * same parent applying twice for the same child gets their open enquiry back
 * instead of a second one.
 */
class AdmissionForm
{
    public static function isOpen(?Shop $shop): bool
    {
        return $shop !== null && $shop->admission_form_enabled && ! $shop->isClosed()
            && $shop->usesTool(EducationTool::Students) && $shop->usesTool(SharedTool::Enquiries);
    }

    /** The form's link token, made the first time it is asked for. */
    public static function token(Shop $shop): string
    {
        if ($shop->admission_token === null) {
            $shop->forceFill(['admission_token' => Str::random(32)])->save();
        }

        return $shop->admission_token;
    }

    /** A new link: the old one stops working at once. */
    public static function rotate(Shop $shop): string
    {
        $shop->forceFill(['admission_token' => Str::random(32)])->save();

        return $shop->admission_token;
    }

    public static function url(Shop $shop): string
    {
        return route('admission.show', self::token($shop));
    }

    /** @return Collection<int, SchoolClass> the classes a parent may apply for, in the school's order */
    public static function classes(Shop $shop): Collection
    {
        return SchoolClass::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('sort_order')->orderBy('name')->get(['id', 'name']);
    }

    /**
     * A parent's application, as an open enquiry. Throws with the field and a
     * message a parent can act on.
     *
     * @param  array<string, mixed>  $input  parent_name, phone, student_name, student_dob, student_gender, school_class_id, note
     * @return array{enquiry: Enquiry, again: bool} again: they had already applied for this child
     */
    public static function submit(Shop $shop, array $input): array
    {
        $input = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $input);
        $data = validator($input, [
            'parent_name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:20'],
            'student_name' => ['required', 'string', 'max:120'],
            'student_dob' => ['required', 'date'],
            'student_gender' => ['nullable', 'string'],
            'school_class_id' => ['required'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], [
            'parent_name.required' => 'Please write your name.',
            'phone.required' => 'Please write your mobile number.',
            'student_name.required' => "Please write your child's name.",
            'student_dob.required' => "Please give your child's date of birth.",
            'school_class_id.required' => 'Please choose the class you are applying for.',
        ], ['student_dob' => 'date of birth'])->validate();

        $phone = PhoneNumber::normalize($data['phone']);

        if ($phone === null) {
            throw ValidationException::withMessages(['phone' => 'Please write a mobile number we can call or WhatsApp, like 0300 1234567.']);
        }

        $existing = Enquiry::withoutGlobalScopes()->where('shop_id', $shop->id)->where('status', EnquiryStatus::Open->value)
            ->where('phone_normalized', $phone)->where('student_name', $data['student_name'])->first();

        if ($existing !== null) {
            return ['enquiry' => $existing, 'again' => true];
        }

        $enquiry = Enquiries::save(null, $shop, [
            'name' => $data['parent_name'],
            'phone' => $data['phone'],
            'student_name' => $data['student_name'],
            'student_dob' => $data['student_dob'],
            'student_gender' => $data['student_gender'] ?? null,
            'school_class_id' => ctype_digit((string) $data['school_class_id']) ? (int) $data['school_class_id'] : -1,
            'source' => EnquirySource::Website->value,
            'next_follow_up_on' => BatchExpiry::today(),
            'note' => $data['note'] ?? null,
        ], null);

        return ['enquiry' => $enquiry, 'again' => false];
    }

    /**
     * What an admission enquiry fills in on the Students form ("Admit
     * student"): the child's name, gender and date of birth, and the section
     * when the class applied for has only one.
     *
     * @return array{name: string, gender: string, date_of_birth: string, class_section_id: string}
     */
    public static function studentPrefill(Enquiry $enquiry): array
    {
        $sections = $enquiry->school_class_id
            ? ClassSection::withoutGlobalScopes()->where('school_class_id', $enquiry->school_class_id)->limit(2)->pluck('id')
            : collect();

        return [
            'name' => (string) $enquiry->student_name,
            'gender' => (string) $enquiry->student_gender?->value,
            'date_of_birth' => (string) $enquiry->student_dob?->toDateString(),
            'class_section_id' => $sections->count() === 1 ? (string) $sections->first() : '',
        ];
    }
}
