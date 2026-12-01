<?php

namespace Tests\Feature;

use App\Auth\AuthContext;
use App\Auth\StudentAccess;
use App\Models\Student;
use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\TestCase;

class StudentAccessTest extends TestCase
{
    use BuildsSchoolRecords;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
            'mock_login.enabled' => true,
            'mock_login.student_enabled' => false,
        ]);

        $this->seedMasterData();

        // Faculty 1: departments 10 and 11. Faculty 2: department 20, inactive:
        // a closed department must not hide its students.
        $this->insertDepartment(10, 1);
        $this->insertDepartment(11, 1);
        $this->insertDepartment(20, 2, ['status' => 'inactive']);
        $this->insertStudent(['id' => 1, 'student_code' => '6500000001', 'teacher_id' => 'advisor', 'system_department_id' => 10]);
        $this->insertStudent(['id' => 2, 'student_code' => '6500000002', 'teacher_id' => null, 'system_department_id' => 11]);
        $this->insertStudent(['id' => 3, 'student_code' => '6500000003', 'teacher_id' => 'advisor', 'system_department_id' => 20]);
        $this->insertStudent(['id' => 4, 'student_code' => '6500000004', 'teacher_id' => null, 'system_department_id' => 20]);
    }

    public function test_admin_sees_every_student(): void
    {
        $this->actAs(['role' => ['admin'], 'nontri_id' => 'admin']);

        $this->assertSame([1, 2, 3, 4], $this->visibleIds());
        $this->assertTrue($this->access()->canUpdate(Student::find(4)));
    }

    public function test_teacher_sees_their_faculty_and_advisees(): void
    {
        $this->actAs(['role' => ['teacher'], 'nontri_id' => 'advisor', 'faculty_id' => 1, 'department_id' => 10]);

        // Faculty 1 (ids 1, 2) plus advisee 3 from another faculty.
        $this->assertSame([1, 2, 3], $this->visibleIds());
        $this->assertTrue($this->access()->canView(Student::find(2)));
        $this->assertFalse($this->access()->canView(Student::find(4)));
        $this->assertFalse($this->access()->canUpdate(Student::find(1)));
    }

    public function test_teacher_without_scope_claims_sees_nobody(): void
    {
        $this->actAs(['role' => ['teacher']]);

        $this->assertSame([], $this->visibleIds());
    }

    public function test_student_sees_only_themselves(): void
    {
        $this->actAs(['role' => ['student'], 'nontri_id' => '6500000002']);

        $this->assertSame([2], $this->visibleIds());
        $this->assertTrue($this->access()->canUpdate(Student::find(2)));
        $this->assertFalse($this->access()->canView(Student::find(1)));
        $this->assertFalse($this->access()->canUpdate(Student::find(1)));
    }

    public function test_student_cannot_read_another_students_files(): void
    {
        $token = $this->token(['role' => ['student'], 'nontri_id' => '6500000002']);

        foreach (['enrollments', 'enrollment-statuses', 'performance-summary'] as $path) {
            $this->withToken($token)
                ->getJson("/api/students/1/{$path}")
                ->assertForbidden();
        }
    }

    public function test_teacher_cannot_read_files_of_another_faculty(): void
    {
        $token = $this->token(['role' => ['teacher'], 'nontri_id' => 't', 'faculty_id' => 1]);

        $this->withToken($token)->getJson('/api/students/4/enrollments')->assertForbidden();
        $this->withToken($token)->getJson('/api/students/999/enrollments')->assertNotFound();
    }

    public function test_student_reads_own_files_by_id(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('data/enrollments/6500000002.json', '[{"course_code":"01417167"}]');

        $this->withToken($this->token(['role' => ['student'], 'nontri_id' => '6500000002', 'student_id' => 2]))
            ->getJson('/api/students/2/enrollments')
            ->assertOk()
            ->assertJsonPath('data.student_code', '6500000002')
            ->assertJsonPath('data.enrollment.0.course_code', '01417167');
    }

    public function test_student_token_and_me_carry_the_students_id(): void
    {
        config(['mock_login.student_enabled' => true, 'mock_login.student_frontend_url' => 'http://web.test']);

        $location = $this->get('/api/mock-login/student/6500000002')->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->withToken($query['token'])
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.nontri_id', '6500000002')
            ->assertJsonPath('data.student_id', 2);
    }

    public function test_student_cannot_update_another_student(): void
    {
        $this->withToken($this->token(['role' => ['student'], 'nontri_id' => '6500000002']))
            ->patchJson('/api/students/1', [])
            ->assertForbidden();
    }

    public function test_notes_are_closed_to_students(): void
    {
        $this->withToken($this->token(['role' => ['student'], 'nontri_id' => '6500000001']))
            ->getJson('/api/notes?student_id=1')
            ->assertForbidden();
    }

    public function test_teacher_cannot_read_notes_of_another_faculty(): void
    {
        $this->withToken($this->token(['role' => ['teacher'], 'nontri_id' => 't', 'faculty_id' => 1]))
            ->getJson('/api/notes?student_id=4')
            ->assertForbidden();
    }

    public function test_only_the_author_or_an_admin_deletes_a_note(): void
    {
        DB::table('notes')->insert([
            'id' => 1, 'student_id' => 1, 'note_type_id' => 1, 'created_by' => 'author', 'created_at' => now(),
        ]);

        $this->withToken($this->token(['role' => ['teacher'], 'nontri_id' => 'someone-else', 'faculty_id' => 1]))
            ->deleteJson('/api/notes/1')
            ->assertForbidden();
        $this->assertNull(DB::table('notes')->where('id', 1)->value('deleted_at'));

        $this->withToken($this->token(['role' => ['teacher'], 'nontri_id' => 'author', 'faculty_id' => 1]))
            ->deleteJson('/api/notes/1')
            ->assertOk();
        $this->assertNotNull(DB::table('notes')->where('id', 1)->value('deleted_at'));
    }

    public function test_teacher_must_name_a_student_for_grade_calculation_history(): void
    {
        $token = $this->token(['role' => ['teacher'], 'nontri_id' => 't', 'faculty_id' => 1]);

        $this->withToken($token)->getJson('/api/grade-calculations')->assertUnprocessable();
        $this->withToken($token)->getJson('/api/grade-calculations?student_id=4')->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function actAs(array $claims): void
    {
        $claims['current_role'] ??= $claims['role'][0];
        request()->attributes->set(AuthContext::class, AuthContext::fromClaims($claims));
    }

    private function access(): StudentAccess
    {
        return app(StudentAccess::class);
    }

    /**
     * @return list<int>
     */
    private function visibleIds(): array
    {
        return $this->access()->scopeVisible(Student::query())->orderBy('id')->pluck('id')->all();
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function token(array $claims): string
    {
        return app(JwtIssuer::class)->issue($claims + [
            'current_role' => $claims['role'][0],
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }
}
