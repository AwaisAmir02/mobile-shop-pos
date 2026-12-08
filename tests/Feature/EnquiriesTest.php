<?php

namespace Tests\Feature;

use App\Actions\CreateSale;
use App\Actions\Enquiries;
use App\Actions\SchoolClasses;
use App\Enums\BusinessCategory;
use App\Enums\CompanyTool;
use App\Enums\EducationTool;
use App\Enums\EnquiryOutcome;
use App\Enums\EnquiryStatus;
use App\Enums\FoodTool;
use App\Enums\MembershipKind;
use App\Enums\OnlineTool;
use App\Enums\ServiceTradeTool;
use App\Enums\SharedTool;
use App\Enums\WholesaleTool;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\Enquiry;
use App\Models\EnquiryFollowUp;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Quotation;
use App\Models\Shop;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EnquiryFixtures;
use Tests\TestCase;

/**
 * Enquiries (SharedTool::Enquiries): which businesses get them, following up,
 * lost and reopened, and won into each business's own first document through
 * its usual screen (quotation, admission, route, membership on the bill).
 */
class EnquiriesTest extends TestCase
{
    use EnquiryFixtures, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_shared_tool_values_never_clash_with_another_groups_tools(): void
    {
        $others = array_merge(
            array_column(WholesaleTool::cases(), 'value'),
            array_column(OnlineTool::cases(), 'value'),
            array_column(ServiceTradeTool::cases(), 'value'),
            array_column(EducationTool::cases(), 'value'),
            array_column(FoodTool::cases(), 'value'),
            array_column(CompanyTool::cases(), 'value'),
        );

        foreach (SharedTool::cases() as $tool) {
            $this->assertNotContains($tool->value, $others, $tool->name);
        }
    }

    public function test_only_companies_schools_and_distributors_always_have_enquiries_and_gyms_may_switch_them_on(): void
    {
        $always = [BusinessCategory::Manufacturer, BusinessCategory::TradingCompany, BusinessCategory::Agency, BusinessCategory::School, BusinessCategory::College, BusinessCategory::Academy, BusinessCategory::Distributor];
        $optional = [BusinessCategory::Gym, BusinessCategory::PersonalTraining];

        foreach (BusinessCategory::cases() as $category) {
            // Stage 2 put a second shared tool on some of these lists (PurchaseSuggestionsTest), so only Enquiries' place is checked here.
            $this->assertSame(in_array($category, $always, true), in_array(SharedTool::Enquiries, $category->sharedTools(), true), $category->value);
            $this->assertSame(in_array($category, $optional, true) ? [SharedTool::Enquiries] : [], $category->optionalSharedTools(), $category->value);
        }

        // A wholesaler's and a trader's dealers come to them; a caterer has its own enquiry stage on the event.
        foreach (['wholesaler', 'trader', 'catering', 'kiryana', 'social_seller', 'salon'] as $category) {
            $this->assertFalse((new Shop(['business_category' => $category]))->usesTool(SharedTool::Enquiries), $category);
        }
    }

    public static function screenAccess(): array
    {
        return [
            'manufacturer' => ['manufacturer', true],
            'agency' => ['agency', true],
            'school' => ['school', true],
            'academy' => ['academy', true],
            'distributor' => ['distributor', true],
            'wholesaler' => ['wholesaler', false],
            'trader' => ['trader', false],
            'gym, not switched on' => ['gym', false],
            'caterer' => ['catering', false],
            'kiryana' => ['kiryana', false],
        ];
    }

    #[DataProvider('screenAccess')]
    public function test_the_screen_and_its_menu_link_are_only_for_the_businesses_that_use_it(string $category, bool $opens): void
    {
        $this->openShop($category);

        $opens ? $this->get(route('enquiries.index'))->assertOk() : $this->get(route('enquiries.index'))->assertNotFound();
        $dashboard = $this->get(route('dashboard'))->assertOk();
        $opens ? $dashboard->assertSee(route('enquiries.index'), false) : $dashboard->assertDontSee(route('enquiries.index'), false);
    }

