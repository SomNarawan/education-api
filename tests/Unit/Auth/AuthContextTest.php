<?php

namespace Tests\Unit\Auth;

use App\Auth\AuthContext;
use PHPUnit\Framework\TestCase;

class AuthContextTest extends TestCase
{
    public function test_reads_claims(): void
    {
        $auth = AuthContext::fromClaims([
            'role' => ['teacher', 'admin'],
            'current_role' => 'teacher',
            'nontri_id' => ' fengxyz ',
            'department_id' => '12',
            'faculty_id' => 3,
        ]);

        $this->assertSame(['teacher', 'admin'], $auth->roles);
        $this->assertTrue($auth->isTeacher());
        $this->assertFalse($auth->isAdmin());
        $this->assertSame('fengxyz', $auth->nontriId);
        $this->assertSame('fengxyz', $auth->actor);
        $this->assertSame(12, $auth->departmentId);
        $this->assertSame(3, $auth->facultyId);
        $this->assertNull($auth->studentCode());
    }

    public function test_current_role_must_be_one_the_user_holds(): void
    {
        $auth = AuthContext::fromClaims(['role' => ['teacher'], 'current_role' => 'admin']);

        $this->assertNull($auth->currentRole);
        $this->assertFalse($auth->actsAs(['admin', 'teacher']));
    }

    public function test_student_code_is_the_students_nontri_id(): void
    {
        $auth = AuthContext::fromClaims([
            'role' => 'student',
            'current_role' => 'student',
            'nontri_id' => '6520500001',
            'student_id' => 42,
        ]);

        $this->assertSame('6520500001', $auth->studentCode());
        $this->assertSame(42, $auth->studentId);
    }

    public function test_actor_falls_back_through_claims(): void
    {
        $this->assertSame('sub-1', AuthContext::fromClaims(['sub' => 'sub-1', 'name' => 'A'])->actor);
        $this->assertSame('unknown', AuthContext::fromClaims([])->actorOr('unknown'));
        $this->assertSame(150, mb_strlen(AuthContext::fromClaims(['nontri_id' => str_repeat('ก', 200)])->actorOr('x')));
    }
}
