<?php

namespace Tests\Feature;

use App\Actions\CodDeposits;
use App\Actions\CodRemittances;
use App\Actions\CourierSettings;
use App\Actions\Franchises;
use App\Actions\ShipperPayouts;
use App\Enums\ConsignmentStatus;
use App\Enums\CourierKey;
use App\Models\CodDeposit;
use App\Models\Consignment;
use App\Models\Expense;
use App\Support\CourierNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** The branch a network's partner couriers pay their COD to: head office, or the one chosen in Courier Setup (owner, 2026-12-21). */
class CourierPartnerBranchTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    private const CASH = ['cash', null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNetwork();
    }

    private function deliveredByPostEx(): Consignment
    {
        $parcel = $this->book();
        Consignment::withoutGlobalScopes()->whereKey($parcel->id)->update(['status' => ConsignmentStatus::Delivered->value, 'forwarded_to' => CourierKey::PostEx->value, 'delivered_at' => now(), 'charged_amount' => 215]);

        return $parcel->fresh();
    }

    private function paid(Consignment $parcel): CodDeposit
    {
        return CodDeposits::fromPartner($this->shop->id, CourierKey::PostEx, [$parcel->id], ['counted' => 2800], self::CASH, null);
    }

    private function refused(string $field, \Closure $action): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());

            return $e->errors()[$field][0];
        }

        $this->fail('Expected an error on '.$field.'.');
    }

    public function test_it_goes_to_head_office_until_another_branch_is_chosen(): void
    {
        // Whatever branch the owner is looking at.
        $this->workingAt($this->karachi);
        $deposit = $this->paid($this->deliveredByPostEx());
        $this->assertSame([$this->lahore->id, true], [$deposit->branch_id, (bool) $deposit->at_head_office]);

        $this->workingAt(null);
        Volt::test('courier-setup.index')->assertSee('data-partner-branch', false)->set('partnerCodBranch', (string) $this->multan->id)->call('savePartnerCodBranch')->assertHasNoErrors();
        $parcel = $this->deliveredByPostEx();
        $deposit = $this->paid($parcel);
        $this->assertSame([$this->multan->id, false], [$deposit->branch_id, (bool) $deposit->at_head_office]);
        $this->assertSame($this->multan->id, Expense::latest('id')->first()->branch_id, 'What they kept is that branch\'s too, so its drawer moves by what came in.');

        // The shipper is paid from it once head office has it, like any branch's cash.
        $ready = fn () => ShipperPayouts::waiting($this->shipper)->pluck('id')->contains($parcel->id);
        $this->assertFalse($ready());
        $sent = CodRemittances::send($this->shop->id, $this->multan->id, [$deposit->id], [], null);
        CodRemittances::receive($sent, ['counted' => 2800], self::CASH, null);
        $this->assertTrue($ready());

        Volt::test('courier-setup.index')->assertSet('partnerCodBranch', (string) $this->multan->id)->set('partnerCodBranch', '')->call('savePartnerCodBranch')->assertHasNoErrors();
        $this->assertSame($this->lahore->id, CourierNetwork::partnerCodBranchId($this->shop->id));
    }

    public function test_the_chosen_branch_records_it_and_no_other_branch_can(): void
    {
        CourierSettings::savePartnerCodBranch($this->shop, $this->multan->id);
        $parcel = $this->deliveredByPostEx();

        $this->actingAs($this->branchStaff($this->karachi));
        Volt::test('cod.index')->assertDontSee('data-cod-partners', false)->call('openPartner', 'postex')->assertForbidden();
        $this->assertStringContainsString('Multan', $this->refused('parcels', fn () => $this->paid($parcel)));

        $this->actingAs($this->branchStaff($this->multan));
        Volt::test('cod.index')->assertSee('data-cod-partners', false)->assertDontSee("show('shippers')", false)->call('openPartner', 'postex')->set('counted', '2800')->call('takePartner')->assertHasNoErrors();
        $this->assertSame($this->multan->id, CodDeposit::sole()->branch_id);
    }

    public function test_only_head_office_chooses_it_and_never_a_franchise(): void
    {
        Franchises::save($this->karachi, ['owner_name' => 'Sana', 'booking_percent' => 10]);
        $this->refused('partner_cod_branch_id', fn () => CourierSettings::savePartnerCodBranch($this->shop, $this->karachi->id));
        CourierSettings::savePartnerCodBranch($this->shop, $this->multan->id);
        $this->refused('branch_id', fn () => Franchises::save($this->multan, ['owner_name' => 'Bilal', 'booking_percent' => 10]));

        // Archived since: back to head office.
        $this->multan->update(['archived_at' => now()]);
        $this->assertSame($this->lahore->id, CourierNetwork::partnerCodBranchId($this->shop->id));

        $this->actingAs($this->branchStaff($this->lahore, ['parcel-setup']));
        Volt::test('courier-setup.index')->assertDontSee('data-partner-branch', false)->call('savePartnerCodBranch')->assertForbidden();
        $this->refused('partner_cod_branch_id', fn () => CourierSettings::savePartnerCodBranch($this->shop, null));
    }
}
