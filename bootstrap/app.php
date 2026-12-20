<?php

use App\Filament\Pages\IssueCenter;
use App\Http\Middleware\EnsurePortalAccess;
use App\Http\Middleware\ObserveIssueResponse;
use App\Models\IssueReport;
use App\Services\Issues\AutomaticIssueDetector;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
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
        $middleware->redirectGuestsTo(fn (Request $request): ?string => $request->routeIs('portal.*') && ! $request->expectsJson()
            ? route('filament.admin.auth.login')
            : null);
        $middleware->alias(['portal' => EnsurePortalAccess::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ThrottleRequestsException $exception, Request $request) {
            if ($request->routeIs('issues.analyze')) {
                $seconds = (int) ($exception->getHeaders()['Retry-After'] ?? 60);
                $issue = $request->route('issue');
                $id = $issue instanceof IssueReport ? $issue->id : $issue;

                return redirect()->to(IssueCenter::getUrl(['issue' => $id]))
                    ->withErrors(['ai' => 'Application analysis limit reached. Retry in '.$seconds.' seconds.'])
                    ->with('ai_retry_after', $seconds)->header('Retry-After', (string) $seconds);
            }
        });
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
