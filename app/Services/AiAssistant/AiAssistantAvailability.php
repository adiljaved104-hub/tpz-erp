<?php

namespace App\Services\AiAssistant;

use Illuminate\Support\Facades\Cache;

class AiAssistantAvailability
{
    private function key(): string
    {
        $settings = app(AiAssistantSettings::class)->current();

        // Private cache identity changes with configuration; never expose its input or key.
        return 'ai:provider-state:'.hash_hmac('sha256', json_encode([$settings['provider'], $settings['model'], config('ai_assistant.base_url'), config('ai_assistant.api_key')]), (string) config('app.key'));
    }

    public function forgetRejection(): void
    {
        Cache::forget($this->key());
    }

    public function status(): array
    {
        $settings = app(AiAssistantSettings::class)->current();
        $reason = match (true) {
            ! $settings['enabled'] => 'AI Assistant is disabled.',
            $settings['provider'] !== 'openai' => 'Issue analysis requires the configured OpenAI provider; preview mode does not generate a diagnosis.',
            blank(config('ai_assistant.api_key')) => 'No server-side Staging API credential is configured.',
            ! isset(config('ai_assistant.cost_per_million_tokens', [])[$settings['model']]) => 'The selected API model has no configured cost rate.',
            default => null,
        };
        if ($reason) {
            return ['available' => false, 'reason' => $reason, 'retry_after' => null];
        }
        $state = Cache::get($this->key());
        if (is_array($state)) {
            $retry = isset($state['retry_at']) ? max(0, $state['retry_at'] - now()->timestamp) : null;
            if ($retry !== 0) {
                return ['available' => false, 'reason' => $state['reason'], 'retry_after' => $retry];
            }
        }
        $summary = app(AiUsageSummary::class);
        $now = now(config('app.timezone'));
        $day = $summary->period($now->copy()->startOfDay(), $now->copy()->endOfDay());
        $month = $summary->period($now->copy()->startOfMonth(), $now->copy()->endOfMonth());
        $reservation = $summary->reservation($settings, true);
        if ($settings['daily_budget_usd'] < $day['exposure'] + $reservation || $settings['monthly_budget_usd'] < $month['exposure'] + $reservation) {
            return ['available' => false, 'reason' => 'The existing AI budget has insufficient remaining capacity, including held reservations.', 'retry_after' => null];
        }

        return ['available' => true, 'reason' => 'Requests run only when explicitly submitted. Provider access is not probed automatically.', 'retry_after' => 0];
    }

    public function rejected(AiProviderFailure $failure): void
    {
        $permanent = in_array($failure->classification, ['authentication', 'permission', 'model_or_request'], true);
        $seconds = max(60, $failure->retryAfter ?: 300);
        $state = ['reason' => $failure->explanation()];
        if (! $permanent) {
            $state['retry_at'] = now()->timestamp + $seconds;
        }
        if ($permanent) {
            Cache::forever($this->key(), $state);
        } else {
            Cache::put($this->key(), $state, $seconds);
        }
    }
}
