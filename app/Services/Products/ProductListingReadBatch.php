<?php

namespace App\Services\Products;

use App\Enums\ProductPermission;
use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\ProductAuthorization;
use Illuminate\Support\Collection;

/** One synchronous table render only. Never stored in session, cache or Livewire state. */
class ProductListingReadBatch
{
    private ?int $actorId = null;

    private array $decisions = [];

    public function __construct(private readonly ProductAuthorization $authorization) {}

    public function begin(User $actor, Collection $records): void
    {
        $this->end();
        $decisions = $this->authorization->listingDecisions($actor, $records);
        $this->actorId = (int) $actor->id;
        $this->decisions = $decisions;
    }

    public function end(): void
    {
        $this->actorId = null;
        $this->decisions = [];
    }

    public function allows(User $actor, ProductPermission $permission, ?Product $product = null): bool
    {
        if ($product !== null && $this->actorId === (int) $actor->id
            && array_key_exists($product->id, $this->decisions)) {
            return $this->decisions[$product->id][$permission->value];
        }

        return $this->authorization->allows($actor, $permission, $product);
    }
}
