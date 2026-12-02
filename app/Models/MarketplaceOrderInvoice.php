<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketplaceOrderInvoice extends Model
{
    protected $guarded = [];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Marketplace invoice links are durable audit records.'));
        static::updating(function (self $record): void {
            if ($record->isDirty(['order_id', 'idempotency_key'])
                || ($record->getRawOriginal('reserved_invoice_number') !== null && $record->isDirty('reserved_invoice_number'))) {
                throw new \LogicException('The invoice Order, idempotency key and reserved number cannot be reassigned.');
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(TaxInvoice::class, 'tax_invoice_id');
    }
}
