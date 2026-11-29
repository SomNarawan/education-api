<?php

namespace App\Providers;

use App\Auth\AuthContext;
use App\Contracts\CmisApi;
use App\Services\External\CmisService;
use App\Services\Health\QueueWorkerHeartbeat;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CmisApi::class, CmisService::class);

        // Read from the current request each time: AuthenticateJwt sets it
        // after the container may already have been asked for one.
        $this->app->bind(AuthContext::class, fn ($app) => AuthContext::fromRequest($app['request']));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::listen(function ($query) {

            Log::info('SQL : '.$query->sql);

            Log::info('Bindings : ', $query->bindings);

            Log::info('Time : '.$query->time.' ms');
        });

        Event::listen(DiagnosingHealth::class, function (): void {
            DB::connection()->getPdo();
        });

        // Fired on every queue:work loop; /api/health reads it to see the worker is alive.
        Event::listen(Looping::class, function (): void {
            QueueWorkerHeartbeat::beat();
        });
    }
}