    public function test_a_gym_owner_switches_enquiries_on_and_off_in_settings_and_nobody_else_can(): void
    {
        $this->openShop('gym');
        $this->get(route('enquiries.index'))->assertNotFound();

        Volt::test('settings.modules')->assertSee('data-optional-tool="enquiries"', false)->call('toggleEnquiries');
        $this->assertTrue($this->shop->fresh()->enquiries_enabled);
        $this->get(route('enquiries.index'))->assertOk();

        // A gym that also does personal training sees one switch, not two.
        $this->shop->update(['business_addons' => ['personal_training']]);
        $this->assertSame([SharedTool::Enquiries], $this->shop->fresh()->optionalSharedTools());

        // Staff can't switch it; a business that always has it (or never can) has no switch.
        $this->actingAs($this->staff(['customers', 'settings']));
        Volt::test('settings.modules')->assertForbidden();

        $this->openShop('salon');
        Volt::test('settings.modules')->assertDontSee('data-optional-tool', false)->call('toggleEnquiries')->assertNotFound();
        $this->openShop('school');
        Volt::test('settings.modules')->assertDontSee('data-optional-tool', false);
    }

    public function test_an_enquiry_needs_a_name_and_a_phone_and_numbers_itself(): void
    {
        $this->openShop('agency');

        try {
            Enquiries::save(null, $this->shop, ['name' => '', 'phone' => '', 'source' => 'phone'], $this->owner->id);
            $this->fail('A blank enquiry was saved.');
        } catch (ValidationException $e) {
            $this->assertEqualsCanonicalizing(['name', 'phone'], array_keys($e->errors()));
        }

        $first = $this->enquiry(['business_name' => 'Softbridge']);
        $second = $this->enquiry(['name' => 'Ayesha']);

        $this->assertSame('ENQ-0001', $first->reference());
        $this->assertSame('ENQ-0002', $second->reference());
        $this->assertSame('923001112233', $first->phone_normalized);
        $this->assertSame('Softbridge (Usman Tariq)', $first->displayName());
        $this->assertSame(EnquiryStatus::Open, $first->status);
        $this->assertNull($first->customer_id);
        $this->assertSame(0, Customer::count());

        // Not a distributor: no route on it.
        $this->expectException(ValidationException::class);
        $this->enquiry(['route_id' => DeliveryRoute::create(['shop_id' => $this->shop->id, 'name' => 'Beat 1'])->id]);
    }

