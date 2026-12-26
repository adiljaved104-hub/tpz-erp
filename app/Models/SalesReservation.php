<?php

namespace App\Models;

use App\Enums\InventoryReservationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesReservation extends Model
{
    protected $guarded = [];

    protected $hidden = ['order_payload', 'idempotency_key', 'request_fingerprint', 'open_external_identity_hash'];

    protected function casts(): array
    {
        return [
            'order_payload' => 'array',
            'released_at' => 'immutable_datetime',
        ];
    }

    public function scopeWithHoldState(Builder $query): Builder
    {
        return $query->withExists([
            'holds as has_active_hold' => fn (Builder $holds) => $holds->where('status', InventoryReservationStatus::Active),
            'holds as has_released_hold' => fn (Builder $holds) => $holds->where('status', InventoryReservationStatus::Released),
        ]);
    }

    public function scopeInStockStatus(Builder $query, InventoryReservationStatus $status): Builder
    {
        if ($status === InventoryReservationStatus::Active) {
            return $query->whereRelation('holds', 'status', InventoryReservationStatus::Active);
        }

        return $query->whereDoesntHave('holds', fn (Builder $holds) => $holds->where('status', InventoryReservationStatus::Active))
            ->when($status === InventoryReservationStatus::Released,
                fn (Builder $groups) => $groups->whereRelation('holds', 'status', InventoryReservationStatus::Released),
                fn (Builder $groups) => $groups->whereDoesntHave('holds', fn (Builder $holds) => $holds->where('status', InventoryReservationStatus::Released)),
            );
    }

    public function stockStatus(): InventoryReservationStatus
    {
        return match (true) {
            (bool) $this->has_active_hold => InventoryReservationStatus::Active,
            (bool) $this->has_released_hold => InventoryReservationStatus::Released,
            default => InventoryReservationStatus::Fulfilled,
        };
    }

    public function holds(): HasMany
    {
        return $this->hasMany(InventoryReservation::class);
    }

    public function convertedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'converted_order_id');
    }
}
