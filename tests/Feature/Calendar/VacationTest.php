<?php

namespace Tests\Feature\Calendar;

use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\VacationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithPermissions;
use Tests\TestCase;

class VacationTest extends TestCase
{
    use InteractsWithPermissions;
    use RefreshDatabase;

    private function group(array $attributes = []): VacationGroup
    {
        return VacationGroup::factory()->create(array_merge([
            'company_id' => $this->company()->id,
            'days_per_year' => 20,
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
        ], $attributes));
    }

    /**
     * @return array<string, mixed>
     */
    private function vacationPayload(array $overrides = []): array
    {
        return array_merge([
            'summary' => 'Holiday',
            'start_time' => '2026-12-01 00:00:00',
            'end_time' => '2026-12-05 23:59:59',
            'type' => 'vacation',
        ], $overrides);
    }

    public function test_vacation_without_manager_is_auto_approved(): void
    {
        $this->actingAsUser($this->member());

        $this->postJson('/api/v1/calendar', $this->vacationPayload())->assertOk();

        $this->assertTrue((bool) Event::firstOrFail()->approved);
    }

    public function test_vacation_with_manager_opens_approval_chat(): void
    {
        $manager = $this->grant($this->member(), $this->company(), ['can-approve-vacation']);
        $employee = $this->member();
        $employee->update(['manager_id' => $manager->id]);
        $this->actingAsUser($employee);

        $this->postJson('/api/v1/calendar', $this->vacationPayload())->assertOk();

        $event = Event::firstOrFail();
        $this->assertFalse((bool) $event->approved);
        $this->assertNotNull($event->chat);
        $this->assertEqualsCanonicalizing([$employee->id, $manager->id], $event->chat->users()->pluck('users.id')->all());
        $this->assertSame('vacation', ChatMessage::where('chat_id', $event->chat->id)->firstOrFail()->message['content'][0]['type']);
    }

    public function test_approving_manager_can_accept_vacation(): void
    {
        $manager = $this->grant($this->member(), $this->company(), ['can-approve-vacation']);
        $employee = $this->member();
        $employee->update(['manager_id' => $manager->id]);
        $this->actingAsUser($employee);
        $this->postJson('/api/v1/calendar', $this->vacationPayload())->assertOk();
        $event = Event::firstOrFail();

        $this->actingAsUser($manager);
        $this->putJson("/api/v1/vacation/{$event->id}", ['status' => 'accept'])->assertOk();

        $this->assertTrue((bool) $event->fresh()->approved);
    }

    public function test_chat_member_without_approval_permission_cannot_approve(): void
    {
        $lead = $this->member();
        $director = $this->grant($this->member(), $this->company(), ['can-approve-vacation']);
        $lead->update(['manager_id' => $director->id]);
        $employee = $this->member();
        $employee->update(['manager_id' => $lead->id]);
        $this->actingAsUser($employee);
        $this->postJson('/api/v1/calendar', $this->vacationPayload())->assertOk();
        $event = Event::firstOrFail();

        $this->actingAsUser($lead);
        $this->putJson("/api/v1/vacation/{$event->id}", ['status' => 'accept'])->assertOk();

        $this->assertFalse((bool) $event->fresh()->approved);
    }

    public function test_outsider_cannot_respond_to_vacation_request(): void
    {
        $manager = $this->grant($this->member(), $this->company(), ['can-approve-vacation']);
        $employee = $this->member();
        $employee->update(['manager_id' => $manager->id]);
        $this->actingAsUser($employee);
        $this->postJson('/api/v1/calendar', $this->vacationPayload())->assertOk();
        $event = Event::firstOrFail();

        $this->actingAsUser($this->companyAdmin());
        $this->putJson("/api/v1/vacation/{$event->id}", ['status' => 'accept'])->assertForbidden();
    }