    public function test_follow_ups_are_kept_line_by_line_and_due_ones_are_counted_on_the_menu(): void
    {
        $this->openShop('manufacturer');
        $today = $this->enquiry(['next_follow_up_on' => '2026-11-10']);
        $late = $this->enquiry(['name' => 'Late', 'next_follow_up_on' => '2026-11-08']);
        $this->enquiry(['name' => 'Later', 'next_follow_up_on' => '2026-11-12']);
        $this->enquiry(['name' => 'No date']);

        $this->assertEqualsCanonicalizing([$today->id, $late->id], Enquiry::query()->due()->pluck('id')->all());
        $this->get(route('dashboard'))->assertSee('data-enquiries-due="2"', false);

        Enquiries::followUp($late, 'Called, wants a sample first', '2026-11-15', $this->owner->id);
        Enquiries::followUp($late->fresh(), 'Sample sent', '2026-11-20', $this->owner->id);

        $this->assertSame('2026-11-20', $late->fresh()->next_follow_up_on->toDateString());
        $this->assertSame(['Sample sent', 'Called, wants a sample first'], $late->fresh()->followUps->pluck('note')->all());
        $this->assertSame(1, Enquiry::query()->due()->count());

        try {
            Enquiries::followUp($today, '  ', null, $this->owner->id);
            $this->fail('An empty follow-up was saved.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }

        Volt::test('enquiries.index')->set('show', 'due')->assertSee($today->reference())->assertDontSee($late->reference());
    }

    public function test_staff_are_told_about_their_own_and_unassigned_follow_ups_and_the_owner_about_all(): void
    {
        $this->openShop('school');
        $nadia = $this->staff(['customers']);
        $kamran = $this->staff(['customers']);

        $this->enquiry(['assigned_to' => $nadia->id, 'next_follow_up_on' => '2026-11-09']);
        $this->enquiry(['assigned_to' => $kamran->id, 'next_follow_up_on' => '2026-11-09']);
        $this->enquiry(['assigned_to' => null, 'next_follow_up_on' => '2026-11-10']);

        $this->assertSame(3, Enquiry::query()->dueFor($this->owner)->count());
        $this->assertSame(2, Enquiry::query()->dueFor($nadia)->count());

        $this->actingAs($nadia);
        $this->get(route('enquiries.index'))->assertOk()->assertSee('data-enquiries-due="2"', false);
        Volt::test('enquiries.index')->set('mine', true)->assertSee('ENQ-0001')->assertDontSee('ENQ-0002')->assertDontSee('ENQ-0003');

        // Without the customers screen, no Enquiries at all.
        $this->actingAs($this->staff(['students']));
        $this->get(route('enquiries.index'))->assertForbidden();
    }

    public function test_lost_needs_a_reason_can_be_reopened_and_only_a_won_one_cant_be_deleted(): void
    {
        $this->openShop('agency');
        $enquiry = $this->enquiry();

        try {
            Enquiries::lose($enquiry, ' ');
            $this->fail('Lost without a reason.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lostReason', $e->errors());
        }

        Enquiries::lose($enquiry, 'Went with a cheaper agency');
        $this->assertSame(EnquiryStatus::Lost, $enquiry->fresh()->status);
        $this->assertSame('Went with a cheaper agency', $enquiry->fresh()->lost_reason);
        $this->assertSame(0, Quotation::count() + Customer::count());

        // A lost one is closed: no follow-ups, no edits.
        try {
            Enquiries::followUp($enquiry, 'Called again', null, $this->owner->id);
            $this->fail('Followed up a lost enquiry.');
        } catch (ValidationException) {
        }

        Enquiries::reopen($enquiry);
        $this->assertSame(EnquiryStatus::Open, $enquiry->fresh()->status);
        $this->assertNull($enquiry->fresh()->lost_reason);

        Enquiries::followUp($enquiry, 'Called', null, $this->owner->id);
        Enquiries::delete($enquiry->fresh());
        $this->assertSame(0, Enquiry::count() + EnquiryFollowUp::count());
    }

    public function test_a_company_wins_an_enquiry_by_saving_the_quotation_made_from_it(): void
    {
        $this->openShop('manufacturer');
        $enquiry = $this->enquiry(['business_name' => 'Hamza Traders', 'interest' => '200 almirahs']);

        Volt::test('enquiries.index')->call('convert', $enquiry->id)->assertRedirect(route('quotations.index', ['enquiry' => $enquiry->id]));

        // The contact is a customer now; the enquiry stays open until the quotation is saved.
        $customer = Customer::sole();
        $this->assertSame(['Usman Tariq', 'Hamza Traders', '0300 1112233'], [$customer->name, $customer->business_name, $customer->phone]);
        $this->assertSame($customer->id, $enquiry->fresh()->customer_id);
        $this->assertSame(EnquiryStatus::Open, $enquiry->fresh()->status);

        Livewire::withQueryParams(['enquiry' => $enquiry->id])->test('quotations.index')
            ->assertSet('customerId', (string) $customer->id)
            ->assertSet('enquiryId', $enquiry->id)
            ->assertSet('note', 'ENQ-0001: 200 almirahs')
            ->assertSee('data-from-enquiry', false)
            ->set('lines.0.description', 'Steel almirah')
            ->set('lines.0.quantity', '200')
            ->set('lines.0.unit_price', '25000')
            ->call('save')
            ->assertHasNoErrors();

        $quotation = Quotation::sole();
        $enquiry->refresh();
        $this->assertSame(EnquiryStatus::Won, $enquiry->status);
        $this->assertSame(EnquiryOutcome::Quotation, $enquiry->outcome);
        $this->assertTrue($quotation->is($enquiry->outcomeDocument()));
        $this->assertSame($customer->id, $quotation->customer_id);

        // Making a quotation again from the same link is an ordinary quotation; the enquiry is closed.
        Livewire::withQueryParams(['enquiry' => $enquiry->id])->test('quotations.index')->assertSet('enquiryId', null);
        Volt::test('enquiries.index')->set('show', 'won')->assertSee($quotation->reference());
    }

    public function test_an_enquiry_from_an_existing_customer_s_phone_uses_that_customer(): void
    {
        $this->openShop('trading_company');
        $existing = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Usman', 'phone' => '+92 300 1112233']);
        $enquiry = $this->enquiry();

        $this->assertTrue($existing->is(Enquiries::customerFor($enquiry)));
        $this->assertTrue($existing->is(Enquiries::customerFor($enquiry->fresh())));
        $this->assertSame(1, Customer::count());
    }

    public function test_a_failed_document_leaves_the_enquiry_open_and_a_won_one_cant_be_won_twice(): void
    {
        $this->openShop('agency');
        $enquiry = $this->enquiry();
        $customer = Enquiries::customerFor($enquiry);

        try {
            Enquiries::convert($enquiry, EnquiryOutcome::Quotation, fn () => throw ValidationException::withMessages(['lines' => 'Add a line.']));
        } catch (ValidationException) {
        }

        $this->assertSame(EnquiryStatus::Open, $enquiry->fresh()->status);

        Enquiries::convert($enquiry, EnquiryOutcome::Quotation, fn () => Quotation::create(['shop_id' => $this->shop->id, 'number' => 1, 'customer_id' => $customer->id, 'quote_date' => '2026-11-10']));

        $this->expectException(ValidationException::class);
        Enquiries::convert($enquiry, EnquiryOutcome::Quotation, fn () => $this->fail('Made a second document.'));
    }

    public function test_a_school_wins_an_admission_enquiry_by_admitting_the_child(): void
    {
        $this->openShop('school');
        $classFive = SchoolClasses::create($this->shop->id, 'Class 5', ['A']);
        $section = $classFive->sections()->first();
        $enquiry = $this->enquiry(['name' => 'Imran Khan', 'phone' => '03001234567', 'interest' => 'Class 5 admission for Ali', 'source' => 'walk_in']);

        // No customer is made before the admission: the admission makes the family.
        Volt::test('enquiries.index')->call('convert', $enquiry->id)->assertRedirect(route('students.index', ['enquiry' => $enquiry->id]));
        $this->assertSame(0, Customer::count());

        Livewire::withQueryParams(['enquiry' => $enquiry->id])->test('students.index')
            ->assertSet('enquiryId', $enquiry->id)
            ->assertSet('familyMode', 'new')
            ->assertSet('familyName', 'Imran Khan')
            ->assertSet('familyPhone', '03001234567')
            ->set('name', 'Ali')
            ->set('classSectionId', (string) $section->id)
            ->call('save')
            ->assertHasNoErrors();

        $student = Student::sole();
        $enquiry->refresh();
        $this->assertSame(EnquiryStatus::Won, $enquiry->status);
        $this->assertSame(EnquiryOutcome::Student, $enquiry->outcome);
        $this->assertTrue($student->is($enquiry->outcomeDocument()));
        $this->assertSame($student->customer_id, $enquiry->customer_id);
        $this->assertSame('Imran Khan', $student->family->name);

        // A brother's enquiry from the same parent joins the same family.
        $brother = $this->enquiry(['name' => 'Imran Khan', 'phone' => '0300-1234567']);
        Livewire::withQueryParams(['enquiry' => $brother->id])->test('students.index')
            ->set('name', 'Bilal')->set('classSectionId', (string) $section->id)->call('save')->assertHasNoErrors();
        $this->assertSame(1, Customer::count());
        $this->assertSame(EnquiryStatus::Won, $brother->fresh()->status);
    }

    public function test_a_distributor_puts_a_won_shop_last_on_its_route_and_the_booker_follows_up(): void
    {
        $this->openShop('distributor');
        $booker = $this->staff(['customers', 'sales']);
        $beat = DeliveryRoute::create(['shop_id' => $this->shop->id, 'name' => 'Model Town', 'booker_id' => $booker->id]);
        Customer::create(['shop_id' => $this->shop->id, 'name' => 'First shop', 'route_id' => $beat->id, 'route_sequence' => 4]);

        $enquiry = $this->enquiry(['name' => 'Rafiq', 'business_name' => 'Rafiq General Store', 'source' => 'visit', 'route_id' => $beat->id]);
        $this->assertSame($booker->id, $enquiry->assigned_to);

        Volt::test('enquiries.index')->call('convert', $enquiry->id)->assertSet('routingId', $enquiry->id)->assertSet('convertRouteId', (string) $beat->id)
            ->set('convertRouteId', '')->call('addToRoute')->assertHasErrors('convertRouteId')
            ->set('convertRouteId', (string) $beat->id)->call('addToRoute')->assertHasNoErrors();

        $customer = Customer::where('name', 'Rafiq')->sole();
        $this->assertSame([$beat->id, 5, 'Rafiq General Store'], [$customer->route_id, $customer->route_sequence, $customer->business_name]);
        $enquiry->refresh();
        $this->assertSame([EnquiryStatus::Won, EnquiryOutcome::RouteCustomer, $customer->id, $customer->id], [$enquiry->status, $enquiry->outcome, $enquiry->outcome_id, $enquiry->customer_id]);
    }

    public function test_a_gym_that_switched_enquiries_on_wins_one_with_the_membership_sold_on_the_bill(): void
    {
        $this->openShop('gym', ['enquiries_enabled' => true]);
        $plan = MembershipPlan::create(['shop_id' => $this->shop->id, 'name' => 'Monthly', 'kind' => MembershipKind::Time, 'price' => 5000, 'duration_value' => 1, 'duration_unit' => 'months']);
        $enquiry = $this->enquiry(['name' => 'Sana', 'interest' => '3-month membership']);
        $other = $this->enquiry(['name' => 'Someone else', 'phone' => '03219998877']);

        Volt::test('enquiries.index')->call('convert', $enquiry->id)->assertRedirect(route('sales.index', ['enquiry' => $enquiry->id]));
        $customer = Customer::sole();
        Livewire::withQueryParams(['enquiry' => $enquiry->id])->test('sales.create')->assertSet('customerId', (string) $customer->id);

        CreateSale::handle(lines: [], invoiceDiscount: 0, customerId: $customer->id, userId: $this->owner->id, saleDate: '2026-11-10', amountPaid: 5000, paymentMethod: 'cash',
            services: [['kind' => 'membership', 'membership_plan_id' => $plan->id]]);

        $enquiry->refresh();
        $this->assertSame([EnquiryStatus::Won, EnquiryOutcome::Membership], [$enquiry->status, $enquiry->outcome]);
        $this->assertTrue(Membership::sole()->is($enquiry->outcomeDocument()));
        $this->assertSame(EnquiryStatus::Open, $other->fresh()->status);
    }

    public function test_converting_needs_the_screen_its_document_is_made_on(): void
    {
        $this->openShop('manufacturer');
        $enquiry = $this->enquiry();
        $this->actingAs($this->staff(['customers']));

        Volt::test('enquiries.index')->assertDontSee('data-convert=', false)->call('convert', $enquiry->id)->assertForbidden();
        $this->assertSame(0, Customer::count());
    }

    public function test_another_shop_never_sees_or_wins_these_enquiries(): void
    {
        $this->openShop('agency');
        $enquiry = $this->enquiry();

        $other = Shop::create(['name' => 'Other agency', 'business_category' => 'agency']);
        $this->actingAs(User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]));

        $this->get(route('enquiries.index'))->assertOk()->assertDontSee('ENQ-0001');
        $this->assertNull(Enquiries::openFor($other, $enquiry->id));
        Livewire::withQueryParams(['enquiry' => $enquiry->id])->test('quotations.index')->assertSet('enquiryId', null);
    }

