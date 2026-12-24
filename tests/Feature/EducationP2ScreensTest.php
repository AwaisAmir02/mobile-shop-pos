<?php

namespace Tests\Feature;

use App\Enums\EducationTool;
use App\Enums\ServiceTradeTool;
use App\Enums\ShopModule;
use App\Enums\ShopScreen;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;
use App\Support\Guide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * Education P2's screens: which sub-type gets which tool (schools and
 * colleges the timetable and transport, academies batches, both for a school
 * with an academy), that every other business sees none of it, and the
 * permissions, modules, sidebar and guides that go with them.
 */
class EducationP2ScreensTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    private const SCREENS = ['exams.index' => EducationTool::Exams, 'timetable.index' => EducationTool::Timetable, 'transport.index' => EducationTool::Transport, 'batches.index' => EducationTool::Batches];

    /** @return array<string, array{string, list<string>, list<string>}> category, addons, routes it has */
    public static function subTypes(): array
    {
        return [
            'school' => ['school', [], ['exams.index', 'timetable.index', 'transport.index']],
            'college' => ['college', [], ['exams.index', 'timetable.index', 'transport.index']],
            'academy' => ['academy', [], ['exams.index', 'batches.index']],
            'school with an academy' => ['school', ['academy'], ['exams.index', 'timetable.index', 'transport.index', 'batches.index']],
        ];
    }

    #[DataProvider('subTypes')]
    public function test_each_sub_type_gets_its_tools_and_screens(string $category, array $addons, array $routes): void
    {
        $this->openSchool($category, ['business_addons' => $addons]);
        $sidebar = $this->get(route('dashboard'))->assertOk();

        foreach (self::SCREENS as $route => $tool) {
            $has = in_array($route, $routes, true);
            $this->assertSame($has, $this->shop->usesTool($tool), $route);
            $has ? $this->get(route($route))->assertOk() : $this->get(route($route))->assertNotFound();
            $has ? $sidebar->assertSee('href="'.route($route).'"', false) : $sidebar->assertDontSee('href="'.route($route).'"', false);
        }

        $this->assertTrue($this->shop->usesTool(ServiceTradeTool::Biometric), 'Schools reuse the fingerprint device');
        $this->get(route('students.show', $this->ali))->assertOk()->assertSee('Private details');
    }

    /** @return array<string, array{string}> */
    public static function otherCategories(): array
    {
        return ['salon' => ['salon'], 'gym' => ['gym'], 'kiryana' => ['kiryana'], 'distributor' => ['distributor']];
    }

    #[DataProvider('otherCategories')]
    public function test_other_businesses_get_none_of_it(string $category): void
    {
        $shop = Shop::create(['name' => 'Other', 'business_category' => $category]);
        app(BusinessCategories::class)->applyDefaults($shop);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));

        foreach (array_keys(self::SCREENS) as $route) {
            $this->get(route($route))->assertNotFound();
        }

        $this->assertSame(0, \App\Models\Subject::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertSame(0, \App\Models\GradingScale::withoutGlobalScopes()->where('shop_id', $shop->id)->count());
        $this->assertSame($category === 'gym', $shop->usesTool(ServiceTradeTool::Biometric));
        $this->assertArrayNotHasKey('School', ShopScreen::grouped($shop));
    }

    public function test_the_new_screens_are_school_permissions_in_their_own_modules(): void
    {
        $this->openSchool();

        $this->assertSame([ShopScreen::Students, ShopScreen::StudentAttendance, ShopScreen::FeeVouchers, ShopScreen::FeeSetup, ShopScreen::Exams, ShopScreen::Timetable, ShopScreen::Transport,
            ShopScreen::Batches, ShopScreen::Homework, ShopScreen::Library], ShopScreen::grouped($this->shop)['School']);
        // A school runs no academy batches, so the Super Admin isn't offered a switch for them.
        $this->assertSame([ShopModule::Students, ShopModule::Exams, ShopModule::Timetable, ShopModule::Transport,
            ShopModule::Homework, ShopModule::Library], ShopModule::grouped($this->shop)['School']);

        $teacher = $this->teacher(['exams'], [$this->fiveA]);
        $this->actingAs($teacher);
        $this->get(route('exams.index'))->assertOk()->assertDontSee('data-add-exam', false);
        $this->get(route('timetable.index'))->assertForbidden();
    }

    public function test_the_admin_switches_exams_off_on_its_own(): void
    {
        $this->openSchool();
        $this->actingAs(User::factory()->create(['shop_id' => null, 'is_super_admin' => true]));

        Livewire::test('admin.shops.show', ['shop' => $this->shop])->assertSee('School: Exams &amp; Report Cards', false)->call('toggleModule', 'exams');
        $this->assertTrue($this->shop->fresh()->isScreenDisabled(ShopScreen::Exams));
        $this->assertFalse($this->shop->fresh()->isScreenDisabled(ShopScreen::Students));
    }

    public function test_every_new_screen_has_a_guide_in_both_languages(): void
    {
        foreach (['students.show', 'exams.index', 'exams.show', 'timetable.index', 'transport.index', 'batches.index'] as $route) {
            $this->assertTrue(Guide::covers($route), $route);
            foreach (array_keys(Guide::LANGUAGES) as $language) {
                $this->assertFileExists(Guide::path($language, $route));
            }
        }
    }
}
