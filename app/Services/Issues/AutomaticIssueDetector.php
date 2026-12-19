<?php

namespace App\Services\Issues;

use App\Models\IssueReport;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class AutomaticIssueDetector
{
    private bool $capturing = false;

    /** Only fixed classifications enter storage; never exception messages or request data. */
    public function capture(string $classification, string $operation = 'application', string $severity = 'high'): void
    {
        if ($this->capturing || ! config('issues.automatic_detection')) {
            return;
        }
        $allowed = ['application_exception', 'failed_job', 'failed_schedule', 'invoice_failure', 'business_failure', 'database_failure', 'storage_failure', 'slow_operation', 'backup_failure'];
        if (! in_array($classification, $allowed, true) || ! in_array($severity, ['high', 'critical'], true) || ! preg_match('/\A[a-z][a-z0-9_.-]{0,63}\z/', $operation)) {
            return;
        }
        $this->capturing = true;
        try {
            // Never write diagnostics inside an active business transaction.
            if (DB::connection()->transactionLevel() !== 0) {
                return;
            }
            $environment = (string) app()->environment();
            if (! preg_match('/\A[a-zA-Z0-9_-]{1,32}\z/', $environment)) {
                $environment = 'unknown';
            }
            $release = config('app.release');
            $release = is_string($release) && preg_match('/\A[a-zA-Z0-9._-]{1,80}\z/', $release) ? $release : null;
            $fingerprint = hash('sha256', implode('|', [$environment, $classification, $operation]));
            DB::transaction(function () use ($classification, $operation, $environment, $release, $fingerprint, $severity): void {
                $now = now();
                $area = explode('.', $operation)[1] ?? '';
                $module = match ($area) {
                    'inventory', 'allocations', 'allocation_totals', 'reservations', 'handover' => 'inventory',
                    'sales_stock', 'invoices', 'supplier_delivery', 'invoice_payments' => 'sales',
                    'purchasing' => 'purchasing', 'finance', 'obligations' => 'finance',
                    'returns', 'return_completion' => 'returns', 'repairs' => 'repairs', 'qc' => 'qc',
                    'inactive_access', 'security' => 'access', default => 'system',
                };
                IssueReport::query()->firstOrCreate(['fingerprint' => $fingerprint], [
                    'reference' => (string) Str::uuid(), 'source' => 'automatic',
                    'reporter_user_id' => null, 'category' => $module, 'severity' => $severity,
                    'description' => 'Automatically detected: '.str_replace('_', ' ', $classification).'.',
                    'page' => $operation, 'release' => $release, 'status' => 'open', 'priority' => 'high',
                    'occurrence_count' => 0, 'first_occurred_at' => $now,
                ]);
                $report = IssueReport::query()->where('fingerprint', $fingerprint)->lockForUpdate()->firstOrFail();
                $report->occurrence_count++;
                $report->last_occurred_at = $now;
                if (in_array($report->status, ['resolved', 'confirmed'], true)) {
                    $from = $report->status;
                    $report->status = 'reopened';
                    $report->resolved_at = null;
                    $report->confirmed_at = null;
                    app(ActivityLogger::class)->log('issue.automatically_reopened', null, $report, ['from' => $from, 'to' => 'reopened']);
                }
                if ($severity === 'critical') {
                    $report->severity = 'critical';
                }
                $report->save();
                DB::table('issue_occurrences')->insert([
                    'issue_report_id' => $report->id, 'correlation_reference' => (string) Str::uuid(),
                    'classification' => $classification, 'operation' => $operation,
                    'environment' => $environment, 'release' => $release, 'created_at' => $now,
                ]);
                DB::afterCommit(fn () => app(IssueEscalation::class)->critical($report));
            });
        } catch (Throwable) {
            // Reporting failure must not cause recursive reporting or fail a business operation.
        } finally {
            $this->capturing = false;
        }
    }
}
