<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // ngrok'un arkasında https şeması ve gerçek istemci IP'si X-Forwarded-* header'larından okunsun.
        // Üretimde '*' yerine sunucunun proxy adresi yazılmalı.
        $middleware->trustProxies(at: '*');

        // Mağaza bazlı CORS (api/widget/*); global HandleCors bu yolları atlar (AppServiceProvider).
        $middleware->append(\App\Http\Middleware\WidgetCors::class);

        $middleware->alias([
            'widget.store' => \App\Http\Middleware\ResolveWidgetStore::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
