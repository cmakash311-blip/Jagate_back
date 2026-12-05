<?php

use App\Core\Exceptions\TenantContextMissingException;
use App\Core\Middleware\EnsurePlatformAdmin;
use App\Core\Middleware\EnsurePlatformPermission;
use App\Core\Middleware\EnsureSocietyAdmin;
use App\Core\Middleware\EnsureSocietyContext;
use App\Core\Middleware\EnsureSocietyPermission;
use App\Core\Middleware\SecurityHeadersMiddleware;
use App\Core\Support\ApiResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->statefulApi();

        $middleware->append(SecurityHeadersMiddleware::class);

        $middleware->alias([
            'platform.admin' => EnsurePlatformAdmin::class,
            'platform.permission' => EnsurePlatformPermission::class,
            'society.context' => EnsureSocietyContext::class,
            'society.admin' => EnsureSocietyAdmin::class,
            'society.permission' => EnsureSocietyPermission::class,
        ]);

        // Ensure TenantContext is populated AFTER auth:sanctum and BEFORE SubstituteBindings runs route-model binding.
        $middleware->prependToPriorityList(
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            EnsureSocietyContext::class,
        );

        // Ensure tenant context is resolved BEFORE route model binding (SubstituteBindings)
        // so BelongsToSociety global scope works transparently on bound models.
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureSocietyAdmin::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, EnsureSocietyContext::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error(
                    $e->getMessage() ?: 'Validation failed.',
                    422,
                    'VALIDATION_ERROR',
                    $e->errors()
                );
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('Unauthenticated.', 401, 'UNAUTHENTICATED');
            }
        });

        $exceptions->render(function (ModelNotFoundException|NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('Resource not found.', 404, 'NOT_FOUND');
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('Too many requests. Please try again shortly.', 429, 'RATE_LIMITED');
            }
        });

        $exceptions->render(function (TenantContextMissingException $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiResponse::error('Active society context is required.', 403, 'TENANT_CONTEXT_MISSING');
            }
        });
    })->create();
