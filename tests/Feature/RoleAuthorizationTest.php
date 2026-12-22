<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RoleAuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        // Routes such as the grade template write files; keep them off the real disk.
        Storage::fake('local');

        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
            // Accept session-less tokens so the role gate is what decides.
            'mock_login.enabled' => true,
            'mock_login.student_enabled' => false,
        ]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function adminOnlyEndpoints(): array
    {
        $endpoints = [
            ['POST', '/api/students'],
            ['POST', '/api/students/restore'],
            ['DELETE', '/api/students/1'],
            ['GET', '/api/students/1/grades'],
            ['DELETE', '/api/students/1/grades'],
            ['GET', '/api/students/create-form-options'],
            ['GET', '/api/students/by-advisor'],
            ['GET', '/api/students/without-advisor'],
            ['PATCH', '/api/students/advisor'],
            ['GET', '/api/students/import/template'],
            ['POST', '/api/students/import'],
            ['GET', '/api/imports'],
            ['GET', '/api/imports/1/result'],
            ['GET', '/api/grades/import/template'],
            ['POST', '/api/grades/import'],
            ['GET', '/api/syncs'],
            ['GET', '/api/syncs/history'],
            ['GET', '/api/student-academic-period-sync/preview'],
            ['GET', '/api/student-academic-period-sync/history'],
            ['POST', '/api/student-academic-period-sync'],
            ['GET', '/api/academic-calendars'],
            ['POST', '/api/academic-calendars/sync'],
            ['GET', '/api/system-departments/all'],
            ['POST', '/api/system-departments/sync'],
            ['GET', '/api/system-faculties/all'],
            ['POST', '/api/system-faculties/sync'],
        ];

        foreach (['titles', 'admission-channels', 'high-schools', 'relationships', 'student-sub-statuses', 'note-types'] as $prefix) {
            $endpoints[] = ['POST', "/api/{$prefix}"];
            $endpoints[] = ['PUT', "/api/{$prefix}/1"];
            $endpoints[] = ['PATCH', "/api/{$prefix}/1"];
            $endpoints[] = ['PATCH', "/api/{$prefix}/1/status"];
        }

        $named = [];

        foreach ($endpoints as [$method, $uri]) {
            $named["{$method} {$uri}"] = [$method, $uri];
        }

        return $named;
    }

    #[DataProvider('adminOnlyEndpoints')]
    public function test_teacher_is_refused_on_admin_only_endpoints(string $method, string $uri): void
    {
        $this->withToken($this->token(['teacher']))
            ->json($method, $uri)
            ->assertForbidden()
            ->assertJsonPath('success', false);
    }

    #[DataProvider('adminOnlyEndpoints')]
    public function test_admin_passes_the_role_gate(string $method, string $uri): void
    {
        $status = $this->withToken($this->token(['teacher', 'admin'], 'admin'))
            ->json($method, $uri)
            ->getStatusCode();

        $this->assertNotSame(403, $status, "{$method} {$uri} refused an admin");
    }

    public function test_the_role_picked_in_the_web_app_decides_not_every_role_held(): void
    {
        // Logged in as admin, then switched to teacher in the header menu.
        $token = $this->token(['teacher', 'admin'], 'admin');

        $this->withToken($token)
            ->withHeader('X-Current-Role', 'teacher')
            ->postJson('/api/titles')
            ->assertForbidden();

        $this->withToken($token)
            ->withHeader('X-Current-Role', 'admin')
            ->postJson('/api/titles')
            ->assertUnprocessable();
    }

    public function test_switching_up_to_admin_works_without_a_new_token(): void
    {
        // Logged in as teacher, then switched to admin.
        $token = $this->token(['teacher', 'admin'], 'teacher');

        $this->withToken($token)->postJson('/api/titles')->assertForbidden();

        $this->withToken($token)
            ->withHeader('X-Current-Role', 'admin')
            ->postJson('/api/titles')
            ->assertUnprocessable();
    }

    public function test_a_role_the_user_does_not_hold_is_ignored(): void
    {
        $this->withToken($this->token(['teacher']))
            ->withHeader('X-Current-Role', 'admin')
            ->postJson('/api/titles')
            ->assertForbidden();
    }

    public function test_me_reports_the_role_picked_in_the_web_app(): void
    {
        $token = $this->token(['teacher', 'admin'], 'admin');

        $this->withToken($token)
            ->withHeader('X-Current-Role', 'teacher')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.current_role', 'teacher');

        $this->withToken($token)
            ->withHeader('X-Current-Role', 'student')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.current_role', 'admin');
    }

    public function test_teacher_cannot_update_a_student(): void
    {
        $token = $this->token(['teacher']);

        $this->withToken($token)->putJson('/api/students/1')->assertForbidden();
        $this->withToken($token)->patchJson('/api/students/1')->assertForbidden();
    }

    public function test_student_and_admin_pass_the_gate_on_student_update(): void
    {
        foreach ([['student'], ['admin']] as $roles) {
            $status = $this->withToken($this->token($roles))->patchJson('/api/students/1')->getStatusCode();

            $this->assertNotSame(403, $status, implode(',', $roles).' was refused');
        }
    }

    public function test_teacher_keeps_the_endpoints_their_pages_use(): void
    {
        $token = $this->token(['teacher']);

        foreach ([
            ['GET', '/api/students'],
            ['GET', '/api/students/1'],
            ['GET', '/api/notes'],
            ['POST', '/api/notes'],
            ['DELETE', '/api/notes/1'],
            ['GET', '/api/titles'],
            ['GET', '/api/note-types'],
        ] as [$method, $uri]) {
            $status = $this->withToken($token)->json($method, $uri)->getStatusCode();

            $this->assertNotSame(403, $status, "{$method} {$uri} refused a teacher");
        }
    }

    /**
     * @param  list<string>  $roles
     */
    private function token(array $roles, ?string $currentRole = null): string
    {
        return app(JwtIssuer::class)->issue([
            'nontri_id' => 'mock-user',
            'name' => 'Mock User',
            'role' => $roles,
            'current_role' => $currentRole ?? $roles[0],
            'department_id' => null,
            'faculty_id' => null,
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }
}
