<?php

namespace Tests\Feature;

use App\Actions\JobCards;
use App\Actions\JobChecklists;
use App\Enums\CheckResult;
use App\Enums\JobCardStatus;
use App\Models\ChecklistTemplate;
use App\Models\JobCard;
use App\Models\JobCardPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\TestCase;

/** Job card photos (before, after, damage) and the inspection checklist. */
class JobCardPhotosAndChecklistTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures;

    protected JobCard $job;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('deliverables.disk'));
        $this->openServiceShop('repair_workshop');
        $this->job = JobCards::open(['customer_id' => $this->client->id], [['kind' => 'ac', 'label' => 'Haier 1.5 ton']], $this->shop->id, $this->owner->id);
    }

    public function test_photos_are_kept_privately_and_served_to_the_shop_only(): void
    {
        Volt::test('job-cards.photos', ['jobCardId' => $this->job->id])
            ->set('stage', 'damage')->set('caption', 'Cracked panel')
            ->set('photo', UploadedFile::fake()->image('panel.jpg', 400, 300))
            ->call('save')->assertHasNoErrors()->assertSee('Cracked panel');

        $photo = JobCardPhoto::firstOrFail();
        $this->assertStringStartsWith($this->shop->id.'/job-cards/'.$this->job->id.'/', $photo->path);
        Storage::disk(config('deliverables.disk'))->assertExists($photo->path);
        $this->get($photo->url())->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->openServiceShop('repair_workshop');
        $this->get(route('job-cards.photo', $photo->id))->assertNotFound();
    }

    public function test_only_images_are_accepted_and_removing_deletes_the_file(): void
    {
        $panel = Volt::test('job-cards.photos', ['jobCardId' => $this->job->id]);
        $panel->set('photo', UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf'))->call('save')->assertHasErrors('photo');

        $panel->set('photo', UploadedFile::fake()->image('a.png'))->call('save')->assertHasNoErrors();
        $photo = JobCardPhoto::firstOrFail();
        $panel->call('remove', $photo->id);

        $this->assertSame(0, JobCardPhoto::count());
        Storage::disk(config('deliverables.disk'))->assertMissing($photo->path);
    }

    public function test_a_checklist_starts_from_a_list_and_skips_items_already_on_it(): void
    {
        $this->assertSame(8, JobChecklists::apply($this->job, JobChecklists::STARTERS['AC service']));
        $this->assertSame(1, JobChecklists::apply($this->job, ['Gas pressure checked', 'Wall bracket tight']));
        $this->assertSame(9, $this->job->checks()->count());
    }

    public function test_items_are_marked_saved_as_a_list_and_printed(): void
    {
        $panel = Volt::test('job-cards.checklist', ['jobCardId' => $this->job->id])
            ->set('template', 'AC service')->call('useTemplate')
            ->set('newCheck', 'Wall bracket tight')->call('addCheck')->assertHasNoErrors();
        $first = $this->job->checks()->first();
        $panel->call('mark', $first->id, 'fault')->set("notes.{$first->id}", 'Filter torn')->call('saveNote', $first->id);

        $first->refresh();
        $this->assertSame(CheckResult::Fault, $first->result);
        $this->assertSame('Filter torn', $first->note);
        $this->assertSame($this->owner->id, $first->checked_by);

        $panel->call('mark', $first->id, 'fault');
        $this->assertNull($first->fresh()->result);

        $panel->set('templateName', 'Inverter AC')->call('saveAsTemplate')->assertHasNoErrors();
        $this->assertSame(9, count(ChecklistTemplate::firstOrFail()->items));
        $this->assertArrayHasKey('Inverter AC', JobChecklists::templates($this->shop));

        $html = view('pdf.job-card', ['job' => $this->job->fresh()->load(['shop', 'customer', 'technician', 'items', 'lines', 'checks']), 'estimate' => false, 'deposits' => 0])->render();
        $this->assertStringContainsString('Inspection checklist', $html);
        $this->assertStringContainsString('Wall bracket tight', $html);
    }

    public function test_a_delivered_job_keeps_its_checklist_read_only(): void
    {
        JobChecklists::apply($this->job, ['Powers on']);
        $this->job->update(['status' => JobCardStatus::Delivered]);

        Volt::test('job-cards.checklist', ['jobCardId' => $this->job->id])
            ->assertDontSee('data-use-checklist', false)
            ->call('mark', $this->job->checks()->first()->id, 'ok')->assertStatus(404);
    }

    public function test_the_job_page_shows_both_panels(): void
    {
        $this->get(route('job-cards.show', $this->job))->assertOk()
            ->assertSee('data-job-checklist', false)->assertSee('data-job-photos', false);
    }
}
