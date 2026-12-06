<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CustomerPayments;
use App\Actions\Projects;
use App\Actions\Quotations;
use App\Actions\SalesTaxSettings;
use App\Enums\ProjectStatus;
use App\Enums\QuotationKind;
use App\Enums\SaleLineKind;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * An agency's projects (Company group P1): milestones, each billed as its
 * own invoice with the shop's sales tax, billed again after its invoice is
 * cancelled, a project from an accepted quotation, and closing a project.
 */
class ProjectsTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
    }

    protected function project(): Project
    {
        return Projects::create($this->shop->id, $this->client->id, 'Website redesign', '2026-12-01', '2027-02-28', null, [
            ['title' => 'Design approved', 'amount' => 100000, 'due_on' => '2026-12-20'],
            ['title' => 'Site live', 'amount' => 150000, 'due_on' => ''],
            ['title' => '', 'amount' => '', 'due_on' => ''],
        ], $this->owner->id);
    }

    public function test_a_project_is_numbered_with_its_milestones(): void
    {
        $project = $this->project();

        $this->assertSame(['PRJ-0001', ProjectStatus::Active, 2], [$project->reference(), $project->status, $project->milestones()->count()]);
        $this->assertSame(['value' => 250000.0, 'billed' => 0.0, 'unbilled' => 250000.0, 'due' => 0.0], Projects::figures($project));

        foreach ([[['title' => 'X', 'amount' => 0]], [['title' => '', 'amount' => 50]], []] as $bad) {
            try {
                Projects::create($this->shop->id, $this->client->id, 'Bad', null, null, null, $bad, $this->owner->id);
                $this->fail('Should refuse '.json_encode($bad));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_milestone_is_billed_once_with_tax_and_again_after_its_invoice_is_cancelled(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 16], null, null);
        $project = $this->project();
        $design = $project->milestones()->firstOrFail();

        $sale = Projects::billMilestone($design, $this->owner->id);
        $this->assertSame([16000.0, 116000.0, 116000.0], [(float) $sale->tax_amount, (float) $sale->total, $sale->amountDue()]);
        $this->assertSame([SaleLineKind::Custom, 'Website redesign: Design approved'], [$sale->items->first()->line_kind, $sale->items->first()->product_name]);

        try {
            Projects::billMilestone($design->fresh(), $this->owner->id);
            $this->fail('A milestone is billed once.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('milestone', $e->errors());
        }

        CustomerPayments::receiveAtCounter($this->client, 50000, 'cash', null, $this->owner->id);
        $this->assertSame(['value' => 250000.0, 'billed' => 100000.0, 'unbilled' => 150000.0, 'due' => 66000.0], Projects::figures($project));

        $other = Projects::billMilestone($project->milestones()->get()[1], $this->owner->id);
        CancelSale::handle($other, $this->owner->id, 'Billed too early');
        $this->assertNull($project->milestones()->get()[1]->sale_id);
        $this->assertSame(150000.0, Projects::figures($project)['unbilled']);
    }

    public function test_an_accepted_quotation_becomes_a_project_with_a_milestone_per_line(): void
    {
        $quotation = Quotations::save(null, $this->shop->id, $this->client->id, QuotationKind::Quotation, '2026-12-10', null, [
            ['product_id' => '', 'description' => 'Brand identity', 'quantity' => 1, 'unit_price' => 80000],
            ['product_id' => '', 'description' => 'Social media kit', 'quantity' => 2, 'unit_price' => 20000, 'discount' => 5000],
        ], 0, null, null, $this->owner->id);

        $project = Quotations::toProject($quotation, 'Rebrand', $this->owner->id);

        $this->assertSame([['Brand identity', 80000.0], ['Social media kit', 35000.0]], $project->milestones()->get()->map(fn ($m) => [$m->title, (float) $m->amount])->all());
        $this->assertSame($project->id, $quotation->fresh()->project_id);
    }

    public function test_a_closed_project_bills_nothing_more(): void
    {
        $project = $this->project();
        Projects::complete($project);

        $this->expectException(ValidationException::class);
        Projects::billMilestone($project->milestones()->firstOrFail(), $this->owner->id);
    }

    public function test_the_project_screens(): void
    {
        Volt::test('projects.index')
            ->call('openForm')
            ->set('customerId', (string) $this->client->id)
            ->set('name', 'App build')
            ->set('milestones.0.title', 'MVP')
            ->set('milestones.0.amount', '300000')
            ->call('save')
            ->assertHasNoErrors();

        $project = Project::sole();
        $this->get(route('projects.index'))->assertOk()->assertSee('App build');
        $this->get(route('projects.show', $project))->assertOk()->assertSee('MVP')->assertSee('300,000.00');

        Volt::test('projects.show', ['project' => $project])->call('bill', $project->milestones()->firstOrFail()->id)->assertHasNoErrors();
        $this->assertNotNull($project->milestones()->firstOrFail()->sale_id);
    }
}
