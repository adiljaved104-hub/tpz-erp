<?php

return [
    'worker_probes' => ['database' => 'default', 'return_evidence_labels' => 'return-evidence-labels', 'return_evidence_uploads' => 'return-evidence-uploads'],
    // Detection is enabled only after the additive schema has been deployed.
    'automatic_detection' => env('ISSUE_AUTOMATIC_DETECTION', false),
    'slow_http_ms' => max(500, (int) env('ISSUE_SLOW_HTTP_MS', 2500)),
    'ai_requests_per_hour' => max(1, (int) env('ISSUE_AI_REQUESTS_PER_HOUR', 3)),
    'backup_health_interval_minutes' => max(15, (int) env('ISSUE_BACKUP_HEALTH_INTERVAL_MINUTES', 60)),
    'monitor_interval_minutes' => max(5, (int) env('ISSUE_MONITOR_INTERVAL_MINUTES', 5)),
    'notification_cooldown_minutes' => max(5, (int) env('ISSUE_NOTIFICATION_COOLDOWN_MINUTES', 60)),
];
