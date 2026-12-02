<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\CorsMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //CORS Middleware
        $middleware->append(CorsMiddleware::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\ActivityLogMiddleware::class);
        $middleware->alias([
            'sanctum.type' => \App\Http\Middleware\SanctumTypeMiddleware::class,
            'perm' => \App\Http\Middleware\PermissionMiddleware::class,
            'store.scope' => \App\Http\Middleware\EnsureSellerOwnsRouteModels::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
