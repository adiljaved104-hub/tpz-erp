<?php

namespace App\Services\Issues;

use App\Services\Backups\BackupHealthService;
use Illuminate\Support\Facades\Cache;

class BackupHealthObservation
{
    public function check(): array
    {
        // Scalar-only payload respects the existing restricted unserialization
        // policy. Never cache Carbon objects or relax allowed_classes.
        $sample = Cache::remember('issues:backup-health:v2', config('issues.backup_health_interval_minutes', 60) * 60, function (): array {
            $health = app(BackupHealthService::class)->status();
            $manifest = isset($health['manifest_path']) && is_file($health['manifest_path']) ? json_decode(file_get_contents($health['manifest_path']), true) : [];
            $kinds = array_column($manifest['files'] ?? [], 'kind');

            return ['enabled' => (bool) $health['enabled'], 'checksums_valid' => (bool) $health['checksums_valid'], 'access_warning' => (bool) $health['access_warning'],
                'latest_timestamp' => $health['latest_at']?->getTimestamp(), 'verified_at' => now()->toIso8601String(),
                'coverage_complete' => (! $health['database_enabled'] || in_array('database', $kinds, true)) && (! $health['storage_enabled'] || in_array('storage', $kinds, true))];
        });
        if (! $sample['enabled']) {
            return ['unknown', 'Scheduled backup monitoring is not enabled.'];
        }
        $timestamp = $sample['latest_timestamp'];
        if ($timestamp !== null && (! is_int($timestamp) || $timestamp > now()->timestamp + 300)) {
            return ['unknown', 'Backup timestamp is invalid; no healthy state is assumed.'];
        }
        $age = $timestamp === null ? null : max(0, (now()->timestamp - $timestamp) / 3600);
        $ok = $sample['checksums_valid'] && ! $sample['access_warning'] && $sample['coverage_complete'] && $age !== null && $age <= config('backup.health.maximum_age_hours', 26);

        return [$ok ? 'healthy' : 'critical', ($ok ? 'Backup checksums and required components verified' : 'Backup overdue, inaccessible, incomplete or unverified').'; last verification: '.$sample['verified_at']];
    }
}
