<?php

namespace App\Services\Orders;

use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\SalesReservation;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExternalOrderIdentityService
{
    public function hash(?int $platformId, ?string $externalOrderNumber): ?string
    {
        $normalized = $this->normalize($externalOrderNumber);

        if ($platformId === null || $normalized === null) {
            return null;
        }

        return hash('sha256', $platformId.'|'.$normalized);
    }

    public function normalize(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === null || $value === '' ? null : mb_strtolower($value);
    }

    private const HELD_MESSAGE = 'An open Sales Reservation already uses this marketplace order number.';

    public function assertAvailableForPosting(?int $platformId, ?string $hash, ?int $ignoreOrderId = null): void
    {
        if ($hash === null) {
            return;
        }
        if ($platformId === null || DB::transactionLevel() === 0) {
            throw new \LogicException('Marketplace identity posting requires a platform and an active transaction.');
        }

        // The two unique indexes cannot exclude each other. Serialize writers on the
        // shared platform row and use current reads even under MySQL repeatable read.
        MarketplacePlatform::query()->lockForUpdate()->findOrFail($platformId);
        if (SalesReservation::query()->where('open_external_identity_hash', $hash)->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages(['external_order_number' => self::HELD_MESSAGE]);
        }
        if (Order::query()->where('external_identity_hash', $hash)
            ->when($ignoreOrderId !== null, fn ($q) => $q->whereKeyNot($ignoreOrderId))
            ->lockForUpdate()->first(['id'])) {
            throw ValidationException::withMessages(['external_order_number' => 'This marketplace order number is already in use.']);
        }
    }

    public function warning(?int $platformId, ?string $value, User $actor, ?int $ignoreOrderId = null): ?string
    {
        $hash = $this->hash($platformId, $value);
        if ($hash === null) {
            return null;
        }
        if (Order::query()->where('external_identity_hash', $hash)->when($ignoreOrderId, fn ($q) => $q->whereKeyNot($ignoreOrderId))->exists()) {
            return app(OrderReferenceSearchService::class)->duplicateValidationMessage($actor, $hash, $ignoreOrderId);
        }

        return SalesReservation::query()->where('open_external_identity_hash', $hash)->exists() ? self::HELD_MESSAGE : null;
    }

    public function duplicateNotice(?int $platformId, ?string $value, User $actor, ?int $ignoreOrderId = null): ?array
    {
        $warning = $this->warning($platformId, $value, $actor, $ignoreOrderId);
        if ($warning === null) {
            return null;
        }
        try {
            $order = app(OrderReferenceSearchService::class)->query($actor)
                ->where('external_identity_hash', $this->hash($platformId, $value))
                ->when($ignoreOrderId, fn ($q) => $q->whereKeyNot($ignoreOrderId))->first();
        } catch (AuthorizationException) {
            $order = null;
        }

        return ['message' => $warning, 'order' => $order];
    }
}
