<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * POST /api/coordinator/meetings/{id}/postpone: moves a scheduled meeting to a
 * later date/time in place, keeps status 'scheduled', records history in
 * meeting_reschedules, notifies participants and writes an audit log entry.
 */
class CoordinatorMeetingPostponeTest extends TestCase
{
    private const PASSWORD = 'postponepass123';

    private array $userIds = [];
    private int $coordinatorId;
    private int $studentId;
    private array $auth = [];
    private string $tz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tz = config('app.meeting_timezone', 'Asia/Kolkata');
        $this->coordinatorId = $this->makeUser('coordinator');
        $this->studentId = $this->makeUser('student');
        $this->auth = ['Authorization' => 'Bearer ' . $this->login($this->coordinatorId)];
    }

    protected function tearDown(): void
    {
        if ($this->userIds) {
            DB::table('notifications')->whereIn('user_id', $this->userIds)->delete();
            DB::table('audit_logs')->whereIn('user_id', $this->userIds)->delete();
            // meeting_reschedules and meeting_participants cascade with the meeting.
            DB::table('meetings')->whereIn('created_by', $this->userIds)->delete();
            DB::table('users')->whereIn('id', $this->userIds)->delete();
        }
        parent::tearDown();
    }

    private function makeUser(string $role): int
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Postpone Test ' . ucfirst($role),
            'email' => 'postponetest_' . $role . '_' . uniqid() . '@rajagiri.edu',
            'password' => Hash::make(self::PASSWORD),
            'role' => $role,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->userIds[] = $id;
        return $id;
    }

    private function login(int $userId): string
    {
        return $this->postJson('/api/auth/login', [
            'email' => DB::table('users')->where('id', $userId)->value('email'),
            'password' => self::PASSWORD,
        ])->assertStatus(200)->json('access_token');
    }

    private function makeMeeting(Carbon $at, string $status = 'scheduled', ?string $location = null): int
    {
        $id = DB::table('meetings')->insertGetId([
            'title' => 'Postpone test ' . uniqid(),
            'scheduled_at' => $at->format('Y-m-d H:i:s'),
            'location' => $location,
            'status' => $status,
            'created_by' => $this->coordinatorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('meeting_participants')->insert([
            'meeting_id' => $id,
            'user_id' => $this->studentId,
            'attendance_status' => 'invited',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return $id;
    }

    private function postpone(int $id, array $payload)
    {
        return $this->withHeaders($this->auth)->postJson("/api/coordinator/meetings/{$id}/postpone", $payload);
    }

    private function now(): Carbon
    {
        return Carbon::now($this->tz)->startOfMinute();
    }

    public function test_postponing_updates_the_meeting_in_place_and_records_history(): void
    {
        $oldAt = $this->now()->addDays(2)->setTime(10, 0);
        $newAt = $this->now()->addDays(4)->setTime(15, 30);
        $id = $this->makeMeeting($oldAt);
        $meetingCount = DB::table('meetings')->count();

        $this->postpone($id, [
            'date' => $newAt->format('Y-m-d'),
            'time' => '15:30',
            'reason' => 'Client asked for a later slot',
        ])->assertStatus(200)
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.status', 'Scheduled')
            ->assertJsonPath('data.scheduled_at', $newAt->format('Y-m-d H:i:s'));

        // Same row, new time, still scheduled; nothing deleted or recreated.
        $meeting = DB::table('meetings')->where('id', $id)->first();
        $this->assertSame($newAt->format('Y-m-d H:i:s'), $meeting->scheduled_at);
        $this->assertSame('scheduled', $meeting->status);
        $this->assertSame($meetingCount, DB::table('meetings')->count());

        $history = DB::table('meeting_reschedules')->where('meeting_id', $id)->get();
        $this->assertCount(1, $history);
        $this->assertSame($oldAt->format('Y-m-d H:i:s'), $history[0]->old_scheduled_at);
        $this->assertSame($newAt->format('Y-m-d H:i:s'), $history[0]->new_scheduled_at);
        $this->assertSame('Client asked for a later slot', $history[0]->reason);
        $this->assertSame($this->coordinatorId, (int) $history[0]->rescheduled_by);
        $this->assertNotNull($history[0]->created_at);

        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $this->studentId)
            ->where('type', 'meeting_rescheduled')
            ->count());

        $this->assertSame(1, DB::table('audit_logs')
            ->where('user_id', $this->coordinatorId)
            ->where('action', 'Meeting Postponed')
            ->where('description', 'like', "%(ID: {$id})%")
            ->count());
    }

    public function test_meetings_list_shows_original_and_new_times(): void
    {
        $oldAt = $this->now()->addDays(2)->setTime(9, 15);
        $id = $this->makeMeeting($oldAt);

        $first = $this->now()->addDays(3)->setTime(11, 0);
        $second = $this->now()->addDays(5)->setTime(14, 45);
        $this->postpone($id, ['date' => $first->format('Y-m-d'), 'time' => '11:00'])->assertStatus(200);
        $this->postpone($id, ['date' => $second->format('Y-m-d'), 'time' => '14:45', 'reason' => 'Room unavailable'])->assertStatus(200);

        $listed = collect($this->withHeaders($this->auth)->getJson('/api/coordinator/meetings')
            ->assertStatus(200)->json('data'))->firstWhere('id', $id);

        $this->assertSame('Scheduled', $listed['status']);
        $this->assertTrue($listed['is_rescheduled']);
        $this->assertSame(2, $listed['reschedule_count']);
        $this->assertSame($second->format('Y-m-d H:i:s'), $listed['scheduled_at']);
        $this->assertSame($second->format('d M Y'), $listed['date']);
        $this->assertSame('02:45 PM', $listed['time']);
        // The original time is the one before the FIRST postponement.
        $this->assertSame($oldAt->format('d M Y'), $listed['original_date']);
        $this->assertSame('09:15 AM', $listed['original_time']);
        $this->assertSame('Room unavailable', $listed['last_postpone_reason']);
    }

    public function test_meeting_that_was_never_postponed_is_not_marked_rescheduled(): void
    {
        $id = $this->makeMeeting($this->now()->addDays(2)->setTime(10, 0));

        $listed = collect($this->withHeaders($this->auth)->getJson('/api/coordinator/meetings')
            ->assertStatus(200)->json('data'))->firstWhere('id', $id);

        $this->assertFalse($listed['is_rescheduled']);
        $this->assertSame(0, $listed['reschedule_count']);
        $this->assertNull($listed['original_date']);
    }

    public function test_new_time_must_be_in_the_future(): void
    {
        // A minutes-pending meeting (time already passed) moved to a time that is
        // also in the past is rejected.
        $id = $this->makeMeeting($this->now()->subDays(3)->setTime(10, 0));
        $past = $this->now()->subHour();

        $this->postpone($id, ['date' => $past->format('Y-m-d'), 'time' => $past->format('H:i')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('time');

        $this->assertSame(0, DB::table('meeting_reschedules')->where('meeting_id', $id)->count());
    }

    public function test_minutes_pending_meeting_can_be_postponed_to_the_future(): void
    {
        $id = $this->makeMeeting($this->now()->subDays(1)->setTime(10, 0));
        $future = $this->now()->addDays(1)->setTime(10, 0);

        $this->postpone($id, ['date' => $future->format('Y-m-d'), 'time' => '10:00'])->assertStatus(200);

        $this->assertSame($future->format('Y-m-d H:i:s'), DB::table('meetings')->where('id', $id)->value('scheduled_at'));
    }

    public function test_new_time_must_be_later_than_the_current_time_of_the_meeting(): void
    {
        $oldAt = $this->now()->addDays(5)->setTime(10, 0);
        $id = $this->makeMeeting($oldAt);

        foreach ([$this->now()->addDays(2)->setTime(10, 0), $oldAt->copy()] as $earlierOrSame) {
            $this->postpone($id, ['date' => $earlierOrSame->format('Y-m-d'), 'time' => $earlierOrSame->format('H:i')])
                ->assertStatus(422)
                ->assertJsonValidationErrors('time');
        }

        $this->assertSame($oldAt->format('Y-m-d H:i:s'), DB::table('meetings')->where('id', $id)->value('scheduled_at'));
        $this->assertSame(0, DB::table('meeting_reschedules')->where('meeting_id', $id)->count());
    }

    public function test_date_and_time_are_required_and_validated(): void
    {
        $id = $this->makeMeeting($this->now()->addDays(2)->setTime(10, 0));
        $future = $this->now()->addDays(3)->format('Y-m-d');

        $this->postpone($id, [])->assertStatus(422)->assertJsonValidationErrors(['date', 'time']);
        $this->postpone($id, ['date' => 'next week', 'time' => '10:00'])->assertStatus(422)->assertJsonValidationErrors('date');
        $this->postpone($id, ['date' => $future, 'time' => '25:99'])->assertStatus(422)->assertJsonValidationErrors('time');
        $this->postpone($id, ['date' => $future, 'time' => '10:00', 'reason' => str_repeat('x', 1001)])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postpone($id, ['date' => $future, 'time' => '10:00', 'location' => str_repeat('x', 256)])
            ->assertStatus(422)->assertJsonValidationErrors('location');
        $this->assertSame(0, DB::table('meeting_reschedules')->where('meeting_id', $id)->count());
    }

    public function test_postponing_with_a_new_venue_updates_the_venue(): void
    {
        $oldAt = $this->now()->addDays(2)->setTime(10, 0);
        $newAt = $this->now()->addDays(5)->setTime(11, 0);
        $id = $this->makeMeeting($oldAt, 'scheduled', 'Carmel Hall');

        $this->postpone($id, [
            'date' => $newAt->format('Y-m-d'),
            'time' => '11:00',
            'location' => '  Seminar Room 2  ',
            'reason' => 'Hall unavailable',
        ])->assertStatus(200)
            ->assertJsonPath('data.location', 'Seminar Room 2')
            ->assertJsonPath('data.venue_changed', true);

        // Saved with the new date/time, and still correct when the list is reloaded.
        $meeting = DB::table('meetings')->where('id', $id)->first();
        $this->assertSame('Seminar Room 2', $meeting->location);
        $this->assertSame($newAt->format('Y-m-d H:i:s'), $meeting->scheduled_at);
        $this->assertSame('scheduled', $meeting->status);

        $listed = collect($this->withHeaders($this->auth)->getJson('/api/coordinator/meetings')
            ->assertStatus(200)->json('data'))->firstWhere('id', $id);
        $this->assertSame('Seminar Room 2', $listed['location']);
        $this->assertTrue($listed['is_rescheduled']);

        // History, notification and audit log are still written, and mention the venue.
        $this->assertSame(1, DB::table('meeting_reschedules')->where('meeting_id', $id)->count());
        $this->assertSame(1, DB::table('notifications')
            ->where('user_id', $this->studentId)
            ->where('type', 'meeting_rescheduled')
            ->where('message', 'like', '%New venue: Seminar Room 2.%')
            ->count());
        $this->assertSame(1, DB::table('audit_logs')
            ->where('action', 'Meeting Postponed')
            ->where('description', 'like', "%(ID: {$id})%Venue changed from \"Carmel Hall\" to \"Seminar Room 2\".%")
            ->count());
    }

    public function test_postponing_without_a_venue_keeps_the_current_venue(): void
    {
        $id = $this->makeMeeting($this->now()->addDays(2)->setTime(10, 0), 'scheduled', 'Carmel Hall');

        // Field omitted, empty, whitespace only and null: venue is never changed.
        $payloads = [[], ['location' => ''], ['location' => '   '], ['location' => null]];
        foreach ($payloads as $i => $extra) {
            $newAt = $this->now()->addDays(3 + $i)->setTime(10, 0);
            $this->postpone($id, array_merge(['date' => $newAt->format('Y-m-d'), 'time' => '10:00'], $extra))
                ->assertStatus(200)
                ->assertJsonPath('data.location', 'Carmel Hall')
                ->assertJsonPath('data.venue_changed', false);

            $meeting = DB::table('meetings')->where('id', $id)->first();
            $this->assertSame('Carmel Hall', $meeting->location);
            $this->assertSame($newAt->format('Y-m-d H:i:s'), $meeting->scheduled_at);
        }

        $this->assertSame(count($payloads), DB::table('meeting_reschedules')->where('meeting_id', $id)->count());
        $this->assertSame(0, DB::table('notifications')
            ->where('user_id', $this->studentId)
            ->where('message', 'like', '%New venue%')
            ->count());
        $this->assertSame(0, DB::table('audit_logs')
            ->where('description', 'like', "%(ID: {$id})%Venue changed%")
            ->count());
    }

    public function test_only_scheduled_meetings_can_be_postponed(): void
    {
        $future = $this->now()->addDays(3);

        foreach (['completed', 'cancelled'] as $status) {
            $id = $this->makeMeeting($this->now()->subDays(2), $status);
            $this->postpone($id, ['date' => $future->format('Y-m-d'), 'time' => '10:00'])->assertStatus(422);
            $this->assertSame($status, DB::table('meetings')->where('id', $id)->value('status'));
        }

        $this->postpone(999999999, ['date' => $future->format('Y-m-d'), 'time' => '10:00'])->assertStatus(404);
    }

    public function test_postponing_requires_coordinator_access(): void
    {
        $id = $this->makeMeeting($this->now()->addDays(2)->setTime(10, 0));
        $payload = ['date' => $this->now()->addDays(3)->format('Y-m-d'), 'time' => '10:00'];

        $this->postJson("/api/coordinator/meetings/{$id}/postpone", $payload)->assertStatus(401);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->login($this->studentId)])
            ->postJson("/api/coordinator/meetings/{$id}/postpone", $payload)
            ->assertStatus(403);

        $this->assertSame(0, DB::table('meeting_reschedules')->where('meeting_id', $id)->count());
    }
}
