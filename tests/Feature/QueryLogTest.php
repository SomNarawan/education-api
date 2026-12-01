<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class QueryLogTest extends TestCase
{
    public function test_queries_are_not_logged_by_default(): void
    {
        Log::spy();

        DB::select('select ? as id_card', ['1103700000001']);

        Log::shouldNotHaveReceived('debug');
        Log::shouldNotHaveReceived('info');
    }

    public function test_enabled_query_log_leaves_out_the_bound_values(): void
    {
        config(['logging.log_queries' => true]);
        (new AppServiceProvider($this->app))->boot();
        Log::spy();

        DB::select('select ? as id_card', ['1103700000001']);

        Log::shouldHaveReceived('debug')->withArgs(
            fn (string $message, array $context) => $message === 'SQL'
                && $context['sql'] === 'select ? as id_card'
                && ! str_contains(json_encode($context), '1103700000001'),
        )->once();
    }
}
