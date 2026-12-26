<?php

namespace App\Models;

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

    public function holds(): HasMany
    {
        return $this->hasMany(InventoryReservation::class);
    }

    public function convertedOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'converted_order_id');
    }
}
