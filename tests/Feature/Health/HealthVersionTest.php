<?php

namespace Tests\Feature\Health;

use App\Services\Health\DeployedVersion;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HealthVersionTest extends TestCase
{
    public function test_health_shows_the_running_version_without_a_token(): void
    {
        Http::fake();
        config(['app.version' => '9.8.7']);

        $this->getJson('/api/health')
            ->assertJsonPath('version', '9.8.7')
            ->assertJsonPath('commit', app(DeployedVersion::class)->commit());
    }
}
