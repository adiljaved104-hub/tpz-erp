<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\InventoryAnalytics\CaptureGuard;
use App\Services\InventoryAnalytics\InventorySnapshotCapture;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class CaptureInventoryAnalytics extends Command
{
    protected $signature = 'inventory:analytics-capture {--actor=} {--expected-environment=} {--expected-database=} {--confirm=} {--scheduled}';

    protected $description = 'Capture one current, immutable inventory observation; never backfills past balances.';

    public function handle(CaptureGuard $guard, InventorySnapshotCapture $captures): int
    {
        try {
            $guard->assertAllowed();
            if ($this->option('scheduled')) {
                $id = $captures->scheduled();
            } else {
                if ($this->option('expected-environment') !== app()->environment() || $this->option('expected-database') !== DB::connection()->getDatabaseName() || $this->option('confirm') !== 'CAPTURE-OBSERVATION') {
                    $this->error('Supply the exact expected environment/database and --confirm=CAPTURE-OBSERVATION. No capture was written.');

                    return self::FAILURE;
                }
                $actor = User::query()->findOrFail((int) $this->option('actor'));
                $id = $captures->capture($actor);
            }
            $this->info('Published observation capture '.$id.'. Existing hourly keys are returned unchanged.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            // Operational values, credentials and connection exception details are never printed.
            $this->error('Capture refused or failed ('.class_basename($exception).'). No incomplete observation was published.');

            return self::FAILURE;
        }
    }
}
