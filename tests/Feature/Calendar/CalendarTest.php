<?php

namespace Tests\Feature\Calendar;

use App\Models\Event;
use App\Models\User;
use App\Models\VideoCalls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setDate(2026, 11, 10)->setTime(9, 0));
        $this->me = User::factory()->create();
        Sanctum::actingAs($this->me);
    }

    /**
     * @return array<string, mixed>
     */
    private function eventPayload(array $overrides = []): array
    {
        return array_merge([
            'summary' => 'Planning',
            'description' => 'Sprint planning',
            'start_time' => '2026-11-12 10:00:00',
            'end_time' => '2026-11-12 11:00:00',
            'type' => 'event',
        ], $overrides);
    }

    public function test_event_is_created_with_attendees(): void
    {
        $guest = User::factory()->create();

        $this->postJson('/api/v1/calendar', $this->eventPayload(['users' => [$guest->id]]))->assertOk();

        $event = Event::where('summary', 'Planning')->firstOrFail();
        $this->assertSame($this->me->id, (int) $event->user_id);
        $this->assertTrue((bool) $event->approved);
        $this->assertSame([$guest->id], $event->user()->pluck('users.id')->all());
    }

    public function test_event_with_video_gets_a_call_room(): void
    {
        $this->postJson('/api/v1/calendar', $this->eventPayload(['has_video' => true]))->assertOk();

        $event = Event::firstOrFail();
        $this->assertSame(1, VideoCalls::where('callable_type', Event::class)->where('callable_id', $event->id)->count());
    }

    public function test_event_validation(): void
    {
        $this->postJson('/api/v1/calendar', [
            'start_time' => '2026-11-12 10:00:00',
            'end_time' => '2026-11-12 09:00:00',
            'type' => 'party',
            'freq' => 'HOURLY',
        ])->assertUnprocessable()->assertJsonValidationErrors(['summary', 'end_time', 'type', 'freq', 'freq_until']);
    }

    public function test_my_events_include_owned_and_invited_events_for_the_month(): void
    {
        $owned = Event::factory()->create(['user_id' => $this->me->id, 'start_time' => '2026-11-05 10:00', 'end_time' => '2026-11-05 11:00']);
        $invited = Event::factory()->create(['start_time' => '2026-11-20 10:00', 'end_time' => '2026-11-20 11:00']);
        $invited->user()->attach($this->me->id);
        Event::factory()->create(['start_time' => '2026-11-06 10:00', 'end_time' => '2026-11-06 11:00']);
        Event::factory()->create(['user_id' => $this->me->id, 'start_time' => '2026-12-05 10:00', 'end_time' => '2026-12-05 11:00']);

        $ids = collect($this->getJson('/api/v1/calendar?year=2026&month=11')->assertOk()->json('data'))->pluck('id');

        $this->assertEqualsCanonicalizing([$owned->id, $invited->id], $ids->all());
    }

    public function test_recurring_event_shows_in_later_months(): void
    {
        $recurring = Event::factory()->create([
            'user_id' => $this->me->id,
            'start_time' => '2026-10-01 10:00',
            'end_time' => '2026-10-01 10:30',
            'freq' => 'WEEKLY',
            'freq_until' => '2027-03-01',
        ]);

        $ids = collect($this->getJson('/api/v1/calendar?year=2026&month=12')->assertOk()->json('data'))->pluck('id');

        $this->assertContains($recurring->id, $ids);
    }

    public function test_owner_can_update_event_and_toggle_video(): void
    {
        $event = Event::factory()->create(['user_id' => $this->me->id]);

        $this->putJson("/api/v1/calendar/{$event->id}", $this->eventPayload(['summary' => 'Renamed', 'has_video' => true]))->assertOk();
        $this->assertSame('Renamed', $event->fresh()->summary);
        $this->assertNotNull($event->fresh()->videocalls);

        $this->putJson("/api/v1/calendar/{$event->id}", $this->eventPayload(['has_video' => false]))->assertOk();
        $this->assertNull($event->fresh()->videocalls);
    }

    public function test_changing_event_to_vacation_requires_reapproval(): void
    {
        $event = Event::factory()->create(['user_id' => $this->me->id, 'approved' => true]);

        $this->putJson("/api/v1/calendar/{$event->id}", $this->eventPayload(['type' => 'vacation']))->assertOk();

        $this->assertFalse((bool) $event->fresh()->approved);
    }

    public function test_non_owner_cannot_update_or_delete_event(): void
    {
        $event = Event::factory()->create();

        $this->putJson("/api/v1/calendar/{$event->id}", $this->eventPayload(['summary' => 'Hacked']))->assertForbidden();
        $this->deleteJson("/api/v1/calendar/{$event->id}")->assertForbidden();

        $this->assertNotSame('Hacked', $event->fresh()->summary);
    }

    public function test_owner_can_delete_event(): void
    {
        $event = Event::factory()->create(['user_id' => $this->me->id]);
        $event->user()->attach(User::factory()->create()->id);

        $this->deleteJson("/api/v1/calendar/{$event->id}")->assertNoContent();

        $this->assertNull(Event::find($event->id));
        $this->assertDatabaseMissing('user_event', ['event_id' => $event->id]);
    }

    public function test_invitee_can_set_attendance(): void
    {
        $event = Event::factory()->create();
        $event->user()->attach($this->me->id);

        $this->putJson("/api/v1/event/{$event->id}", ['attendance' => true])->assertOk();
        $this->assertSame(1, (int) $event->user()->whereKey($this->me->id)->first()->pivot->attending);

        $this->putJson("/api/v1/event/{$event->id}", ['attendance' => false])->assertOk();
        $this->assertSame(0, (int) $event->user()->whereKey($this->me->id)->first()->pivot->attending);
    }

    public function test_non_invitee_cannot_set_attendance(): void
    {
        $event = Event::factory()->create();

        $this->putJson("/api/v1/event/{$event->id}", ['attendance' => true])->assertNotFound();
    }

    public function test_event_details_can_be_viewed(): void
    {
        $event = Event::factory()->create(['user_id' => $this->me->id, 'summary' => 'Retro']);

        $this->getJson("/api/v1/event/{$event->id}")
            ->assertOk()
            ->assertJsonPath('data.summary', 'Retro');
    }

    public function test_caldav_feed_requires_basic_auth(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $this->get('/calendar')->assertUnauthorized();
    }

    public function test_caldav_feed_returns_icalendar(): void
    {
        Event::factory()->create(['user_id' => $this->me->id, 'summary' => 'Standup']);

        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        $response = $this->withBasicAuth($this->me->email, 'Password_123')->get('/calendar');

        $response->assertOk();
        $this->assertStringContainsString('text/calendar', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('BEGIN:VCALENDAR', $response->getContent());
    }
}
