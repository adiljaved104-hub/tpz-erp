<?php

namespace App\Services\AiAssistant;

use RuntimeException;

class AiProviderFailure extends RuntimeException
{
    public array $confirmedUsage = [];

    public function __construct(public readonly int $httpStatus, public readonly string $classification, public readonly int $retryAfter = 0)
    {
        parent::__construct('AI provider rejected the request: '.$classification, $httpStatus);
    }

    public function explanation(): string
    {
        return match ($this->classification) {
            'authentication' => 'The Staging API credential was rejected by the provider (401). An authorized operator must verify the Staging credential; no key is shown here.',
            'permission' => 'The provider denied access to this project or model (403). Verify the Staging project permissions.',
            'quota' => 'The provider reports insufficient quota. ERP budgets have not been increased.',
            'rate_limit' => 'The provider rate limit was reached. Retry after the displayed cooldown.',
            'model_or_request' => 'The provider rejected this model or request configuration. Verify the configured API model identifier.',
            default => 'The provider is temporarily unavailable. Issue management remains available.',
        };
    }
}
