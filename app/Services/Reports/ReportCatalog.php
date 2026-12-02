<?php

namespace App\Services\Reports;

use App\DTOs\Reports\ReportDefinition;
use App\Models\User;
use App\Services\Authorization\ReportAuthorization;

class ReportCatalog
{
    public function __construct(private readonly ReportRegistry $registry, private readonly ReportAuthorization $authorization) {}

    /** @return array<string, array<string, mixed>> */
    public function available(User $user): array
    {
        return collect($this->registry->all())
            ->filter(fn (ReportDefinition $definition): bool => $this->authorization->canView($user, $definition))
            ->map(fn (ReportDefinition $definition): array => $this->metadata($user, $definition))
            ->all();
    }

    /** @return array<string, mixed> */
    public function get(User $user, string $key): array
    {
        return $this->metadata($user, $this->resolve($user, $key));
    }

    public function resolve(User $user, string $key): ReportDefinition
    {
        $definition = $this->registry->find($key);
        abort_unless($definition !== null && $this->authorization->canView($user, $definition), 403);

        return $definition;
    }

    public function canExport(User $user, string $key, ?string $format = null): bool
    {
        $definition = $this->resolve($user, $key);

        return $format === null
            ? collect($definition->formats)->contains(fn (string $supported): bool => $this->authorization->canExport($user, $definition, $supported))
            : $this->authorization->canExport($user, $definition, $format);
    }

    private function metadata(User $user, ReportDefinition $definition): array
    {
        return $definition->toArray() + ['responsibility_scopes' => ReportAuthorization::family($definition->key) !== null ? $this->authorization->scopes($user, $definition->key) : []];
    }
}
