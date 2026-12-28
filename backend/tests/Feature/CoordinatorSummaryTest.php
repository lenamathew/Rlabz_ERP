<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * GET /api/coordinator/summary — global dashboard totals shared by Coordinator
 * Overview, Reports and the Projects page. Runs against a real database that
 * already holds other projects, so count assertions compare before/after deltas
 * for the fixtures created here.
 */
class CoordinatorSummaryTest extends TestCase
{
    private const PASSWORD = 'summarypass123';

    private array $userIds = [];
    private array $projectIds = [];
    private array $auth = [];
    private int $coordinatorId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coordinatorId = $this->makeUser('coordinator');
        $token = $this->postJson('/api/auth/login', [
            'email' => DB::table('users')->where('id', $this->coordinatorId)->value('email'),
            'password' => self::PASSWORD,
        ])->assertStatus(200)->json('access_token');
        $this->auth = ['Authorization' => 'Bearer ' . $token];
    }

    protected function tearDown(): void
    {
        if ($this->projectIds) {
            $moduleIds = DB::table('modules')->whereIn('project_id', $this->projectIds)->pluck('id');
            DB::table('tasks')->whereIn('module_id', $moduleIds)->delete();
            DB::table('module_student')->whereIn('module_id', $moduleIds)->delete();
            DB::table('modules')->whereIn('id', $moduleIds)->delete();
            DB::table('project_student')->whereIn('project_id', $this->projectIds)->delete();
            DB::table('projects')->whereIn('id', $this->projectIds)->delete();
        }
        if ($this->userIds) {
            DB::table('users')->whereIn('id', $this->userIds)->delete();
        }
        parent::tearDown();
    }

    private function makeUser(string $role): int
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'Summary Test ' . ucfirst($role),
            'email' => 'summarytest_' . $role . '_' . uniqid() . '@rajagiri.edu',
            'password' => Hash::make(self::PASSWORD),
            'role' => $role,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->userIds[] = $id;
        return $id;
    }

    private function makeProject(string $status, string $priority = 'normal'): int
    {
        $id = DB::table('projects')->insertGetId([
            'title' => 'AUTOMATED_TEST_SUMMARY_' . uniqid(),
            'priority' => $priority,
            'status' => $status,
            'created_by' => $this->coordinatorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->projectIds[] = $id;
        return $id;
    }

    private function makeModule(int $projectId): int
    {
        return DB::table('modules')->insertGetId([
            'project_id' => $projectId,
            'module_name' => 'Summary test module',
            'created_by' => $this->coordinatorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeTasks(int $moduleId, int $completed, int $open): void
    {
        foreach (array_merge(array_fill(0, $completed, 'completed'), array_fill(0, $open, 'in_progress')) as $status) {
            DB::table('tasks')->insert([
                'module_id' => $moduleId,
                'title' => 'Summary test task',
                'status' => $status,
                'created_by' => $this->coordinatorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function onProject(int $studentId, int $projectId): void
    {
        DB::table('project_student')->insert([
            'project_id' => $projectId,
            'student_id' => $studentId,
            'role' => 'developer',
            'assigned_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function onModule(int $studentId, int $moduleId): void
    {
        DB::table('module_student')->insert([
            'module_id' => $moduleId,
            'student_id' => $studentId,
            'assigned_date' => now()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function summary(): array
    {
        return $this->withHeaders($this->auth)->getJson('/api/coordinator/summary')
            ->assertStatus(200)
            ->json('data');
    }

    /** Independent re-statement of the agreed Average Progress definition. */
    private function expectedAverageProgress(): int
    {
        $percents = [];
        foreach (DB::table('projects')->where('status', 'in_progress')->pluck('id') as $projectId) {
            $moduleIds = DB::table('modules')->where('project_id', $projectId)->pluck('id');
            $total = DB::table('tasks')->whereIn('module_id', $moduleIds)->count();
            $done = DB::table('tasks')->whereIn('module_id', $moduleIds)->where('status', 'completed')->count();
            $percents[] = $total > 0 ? ($done / $total) * 100 : 0;
        }
        return $percents ? (int) round(array_sum($percents) / count($percents)) : 0;
    }

    public function test_summary_counts_follow_the_agreed_definitions(): void
    {
        $before = $this->summary();

        $s1 = $this->makeUser('student');
        $s2 = $this->makeUser('student');
        $s3 = $this->makeUser('student');
        $s4 = $this->makeUser('student');

        // In progress, 1 of 4 tasks completed (25%).
        $p1 = $this->makeProject('in_progress');
        $m1 = $this->makeModule($p1);
        $this->makeTasks($m1, 1, 3);
        // In progress, no tasks (counts as 0%).
        $p2 = $this->makeProject('in_progress');
        // Closed + urgent: counted as closed, NOT as an open urgent project.
        $p3 = $this->makeProject('closed', 'urgent');
        // Proposed + urgent: counted as proposed and as an open urgent project.
        $this->makeProject('proposed', 'urgent');

        $this->onProject($s1, $p1);
        $this->onModule($s1, $m1);   // same student via the module: still one student
        $this->onProject($s2, $p2);
        $this->onProject($s2, $p3);  // also on a closed project: still one student
        $this->onProject($s3, $p3);  // only on a closed project: not counted
        $this->onModule($s4, $m1);   // only via a module of an in-progress project: counted

        $after = $this->summary();

        $this->assertSame($before['total_projects'] + 4, $after['total_projects']);
        $this->assertSame($before['in_progress'] + 2, $after['in_progress']);
        $this->assertSame($before['proposed'] + 1, $after['proposed']);
        $this->assertSame($before['closed'] + 1, $after['closed']);
        $this->assertSame($before['urgent_open'] + 1, $after['urgent_open']);
        $this->assertSame($before['students_assigned'] + 3, $after['students_assigned']);
        $this->assertSame($before['in_progress_without_tasks'] + 1, $after['in_progress_without_tasks']);
        $this->assertSame($this->expectedAverageProgress(), $after['average_progress']);
    }

    public function test_totals_match_the_whole_projects_table_not_a_page(): void
    {
        $data = $this->summary();

        $this->assertSame(DB::table('projects')->count(), $data['total_projects']);
        $this->assertSame(DB::table('projects')->where('status', 'in_progress')->count(), $data['in_progress']);
        $this->assertSame(DB::table('projects')->where('status', 'proposed')->count(), $data['proposed']);
        $this->assertSame(DB::table('projects')->whereIn('status', ['closed', 'completed'])->count(), $data['closed']);
        $this->assertSame(
            DB::table('projects')->where('priority', 'urgent')->whereNotIn('status', ['closed', 'completed'])->count(),
            $data['urgent_open']
        );
        $this->assertSame($this->expectedAverageProgress(), $data['average_progress']);
        $this->assertGreaterThanOrEqual(0, $data['average_progress']);
        $this->assertLessThanOrEqual(100, $data['average_progress']);
    }

    public function test_average_progress_ignores_projects_that_are_not_in_progress(): void
    {
        $before = $this->summary();

        // A closed project with every task completed and a proposed project with
        // none must not move the average or the in-progress counts.
        $closed = $this->makeProject('closed');
        $this->makeTasks($this->makeModule($closed), 3, 0);
        $this->makeProject('proposed');

        $after = $this->summary();

        $this->assertSame($before['average_progress'], $after['average_progress']);
        $this->assertSame($before['in_progress'], $after['in_progress']);
        $this->assertSame($before['in_progress_without_tasks'], $after['in_progress_without_tasks']);
    }

    public function test_summary_requires_coordinator_access(): void
    {
        $this->getJson('/api/coordinator/summary')->assertStatus(401);

        $studentId = $this->makeUser('student');
        $token = $this->postJson('/api/auth/login', [
            'email' => DB::table('users')->where('id', $studentId)->value('email'),
            'password' => self::PASSWORD,
        ])->assertStatus(200)->json('access_token');

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->getJson('/api/coordinator/summary')
            ->assertStatus(403);
    }

    public function test_project_list_pages_cover_every_project_exactly_once(): void
    {
        // Several projects with an identical created_at, which made page
        // boundaries unstable before the id tie-breaker was added.
        $stamp = now()->subYears(5);
        for ($i = 0; $i < 3; $i++) {
            $id = $this->makeProject('proposed');
            DB::table('projects')->where('id', $id)->update(['created_at' => $stamp]);
        }

        $seen = [];
        $page = 1;
        do {
            $body = $this->withHeaders($this->auth)
                ->getJson('/api/coordinator/projects?per_page=7&page=' . $page)
                ->assertStatus(200)
                ->json();
            foreach ($body['data'] as $project) {
                $seen[] = $project['id'];
            }
            $lastPage = $body['pagination']['last_page'];
            $page++;
        } while ($page <= $lastPage);

        $this->assertSame(count($seen), count(array_unique($seen)), 'A project appeared on more than one page.');
        $this->assertEqualsCanonicalizing(DB::table('projects')->pluck('id')->all(), $seen);
    }
}
