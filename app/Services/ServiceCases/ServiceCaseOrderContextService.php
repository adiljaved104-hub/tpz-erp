<?php

namespace App\Services\ServiceCases;

use App\Enums\CustomerReturnPermission;
use App\Enums\WarrantyRepairPermission;
use App\Models\CustomerReturn;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\WarrantyRepair;
use App\Services\Authorization\CustomerReturnAuthorization;
use App\Services\Authorization\WarrantyRepairAuthorization;
use App\Services\Orders\AfterSalesOrderReferenceService;
use App\Services\Orders\OrderResponsibilityScopeService;
use App\Services\Returns\CustomerReturnReadService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ServiceCaseOrderContextService
{
    /** @return array<int, string> */
    public function __construct(
        private readonly AfterSalesOrderReferenceService $orderReferences,
        private readonly OrderResponsibilityScopeService $responsibilities,
    ) {}

    public function searchOrders(string $search, ?User $user = null): array
    {
        $actor = $user ?? auth()->user();

        return $actor instanceof User ? $this->orderReferences->options($actor, $search) : [];
    }

    public function orderLabel(Order $order): string
    {
        return $this->orderReferences->label($order);
    }

    public function findOrder(int $orderId, ?User $user = null): ?Order
    {
        $actor = $user ?? auth()->user();

        return $actor instanceof User ? $this->orderReferences->findAuthorized($actor, $orderId) : null;
    }

    /** @return array<int, string> */
    public function orderProducts(int $orderId, ?User $user = null): array
    {
        return $this->authorizedItems($orderId, $user)
            ->with('product:id,sku,name')
            ->get()
            ->mapWithKeys(fn ($item): array => [$item->product_id => "{$item->product->sku} — {$item->product->name}"])
            ->all();
    }

    /** @return array{platform_id: int|null, warehouse_id: int, product_id: int|null, quantity: int, customer_return_id: int|null, warranty_repair_id: int|null} */
    public function context(int $orderId, ?User $user = null): array
    {
        $order = $this->ordersFor($user)->findOrFail($orderId);
        $items = $this->authorizedItems($orderId, $user)->get();
        $singleItem = $items->count() === 1 ? $items->first() : null;

        return [
            'platform_id' => $order->marketplace_platform_id,
            'warehouse_id' => $order->warehouse_id,
            'product_id' => $singleItem?->product_id,
            'quantity' => $singleItem?->ordered_quantity ?? 1,
            'customer_return_id' => $singleItem ? $this->returnId($orderId, $singleItem->product_id, $user) : null,
            'warranty_repair_id' => $singleItem ? $this->warrantyId($order->id, $singleItem->product_id, $user) : null,
        ];
    }

    public function productQuantity(int $orderId, int $productId, ?User $user = null): int
    {
        return (int) $this->authorizedItems($orderId, $user)->where('product_id', $productId)->value('ordered_quantity');
    }

    public function warrantyId(int $orderId, int $productId, ?User $user = null): ?int
    {
        if (! $this->authorizedItems($orderId, $user)->where('product_id', $productId)->exists()) {
            return null;
        }
        $actor = $user ?? auth()->user();
        $auth = app(WarrantyRepairAuthorization::class);

        return $auth->allows($actor, WarrantyRepairPermission::View)
            ? $auth->scopeQuery(WarrantyRepair::query(), $actor)->where('order_id', $orderId)->where('product_id', $productId)->latest('id')->value('id') : null;
    }

    public function returnId(int $orderId, int $productId, ?User $user = null): ?int
    {
        $actor = $user ?? auth()->user();
        if (! $this->authorizedItems($orderId, $actor)->where('product_id', $productId)->exists()
            || ! app(CustomerReturnAuthorization::class)->allows($actor, CustomerReturnPermission::View)) {
            return null;
        }

        return app(CustomerReturnReadService::class)->query($actor)->where('order_id', $orderId)
            ->whereHas('items', fn (Builder $items) => $items->where('product_id', $productId))
            ->latest('id')->value('id');
    }

    public function assertProductBelongsToOrder(?int $orderId, int $productId, ?User $user = null): void
    {
        if ($orderId !== null && ($this->findOrder($orderId, $user) === null || ! $this->authorizedItems($orderId, $user)->where('product_id', $productId)->exists())) {
            throw ValidationException::withMessages(['product_id' => 'The selected Product does not belong to this Order.']);
        }
    }

    /** @return array<int, string> */
    public function productOptions(?int $platformId, ?int $warehouseId, ?User $user = null): array
    {
        $actor = $user ?? auth()->user();
        if (! $actor instanceof User) {
            return [];
        }

        $query = Product::query()->products()->where('status', 'active')->orderBy('name');
        if ($this->responsibilities->requiresScope($actor)) {
            if ($warehouseId === null) {
                return [];
            }

            $this->responsibilities->applyProducts($query, $actor, $platformId, $warehouseId);
        }

        return $query->get(['id', 'sku', 'name'])
            ->mapWithKeys(fn (Product $product): array => [$product->id => "{$product->sku} — {$product->name}"])
            ->all();
    }

    /** @return array<int, string> */
    public function searchProducts(string $search, ?int $platformId, ?int $warehouseId, ?User $user = null): array
    {
        if (mb_strlen(trim($search)) < 2) {
            return [];
        }

        $actor = $user ?? auth()->user();
        if (! $actor instanceof User) {
            return [];
        }

        $query = Product::query()->products()->where('status', 'active')
            ->where(fn (Builder $query) => $query
                ->where('sku', 'like', '%'.trim($search).'%')
                ->orWhere('name', 'like', '%'.trim($search).'%'));
        if ($this->responsibilities->requiresScope($actor)) {
            if ($warehouseId === null) {
                return [];
            }
            $this->responsibilities->applyProducts($query, $actor, $platformId, $warehouseId);
        }

        return $query->orderBy('sku')->limit(50)->get(['id', 'sku', 'name'])
            ->mapWithKeys(fn (Product $product): array => [$product->id => "{$product->sku} — {$product->name}"])
            ->all();
    }

    public function selectedProductLabel(int $productId, ?int $platformId, ?int $warehouseId, ?User $user = null): ?string
    {
        $actor = $user ?? auth()->user();
        if (! $actor instanceof User) {
            return null;
        }

        $query = Product::query()->products()->whereKey($productId)->where('status', 'active');
        if ($this->responsibilities->requiresScope($actor)) {
            if ($warehouseId === null) {
                return null;
            }
            $this->responsibilities->applyProducts($query, $actor, $platformId, $warehouseId);
        }
        $product = $query->first(['id', 'sku', 'name']);

        return $product ? "{$product->sku} — {$product->name}" : null;
    }

    /** @return array<int, string> */
    public function platformOptions(?User $user = null): array
    {
        $actor = $user ?? auth()->user();
        if (! $actor instanceof User) {
            return [];
        }

        $query = MarketplacePlatform::query()->active()->orderBy('name');
        if (! $this->responsibilities->requiresScope($actor)) {
            return $query->pluck('name', 'id')->all();
        }

        $employeeId = $actor->employee?->id;
        if ($employeeId === null) {
            return [];
        }

        $hasGlobalPlatformScope = DB::table('responsibility_assignments as platform_ra')
            ->where('platform_ra.employee_id', $employeeId)->where('platform_ra.status', 'active')->whereNull('platform_ra.ended_at')
            ->whereNotExists(fn ($scope) => $scope->selectRaw('1')->from('responsibility_assignment_platforms as platform_scope')->whereColumn('platform_scope.assignment_id', 'platform_ra.id'))
            ->exists();

        if ($hasGlobalPlatformScope) {
            return $query->pluck('name', 'id')->all();
        }

        return $query->whereIn('id', DB::table('responsibility_assignment_platforms as platform_scope')
            ->join('responsibility_assignments as platform_ra', 'platform_ra.id', '=', 'platform_scope.assignment_id')
            ->where('platform_ra.employee_id', $employeeId)->where('platform_ra.status', 'active')->whereNull('platform_ra.ended_at')
            ->select('platform_scope.marketplace_platform_id'))
            ->pluck('name', 'id')->all();
    }

    /** Validate context again on submission; hidden fields are not authority. */
    public function validateRelatedRecords(array $data, User $actor): void
    {
        $productId = (int) $data['product_id'];
        if (filled($data['order_id'] ?? null)) {
            $order = $this->findOrder((int) $data['order_id'], $actor);
            if ($order === null || ! $this->authorizedItems($order->id, $actor)->where('product_id', $productId)->exists()
                || (isset($data['warehouse_id']) && (int) $data['warehouse_id'] !== $order->warehouse_id)
                || (isset($data['marketplace_platform_id']) ? (int) $data['marketplace_platform_id'] : null) !== $order->marketplace_platform_id) {
                throw ValidationException::withMessages(['order_id' => 'Select an authorized product and the original order location and platform.']);
            }
        }
        if (filled($data['customer_return_id'] ?? null)) {
            $return = CustomerReturn::query()->findOrFail($data['customer_return_id']);
            app(CustomerReturnAuthorization::class)->authorize($actor, CustomerReturnPermission::View, $return);
            if (! $return->items()->where('product_id', $productId)->exists()
                || (isset($data['order_id']) && $return->order_id !== (int) $data['order_id'])
                || $return->marketplace_platform_id !== (isset($data['marketplace_platform_id']) ? (int) $data['marketplace_platform_id'] : null)) {
                throw ValidationException::withMessages(['customer_return_id' => 'The Return must contain the selected product and match this order context.']);
            }
        }
        if (filled($data['warranty_repair_id'] ?? null)) {
            $repair = WarrantyRepair::query()->findOrFail($data['warranty_repair_id']);
            app(WarrantyRepairAuthorization::class)->authorize($actor, WarrantyRepairPermission::View, $repair);
            if ($repair->product_id !== $productId || $repair->order_id !== (isset($data['order_id']) ? (int) $data['order_id'] : null)) {
                throw ValidationException::withMessages(['warranty_repair_id' => 'The Warranty case must match the selected product and order.']);
            }
        }
    }

    private function authorizedItems(int $orderId, ?User $user): Builder
    {
        $actor = $user ?? auth()->user();
        $order = $this->ordersFor($user)->findOrFail($orderId);

        return $this->orderReferences->items($order, $actor);
    }

    private function ordersFor(?User $user = null): Builder
    {
        $actor = $user ?? auth()->user();

        return $actor instanceof User
            ? $this->orderReferences->query($actor)
            : Order::query()->whereRaw('1 = 0');
    }
}
