<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

/**
 * Syncing sets each studying student's study year (from the entry year) and
 * term (from the calendar of the reference date), one history row per
 * calendar (Thai and international).
 */
class StudentAcademicPeriodSyncTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    private const URL = '/api/student-academic-period-sync';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true]);
        $this->seedMasterData();

        Storage::disk('local')->put('data/academic_calendars/2026.json', json_encode([
            'academicYear' => 2026,
            'terms' => [
                ['code' => 'first', 'nameTh' => 'ภาคต้น', 'curriculum' => 'thai', 'startDate' => '2026-06-22', 'endDate' => '2026-11-02'],
                ['code' => 'second', 'nameTh' => 'ภาคปลาย', 'curriculum' => 'thai', 'startDate' => '2026-11-23', 'endDate' => '2027-03-29'],
                ['code' => 'summer', 'nameTh' => 'ภาคฤดูร้อน', 'curriculum' => 'thai', 'startDate' => '2027-04-19', 'endDate' => '2027-06-01'],
                ['code' => 'first', 'nameTh' => 'ภาคต้น', 'curriculum' => 'international', 'startDate' => '2026-08-03', 'endDate' => '2026-12-14'],
                ['code' => 'second', 'nameTh' => 'ภาคปลาย', 'curriculum' => 'international', 'startDate' => '2027-01-04', 'endDate' => '2027-05-10'],
            ],
        ]));
    }

    public function test_it_moves_studying_students_to_the_term_of_the_reference_date(): void
    {
        $thai = $this->insertStudent(['student_code' => '6600000001', 'entry_year' => 2024]);
        $international = $this->insertStudent(['student_code' => '6600000002', 'entry_year' => 2025, 'is_international' => true]);
        $graduated = $this->insertStudent(['student_code' => '6600000003', 'entry_year' => 2020, 'student_status_id' => 2]);
        $futureEntry = $this->insertStudent(['student_code' => '6600000004', 'entry_year' => 2027]);

        $this->sync('2026-12-14')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertStudent($thai, 3, 2, 'ปีที่ 3 ภาคปลาย');
        $this->assertStudent($international, 2, 1, 'ปีที่ 2 ภาคต้น');
        $this->assertStudent($graduated, null, null, null);
        $this->assertStudent($futureEntry, null, null, null);

        $history = DB::table('student_academic_period_syncs')->orderBy('id')->get();
        $this->assertSame([0, 1], $history->pluck('is_international')->map(fn ($value) => (int) $value)->all());
        $this->assertSame(['partial', 'success'], $history->pluck('status')->all());
        $this->assertSame([1, 1], $history->pluck('updated_count')->map(fn ($value) => (int) $value)->all());
        $this->assertSame(1, (int) $history[0]->failed_count);
        $this->assertSame('ปีการศึกษาที่เข้าไม่ถูกต้อง 1 คน: 6600000004 (ปีที่เข้า 2570)', $history[0]->error_message);
        $this->assertNull($history[1]->error_message);
    }

    public function test_a_break_keeps_the_term_before_it_and_a_second_run_changes_nothing(): void
    {
        $thai = $this->insertStudent(['student_code' => '6600000001', 'entry_year' => 2026]);

        $this->sync('2026-11-10')->assertOk();
        $this->assertStudent($thai, 1, 1, 'ปีที่ 1 ภาคต้น');

        $this->sync('2026-11-10')->assertOk();
        $last = DB::table('student_academic_period_syncs')->where('is_international', false)->latest('id')->first();
        $this->assertSame([0, 1], [(int) $last->updated_count, (int) $last->skipped_count]);
    }

    public function test_a_date_without_a_calendar_changes_no_student(): void
    {
        $thai = $this->insertStudent(['student_code' => '6600000001', 'entry_year' => 2026, 'study_year' => 1, 'study_semester' => 3, 'study_period' => 'ปีที่ 1 ภาคฤดูร้อน']);

        $this->sync('2027-06-10')->assertOk();

        $this->assertStudent($thai, 1, 3, 'ปีที่ 1 ภาคฤดูร้อน');
        $this->assertSame('failed', DB::table('student_academic_period_syncs')->where('is_international', false)->value('status'));
    }

    private function assertStudent(int $id, ?int $year, ?int $semester, ?string $period): void
    {
        $row = DB::table('students')->where('id', $id)->first(['study_year', 'study_semester', 'study_period']);
        $this->assertSame(
            [$year, $semester, $period],
            [$row->study_year === null ? null : (int) $row->study_year, $row->study_semester === null ? null : (int) $row->study_semester, $row->study_period],
        );
    }

    private function sync(string $date): TestResponse
    {
        $token = app(JwtIssuer::class)->issue([
            'role' => ['admin'], 'current_role' => 'admin', 'nontri_id' => 'admin',
            'iat' => time(), 'exp' => time() + 3600,
        ]);

        return $this->withToken($token)->postJson(self::URL, ['reference_date' => $date]);
    }
}