    public function test_the_screen_records_edits_follows_up_and_loses_an_enquiry(): void
    {
        $this->openShop('college');

        Volt::test('enquiries.index')->call('openForm')
            ->assertSet('assignedTo', (string) $this->owner->id)
            ->assertSet('nextFollowUpOn', '2026-11-12')
            ->set('name', 'Farah')->set('phone', '03335556677')->set('interest', 'BBA evening')->set('source', 'website')
            ->call('save')->assertHasNoErrors();

        $enquiry = Enquiry::sole();
        $this->assertSame(['Farah', 'BBA evening', 'website'], [$enquiry->name, $enquiry->interest, $enquiry->source->value]);

        Volt::test('enquiries.index')->call('openForm', $enquiry->id)->set('phone', '')->call('save')->assertHasErrors('phone')
            ->set('phone', '03335556677')->set('nextFollowUpOn', '')->call('save')->assertHasNoErrors();
        $this->assertNull($enquiry->fresh()->next_follow_up_on);

        Volt::test('enquiries.index')->call('openFollowUp', $enquiry->id)->set('followUpNote', 'Visited the campus')->call('saveFollowUp')->assertHasNoErrors()
            ->call('openFollowUp', $enquiry->id)->assertSee('Visited the campus')
            ->call('openLost', $enquiry->id)->call('markLost')->assertHasErrors('lostReason')
            ->set('lostReason', 'Chose another college')->call('markLost')->assertHasNoErrors();

        $this->assertSame(EnquiryStatus::Lost, $enquiry->fresh()->status);
        $this->assertSame('2026-11-13', EnquiryFollowUp::sole()->next_follow_up_on->toDateString());
    }
}
