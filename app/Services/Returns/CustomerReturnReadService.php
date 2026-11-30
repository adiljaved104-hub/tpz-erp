<?php

namespace App\Services\Returns;

use App\Models\CustomerReturn;
use App\Models\User;
use App\Services\Orders\OrderResponsibilityScopeService;
use Illuminate\Database\Eloquent\Builder;

class CustomerReturnReadService
{
    public function query(User $user): Builder
    {
        return app(OrderResponsibilityScopeService::class)->applyCustomerReturns(CustomerReturn::query(), $user);
    }
}
