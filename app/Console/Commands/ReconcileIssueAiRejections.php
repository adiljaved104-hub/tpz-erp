<?php

namespace App\Console\Commands;

use App\Enums\EmployeeRole;
use App\Models\AiAssistantAudit;
use App\Models\AiAssistantUsage;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ReconcileIssueAiRejections extends Command
{
    protected $signature = 'issues:reconcile-ai-rejections {--owner= : Active Owner user ID} {--apply : Apply the verified December 18 Staging incident only}';

    protected $description = 'Dry-run or reconcile the three proven Staging 401 reservations, retaining append-only evidence';

    public function handle(): int
    {
        if (DB::connection()->getDatabaseName() !== 'tpz_erp_staging' || realpath(base_path()) !== '/var/www/tpz-erp-staging') {
            $this->error('This incident procedure is restricted to the exact Staging application and database.');

            return self::FAILURE;
        }
        $owner = User::query()->find($this->option('owner'));
        if (! $owner || $owner->employee?->status !== true || $owner->employee?->role !== EmployeeRole::Owner) {
            $this->error('An active Owner identity is required for the audit.');

            return self::FAILURE;
        }
        $logPath = storage_path('logs/laravel.log');
        if (! is_file($logPath) || filesize($logPath) > 16 * 1024 * 1024) {
            $this->error('Incident log evidence is missing or exceeds the bounded review size; preserve and review it manually.');

            return self::FAILURE;
        }
        $log = @file_get_contents($logPath);
        if (! is_string($log)) {
            $this->error('Original application log evidence is unavailable. No reservation was changed.');

            return self::FAILURE;
        }
        $incident = [37 => [74, '11:05:30', '11:05:31'], 38 => [76, '11:05:43', '11:05:44'], 39 => [78, '11:09:57', '11:09:58']];
        try {
            DB::transaction(function () use ($incident, $owner, $log): void {
                foreach ($incident as $id => [$messageId, $created, $failed]) {
                    $usage = AiAssistantUsage::query()->lockForUpdate()->findOrFail($id);
                    $message = DB::table('ai_assistant_messages')->where('id', $messageId)->first();
                    $history = $message ? DB::table('ai_assistant_messages')->where('conversation_id', $message->conversation_id)->orderBy('id')->get() : collect();
                    $issueOnly = $history->count() === 2 && $history->first()->role === 'user' && str_starts_with($history->first()->content, 'Task: ') && str_contains($history->first()->content, 'Issue evidence: ') && $history->last()->id === $messageId;
                    $proof = collect(explode("\n", $log))->first(fn ($line) => str_contains($line, '[2026-12-18 '.$failed.']') && str_contains($line, 'TPZ AI Assistant provider HTTP failure') && str_contains($line, '"http_status":401') && str_contains($line, '"model":"gpt-6-luna"'));
                    if ($usage->status === 'rejected' && AiAssistantAudit::query()->where('event', 'usage.reconciled_rejection')->where('metadata->usage_id', $id)->exists()) {
                        continue;
                    }
                    if (! $proof || ! $message || ! $issueOnly || (int) $usage->message_id !== $messageId || $usage->model !== 'gpt-6-luna' || $usage->provider !== 'openai' || $usage->status !== 'failed'
                        || (int) $usage->input_tokens !== 0 || (int) $usage->output_tokens !== 0 || abs((float) $usage->estimated_cost_usd - 0.0536) > 0.000001
                        || $usage->created_at->format('Y-m-d H:i:s') !== '2026-12-18 '.$created || $message->status !== 'failed' || $message->error_code !== 'provider_error') {
                        throw new \RuntimeException('Incident evidence differs for usage #'.$id.'. No changes were committed.');
                    }
                    $this->line('Verified usage #'.$id.': definitive HTTP 401; reservation USD 0.053600; zero reported tokens.');
                    if ($this->option('apply')) {
                        AiAssistantAudit::query()->create(['user_id' => $owner->id, 'conversation_id' => $message->conversation_id, 'event' => 'usage.reconciled_rejection',
                            'metadata' => ['usage_id' => $id, 'message_id' => $messageId, 'original_status' => $usage->status, 'original_reserved_usd' => (float) $usage->estimated_cost_usd, 'http_status' => 401, 'log_line_sha256' => hash('sha256', $proof)]]);
                        $usage->update(['status' => 'rejected', 'estimated_cost_usd' => 0]);
                    }
                }
            });
            $this->info($this->option('apply') ? 'Verified rejection reservations reconciled; original evidence retained in audit.' : 'Dry run passed. No data changed.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error('Reconciliation stopped: incident verification failed. No changes were committed.');

            return self::FAILURE;
        }
    }
}
