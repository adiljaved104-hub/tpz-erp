<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

class IssueWorkerProbe implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 10;

    public function __construct(public string $probeKey) {}

    public function handle(): void
    {
        Cache::put('issues:worker-probe:'.$this->probeKey, now()->toIso8601String(), 3600);
    }
}
