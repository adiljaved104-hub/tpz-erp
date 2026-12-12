<?php

namespace App\Services\Invoices;

use App\Enums\OrderPermission;
use App\Enums\OrderStatus;
use App\Models\MarketplaceOrderInvoice;
use App\Models\Order;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\MarketplaceInvoiceAuthorization;
use App\Services\Authorization\OrderAuthorization;
use App\Services\ReferenceSequenceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class MarketplaceOrderInvoiceService
{
    /** Read-only: rendering or downloading never starts invoice generation. */
    public function summary(Order $order, User $actor): array
    {
        app(OrderAuthorization::class)->authorize($actor, OrderPermission::View, $order);
        $order->loadMissing(['platform', 'marketplaceInvoice.invoice']);
        $record = $order->marketplaceInvoice;
        $eligible = $this->eligible($order);
        if (! $eligible && ! $record) {
            return ['status' => 'not_applicable', 'label' => '—', 'can_generate' => false, 'can_download' => false, 'invoice_number' => null, 'pdf_url' => null];
        }
        $issued = $order->taxInvoices()->where('status', 'issued')->limit(2)->get();
        if ($issued->count() > 1) {
            return ['status' => 'failed', 'label' => 'Invoice Review Required', 'can_generate' => false, 'can_download' => false, 'invoice_number' => null, 'pdf_url' => null];
        }
        $invoice = $issued->first();
        $status = $invoice ? 'generated' : ($order->status !== OrderStatus::Fulfilled ? 'pending_shipment'
            : ($record?->status === 'failed' ? 'failed' : 'not_generated'));
        $auth = app(MarketplaceInvoiceAuthorization::class);
        $download = $invoice !== null && $auth->allows($actor, $order, true);

        return [
            'status' => $status,
            'label' => match ($status) {
                'generated' => 'Generated', 'pending_shipment' => 'Pending Shipment', 'failed' => 'Generation Failed', default => 'Not Generated'
            },
            'invoice_number' => $invoice?->invoice_number,
            'can_generate' => ! $invoice && $eligible && $order->status === OrderStatus::Fulfilled && ! $record?->tax_invoice_id && $auth->allows($actor, $order),
            'can_download' => $download,
            'pdf_url' => $download ? route('tax-invoices.pdf', ['invoice' => $invoice]) : null,
        ];
    }

    public function eligible(Order $order): bool
    {
        return $order->isPlatformSale() && $order->platform?->status === true
            && $order->platform->automatic_tax_invoice_enabled === true;
    }

    public function managed(Order $order): bool
    {
        return $order->isPlatformSale() && ($order->platform?->automatic_tax_invoice_enabled === true
            || $order->marketplaceInvoice !== null);
    }

    public function complete(Order $order): bool
    {
        return filled(trim((string) $order->invoice_customer_name))
            && filled(trim((string) $order->invoice_customer_address))
            && filled(trim((string) $order->external_order_number))
            && $order->items->isNotEmpty()
            && $order->items->every(fn ($item): bool => filled(trim((string) $item->invoice_description)));
    }

    /** Called only by the after-commit hook; invoice failures never undo shipment. */
    public function afterShipment(int $orderId): void
    {
        try {
            $order = Order::query()->with(['platform', 'items', 'fulfillment'])->find($orderId);
            $actor = $order?->fulfillment?->fulfilledBy;
            if (! $order || ! $actor instanceof User || ! $this->eligible($order) || ! $this->complete($order)
                || ! app(MarketplaceInvoiceAuthorization::class)->allows($actor, $order)) {
                return;
            }
            $this->generate($order, $actor);
        } catch (Throwable $exception) {
            // The attempt record is persisted by generate(). Only server logs
            // receive diagnostics; employees receive a generic retry status.
            try {
                report($exception);
            } catch (Throwable) {
                // Even a reporting transport failure must not turn a committed
                // shipment into an apparent failed stock operation.
            }
        }
    }

    /**
     * Never calls shipment, reservation, inventory posting, receipts or journals.
     * Metadata editing, existing-invoice adoption and issue share one order lock.
     */
    public function generate(Order $order, User $actor, ?array $metadata = null): TaxInvoice
    {
        app(MarketplaceInvoiceAuthorization::class)->authorize($actor, $order);

        return app(MarketplaceInvoiceLock::class)->run($order->id, function () use ($order, $actor, $metadata): TaxInvoice {
            $state = DB::transaction(function () use ($order, $actor, $metadata): MarketplaceOrderInvoice {
                $locked = Order::query()->with(['platform', 'items', 'fulfillment'])->lockForUpdate()->findOrFail($order->id);
                app(MarketplaceInvoiceAuthorization::class)->authorize($actor, $locked);
                if (! $this->eligible($locked) || $locked->status !== OrderStatus::Fulfilled || ! $locked->fulfillment) {
                    throw ValidationException::withMessages(['invoice' => 'Only a shipped Order on an enabled marketplace may generate an Invoice.']);
                }
                $state = MarketplaceOrderInvoice::query()->firstOrCreate(['order_id' => $locked->id], [
                    'idempotency_key' => (string) Str::uuid(), 'requested_by_user_id' => $actor->id,
                ]);
                $issued = $locked->taxInvoices()->where('status', 'issued')->limit(2)->get();
                if ($issued->count() > 1) {
                    throw ValidationException::withMessages(['invoice' => 'Multiple issued Invoices are explicitly linked to this Order. An authorized invoice review is required; no association will be guessed.']);
                }
                $existing = $issued->first();
                if ($existing) {
                    $state->update(['tax_invoice_id' => $existing->id, 'status' => 'generated', 'last_error_code' => null]);

                    return $state;
                }
                if ($state->tax_invoice_id !== null) {
                    throw ValidationException::withMessages(['invoice' => 'This Invoice was voided. Use the existing authorized correction workflow; do not automatically reissue it.']);
                }
                $this->assertNoUnlinkedIssuedInvoice($locked);
                if ($metadata !== null) {
                    $this->saveMetadata($locked, $metadata, $actor);
                }
                if (! $this->complete($locked->refresh()->load('items'))) {
                    throw ValidationException::withMessages(['invoice' => 'Enter customer name, address, marketplace Order ID and an invoice title for every item. Shipment is not repeated.']);
                }

                return $state;
            });
            if ($state->tax_invoice_id) {
                return $state->invoice;
            }

            // Durable number reservation occurs at transaction level ZERO under
            // the same per-order session lock. Retrying reuses this reservation,
            // never rewinds the official sequence or changes its owner.
            try {
                if ($state->reserved_invoice_number === null) {
                    $settings = app(InvoiceSettingsService::class)->settings();
                    $number = app(ReferenceSequenceService::class)->nextTaxInvoiceNumber($settings->invoice_prefix, (int) $settings->starting_number);
                    $state->update(['reserved_invoice_number' => $number]);
                }

                return DB::transaction(function () use ($order, $actor, $state): TaxInvoice {
                    $locked = Order::query()->with(['items', 'platform', 'fulfillment'])->lockForUpdate()->findOrFail($order->id);
                    app(MarketplaceInvoiceAuthorization::class)->authorize($actor, $locked);
                    if (! $this->eligible($locked) || ! $this->complete($locked) || $locked->status !== OrderStatus::Fulfilled) {
                        throw ValidationException::withMessages(['invoice' => 'Order eligibility changed. Refresh before generating an Invoice.']);
                    }
                    $existing = $locked->taxInvoices()->where('status', 'issued')->first();
                    $invoice = $existing ?? app(TaxInvoiceService::class)->createForMarketplaceOrder(
                        $locked, $actor, $state->idempotency_key, $state->reserved_invoice_number,
                    );
                    $state->update(['tax_invoice_id' => $invoice->id, 'status' => 'generated',
                        'attempts' => $state->attempts + 1, 'last_error_code' => null, 'requested_by_user_id' => $actor->id]);
                    app(ActivityLogger::class)->log('order.marketplace_invoice.generated', $actor, $locked, [
                        'invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number,
                        'idempotency_key' => $state->idempotency_key, 'order_reference' => $locked->reference,
                    ]);

                    return $invoice;
                });
            } catch (Throwable $exception) {
                $state->refresh()->update(['status' => 'failed', 'attempts' => $state->attempts + 1, 'last_error_code' => 'invoice_generation_failed']);
                app(ActivityLogger::class)->log('order.marketplace_invoice.failed', $actor, $order, ['idempotency_key' => $state->idempotency_key]);
                throw $exception;
            }
        });
    }

    public function assertNoUnlinkedIssuedInvoice(Order $order): void
    {
        $references = array_values(array_filter([mb_strtolower(trim((string) $order->reference)), mb_strtolower(trim((string) $order->external_order_number))], fn (string $reference): bool => $reference !== ''));
        if (TaxInvoice::query()->where('status', 'issued')->whereNull('source_order_id')->whereIn(DB::raw('LOWER(TRIM(order_reference))'), $references)->exists()) {
            throw ValidationException::withMessages(['invoice' => 'An issued Tax Invoice already matches this Order or marketplace reference without a confirmed Order link. An authorized invoice review is required before another Invoice can be generated. Existing Invoices have not been changed.']);
        }
    }

    private function saveMetadata(Order $order, array $data, User $actor): void
    {
        if (is_string($data['invoice_customer_trn'] ?? null)) {
            $trn = trim($data['invoice_customer_trn']);
            $data['invoice_customer_trn'] = $trn === '' ? null : $trn;
        }
        $data = validator($data, [
            'invoice_customer_name' => 'required|string|max:255',
            'invoice_customer_address' => 'required|string|max:2000',
            'invoice_customer_trn' => ['nullable', 'string', 'regex:/^[0-9]{15}$/'],
            'items' => 'required|array|min:1|max:100', 'items.*.id' => 'required|integer|distinct',
            'items.*.invoice_description' => 'required|string|max:2000',
        ])->validate();
        $ids = array_map('intval', array_column($data['items'], 'id'));
        $actual = $order->items->pluck('id')->all();
        sort($ids);
        sort($actual);
        if ($ids !== $actual) {
            throw ValidationException::withMessages(['items' => 'Invoice details must cover exactly this Order’s items.']);
        }
        $order->forceFill(['invoice_customer_name' => trim($data['invoice_customer_name']), 'invoice_customer_address' => trim($data['invoice_customer_address']),
            'invoice_customer_trn' => array_key_exists('invoice_customer_trn', $data) ? ($data['invoice_customer_trn'] ?: null) : $order->invoice_customer_trn])->save();
        foreach ($data['items'] as $item) {
            $order->items->find($item['id'])->forceFill(['invoice_description' => trim($item['invoice_description'])])->save();
        }
        app(ActivityLogger::class)->log('order.marketplace_invoice.details_updated', $actor, $order, ['changed_fields' => ['invoice_customer_name', 'invoice_customer_address', 'invoice_customer_trn', 'invoice_description']]);
    }
}
