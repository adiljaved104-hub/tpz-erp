<?php

namespace App\Filament\Actions;

use App\Actions\Suppliers\CreateSupplier;
use App\Actions\Suppliers\UpdateSupplier;
use App\DTOs\Suppliers\CreateSupplierData;
use App\DTOs\Suppliers\UpdateSupplierData;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Models\Supplier;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Schemas\Schema;

final class SupplierOperationalActions
{
    /** @return list<Action> */
    public static function records(): array
    {
        return [
            EditAction::make()->label('Edit Supplier')
                ->fillForm(fn (Supplier $record): array => $record->only([
                    'name', 'contact_person', 'phone', 'email', 'address', 'vat_number', 'notes',
                ]))
                ->authorize(fn (Supplier $record): bool => SupplierResource::canEdit($record))
                ->visible(fn (Supplier $record): bool => SupplierResource::canEdit($record))
                ->schema(fn (Schema $schema): Schema => SupplierResource::form($schema))
                ->using(fn (Supplier $record, array $data) => app(UpdateSupplier::class)->handle(
                    $record, new UpdateSupplierData(...self::data($data)), auth()->user(),
                ))->after(fn (Action $action) => $action->getLivewire()->dispatch('workspace-records-updated')),
        ];
    }

    /** @return list<Action> */
    public static function headers(): array
    {
        return [
            CreateAction::make('createSupplier')->label('Create Supplier')->model(Supplier::class)
                ->authorize(fn (): bool => SupplierResource::canCreate())
                ->visible(fn (): bool => SupplierResource::canCreate())
                ->schema(fn (Schema $schema): Schema => SupplierResource::form($schema))
                ->using(fn (array $data) => app(CreateSupplier::class)->handle(
                    new CreateSupplierData(...self::data($data)), auth()->user(),
                ))->after(fn (Action $action) => $action->getLivewire()->dispatch('workspace-records-updated')),
        ];
    }

    /** Only existing Supplier DTO fields; never mass-assign browser data. @return array<string, mixed> */
    private static function data(array $data): array
    {
        return [
            'name' => $data['name'], 'contactPerson' => $data['contact_person'] ?? null,
            'phone' => $data['phone'] ?? null, 'email' => $data['email'] ?? null,
            'address' => $data['address'] ?? null, 'vatNumber' => $data['vat_number'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
    }
}
