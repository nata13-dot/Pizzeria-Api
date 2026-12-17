<?php

use App\Exceptions\ApiErrorRenderer;
use App\Exceptions\BusinessRuleException;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\RequirePermission;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v2',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'permission' => RequirePermission::class,
            'active' => EnsureActiveUser::class,
        ]);
        $middleware->throttleApi('120,1');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);
        // Las reglas de negocio son respuestas normales, no fallas: no van al log.
        $exceptions->dontReport([BusinessRuleException::class]);
        $exceptions->render(fn (Throwable $e, $request) => app(ApiErrorRenderer::class)->render($e, $request));
    })->create();
