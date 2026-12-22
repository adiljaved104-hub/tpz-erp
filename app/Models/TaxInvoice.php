<?php

namespace App\Models;

use App\Enums\ProductTitleMode;
use App\Enums\TaxInvoiceTermsProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

class TaxInvoice extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'invoice_date' => 'immutable_date', 'issued_at' => 'immutable_datetime', 'voided_at' => 'immutable_datetime',
            'seller_snapshot' => 'array', 'vat_rate' => 'decimal:2', 'subtotal_excluding_vat' => 'decimal:2',
            'vat_amount' => 'decimal:2', 'grand_total' => 'decimal:2',
            'title_mode' => ProductTitleMode::class,
            'terms_profile' => TaxInvoiceTermsProfile::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (TaxInvoice $invoice): void {
            $allowed = ['status', 'voided_at', 'voided_by_user_id', 'void_reason', 'updated_at'];
            if (array_diff(array_keys($invoice->getDirty()), $allowed) !== []) {
                throw new LogicException('Issued Invoice content is immutable. Void and reissue for material corrections.');
            }
        });
        static::deleting(fn () => throw new LogicException('Tax Invoices cannot be hard-deleted.'));
    }

    public function items(): HasMany
    {
        return $this->hasMany(TaxInvoiceItem::class)->orderBy('line_number');
    }

    public function paymentEvents(): HasMany
    {
        return $this->hasMany(TaxInvoicePaymentEvent::class, 'tax_invoice_id');
    }

    public function latestPaymentEvent(): HasOne
    {
        return $this->hasOne(TaxInvoicePaymentEvent::class, 'tax_invoice_id')->latestOfMany();
    }

    public function getPaymentStatusAttribute(): string
    {
        return $this->latestPaymentEvent?->status ?? 'unverified';
    }

    public function sourceOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'source_order_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    public function customerRevisions(): HasMany
    {
        return $this->hasMany(TaxInvoiceCustomerRevision::class)->orderBy('revision_number');
    }

    public function customerDetailAmendments(): MorphMany
    {
        return $this->morphMany(ActivityLog::class, 'subject')
            ->where('event', 'tax_invoice.customer_details_updated')
            ->latest('created_at')
            ->latest('id');
    }
}
