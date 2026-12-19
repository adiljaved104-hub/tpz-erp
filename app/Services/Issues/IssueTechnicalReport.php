<?php

namespace App\Services\Issues;

use App\Models\IssueReport;
use App\Models\User;
use App\Services\AiAssistant\SensitiveTextSanitizer;

class IssueTechnicalReport
{
    public function render(User $user, IssueReport $report): string
    {
        abort_unless(app(IssueManagement::class)->owner($user), 403);
        $report->load(['events' => fn ($q) => $q->latest('id')->limit(30)]);
        $lines = ['# ERP Issue '.$report->reference, '', 'Module: '.$report->category,
            'Source: '.($report->source ?? 'manual'), 'Status: '.$report->status,
            'Release: '.($report->release ?? 'Unknown'), 'Occurrences: '.($report->occurrence_count ?? 1),
            'Fix/release reference: '.($report->fix_reference ?? 'Not recorded'), '', '## Reported behavior', $report->description,
            '', '## Resolution history'];
        foreach ($report->events as $event) {
            if ($event->body) {
                $lines[] = $event->created_at->toIso8601String().' · '.$event->type.': '.$event->body;
            }
        }
        $lines[] = '';
        $lines[] = 'Screenshots, credentials and raw request data are excluded. Validate findings before creating a development task or deploying a fix.';

        return app(SensitiveTextSanitizer::class)->sanitize(implode("\n", $lines));
    }
}
