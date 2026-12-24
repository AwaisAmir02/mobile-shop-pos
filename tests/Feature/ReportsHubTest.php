<?php

namespace Tests\Feature;

use App\Enums\BusinessCategory;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StoreCreditEntry;
use App\Models\User;
use App\Support\ReportCards;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Reports hub shows each kind of business exactly the reports that mean
 * something for it (App\Support\ReportCards): nothing it tracks is missing,
 * nothing from another trade clutters it, and every card opens.
 */
class ReportsHubTest extends TestCase
{
    use RefreshDatabase;

    /** Every shop's owner sees these. */
    private const EVERYONE = ['reports.screens', 'reports.sales', 'sales.history', 'party-ledger.index', 'udhaar.index', 'cash-balances.index', 'expenses.index'];

    /** A shop that keeps stock adds these. */
    private const STOCK = ['profit.index', 'reports.sales-returns', 'reports.promotions', 'reports.stock', 'reports.stock-movements', 'reports.purchases', 'stock-ins.history', 'stock-ins.write-offs', 'store-credit.index'];

    private const DEVICES = ['sales.installments', 'sales.warranty', 'buybacks.index'];

    private const SERVICE_STAFF = ['reports.client-visits', 'staff-earnings.index', 'staff-attendance.index'];

    private const SCHOOL = ['fee-vouchers.index', 'fee-vouchers.index?tab=defaulters', 'student-attendance.index', 'exams.index', 'staff-attendance.index'];

    /** @return array<string, array{0: ?string, 1: list<string>}> category => what it adds to EVERYONE */
    public static function businessTypes(): array
    {
        $stock = self::STOCK;
        $retail = [...$stock, 'purchase-returns.index'];
        // Promotions run on the sales register and the shop's own price list: not for a kitchen with the register off, nor a factory or importer (TypeProfile).
        $noPromotions = fn (array $cards) => array_values(array_diff($cards, ['reports.promotions']));

        return [
            'shop from before categories (mobile)' => [null, [...$retail, ...self::DEVICES]],
            'mobile & electronics' => ['mobile_electronics', [...$retail, ...self::DEVICES]],
            'kiryana' => ['kiryana', $retail],
            'pharmacy' => ['pharmacy', [...$retail, 'prescriptions.index']],
            'clothing & shoes' => ['clothing', $retail],
            'other shop' => ['other', $retail],
            'wholesaler' => ['wholesaler', [...$retail, 'cheques.index', 'dues-aging.index']],
            'trader' => ['trader', [...$retail, 'cheques.index', 'dues-aging.index']],
            'distributor' => ['distributor', [...$retail, 'cheques.index', 'dues-aging.index', 'sales-performance.index', 'schemes.index']],
            'social seller' => ['social_seller', [...$stock, 'courier-settlements.index']],
            'daraz seller' => ['daraz_seller', [...$stock, 'courier-settlements.index']],
            'online brand' => ['online_brand', [...$stock, 'courier-settlements.index']],
            'repair workshop' => ['repair_workshop', [...$stock, 'reports.job-cards', ...self::SERVICE_STAFF]],
            'local courier' => ['local_courier', ['reports.courier', 'cod.index', 'shipper-invoices.index', 'dues-aging.index']],
            'courier network' => ['courier_network', ['reports.courier', 'reports.courier-network', 'cod.index', 'shipper-invoices.index', 'dues-aging.index']],
            'salon' => ['salon', ['reports.appointments', 'memberships.index', ...self::SERVICE_STAFF]],
            'spa' => ['spa', ['reports.appointments', 'memberships.index', ...self::SERVICE_STAFF]],
            'gym' => ['gym', ['reports.appointments', 'memberships.index', ...self::SERVICE_STAFF]],
            'personal training' => ['personal_training', ['reports.appointments', 'memberships.index', ...self::SERVICE_STAFF]],
            'school' => ['school', self::SCHOOL],
            'college' => ['college', self::SCHOOL],
            'academy / tuition' => ['academy', [...self::SCHOOL, 'batches.index']],
            'restaurant' => ['restaurant', [...$noPromotions($stock), 'food-reports.index', 'staff-attendance.index']],
            'home kitchen' => ['home_kitchen', [...$noPromotions($stock), 'food-reports.index', 'staff-attendance.index']],
            'bakery' => ['bakery', [...$stock, 'food-reports.index', 'staff-attendance.index', 'reports.production']],
            'catering' => ['catering', [...$noPromotions($stock), 'food-reports.index', 'staff-attendance.index', 'reports.catering']],
            // Companies bill businesses on credit, so they age their dues too.
            'manufacturer' => ['manufacturer', [...$noPromotions($retail), 'cheques.index', 'dues-aging.index', 'staff-attendance.index', 'reports.production', 'reports.manufacturing']],
            'importer / trading house' => ['trading_company', [...$noPromotions($retail), 'cheques.index', 'dues-aging.index', 'staff-attendance.index']],
            'agency' => ['agency', ['dues-aging.index', 'staff-attendance.index', 'reports.client-visits', 'reports.project-profit', 'reports.staff-utilisation']],
            // Clinics and hospitals: their own report, doctors' shares and attendance, and the dispensary's register of controlled medicines.
            'clinic' => ['clinic', ['health-report.index', 'staff-earnings.index', 'staff-attendance.index', 'prescriptions.index']],
            'hospital' => ['hospital', ['health-report.index', 'staff-earnings.index', 'staff-attendance.index', 'prescriptions.index']],
        ];
    }

