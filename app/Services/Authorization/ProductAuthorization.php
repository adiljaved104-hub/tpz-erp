<?php

namespace App\Services\Authorization;

use App\Contracts\ProductPermissionResolver;
use App\Enums\ProductPermission;
use App\Models\Product;
use App\Models\User;
use App\Services\Responsibilities\ResponsibilityProductScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductAuthorization
{
    public function __construct(
        private readonly ProductPermissionResolver $resolver,
        private readonly ResponsibilityProductScopeService $responsibilityScope,
    ) {}

    public function allows(User $user, ProductPermission $permission, ?Product $product = null): bool
    {
        $employee = $user->employee;

        if ($employee?->status !== true) {
            return false;
        }

        if (! $this->resolver->allows($user, $permission, $product)) {
            return false;
        }

        return $product === null || $this->responsibilityScope->canAccessProduct($user, (int) $product->getKey());
    }

    /** Apply the shared Product-module visibility scope; operational selectors use their own context rules. */
    public function applyVisibilityScope(Builder|QueryBuilder $query, User $user): void
    {
        $queryBuilder = $query instanceof Builder ? $query->getQuery() : $query;
        $this->responsibilityScope->apply($queryBuilder, 'products.id', $user);
    }

    public function authorize(User $user, ProductPermission $permission, ?Product $product = null): void
    {
        if (! $this->allows($user, $permission, $product)) {
            throw new AuthorizationException;
        }
    }

    /**
     * Read-only action presentation for one table render. Writers always use authorize().
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, array<string, bool>>
     */
    public function listingDecisions(User $user, Collection $products): array
    {
        $query = DB::table('products')->whereIn('products.id', $products->pluck('id')->all());
        $this->applyVisibilityScope($query, $user);
        $visible = $query->pluck('products.id')->flip();
        $decisions = [];
        foreach ($products as $product) {
            foreach (ProductPermission::cases() as $permission) {
                $decisions[$product->id][$permission->value] = $user->employee?->status === true
                    && $visible->has($product->id) && $this->resolver->allows($user, $permission, $product);
            }
        }

        return $decisions;
    }
}
