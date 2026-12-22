<?php

namespace Tests\Feature;

use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each endpoint that validates through a FormRequest refuses bad input with
 * the field's error, which also proves its request class resolves.
 */
class FormRequestValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true]);
    }

    public static function invalidRequests(): array
    {
        $statusUpdates = [];

        foreach (['titles', 'admission-channels', 'high-schools', 'relationships', 'student-sub-statuses', 'note-types'] as $resource) {
            $statusUpdates["{$resource} status"] = ['PATCH', "/api/{$resource}/1/status", ['status' => 'unknown'], 'status'];
        }

        return $statusUpdates + [
            'import history type' => ['GET', '/api/imports', [], 'type'],
            'sync status' => ['GET', '/api/syncs?status=unknown', [], 'status'],
            'sync history page size' => ['GET', '/api/syncs/history?per_page=101', [], 'per_page'],
            'curriculum categories plan' => ['GET', '/api/curriculum-categories', [], 'study_plan_id'],
            'advisor summary teacher' => ['GET', '/api/students/advisor-summary?teacher_id='.str_repeat('x', 51), [], 'teacher_id'],
            'students without advisor plan' => ['GET', '/api/students/without-advisor', [], 'study_plan_id'],
        ];
    }

    #[DataProvider('invalidRequests')]
    public function test_bad_input_is_refused_with_the_field_error(string $method, string $uri, array $body, string $field): void
    {
        $token = app(JwtIssuer::class)->issue([
            'role' => ['admin'],
            'current_role' => 'admin',
            'nontri_id' => 'admin',
            'iat' => time(),
            'exp' => time() + 3600,
        ]);

        $this->withToken($token)->json($method, $uri, $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    }
}
