<?php

use App\Http\Middleware\ObserveIssueResponse;
use App\Services\Issues\AutomaticIssueDetector;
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
        $middleware->append(ObserveIssueResponse::class);
        $middleware->redirectGuestsTo(null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $exception): void {
            app(AutomaticIssueDetector::class)->capture('application_exception', 'exception.'.substr(hash('sha256', $exception::class), 0, 24));
        });
        $exceptions->render(function (DomainException $exception, Request $request) {
            if ($request->is('api/mobile/*')) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
