<?php

namespace Tests\Feature;

use App\Actions\CateringCrew;
use App\Actions\CateringEvents;
use App\Enums\CateringEquipmentSource;
use App\Models\CateringEvent;
use App\Models\CateringEventEquipment;
use App\Services\CateringBeoPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/** A catering event's staff, equipment and timings (App\Actions\CateringCrew) and its event sheet (BEO). */
class CateringCrewTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected CateringEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant('catering');
        $this->event = CateringEvents::save($this->shop, [
            'new_name' => 'Imran', 'new_phone' => '03001234567', 'title' => 'Walima', 'event_date' => '2026-11-20', 'guests_expected' => 100,
        ], $this->owner->id);
    }

    public function test_staff_equipment_and_timings_are_kept_and_returned_marks_survive_a_save(): void
    {
        CateringCrew::saveStaff($this->event, [
            ['employee_id' => (string) $this->bilal->id, 'arrive_at' => '17:00', 'cost' => '1500'],
            ['name' => 'Hired waiter', 'role' => 'Waiter', 'arrive_at' => '16:30', 'cost' => '2000'],
            ['name' => '', 'employee_id' => ''],
        ]);
        $staff = $this->event->fresh()->staff;
        $this->assertSame(['Hired waiter', 'Bilal'], $staff->pluck('name')->all(), 'In order of arrival.');
        $this->assertSame('Waiter', $staff[1]->role, 'A staff member brings their designation.');

        CateringCrew::saveEquipment($this->event, [
            ['item' => 'Chafing dish', 'quantity' => '12', 'source' => 'own'],
            ['item' => 'Chairs', 'quantity' => '100', 'source' => 'rented', 'supplier' => 'Ali Tent Service', 'cost' => '5000'],
        ]);
        $chairs = CateringEventEquipment::where('item', 'Chairs')->sole();
        $this->assertSame([CateringEquipmentSource::Rented, 'Ali Tent Service'], [$chairs->source, $chairs->supplier]);

        CateringCrew::markReturned($chairs, true);
        CateringCrew::saveEquipment($this->event, [
            ['id' => (string) $chairs->id, 'item' => 'Chairs', 'quantity' => '120', 'source' => 'rented', 'supplier' => 'Ali Tent Service', 'cost' => '6000'],
        ]);
        $this->assertNotNull(CateringEventEquipment::sole()->returned_at);

        CateringCrew::saveSchedule($this->event, [['time' => '19:00', 'what' => 'Serve'], ['time' => '15:00', 'what' => 'Load the van']]);
        $this->assertSame(['15:00', '19:00'], array_column($this->event->fresh()->schedule, 'time'));

        $this->assertSame(['staff' => 3500.0, 'equipment' => 6000.0, 'rented' => 6000.0], CateringCrew::costs($this->event->fresh()));
    }

    public function test_bad_rows_and_a_cancelled_event_are_refused(): void
    {
        foreach ([
            'staff.0.arrive_at' => fn () => CateringCrew::saveStaff($this->event, [['name' => 'A', 'arrive_at' => '7pm']]),
            'equipment.0.quantity' => fn () => CateringCrew::saveEquipment($this->event, [['item' => 'Chairs', 'quantity' => '0']]),
            'schedule.0.time' => fn () => CateringCrew::saveSchedule($this->event, [['what' => 'Serve']]),
        ] as $key => $call) {
            try {
                $call();
                $this->fail("{$key} should be refused.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        CateringEvents::cancel($this->event, 'Postponed');
        $this->expectException(ValidationException::class);
        CateringCrew::saveStaff($this->event->fresh(), [['name' => 'A']]);
    }

    public function test_the_event_page_edits_the_crew_and_prints_the_sheet(): void
    {
        $this->get(route('catering.show', $this->event))->assertOk()->assertSee('Event sheet')->assertSee('No one assigned yet.');

        Livewire::test('catering.crew', ['event' => $this->event])
            ->call('editStaff')->set('staff.0.name', 'Kashif')->set('staff.0.arrive_at', '16:00')->call('saveStaff')->assertHasNoErrors()
            ->call('editEquipment')->set('equipment.0.item', 'Generator')->call('saveEquipment')->assertHasNoErrors()
            ->call('editSchedule')->set('schedule.0.time', '18:00')->set('schedule.0.what', 'Guests arrive')->call('saveSchedule')->assertHasNoErrors()
            ->assertSee('Kashif')->assertSee('1 × Generator')->assertSee('Guests arrive');

        $piece = CateringEventEquipment::sole();
        Livewire::test('catering.crew', ['event' => $this->event])->call('toggleReturned', $piece->id);
        $this->assertNotNull($piece->fresh()->returned_at);

        $this->get(route('catering.beo', $this->event))->assertOk()->assertDownload('event-sheet-'.$this->event->reference().'.pdf');
        $html = view('pdf.catering-beo', [
            'event' => $this->event->fresh(['staff', 'equipment', 'options.items', 'customer']), 'shop' => $this->shop, 'options' => collect(), 'prep' => [],
        ])->render();
        $this->assertStringContainsString('Kashif', $html);
        $this->assertStringContainsString('Guests arrive', $html);
        $this->assertNotEmpty(app(CateringBeoPdfService::class)->render($this->event->fresh()));
    }
}
