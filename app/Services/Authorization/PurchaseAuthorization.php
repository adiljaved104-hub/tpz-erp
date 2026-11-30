<?php

namespace App\Services\Authorization;

use App\Contracts\PurchasePermissionResolver;
use App\Enums\PurchasePermission;
use App\Models\Purchase;
use App\Models\PurchaseReceipt;
use App\Models\User;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Auth\Access\AuthorizationException;

class PurchaseAuthorization
{
    public function __construct(private readonly PurchasePermissionResolver $resolver, private readonly OrderResponsibilityScopeService $scope) {}

    public function allows(User $user, PurchasePermission $permission, ?Purchase $purchase = null): bool
    {
        return $user->employee?->status === true && $this->resolver->allows($user, $permission, $purchase)
            && ($purchase === null || $this->scope->applyPurchases(Purchase::query()->whereKey($purchase->id), $user)->exists());
    }

    public function allowsReceipt(User $user, PurchaseReceipt $receipt): bool
    {
        return $this->allows($user, PurchasePermission::ViewReceipts, $receipt->purchase)
            && $this->scope->applyPurchaseReceipts(PurchaseReceipt::query()->whereKey($receipt->id), $user)->exists();
    }

    public function authorize(User $user, PurchasePermission $permission, ?Purchase $purchase = null): void
    {
        if (! $this->allows($user, $permission, $purchase)) {
            throw new AuthorizationException;
        }
    }
}
