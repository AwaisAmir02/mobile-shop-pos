<?php

namespace Tests\Feature;

use App\Models\MainCategory;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** The Products screen and the product importer in a shop that has no Mobile Phone or Accessory category. */
class ProductsWithoutDeviceCategoriesTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::create(['name' => 'Kapra', 'business_category' => 'clothing', 'import_enabled' => true]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]));
        MainCategory::ensureDefaultsExist($this->shop->id);
    }

    /** @param list<list<string>> $rows */
    private function sheet(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray(['Name', 'Main Category', 'Sub-Category', 'Brand', 'Model', 'IMEI/Serial', 'Selling Price', 'Cost Price', 'Stock Qty'], null, 'A1');
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A2');
        $path = sys_get_temp_dir().'/'.uniqid('no_devices_', true).'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    public function test_the_product_form_opens_on_the_shops_own_category_and_saves(): void
    {
        Livewire::test('products.index')->assertSet('type', 'men')
            ->call('openCreate')->assertSet('type', 'men')->assertDontSee('IMEI')
            ->set('name', 'Kurta')->set('price', '2500')->call('save')->assertHasNoErrors();

        $this->assertSame('men', Product::where('name', 'Kurta')->sole()->type);
        $this->assertSame(['Men', 'Women', 'Kids'], MainCategory::orderBy('id')->pluck('name')->all());
    }

    public function test_a_shop_whose_categories_were_all_removed_still_opens_the_screen(): void
    {
        MainCategory::query()->delete();

        Livewire::test('products.index')->assertOk()->call('openCreate')->assertOk();
    }

    public function test_an_imported_mobile_phone_row_is_an_ordinary_category_here(): void
    {
        $path = $this->sheet([
            ['Old Handset', 'Mobile Phone', '', 'Samsung', 'A15', '351756051523993', '4000', '3000', '1'],
            ['Cap', 'Accessory', '', '', '', '', '500', '300', '4'],
            ['Shawl', 'Women', '', '', '', '', '1800', '900', '3'],
        ]);

        $preview = app(ProductImportService::class)->preview($path, $this->shop->id);
        $this->assertTrue($preview['valid'], implode(' ', $preview['rowErrors']));
        $this->assertContains('Brand, Model and IMEI/Serial were ignored because this shop has no Mobile Phone category.', $preview['notices']);

        app(ProductImportService::class)->commit($path, $this->shop->id);

        $this->assertSame(3, Product::count());
        // Never the built-in slugs, which would make the form ask for a brand or a sub-category.
        $this->assertSame(0, MainCategory::whereIn('slug', ['mobile', 'accessory'])->count());
        $this->assertArrayNotHasKey('imei', Product::where('name', 'Old Handset')->sole()->details ?? []);
    }

    public function test_the_template_leaves_out_the_phone_columns(): void
    {
        $read = function (bool $withDevices, string $category) {
            ob_start();
            app(ProductImportService::class)->templateResponse(withDevices: $withDevices, exampleCategory: $category)->sendContent();
            $path = sys_get_temp_dir().'/'.uniqid('template_', true).'.xlsx';
            file_put_contents($path, ob_get_clean());

            return IOFactory::load($path);
        };

        $book = $read(false, 'Men');
        $this->assertSame(['Name', 'Main Category', 'Sub-Category', 'Selling Price', 'Cost Price', 'Stock Qty', 'Barcode'], $book->getSheetByName('Products')->rangeToArray('A1:G1')[0]);
        $this->assertSame('Men', $book->getSheetByName('Example')->getCell('B2')->getValue());
        $this->assertStringNotContainsString('Mobile Phone', json_encode($book->getSheetByName('Example')->toArray()));

        $this->assertContains('IMEI/Serial', $read(true, 'Mobile Phone')->getSheetByName('Products')->rangeToArray('A1:J1')[0]);
    }

    public function test_the_import_window_does_not_mention_phones(): void
    {
        Livewire::test('products.import')->assertDontSee('Mobile Phone')->assertDontSee('IMEI');
    }
}
