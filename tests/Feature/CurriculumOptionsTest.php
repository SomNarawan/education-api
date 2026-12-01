<?php

namespace Tests\Feature;

use App\Contracts\CmisApi;
use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The curriculum options offer published and archived curriculums: students
 * of an archived curriculum still need advisors and grades.
 */
class CurriculumOptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_published_and_archived_curriculums_are_offered(): void
    {
        config([
            'jwt.secret' => 'test-jwt-secret',
            'jwt.require_expiration' => true,
            'mock_login.enabled' => true,
        ]);

        $this->mock(CmisApi::class)->shouldReceive('getCurriculums')->andReturn([
            ['id' => 1, 'code' => 'CUR-PUBLISHED', 'status' => 'published'],
            ['id' => 2, 'code' => 'CUR-ARCHIVED', 'status' => 'archived'],
            ['id' => 3, 'code' => 'CUR-DRAFT', 'status' => 'draft'],
            ['id' => 4, 'code' => 'CUR-NO-STATUS'],
        ]);

        $token = app(JwtIssuer::class)->issue([
            'role' => ['admin'],
            'current_role' => 'admin',
            'nontri_id' => 'admin',
            'iat' => time(),
            'exp' => time() + 3600,
        ]);

        $this->withToken($token)
            ->getJson('/api/list-of-values/curriculums')
            ->assertOk()
            ->assertJsonPath('data.*.name_th', ['CUR-PUBLISHED', 'CUR-ARCHIVED']);
    }
}
