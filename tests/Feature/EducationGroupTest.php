<?php

namespace Tests\Feature;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Enums\EducationTool;
use App\Enums\ServiceTradeTool;
use App\Enums\ShopModule;
use App\Enums\ShopScreen;
use App\Models\FeeHead;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/** The Education group itself: sub-types, tools, and that its screens appear only for schools. */
class EducationGroupTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    public function test_three_sub_types_with_school_and_academy_combining(): void
    {
        $this->assertSame([BusinessCategory::School, BusinessCategory::College, BusinessCategory::Academy], BusinessGroup::Education->signupCases());
        $this->assertSame(BusinessGroup::Education, BusinessCategory::Academy->group());
        $this->assertSame(['academy'], BusinessCategory::School->cleanAddons(['academy', 'college', 'salon']));
        $this->assertSame([], BusinessCategory::College->combinesWith());

        $shop = Shop::create(['name' => 'School + academy', 'business_category' => 'academy', 'business_addons' => ['school']]);
        $this->assertTrue($shop->isEducation());
        $this->assertTrue($shop->usesTool(EducationTool::Fees));
        $this->assertTrue($shop->usesTool(ServiceTradeTool::StaffAttendance));
        $this->assertFalse($shop->usesTool(ServiceTradeTool::JobCards));
        $this->assertFalse($shop->isServiceTrade());
    }

    /** @return array<string, array{string}> */
    public static function otherCategories(): array
    {
        return ['salon' => ['salon'], 'kiryana' => ['kiryana'], 'distributor' => ['distributor'], 'social seller' => ['social_seller']];
    }

    #[DataProvider('otherCategories')]
    public function test_other_businesses_get_none_of_it(string $category): void
    {
        $shop = Shop::create(['name' => 'Other', 'business_category' => $category]);
        app(BusinessCategories::class)->applyDefaults($shop);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));

        foreach (EducationTool::cases() as $tool) {
            $this->assertFalse($shop->usesTool($tool));
        }

        foreach (['students.index', 'classes.index', 'student-attendance.index', 'fee-vouchers.index', 'fee-setup.index'] as $route) {
            $this->get(route($route))->assertNotFound();
        }

        $this->get(route('dashboard'))->assertOk()->assertDontSee('Fee Vouchers')->assertDontSee('>School<', false);
        $this->assertArrayNotHasKey('School', ShopScreen::grouped($shop));
        $this->assertArrayNotHasKey('School', ShopModule::grouped($shop));
        $this->assertSame(0, FeeHead::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->get(route('settings.index', ['tab' => 'roles']))->assertDontSee('data-own-classes', false);
    }

    public function test_a_school_gets_its_screens_starters_and_staff_attendance(): void
    {
        $this->openSchool('college');

        $this->assertSame(['Tuition fee', 'Admission fee', 'Annual charges', 'Exam fee', 'Transport'], FeeHead::orderBy('sort_order')->pluck('name')->all());
        $this->assertSame([4], FeeHead::where('name', 'Annual charges')->first()->months);
        $this->assertArrayHasKey('School', ShopScreen::grouped($this->shop));
        $this->assertArrayHasKey('School', ShopModule::grouped($this->shop));
        $this->assertArrayHasKey('School', ShopScreen::grouped());

        $this->get(route('dashboard'))->assertOk()->assertSee('Students')->assertSee('Fee Vouchers')->assertSee('Staff Attendance');
        $this->get(route('staff-attendance.index'))->assertOk()->assertSee('Staff Attendance');
        $this->get(route('students.index'))->assertOk();
        $this->get(route('classes.index'))->assertOk()->assertSee('Class 5 - B');
        $this->get(route('student-attendance.index'))->assertOk();
    }

    public function test_a_teacher_role_is_limited_to_own_classes_from_the_role_form(): void
    {
        $this->openSchool();

        Livewire::test('settings.index')
            ->call('openRoleCreate')
            ->assertSee('Only their own classes (for teachers)')
            ->set('roleName', 'Teacher')->set('rolePermissions', ['students', 'student-attendance'])->set('roleOwnClassesOnly', true)
            ->call('saveRole')->assertHasNoErrors();

        $this->assertTrue(Role::where('name', 'Teacher')->first()->own_classes_only);
    }

    public function test_screen_access_is_by_permission_and_fees_need_their_own(): void
    {
        $this->openSchool();
        $clerk = $this->teacher(['student-attendance'], [$this->fiveA]);
        $this->actingAs($clerk);

        $this->get(route('student-attendance.index'))->assertOk();
        $this->get(route('fee-vouchers.index'))->assertForbidden();
        $this->get(route('students.index'))->assertForbidden();
        $this->get(route('dashboard'))->assertDontSee('Fee Vouchers');
    }

    public function test_the_admin_switches_the_whole_module_for_a_school_only(): void
    {
        $this->openSchool();
        $admin = User::factory()->create(['shop_id' => null, 'is_super_admin' => true]);
        $this->actingAs($admin);

        Livewire::test('admin.shops.show', ['shop' => $this->shop])->assertSee('School: Students, Attendance &amp; Fees', false)->call('toggleModule', 'students');
        $this->assertTrue($this->shop->fresh()->isScreenDisabled(ShopScreen::FeeSetup));

        $other = Shop::create(['name' => 'Salon', 'business_category' => 'salon']);
        Livewire::test('admin.shops.show', ['shop' => $other])->assertDontSee('School: Students');
    }
}
