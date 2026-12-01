<?php

namespace Tests\Feature\Reports;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Task;
use App\Models\TimeSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsProjects;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use BuildsProjects;
    use InteractsWithPermissions;
    use RefreshDatabase;

    public function test_reports_require_timesheet_report_permission(): void
    {
        $this->actingAsUser($this->member());

        foreach (['time-tracking', 'project-overview', 'team-workload', 'invoice-summary'] as $report) {
            $this->getJson("/api/v1/reports/{$report}")->assertForbidden();
        }
    }

    public function test_time_tracking_lists_and_filters_entries(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $task = Task::factory()->create(['name' => 'Login page']);
        $match = TimeSheet::factory()->create(['task_id' => $task->id, 'start' => '2026-11-10 09:00', 'end' => '2026-11-10 10:00']);
        TimeSheet::factory()->create(['task_id' => $task->id, 'start' => '2026-10-01 09:00', 'end' => '2026-10-01 10:00']);
        TimeSheet::factory()->create(['start' => '2026-11-10 09:00', 'end' => '2026-11-10 10:00']);

        $ids = collect($this->getJson("/api/v1/reports/time-tracking?project_id={$task->project_id}&search=Login&date_from=2026-11-01")
            ->assertOk()->json('data'))->pluck('id');

        $this->assertSame([$match->id], $ids->all());
    }

    /**
     * ReportController::projectOverview uses withCount('tasks'), but Project defines no tasks() relation,
     * so this report always returns 500.
     */
    #[Group('known-bug')]
    public function test_project_overview_counts_tasks_and_hours(): void
    {
        $this->actingAsUser($this->companyAdmin());
        ['project' => $project, 'sprint' => $sprint, 'todo' => $todo, 'done' => $done] = $this->projectWithBoard(['name' => 'Apollo']);
        $open = Task::factory()->create(['project_id' => $project->id]);
        $closed = Task::factory()->create(['project_id' => $project->id]);
        $this->placeInSprint($open, $sprint, $todo);
        $this->placeInSprint($closed, $sprint, $done);
        TimeSheet::factory()->create(['task_id' => $open->id, 'start' => '2026-11-10 09:00', 'end' => '2026-11-10 10:30']);

        $row = collect($this->getJson('/api/v1/reports/project-overview?search=Apollo')->assertOk()->json('data'))->firstWhere('id', $project->id);

        $this->assertSame(2, $row['total_tasks']);
        $this->assertSame(1, $row['open_tasks']);
        $this->assertSame(1, $row['closed_tasks']);
        $this->assertEquals(1.5, $row['total_hours']);
    }

    public function test_team_workload_reports_completion_and_hours(): void
    {
        $admin = $this->actingAsUser($this->companyAdmin());
        ['project' => $project, 'sprint' => $sprint, 'todo' => $todo, 'done' => $done] = $this->projectWithBoard();
        $dev = $this->member();
        $first = Task::factory()->create(['project_id' => $project->id, 'user_id' => $dev->id]);
        $second = Task::factory()->create(['project_id' => $project->id, 'user_id' => $dev->id]);
        $this->placeInSprint($first, $sprint, $done);
        $this->placeInSprint($second, $sprint, $todo);
        TimeSheet::factory()->create(['user_id' => $dev->id, 'task_id' => $first->id, 'start' => '2026-11-10 09:00', 'end' => '2026-11-10 11:00']);

        $row = collect($this->getJson("/api/v1/reports/team-workload?project_id={$project->id}")->assertOk()->json('data'))->firstWhere('id', $dev->id);

        $this->assertSame(2, $row['tasks_assigned']);
        $this->assertSame(1, $row['tasks_completed']);
        $this->assertEquals(50, $row['completion_rate']);
        $this->assertEquals(2, $row['hours_logged']);
    }

    public function test_invoice_summary_aggregates_per_customer(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $customer = Company::factory()->create(['is_costumer_company' => true, 'name' => 'Acme']);
        Company::factory()->create(['is_costumer_company' => true, 'name' => 'No invoices']);
        $invoice = Invoice::factory()->create(['company_id' => $customer->id, 'total' => 20000]);
        Payment::factory()->create(['invoice_id' => $invoice->id, 'value' => 5000]);

        $this->getJson('/api/v1/reports/invoice-summary')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Acme')
            ->assertJsonPath('data.0.total_invoiced', 200)
            ->assertJsonPath('data.0.total_paid', 50)
            ->assertJsonPath('data.0.outstanding', 150)
            ->assertJsonPath('data.0.payment_rate', 25)
            ->assertJsonPath('totals.invoices_count', 1);
    }
}
