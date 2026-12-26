<?php

namespace App\DTOs\Inventory;

final readonly class ReserveInventoryData
{
    public function __construct(
        public int $productInventoryId,
        public int $quantity,
        public string $reason,
        public string $idempotencyKey,
        public ?string $reservationReference = null,
        public ?string $movementReference = null,
        public ?int $platformId = null,
        public ?string $reservationDate = null,
        public ?string $sellingPrice = null,
        public ?string $externalOrderNumber = null,
        /** @var array<int, int>|null */
        public ?array $allocationSources = null,
    ) {}
}