    private function owner(?string $category, array $attributes = []): User
    {
        $shop = Shop::create(['name' => 'Shop '.($category ?? 'legacy'), 'business_category' => $category] + $attributes);
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);

        // A clinic's owner opens clinical records, so signs in with the second step too.
        $this->withSession([TwoFactor::SESSION_KEY => $owner->id]);

        return $owner;
    }

    /** @return list<string> the cards on the page, as ReportCards::keys() names them */
    private function cards(User $user): array
    {
        $html = $this->actingAs($user)->get(route('reports.index'))->assertOk()->getContent();
        preg_match_all('/data-report-card="([^"]+)"/', $html, $matches);

        return array_map('html_entity_decode', $matches[1]);
    }

    #[DataProvider('businessTypes')]
    public function test_each_business_type_sees_exactly_its_reports_and_each_one_opens(?string $category, array $adds): void
    {
        $owner = $this->owner($category);
        $cards = $this->cards($owner);

        // LEDGER_FORCE_ON starts the ledger on every shop (tests/TestCase.php), and a shop with the ledger on has its reports.
        $ledger = env('LEDGER_FORCE_ON') ? ['ledger.profit-and-loss', 'ledger.balance-sheet', 'ledger.trial-balance', 'ledger.cash-book'] : [];

        $this->assertEqualsCanonicalizing([...self::EVERYONE, ...$adds, ...$ledger], $cards);
        $this->assertSame(ReportCards::keys($owner), $cards);

        foreach ($cards as $card) {
            $this->assertSame(200, $this->actingAs($owner)->get($this->path($card))->getStatusCode(), $card);
        }
    }

    private function path(string $card): string
    {
        [$route, $query] = array_pad(explode('?', $card, 2), 2, null);

        return route($route).($query ? '?'.$query : '');
    }

    public function test_every_business_type_is_covered(): void
    {
        $covered = array_filter(array_column(self::businessTypes(), 0));

        foreach (BusinessCategory::cases() as $category) {
            if ($category === BusinessCategory::OnlineSeller) {
                continue; // retired: signup no longer offers it
            }
            $this->assertContains($category->value, $covered, $category->value);
        }
    }

    public function test_a_service_business_that_receives_stock_gets_the_stock_reports(): void
    {
        $owner = $this->owner('salon');
        $this->assertNotContains('reports.stock', $this->cards($owner));

        $product = Product::create(['shop_id' => $owner->shop_id, 'type' => 'accessory', 'name' => 'Shampoo', 'price' => 1200, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        StockIn::create(['shop_id' => $owner->shop_id, 'product_id' => $product->id, 'product_name' => 'Shampoo', 'quantity' => 5, 'quantity_remaining' => 5, 'stock_date' => '2026-11-01', 'payment_status' => 'paid', 'amount_paid' => 0]);

        $cards = $this->cards($owner->fresh());
        $this->assertContains('reports.stock', $cards);
        $this->assertContains('reports.purchases', $cards);
        $this->assertContains('profit.index', $cards);
    }

    public function test_store_credit_stays_for_a_shop_without_stock_that_has_given_some(): void
    {
        $owner = $this->owner('gym');
        $this->assertNotContains('store-credit.index', $this->cards($owner));

        $customer = Customer::create(['shop_id' => $owner->shop_id, 'name' => 'Hina', 'phone' => '03001234567']);
        StoreCreditEntry::create(['shop_id' => $owner->shop_id, 'customer_id' => $customer->id, 'type' => StoreCreditEntry::ISSUE, 'amount' => 500, 'remaining' => 500, 'entry_date' => '2026-11-01']);

        $this->assertContains('store-credit.index', $this->cards($owner->fresh()));
    }

    public function test_switches_and_permissions_still_decide_as_before(): void
    {
        // Expiry, purchasing and payroll follow their switches; ledger cards need the ledger on.
        $owner = $this->owner('pharmacy', ['expiry_tracking_enabled' => true, 'purchase_orders_enabled' => true, 'payroll_enabled' => true]);
        $cards = $this->cards($owner);
        foreach (['stock-ins.expiry', 'purchase-orders.receipts', 'purchase-orders.invoices', 'payroll.history'] as $card) {
            $this->assertContains($card, $cards);
        }

        // A role sees only what it may open: stock reports need their screens.
        $role = Role::create(['shop_id' => $owner->shop_id, 'name' => 'Counter', 'permissions' => ['reports', 'sales']]);
        $staff = User::factory()->staff()->create(['shop_id' => $owner->shop_id, 'role_id' => $role->id]);
        $this->assertEqualsCanonicalizing(['reports.screens', 'reports.sales', 'sales.history', 'prescriptions.index'], $this->cards($staff));
    }
}
