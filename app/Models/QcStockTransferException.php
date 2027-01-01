<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class QcStockTransferException extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['stock_transfer_id' => 'integer', 'stock_transfer_item_id' => 'integer', 'product_id' => 'integer', 'source_warehouse_id' => 'integer', 'destination_warehouse_id' => 'integer', 'requested_quantity' => 'integer', 'quantity' => 'integer', 'approved_by_user_id' => 'integer', 'revoked_by_user_id' => 'integer', 'approved_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn (): never => throw new LogicException('QC transfer exception history cannot be deleted.'));
        static::updating(function (self $exception): void {
            if ($exception->getRawOriginal('revoked_at') !== null
                || array_diff(array_keys($exception->getDirty()), ['revoked_at', 'revoked_by_user_id', 'revocation_reason']) !== []
                || $exception->revoked_at === null || $exception->revoked_by_user_id === null || blank($exception->revocation_reason)) {
                throw new LogicException('Only a complete, one-time QC exception revocation may change history.');
            }
        });
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function transferItem(): BelongsTo
    {
        return $this->belongsTo(StockTransferItem::class, 'stock_transfer_item_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    public function matchesItem(StockTransfer $transfer, StockTransferItem $item): bool
    {
        return $this->stock_transfer_id === (int) $transfer->id && $this->stock_transfer_item_id === (int) $item->id
            && $this->product_id === (int) $item->product_id && $this->requested_quantity === (int) $item->quantity
            && $this->source_warehouse_id === (int) $transfer->source_warehouse_id
            && $this->destination_warehouse_id === (int) $transfer->destination_warehouse_id;
    }
}
