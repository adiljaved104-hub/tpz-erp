<?php

namespace App\Http\Middleware;

use App\Services\Issues\AutomaticIssueDetector;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ObserveIssueResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('issue_observation_started', hrtime(true));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! config('issues.automatic_detection') && ! Cache::get('issues:health-observation-enabled', false)) {
            return;
        }
        try {
            $start = $request->attributes->get('issue_observation_started');
            if (! is_int($start)) {
                return;
            }
            $ms = max(0, (int) ((hrtime(true) - $start) / 1_000_000));
            Cache::put('issues:http-observation', ['milliseconds' => $ms, 'status' => $response->getStatusCode(), 'observed_at' => now()->toIso8601String()], 600);
            if (! config('issues.automatic_detection')) {
                return;
            }
            if ($response->getStatusCode() >= 500) {
                app(AutomaticIssueDetector::class)->capture('application_exception', 'http.server_error');
            } elseif ($ms >= config('issues.slow_http_ms', 2500)) {
                app(AutomaticIssueDetector::class)->capture('slow_operation', 'http.response');
            }
        } catch (Throwable) {
            // A telemetry failure cannot affect the response already sent.
        }
    }
}
