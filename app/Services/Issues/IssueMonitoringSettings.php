<?php

namespace App\Services\Issues;

use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class IssueMonitoringSettings
{
    public function current(): array
    {
        $stored = DB::table('issue_monitor_settings')->where('id', 1)->value('settings');

        return $this->typed(array_replace([
            'enabled' => false, 'workflow_enabled' => false,
            'interval_minutes' => 5, 'slow_database_ms' => 1000,
            'disk_warning_percent' => 80, 'disk_critical_percent' => 95,
            'heartbeat_minutes' => 15, 'cooldown_minutes' => 60,
            'notification_mode' => 'disabled',
            'resolution_hours' => 48, 'batch_size' => 100,
        ], is_string($stored) ? (json_decode($stored, true) ?: []) : []));
    }

    public function update(User $user, array $data): void
    {
        abort_unless(app(IssueManagement::class)->owner($user), 403);
        $data = Validator::make($data, [
            'enabled' => 'required|boolean', 'workflow_enabled' => 'required|boolean',
            'interval_minutes' => 'required|integer|min:5|max:60',
            'slow_database_ms' => 'required|integer|min:100|max:30000',
            'disk_warning_percent' => 'required|integer|min:50|max:95',
            'disk_critical_percent' => 'required|integer|gt:disk_warning_percent|max:99',
            'heartbeat_minutes' => 'required|integer|min:3|max:60',
            'cooldown_minutes' => 'required|integer|min:5|max:1440',
            'resolution_hours' => 'required|integer|min:1|max:720',
            'batch_size' => 'required|integer|min:10|max:250',
            'notification_mode' => 'sometimes|in:disabled,owner_in_app,normal',
        ])->validate();
        $data['notification_mode'] ??= 'disabled';
        $data = $this->typed($data);
        DB::transaction(function () use ($user, $data): void {
            DB::table('issue_monitor_settings')->updateOrInsert(['id' => 1], ['settings' => json_encode($data), 'updated_at' => now(), 'created_at' => now()]);
            app(ActivityLogger::class)->log('issue.monitoring_settings_updated', $user);
            DB::afterCommit(fn () => Cache::forever('issues:health-observation-enabled', (bool) $data['enabled']));
        });
    }

    private function typed(array $settings): array
    {
        foreach (['enabled', 'workflow_enabled'] as $key) {
            $settings[$key] = (bool) $settings[$key];
        }
        foreach (['interval_minutes', 'slow_database_ms', 'disk_warning_percent', 'disk_critical_percent', 'heartbeat_minutes', 'cooldown_minutes', 'resolution_hours', 'batch_size'] as $key) {
            $settings[$key] = (int) $settings[$key];
        }

        return $settings;
    }
}
