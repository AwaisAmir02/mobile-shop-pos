<?php

namespace Tests\Feature;

use App\Enums\ScaleBarcodeKind;
use App\Support\ScaleBarcode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\MeasuredFixtures;
use Tests\TestCase;

/**
 * A weighing scale's labels at the register: prefix, item code (the
 * product's barcode), weight in grams or price in rupees, check digit. Read
 * only when no product's barcode matches exactly, and only for weighed items.
 */
class ScaleBarcodeTest extends TestCase
{
    use MeasuredFixtures, RefreshDatabase;

    /** The full 13 digits, check digit worked out. */
    protected static function label(string $twelve): string
    {
        $sum = 0;

        for ($i = 0; $i < 12; $i++) {
            $sum += (int) $twelve[$i] * ($i % 2 === 0 ? 1 : 3);
        }

        return $twelve.((10 - $sum % 10) % 10);
    }

    public function test_a_weight_label_adds_the_item_with_its_weight(): void
    {
        $shop = $this->shop(['barcode_enabled' => true, 'scale_barcode_prefix' => 21]);
        $daal = $this->product($shop, ['name' => 'Daal Chana', 'barcode' => '42']);
        $this->batch($daal, 10);

        $this->assertSame('2100042012509', self::label('210004201250'));

        Livewire::test('sales.create')
            ->call('scanBarcode', '2100042012509')
            ->assertSet("cart.{$daal->id}.quantity", 1.25)
            ->call('scanBarcode', self::label('210004200500'))
            ->assertSet("cart.{$daal->id}.quantity", 1.75);
    }

    public function test_a_price_label_works_out_the_weight_from_the_rate(): void
    {
        $shop = $this->shop(['barcode_enabled' => true, 'scale_barcode_prefix' => 22, 'scale_barcode_kind' => ScaleBarcodeKind::Price]);
        $rice = $this->product($shop, ['barcode' => '00007', 'price' => 400]);
        $this->batch($rice, 10);

        Livewire::test('sales.create')
            ->call('scanBarcode', self::label('220000700600'))
            ->assertSet("cart.{$rice->id}.quantity", 1.5);
    }

    public function test_it_is_read_only_when_nothing_matches_and_never_for_pieces_or_a_bad_check_digit(): void
    {
        $shop = $this->shop(['barcode_enabled' => true, 'scale_barcode_prefix' => 21]);
        $cable = $this->piece($shop, ['barcode' => '42']);
        $this->batch($cable, 5);

        $this->assertNull(ScaleBarcode::read($shop, self::label('210004201250')), 'a piece is never weighed');
        $this->assertNull(ScaleBarcode::read($shop, '2100042012500'), 'wrong check digit');
        $this->assertNull(ScaleBarcode::read($shop, self::label('230004201250')), 'another prefix');

        // A product whose own barcode is the whole label is that product, not a scale reading.
        $boxed = $this->product($shop, ['name' => 'Boxed Tea', 'barcode' => self::label('210004201250')]);
        $this->batch($boxed, 5);
        Livewire::test('sales.create')->call('scanBarcode', self::label('210004201250'))->assertSet('quantityPromptId', $boxed->id);
    }

    public function test_off_without_a_prefix_or_without_barcodes(): void
    {
        $shop = $this->shop(['barcode_enabled' => true]);
        $daal = $this->product($shop, ['barcode' => '42']);

        $this->assertNull(ScaleBarcode::read($shop, self::label('210004201250')));

        $shop->update(['barcode_enabled' => false, 'scale_barcode_prefix' => 21]);
        $this->assertFalse($shop->fresh()->canReadScaleLabels());
        $this->get(route('settings.index', ['tab' => 'scale']))->assertOk()->assertDontSee('data-scale-settings', false);
        $this->assertNotNull($daal);
    }

    public function test_the_owner_sets_it_in_settings(): void
    {
        $shop = $this->shop(['barcode_enabled' => true]);

        $this->get(route('settings.index', ['tab' => 'scale']))->assertOk()->assertSee('data-scale-settings', false);

        Livewire::test('settings.scale-barcodes')->set('prefix', '19')->call('save')->assertHasErrors('prefix');
        Livewire::test('settings.scale-barcodes')->set('prefix', '24')->set('kind', 'price')->call('save')->assertHasNoErrors();

        $this->assertSame(24, $shop->fresh()->scale_barcode_prefix);
        $this->assertSame(ScaleBarcodeKind::Price, $shop->fresh()->scale_barcode_kind);
    }
}