    public function test_vacation_response_status_is_validated(): void
    {
        $this->actingAsUser($this->member());
        $event = Event::factory()->create(['type' => 'vacation']);

        $this->putJson("/api/v1/vacation/{$event->id}", ['status' => 'maybe'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_admin_can_manage_vacation_groups(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/vacation-groups', [
            'name' => 'Full time',
            'days_per_year' => 25,
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
        ])->assertNoContent();
        $group = VacationGroup::where('name', 'Full time')->firstOrFail();
        $this->assertSame($this->company()->id, (int) $group->company_id);

        $this->getJson('/api/v1/vacation-groups')->assertOk()->assertJsonCount(1, 'data');

        $this->putJson("/api/v1/vacation-groups/{$group->id}", [
            'name' => 'Full-time',
            'days_per_year' => 26,
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
        ])->assertNoContent();
        $this->assertSame(26, (int) $group->fresh()->days_per_year);

        $this->deleteJson("/api/v1/vacation-groups/{$group->id}")->assertNoContent();
        $this->assertModelMissing($group);
    }

    public function test_vacation_group_validation(): void
    {
        $this->actingAsUser($this->companyAdmin());

        $this->postJson('/api/v1/vacation-groups', [
            'days_per_year' => -1,
            'period_start' => '2026-12-31',
            'period_end' => '2026-01-01',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'days_per_year', 'period_end']);
    }

    public function test_member_cannot_manage_vacation_groups(): void
    {
        $this->actingAsUser($this->member());

        $this->getJson('/api/v1/vacation-groups')->assertForbidden();
        $this->postJson('/api/v1/vacation-groups', ['name' => 'X', 'days_per_year' => 1, 'period_start' => '2026-01-01', 'period_end' => '2026-02-01'])->assertForbidden();
    }

    public function test_vacation_group_of_another_company_cannot_be_changed(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $foreign = VacationGroup::factory()->create();

        $this->putJson("/api/v1/vacation-groups/{$foreign->id}", ['name' => 'X', 'days_per_year' => 1, 'period_start' => '2026-01-01', 'period_end' => '2026-02-01'])->assertForbidden();
        $this->deleteJson("/api/v1/vacation-groups/{$foreign->id}")->assertForbidden();
        $this->getJson("/api/v1/vacation-groups/{$foreign->id}/users")->assertForbidden();
    }

    public function test_group_members_can_be_allocated_days(): void
    {
        $this->actingAsUser($this->companyAdmin());
        $group = $this->group();
        $employee = $this->member();

        $this->postJson("/api/v1/vacation-groups/{$group->id}/users", ['user_id' => $employee->id, 'days_allocated' => 30])->assertNoContent();
        $this->getJson("/api/v1/vacation-groups/{$group->id}/users")->assertOk()->assertJsonCount(1, 'data');

        $this->deleteJson("/api/v1/vacation-groups/{$group->id}/users/{$employee->id}")->assertNoContent();
        $this->assertSame(0, $group->users()->count());
    }

    public function test_my_stats_report_allocated_used_and_remaining_days(): void
    {
        $employee = $this->actingAsUser($this->member());
        $group = $this->group();
        $group->users()->attach($employee->id, ['days_allocated' => 22]);
        Event::factory()->create([
            'user_id' => $employee->id,
            'type' => 'vacation',
            'approved' => true,
            'vacation_group_id' => $group->id,
            'start_time' => '2026-03-02 00:00:00',
            'end_time' => '2026-03-06 23:59:59',
            'freq_until' => '2026-03-06 00:00:00',
        ]);
        Event::factory()->create([
            'user_id' => $employee->id,
            'type' => 'vacation',
            'approved' => false,
            'vacation_group_id' => $group->id,
            'start_time' => '2026-04-01 00:00:00',
            'end_time' => '2026-04-01 23:59:59',
        ]);

        $this->getJson('/api/v1/vacation/my-stats')
            ->assertOk()
            ->assertJsonPath('data.0.allocated', 22)
            ->assertJsonPath('data.0.used', 4)
            ->assertJsonPath('data.0.remaining', 18);
    }

    public function test_user_stats_require_approval_permission(): void
    {
        $employee = $this->member();
        $this->group();

        $this->actingAsUser($this->member());
        $this->getJson("/api/v1/vacation/user-stats/{$employee->id}")->assertForbidden();

        $this->actingAsUser($this->grant($this->member(), $this->company(), ['can-approve-vacation']));
        $this->getJson("/api/v1/vacation/user-stats/{$employee->id}")
            ->assertOk()
            ->assertJsonPath('data.stats.0.allocated', 20)
            ->assertJsonStructure(['data' => ['stats', 'history']]);
    }
}
