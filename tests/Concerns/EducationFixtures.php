<?php

namespace Tests\Concerns;

use App\Actions\FeeHeads;
use App\Actions\SchoolClasses;
use App\Actions\Students;
use App\Enums\FeeFrequency;
use App\Models\ClassSection;
use App\Models\Customer;
use App\Models\FeeHead;
use App\Models\SchoolClass;
use App\Models\Shop;
use App\Models\Student;
use App\Models\User;
use App\Services\BusinessCategories;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;

/**
 * A school (Education group tests): the owner signed in, the starter fee
 * heads (Tuition monthly with concession, Admission one-off, Annual charges in
 * April, Exam one-off) plus Transport (monthly, charged only to those given
 * their own amount). Class 5 (sections A and B: tuition Rs 3,000, admission
 * Rs 5,000, annual Rs 2,000) and Class 6 (one section: tuition Rs 3,500).
 * The Khan family (03001234567) has Ali in 5-A and Sara in 6; the Butt family
 * (03007654321) has Hamza in 5-B. Today is 10 Nov 2026.
 */
trait EducationFixtures
{
    protected Shop $shop;

    protected User $owner;

    protected SchoolClass $class5;

    protected SchoolClass $class6;

    protected ClassSection $fiveA;

    protected ClassSection $fiveB;

    protected ClassSection $six;

    protected FeeHead $tuition;

    protected FeeHead $admission;

    protected FeeHead $annual;

    protected FeeHead $transport;

    protected Customer $khan;

    protected Customer $butt;

    protected Student $ali;

    protected Student $sara;

    protected Student $hamza;

    protected function openSchool(string $category = 'school', array $attributes = []): void
    {
        // Midday UTC: the school's day (Karachi) and the server's day agree.
        Carbon::setTestNow('2026-11-10 08:00:00');

        $this->shop = Shop::create(['name' => 'Bright Future '.$category, 'business_category' => $category, 'phone' => '0421112223'] + $attributes);
        app(BusinessCategories::class)->applyDefaults($this->shop);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true, 'password' => Hash::make('secret')]);
        $this->actingAs($this->owner);

        $this->class5 = SchoolClasses::create($this->shop->id, 'Class 5', ['A', 'B']);
        $this->class6 = SchoolClasses::create($this->shop->id, 'Class 6');
        $this->fiveA = $this->class5->sections()->where('name', 'A')->first();
        $this->fiveB = $this->class5->sections()->where('name', 'B')->first();
        $this->six = $this->class6->sections()->first();

        $this->tuition = FeeHead::where('name', 'Tuition fee')->firstOrFail();
        $this->admission = FeeHead::where('name', 'Admission fee')->firstOrFail();
        $this->annual = FeeHead::where('name', 'Annual charges')->firstOrFail();
        $this->transport = FeeHeads::save($this->shop->id, ['name' => 'Transport', 'frequency' => FeeFrequency::Monthly->value]);

        FeeHeads::setClassFees($this->class5, [$this->tuition->id => 3000, $this->admission->id => 5000, $this->annual->id => 2000]);
        FeeHeads::setClassFees($this->class6, [$this->tuition->id => 3500]);

        $this->ali = $this->admit('Ali', $this->fiveA, ['name' => 'Imran Khan', 'phone' => '03001234567']);
        $this->khan = $this->ali->family;
        $this->sara = $this->admit('Sara', $this->six, ['customer_id' => $this->khan->id]);
        $this->hamza = $this->admit('Hamza', $this->fiveB, ['name' => 'Tariq Butt', 'phone' => '03007654321']);
        $this->butt = $this->hamza->family;
    }

    /** @param  array<string, mixed>  $family  Students::admit's family */
    protected function admit(string $name, ClassSection $section, array $family, array $extra = [], array $overrides = [], array $oneOffs = []): Student
    {
        return Students::admit($this->shop->id, $extra + ['name' => $name, 'class_section_id' => $section->id, 'admitted_on' => '2026-04-01'], $family, $overrides, $oneOffs, $this->owner->id);
    }

    /** A staff login with a role, optionally a teacher limited to their own classes, teaching these sections. */
    protected function teacher(array $permissions, array $sections = [], bool $ownClassesOnly = true): User
    {
        $role = \App\Models\Role::create(['shop_id' => $this->shop->id, 'name' => 'Teacher '.uniqid(), 'permissions' => $permissions, 'own_classes_only' => $ownClassesOnly]);
        $user = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $employee = \App\Models\Employee::create(['shop_id' => $this->shop->id, 'name' => 'Miss Nadia '.uniqid(), 'designation' => 'Teacher', 'rate' => 30000, 'joined_on' => '2026-01-01', 'user_id' => $user->id]);

        foreach ($sections as $section) {
            SchoolClasses::setTeachers($section, array_merge($section->teachers()->pluck('employees.id')->all(), [$employee->id]));
        }

        return $user;
    }
}
