<?php

namespace App\Services\AiAssistant;

use App\Models\AiAssistantUsage;
use Carbon\CarbonInterface;

class AiUsageSummary
{
    public function period(CarbonInterface $start, CarbonInterface $end): array
    {
        $rows = AiAssistantUsage::query()->whereBetween('created_at', [$start, $end])
            ->selectRaw('status, SUM(estimated_cost_usd) AS estimate, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens')
            ->groupBy('status')->get();
        $confirmed = (float) $rows->whereIn('status', ['complete', 'partial'])->sum('estimate');
        $held = max(0, (float) $rows->sum('estimate') - $confirmed);

        return ['confirmed' => $confirmed, 'held' => $held, 'exposure' => $confirmed + $held,
            'tokens' => (int) $rows->sum('input_tokens') + (int) $rows->sum('output_tokens')];
    }

    public function reservation(array $settings, bool $evidenceOnly = false): float
    {
        $rates = config('ai_assistant.cost_per_million_tokens', [])[$settings['model']] ?? ['input' => 0, 'output' => 0];
        $turns = $evidenceOnly ? 1 : 4;

        return $settings['provider'] === 'mock' ? 0 : (($turns * 128000 * $rates['input']) + ($turns * config('ai_assistant.max_output_tokens') * $rates['output'])) / 1_000_000;
    }
}
