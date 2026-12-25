<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StudentMockLoginTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
            'mock_login.enabled' => false,
            'mock_login.student_enabled' => true,
        ]);
    }

    public function test_student_switch_keeps_staff_mock_logins_closed(): void
    {
        $this->getJson('/api/mock-login/search')->assertNotFound();
        $this->get('/api/mock-login/system-teacher/fengame')->assertNotFound();
    }

    public function test_student_token_reaches_student_routes(): void
    {
        $this->withToken($this->token(['student']))->getJson('/api/me')->assertOk();
    }

    public function test_student_token_is_not_blocked_on_curriculum_lookups(): void
    {
        Http::fake();

        $token = $this->token(['student']);

        foreach (['/api/curriculum-categories'] as $uri) {
            $this->assertNotSame(403, $this->withToken($token)->getJson($uri)->getStatusCode());
        }
    }

    public function test_student_token_cannot_reach_staff_routes(): void
    {
        $token = $this->token(['student']);

        $this->withToken($token)->getJson('/api/syncs')->assertForbidden();
        $this->withToken($token)->postJson('/api/system-faculties/sync')->assertForbidden();
        $this->withToken($token)->postJson('/api/students/import')->assertForbidden();
        $this->withToken($token)->postJson('/api/students')->assertForbidden();
        $this->withToken($token)->deleteJson('/api/students/1')->assertForbidden();
        $this->withToken($token)->getJson('/api/students/by-advisor')->assertForbidden();
        $this->withToken($token)->patchJson('/api/students/advisor')->assertForbidden();
    }

    public function test_staff_token_without_a_session_is_refused(): void
    {
        $this->withToken($this->token(['admin']))->getJson('/api/me')->assertUnauthorized();
        $this->withToken($this->token(['teacher']))->getJson('/api/me')->assertUnauthorized();
        $this->withToken($this->token(['student', 'admin']))->getJson('/api/me')->assertUnauthorized();
    }

    public function test_student_token_is_refused_with_both_switches_off(): void
    {
        config(['mock_login.student_enabled' => false]);

        $this->withToken($this->token(['student']))->getJson('/api/me')->assertUnauthorized();
        $this->getJson('/api/mock-login/students/search')->assertNotFound();
    }

    public function test_staff_switch_keeps_every_route_open_for_local_development(): void
    {
        config(['mock_login.enabled' => true, 'mock_login.student_enabled' => false]);

        $this->withToken($this->token(['admin']))->getJson('/api/me')->assertOk();
        $this->withToken($this->token(['student']))->getJson('/api/me')->assertOk();
    }

    public function test_mock_login_grants_department_head_only_when_asked_and_never_in_production(): void
    {
        config(['mock_login.enabled' => true]);
        $this->app->instance('env', 'local');
        $this->getJson('/api/mock-login/search?q=mock-department-head')->assertOk()
            ->assertJsonPath('0.nontri_id', 'mock-department-head')
            ->assertJsonPath('0.is_department_head', true);
        $this->getJson('/api/mock-login/search?q=fengvry')->assertOk()->assertJsonPath('0.is_department_head', false);
        $token = $this->teacherLoginToken('fengvry');
        $this->withToken($token)->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.role', ['teacher', 'admin'])
            ->assertJsonPath('data.current_role', 'teacher')
            ->assertJsonPath('data.department_id', 1);
        $this->withToken($token)->getJson('/api/students/department-dashboard')->assertForbidden();
        $this->withToken($token)->getJson('/api/students/department-dashboard/options')->assertForbidden();

        $head = $this->teacherLoginToken('mock-teacher?department_head=1');
        $this->withToken($head)->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.role', ['teacher', 'department_head'])
            ->assertJsonPath('data.current_role', 'teacher');
        $this->assertNotSame(403, $this->withToken($head)->getJson('/api/students/department-dashboard/options')->status());

        $this->withToken($this->teacherLoginToken('mock-department-head'))->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.role', ['teacher', 'department_head']);

        $this->withToken($this->teacherLoginToken('fengvry?admin=1&department_head=1'))->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.role', ['teacher', 'admin', 'department_head']);

        $this->app->instance('env', 'production');
        $this->withToken($this->teacherLoginToken('mock-teacher?department_head=1'))->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.role', ['teacher']);
        $this->withToken($this->teacherLoginToken('fengvry?department_head=1'))->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.role', ['teacher', 'admin']);
        $this->withToken($this->teacherLoginToken('mock-department-head'))->getJson('/api/me')->assertOk()
            ->assertJsonPath('data.role', ['teacher']);
    }

    private function teacherLoginToken(string $teacher): string
    {
        $response = $this->get('/api/mock-login/system-teacher/'.$teacher)->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query['token'];
    }

    /**
     * @param  list<string>  $roles
     */
    private function token(array $roles): string
    {
        return app(JwtIssuer::class)->issue([
            'nontri_id' => '6500000001',
            'name' => 'Mock User',
            'role' => $roles,
            'current_role' => $roles[0],
            'department_id' => null,
            'faculty_id' => null,
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }
}
