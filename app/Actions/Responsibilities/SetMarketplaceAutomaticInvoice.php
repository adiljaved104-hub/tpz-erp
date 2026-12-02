<?php

namespace App\Actions\Responsibilities;

use App\Enums\ResponsibilityPermission;
use App\Models\MarketplacePlatform;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\ResponsibilityAuthorization;
use Illuminate\Support\Facades\DB;

class SetMarketplaceAutomaticInvoice
{
    public function handle(MarketplacePlatform $platform, bool $enabled, User $actor): MarketplacePlatform
    {
        app(ResponsibilityAuthorization::class)->authorize($actor, ResponsibilityPermission::ManagePlatforms);

        return DB::transaction(function () use ($platform, $enabled, $actor): MarketplacePlatform {
            $platform = MarketplacePlatform::query()->lockForUpdate()->findOrFail($platform->id);
            $platform->forceFill(['automatic_tax_invoice_enabled' => $enabled])->save();
            app(ActivityLogger::class)->log('marketplace_platform.automatic_invoice_configuration_changed', $actor, $platform, ['enabled' => $enabled]);

            return $platform;
        });
    }
}
