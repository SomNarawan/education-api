<?php

use App\Helpers\ApiResponse;
use App\Helpers\UserMessage;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\EnsureMockLoginEnabled;
use App\Http\Middleware\EnsureRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prependToGroup('api', AssignRequestId::class);
        $middleware->appendToGroup('api', AuthenticateJwt::class);
        $middleware->alias([
            'role' => EnsureRole::class,
            'mock_login' => EnsureMockLoginEnabled::class,
        ]);

        // Apache on the host forwards to the container, so every request comes
        // from a private Docker address. Take the client IP from X-Forwarded-For
        // so per-IP throttles (portal-login) count each user, not the proxy.
        // Host and scheme headers stay untrusted to keep generated URLs as-is.
        $middleware->trustProxies(
            at: ['127.0.0.1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API clients such as Portal Main call without `Accept: application/json`;
        // without this, a failed validation redirects (302) instead of answering 422.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        // Our own API answers every error in the ApiResponse envelope with a
        // Thai message. Portal Main's endpoints keep the framework's format,
        // which that external client was built against.
        $usesApiEnvelope = fn (Request $request): bool => $request->is('api/*')
            && ! $request->is('api/portal-main-student/*');

        $exceptions->render(function (ValidationException $exception, Request $request) use ($usesApiEnvelope) {
            if (! $usesApiEnvelope($request)) {
                return null;
            }

            $errors = $exception->errors();
            $firstMessage = collect($errors)->flatten()->first();

            return ApiResponse::error(
                is_string($firstMessage) ? $firstMessage : __('errors.validation_failed'),
                $exception->status,
                $errors,
                'VALIDATION_FAILED',
            );
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) use ($usesApiEnvelope) {
            if (! $usesApiEnvelope($request)) {
                return null;
            }

            $status = $exception->getStatusCode();
            $message = $exception->getMessage();

            // Messages the app passes to abort() are Thai (from lang/th); the
            // framework's own ("No query results for model ...", "The route
            // ... could not be found.") are English and are replaced.
            if (! UserMessage::isForUsers($message)) {
                $message = Lang::has("errors.http.{$status}")
                    ? __("errors.http.{$status}")
                    : ($status >= 500 ? __('errors.internal_server') : __('errors.http.400'));
            }

            $response = ApiResponse::error($message, $status);
            $response->headers->add($exception->getHeaders());

            return $response;
        });

        $exceptions->render(function (Throwable $exception, Request $request) use ($usesApiEnvelope) {
            if (! $usesApiEnvelope($request) || config('app.debug')) {
                return null;
            }

            return ApiResponse::error();
        });
    })->create();
