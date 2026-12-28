<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Meeting past/upcoming/today decisions in the Faculty and Student modules use
 * the meeting time zone (config app.meeting_timezone, Asia/Kolkata), not the
 * application's UTC clock.
 *
 * The clock is frozen at instants where the UTC and IST dates/times differ, so a
 * comparison made against UTC gives a different (wrong) answer:
 *   2027-03-10 20:00 UTC = 2027-03-11 01:30 IST  (different calendar day)
 *   2027-03-11 06:30 UTC = 2027-03-11 12:00 IST  (same day, 5.5 h apart)
 * scheduled_at values below are IST wall-clock times, as the app stores them.
 */
class MeetingTimezoneTest extends TestCase
{
    private const PASSWORD = 'tzpass12345';

    private array $userIds = [];
    private int $coordinatorId;
    private int $facultyId;
    private int $studentId;
    private int $projectId;
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('Asia/Kolkata', config('app.meeting_timezone'));

        $this->coordinatorId = $this->makeUser('coordinator');
        $this->facultyId = $this->makeUser('faculty');
        $this->studentId = $this->makeUser('student');

        $this->projectId = DB::table('projects')->insertGetId([
            'title' => 'AUTOMATED_TEST_MEETING_TZ_' . uniqid(),
            'priority' => 'normal',
            'status' => 'in_progress',
            'created_by' => $this->coordinatorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('project_faculty')->insert([
            'project_id' => $this->projectId,
            'faculty_id' => $this->facultyId,
            'assigned_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('project_student')->insert([
            'project_id' => $this->projectId,
            'student_id' => $this->studentId,
            'role' => 'developer',
            'assigned_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Log in before the clock is frozen (JWT expiry uses the real clock).
        foreach (['coordinator' => $this->coordinatorId, 'faculty' => $this->facultyId, 'student' => $this->studentId] as $role => $id) {
            $this->tokens[$role] = $this->postJson('/api/auth/login', [
                'email' => DB::table('users')->where('id', $id)->value('email'),
                'password' => self::PASSWORD,
            ])->assertStatus(200)->json('access_token');
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::table('notifications')->whereIn('user_id', $this->userIds)->delete();
        DB::table('audit_logs')->whereIn('user_id', $this->userIds)->delete();
        DB::table('meetings')->where('project_id', $this->projectId)->delete();
        DB::table('meetings')->whereIn('created_by', $this->userIds)->delete();
        DB::table('project_student')->where('project_id', $this->projectId)->delete();
        DB::table('project_faculty')->where('project_id', $this->projectId)->delete();
        DB::table('projects')->where('id', $this->projectId)->delete();
        DB::table('users')->whereIn('id', $this->userIds)->delete();
        parent::tearDown();
    }

    private function makeUser(string $role): int
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'TZ Test ' . ucfirst($role),
            'email' => 'tztest_' . $role . '_' . uniqid() . '@rajagiri.edu',
            'password' => Hash::make(self::PASSWORD),
            'role' => $role,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->userIds[] = $id;
        return $id;
    }

    private function freezeUtc(string $utc): void
    {
        Carbon::setTestNow(Carbon::parse($utc, 'UTC'));
    }

    private function meeting(string $istWallClock): int
    {
        $id = DB::table('meetings')->insertGetId([
            'project_id' => $this->projectId,
            'title' => 'TZ meeting ' . $istWallClock,
            'scheduled_at' => $istWallClock,
            'status' => 'scheduled',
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

    private function as(string $role)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokens[$role]]);
    }

    private function facultyDashboard(): array
    {
        return $this->as('faculty')->getJson('/api/faculty/dashboard')->assertStatus(200)->json();
    }

    /** @return array<int,bool> meeting id => is_date_over */
    private function facultyDateOver(): array
    {
        return collect($this->as('faculty')->getJson('/api/faculty/meetings')->assertStatus(200)->json())
            ->mapWithKeys(fn ($m) => [$m['id'] => $m['is_date_over']])->all();
    }

    /** @return array<int,bool> meeting id => isUpcoming */
    private function studentDashboardUpcoming(): array
    {
        return collect($this->as('student')->getJson('/api/student/dashboard')->assertStatus(200)->json('meetings'))
            ->mapWithKeys(fn ($m) => [$m['id'] => $m['isUpcoming']])->all();
    }

    /** @return array<int,array> meeting id => calendar event */
    private function studentCalendarMeetings(): array
    {
        return collect($this->as('student')->getJson('/api/student/calendar-events')->assertStatus(200)->json())
            ->where('category', 'meeting')
            ->keyBy('source_id')->all();
    }

    public function test_faculty_uses_meeting_zone_when_the_utc_date_is_still_yesterday(): void
    {
        $this->freezeUtc('2027-03-10 20:00:00'); // = 2027-03-11 01:30 IST

        $yesterday = $this->meeting('2027-03-10 22:00:00');   // IST yesterday (UTC "later today")
        $earlierToday = $this->meeting('2027-03-11 00:45:00'); // passed 45 min ago
        $laterToday = $this->meeting('2027-03-11 10:00:00');
        $tomorrow = $this->meeting('2027-03-12 09:00:00');

        $dash = $this->facultyDashboard();
        $this->assertSame(2, $dash['stats']['meetings_today_count'], 'today = 11 Mar in IST: earlier-today and later-today');
        $this->assertSame(2, $dash['stats']['past_meetings_pending_count'], 'yesterday and earlier-today have passed');
        $this->assertEqualsCanonicalizing([$laterToday, $tomorrow], array_column($dash['upcoming_meetings'], 'id'));

        $over = $this->facultyDateOver();
        $this->assertTrue($over[$yesterday]);
        $this->assertTrue($over[$earlierToday]);
        $this->assertFalse($over[$laterToday]);
        $this->assertFalse($over[$tomorrow]);
    }

    public function test_faculty_same_day_earlier_and_later_meetings(): void
    {
        $this->freezeUtc('2027-03-11 06:30:00'); // = 2027-03-11 12:00 IST

        $earlierToday = $this->meeting('2027-03-11 09:00:00'); // UTC-based check would call this upcoming
        $laterToday = $this->meeting('2027-03-11 15:00:00');

        $dash = $this->facultyDashboard();
        $this->assertSame(2, $dash['stats']['meetings_today_count']);
        $this->assertSame(1, $dash['stats']['past_meetings_pending_count']);
        $this->assertSame([$laterToday], array_column($dash['upcoming_meetings'], 'id'));

        $over = $this->facultyDateOver();
        $this->assertTrue($over[$earlierToday]);
        $this->assertFalse($over[$laterToday]);
    }

    public function test_faculty_cannot_schedule_on_an_ist_past_date(): void
    {
        $this->freezeUtc('2027-03-10 20:00:00'); // UTC date 10 Mar, IST date 11 Mar

        $this->as('faculty')->postJson('/api/faculty/meetings', [
            'project_id' => $this->projectId,
            'title' => 'TZ faculty past',
            'scheduled_at' => '2027-03-10 23:00:00', // yesterday in IST, "today" in UTC
        ])->assertStatus(422);

        $this->as('faculty')->postJson('/api/faculty/meetings', [
            'project_id' => $this->projectId,
            'title' => 'TZ faculty today',
            'scheduled_at' => '2027-03-11 09:00:00',
        ])->assertStatus(201);
        $this->assertSame('2027-03-11 09:00:00', DB::table('meetings')
            ->where('title', 'TZ faculty today')->where('created_by', $this->facultyId)->value('scheduled_at'));
    }

    public function test_student_dashboard_and_calendar_use_meeting_zone(): void
    {
        $this->freezeUtc('2027-03-10 20:00:00'); // = 2027-03-11 01:30 IST

        $over24h = $this->meeting('2027-03-10 01:00:00');      // 24.5 h ago in IST
        $yesterday = $this->meeting('2027-03-10 22:00:00');    // 3.5 h ago
        $earlierToday = $this->meeting('2027-03-11 00:45:00');
        $laterToday = $this->meeting('2027-03-11 10:00:00');

        // Dashboard keeps its existing 24-hour grace window, now measured in IST.
        $upcoming = $this->studentDashboardUpcoming();
        $this->assertFalse($upcoming[$over24h]);
        $this->assertTrue($upcoming[$yesterday]);
        $this->assertTrue($upcoming[$earlierToday]);
        $this->assertTrue($upcoming[$laterToday]);

        // Calendar: overdue = scheduled on an earlier IST date; upcoming = today or later.
        $calendar = $this->studentCalendarMeetings();
        $this->assertTrue($calendar[$yesterday]['is_overdue']);
        $this->assertFalse($calendar[$yesterday]['is_upcoming']);
        $this->assertFalse($calendar[$earlierToday]['is_overdue']);
        $this->assertTrue($calendar[$earlierToday]['is_upcoming']);
        $this->assertSame('2027-03-11', $calendar[$laterToday]['date']);
        $this->assertSame('10:00 AM', $calendar[$laterToday]['time']);
    }

    public function test_postponed_meeting_moves_to_the_upcoming_category_everywhere(): void
    {
        $this->freezeUtc('2027-03-11 06:30:00'); // = 2027-03-11 12:00 IST

        $id = $this->meeting('2027-03-11 09:00:00'); // earlier today: minutes pending

        $before = $this->facultyDashboard();
        $this->assertSame(1, $before['stats']['past_meetings_pending_count']);
        $this->assertNotContains($id, array_column($before['upcoming_meetings'], 'id'));
        $this->assertTrue($this->facultyDateOver()[$id]);

        // Coordinator postpones it to later today (15:00 IST = 09:30 UTC).
        $this->as('coordinator')->postJson("/api/coordinator/meetings/{$id}/postpone", [
            'date' => '2027-03-11',
            'time' => '15:00',
            'reason' => 'Faculty unavailable in the morning',
        ])->assertStatus(200);
        $this->assertSame('2027-03-11 15:00:00', DB::table('meetings')->where('id', $id)->value('scheduled_at'));

        $after = $this->facultyDashboard();
        $this->assertSame(0, $after['stats']['past_meetings_pending_count']);
        $this->assertSame(1, $after['stats']['meetings_today_count']);
        $this->assertContains($id, array_column($after['upcoming_meetings'], 'id'));
        $this->assertFalse($this->facultyDateOver()[$id]);

        $this->assertTrue($this->studentDashboardUpcoming()[$id]);
        $calendar = $this->studentCalendarMeetings();
        $this->assertFalse($calendar[$id]['is_overdue']);
        $this->assertSame('03:00 PM', $calendar[$id]['time']);

        $listed = collect($this->as('coordinator')->getJson('/api/coordinator/meetings')->assertStatus(200)->json('data'))
            ->firstWhere('id', $id);
        $this->assertTrue($listed['is_rescheduled']);
        $this->assertSame('09:00 AM', $listed['original_time']);
        $this->assertSame('03:00 PM', $listed['time']);

        // Once 15:00 IST passes it becomes minutes pending again (but not before).
        $this->freezeUtc('2027-03-11 09:29:00'); // 14:59 IST
        $this->assertFalse($this->facultyDateOver()[$id]);
        $this->freezeUtc('2027-03-11 09:30:00'); // 15:00 IST
        $this->assertTrue($this->facultyDateOver()[$id]);
        $this->assertSame(1, $this->facultyDashboard()['stats']['past_meetings_pending_count']);
    }
}
