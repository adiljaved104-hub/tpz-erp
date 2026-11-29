<?php

namespace App\Http\Controllers;

use App\Enums\InventoryPermission;
use App\Enums\ProductPermission;
use App\Models\Product;
use App\Services\Authorization\InventoryAuthorization;
use App\Services\Authorization\ProductAuthorization;
use App\Services\Inventory\EmployeeOwnedInventoryReadService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ProductImageController
{
    public function __invoke(Request $request, Product $product): Response
    {
        $user = $request->user();
        $inventory = app(InventoryAuthorization::class);
        $allowed = app(ProductAuthorization::class)->allows($user, ProductPermission::View, $product)
            || ($inventory->allows($user, InventoryPermission::View)
                && $inventory->allows($user, InventoryPermission::ViewLocationBalances)
                && app(EmployeeOwnedInventoryReadService::class)->locationInventories($user)
                    ->where('product_inventories.product_id', $product->id)->exists());
        abort_unless($allowed, 404);

        $encoded = DB::table('product_images')->where('product_id', $product->id)->value('jpeg_base64');
        abort_unless(is_string($encoded), 404);
        $jpeg = base64_decode($encoded, true);
        abort_unless($jpeg !== false, 404);

        return response($jpeg, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
