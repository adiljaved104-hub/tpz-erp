<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Enums\ComplaintCategory;
use App\Enums\ComplaintPermission;
use App\Enums\WarrantyRepairPermission;
use App\Enums\WarrantyRepairSource;
use App\Services\Authorization\ComplaintAuthorization;
use App\Services\Authorization\WarrantyRepairAuthorization;
use App\Services\ServiceCases\ComplaintService;
use App\Services\ServiceCases\ServiceCaseOrderContextService;
use App\Services\ServiceCases\WarrantyRepairService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AfterSalesCaseController extends MobileController
{
    public function options(Request $request, string $kind): JsonResponse
    {
        $this->authorizeCreation($request, $kind);
        $data = $request->validate([
            'q' => 'nullable|string|max:100', 'order_id' => 'nullable|integer|min:1',
            'warehouse_id' => 'nullable|integer|min:1', 'marketplace_platform_id' => 'nullable|integer|min:1',
        ]);
        $context = app(ServiceCaseOrderContextService::class);
        $actor = $request->user();
        $orderId = isset($data['order_id']) ? (int) $data['order_id'] : null;
        $products = $orderId !== null ? $context->orderProducts($orderId, $actor)
            : $context->searchProducts($data['q'] ?? '', isset($data['marketplace_platform_id']) ? (int) $data['marketplace_platform_id'] : null, isset($data['warehouse_id']) ? (int) $data['warehouse_id'] : null, $actor);
        $fields = [$this->field('product_id', 'Product', 'select', true, null, collect($products)->map(fn ($label, $id) => ['value' => $id, 'label' => $label])->values()->all()),
            $this->field('quantity', 'Quantity', 'number', true, 1)];
        if ($kind === 'warranty') {
            $fields[] = $this->field('issue_description', 'Issue description', 'multiline', true);
            $fields[] = $this->field('received_at', 'Received date and time', 'date', true, now()->toIso8601String());
            $fields[] = $this->field('expected_return_at', 'Expected return date', 'date');
            $fields[] = $this->field('notes', 'Notes', 'multiline');
        } else {
            $fields[] = $this->field('category', 'Category', 'select', true, null, collect(ComplaintCategory::cases())->map(fn ($category) => ['value' => $category->value, 'label' => $category->getLabel()])->all());
            $fields[] = $this->field('description', 'Description', 'multiline', true);
        }

        return response()->json(['data' => [
            'orders' => $context->searchOrders($data['q'] ?? '', $actor),
            'products' => $products,
            'fields' => $fields,
            'context' => $orderId !== null ? $context->context($orderId, $actor) : null,
            'sources' => $kind === 'warranty' ? collect(WarrantyRepairSource::cases())->reject(fn ($source) => $source === WarrantyRepairSource::DamagedItem)->map(fn ($source) => $source->value)->values()->all() : [],
            'categories' => $kind === 'complaints' ? collect(ComplaintCategory::cases())->mapWithKeys(fn ($category) => [$category->value => $category->getLabel()])->all() : [],
        ]]);
    }

    public function storeWarranty(Request $request): JsonResponse
    {
        $this->authorizeCreation($request, 'warranty');
        $data = $request->validate([
            'product_id' => 'required|integer', 'warehouse_id' => 'required|integer', 'quantity' => 'required|integer|min:1',
            'source' => ['required', Rule::enum(WarrantyRepairSource::class)->except([WarrantyRepairSource::DamagedItem])],
            'issue_description' => 'required|string|max:5000', 'received_at' => 'required|date|before_or_equal:now',
            'expected_return_at' => 'nullable|date|after_or_equal:received_at', 'idempotency_key' => 'required|uuid',
            'marketplace_platform_id' => 'nullable|integer', 'order_id' => 'nullable|integer', 'customer_return_id' => 'nullable|integer',
            'serial_number' => 'nullable|string|max:255', 'received_from' => 'nullable|string|max:255', 'notes' => 'nullable|string|max:5000',
            'damaged_stock_event_id' => 'prohibited', 'product_inventory_id' => 'prohibited',
        ]);
        $case = app(WarrantyRepairService::class)->create($data, $request->user());

        return response()->json(['data' => ['id' => $case->id, 'reference' => $case->reference, 'status' => $case->status->value]], 201);
    }

    public function storeComplaint(Request $request): JsonResponse
    {
        $this->authorizeCreation($request, 'complaints');
        $data = $request->validate([
            'product_id' => 'required|integer', 'category' => ['required', Rule::enum(ComplaintCategory::class)],
            'description' => 'required|string|max:5000', 'quantity' => 'nullable|integer|min:1', 'idempotency_key' => 'required|uuid',
            'marketplace_platform_id' => 'nullable|integer', 'order_id' => 'nullable|integer',
            'customer_return_id' => 'nullable|integer', 'warranty_repair_id' => 'nullable|integer',
        ]);
        $case = app(ComplaintService::class)->create($data, $request->user());

        return response()->json(['data' => ['id' => $case->id, 'reference' => $case->reference, 'status' => $case->status->value]], 201);
    }

    private function authorizeCreation(Request $request, string $kind): void
    {
        if ($kind === 'warranty') {
            $auth = app(WarrantyRepairAuthorization::class);
            $auth->authorize($request->user(), WarrantyRepairPermission::View);
            $auth->authorize($request->user(), WarrantyRepairPermission::Create);
        } else {
            abort_unless($kind === 'complaints', 404);
            $auth = app(ComplaintAuthorization::class);
            $auth->authorize($request->user(), ComplaintPermission::View);
            $auth->authorize($request->user(), ComplaintPermission::Create);
        }
    }
}
