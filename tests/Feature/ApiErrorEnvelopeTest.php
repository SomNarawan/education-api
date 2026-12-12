<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateJwt;
use App\Services\Auth\JwtIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * Every error from our API comes in the ApiResponse envelope with a Thai
 * message the web app can show as is; a server fault also carries the id
 * that tags the request's log lines.
 */
class ApiErrorEnvelopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false, 'jwt.secret' => 'test-jwt-secret', 'jwt.require_expiration' => true]);
    }

    public function test_validation_error_uses_the_envelope_and_the_first_field_message(): void
    {
        $response = $this->withToken($this->adminToken())->postJson('/api/notes', []);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['student_id', 'note_type_id']);

        $this->assertSame($response->json('errors.student_id.0'), $response->json('message'));
        $this->assertStringNotContainsString('more error', $response->json('message'));
    }

    public function test_unknown_route_answers_in_thai(): void
    {
        $this->withToken($this->adminToken())->getJson('/api/no-such-route')
            ->assertNotFound()
            ->assertExactJson([
                'success' => false,
                'message' => __('errors.http.404'),
                'errors' => null,
            ]);
    }

    public function test_server_fault_hides_the_exception_and_returns_the_request_id(): void
    {
        Route::middleware('api')->withoutMiddleware(AuthenticateJwt::class)
            ->get('/api/_test-fault', fn () => throw new RuntimeException('database password leaked'));

        $response = $this->getJson('/api/_test-fault');

        $response->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', __('errors.internal_server'));

        $requestId = $response->json('request_id');
        $this->assertIsString($requestId);
        $this->assertSame($requestId, $response->headers->get('X-Request-Id'));
        $this->assertStringNotContainsString('database password', $response->getContent());
    }

    public function test_portal_main_api_keeps_the_framework_error_format(): void
    {
        config(['portal_main_api.api_key' => 'test-key']);

        $response = $this->withHeader('X-API-Key', 'test-key')
            ->getJson('/api/portal-main-student/search-nontri-by-any');

        $response->assertUnprocessable()->assertJsonMissingPath('success');
    }

    private function adminToken(): string
    {
        return app(JwtIssuer::class)->issue([
            'role' => ['admin'],
            'current_role' => 'admin',
            'nontri_id' => 'admin',
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }
}
