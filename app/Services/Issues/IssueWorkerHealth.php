<?php

namespace App\Services\Issues;

use App\Jobs\IssueWorkerProbe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class IssueWorkerHealth
{
    public function observe(int $overdueMinutes): array
    {
        $states = [];
        foreach (config('issues.worker_probes', []) as $connection => $queue) {
            $key = $connection.':'.$queue;
            if (config('queue.connections.'.$connection.'.driver') !== 'database') {
                $states[] = $key.' unknown (unsupported probe transport)';

                continue;
            }
            // A tiny diagnostic job verifies execution on each isolated queue. It
            // never touches operational records or requires a worker restart.
            $lock = Cache::lock('issues:worker-probe-dispatch:'.$key, 300);
            if ($lock->get()) {
                try {
                    IssueWorkerProbe::dispatch($key)->onConnection($connection)->onQueue($queue);
                    // Keep the bounded dispatch lease until its TTL expires.
                } catch (Throwable) {
                    $lock->release();
                }
            }
            $last = Cache::get('issues:worker-probe:'.$key);
            $states[] = $key.' '.(! is_string($last) ? 'unknown (awaiting execution)' : (CarbonImmutable::parse($last)->lessThan(now()->subMinutes($overdueMinutes)) ? 'overdue' : 'healthy'));
        }
        $summary = implode('; ', $states);

        return [str_contains($summary, 'overdue') ? 'critical' : ($states === [] || str_contains($summary, 'unknown') ? 'unknown' : 'healthy'), $summary ?: 'No queue execution probes are configured.'];
    }
}
