<?php

namespace App\Services\Invoices;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\InvoicePermission;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\ProductCondition;
use App\Enums\ProductTitleMode;
use App\Enums\TaxInvoiceTermsProfile;
use App\Models\MarketplaceOrderInvoice;
use App\Models\Order;
use App\Models\TaxInvoice;
use App\Models\TaxInvoiceAdjustmentDocument;
use App\Models\TaxInvoiceCustomerRevision;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Authorization\InvoiceAuthorization;
use App\Services\Authorization\MarketplaceInvoiceAuthorization;
use App\Services\CompanyProfileService;
use App\Services\ReferenceSequenceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TaxInvoiceService
{
    public function __construct(private readonly InvoiceAuthorization $authorization, private readonly ReferenceSequenceService $references, private readonly CompanyProfileService $company, private readonly InvoiceSettingsService $settings, private readonly ActivityLogger $activity, private readonly TaxInvoiceOrderImportService $orderImport) {}

    public function create(array $data, User $actor, ?string $reservedInvoiceNumber = null): TaxInvoice
    {
        $this->authorization->authorize($actor, InvoicePermission::Create);
        $source = filled($data['source_order_id'] ?? null) ? Order::query()->find((int) $data['source_order_id']) : null;
        if ($source && app(MarketplaceOrderInvoiceService::class)->managed($source)) {
            // Existing quotation/invoice callers can own an outer transaction
            // with a number already allocated through the canonical sequence.
            // Preserve that API, but never allocate a number inside it.
            if (DB::transactionLevel() > 0) {
                if ($reservedInvoiceNumber === null) {
                    throw new \LogicException('Preallocate the Invoice number before opening a business transaction.');
                }

                return $this->issue($data, $actor, $reservedInvoiceNumber);
            }

            return app(MarketplaceInvoiceLock::class)->run($source->id, function () use ($source, $data, $actor, $reservedInvoiceNumber): TaxInvoice {
                $existing = $source->taxInvoices()->where('status', 'issued')->first();
                if ($existing && $existing->idempotency_key !== ($data['idempotency_key'] ?? null)) {
                    throw ValidationException::withMessages(['source_order_id' => 'This Order already has an issued Tax Invoice. Open its existing Invoice.']);
                }
                if (! $existing) {
                    app(MarketplaceOrderInvoiceService::class)->assertNoUnlinkedIssuedInvoice($source);
                }

                return $this->issue($data, $actor, $reservedInvoiceNumber);
            });
        }

        return $this->issue($data, $actor, $reservedInvoiceNumber);
    }

    /** Narrow order capability: never grants general invoice-module access. */
    public function createForMarketplaceOrder(Order $order, User $actor, string $key, string $number): TaxInvoice
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Marketplace invoice posting requires its order transaction.');
        }
        $order = Order::query()->with(['items', 'platform', 'fulfillment'])->lockForUpdate()->findOrFail($order->id);
        app(MarketplaceInvoiceAuthorization::class)->authorize($actor, $order);
        $workflow = app(MarketplaceOrderInvoiceService::class);
        if ($order->status !== OrderStatus::Fulfilled || ! $order->fulfillment
            || ! $workflow->eligible($order) || ! $workflow->complete($order)
            || ! MarketplaceOrderInvoice::query()->where('order_id', $order->id)
                ->where('idempotency_key', $key)->where('reserved_invoice_number', $number)->exists()) {
            throw ValidationException::withMessages(['invoice' => 'The shipped Order and its reserved invoice identity must remain valid.']);
        }
        $data = $this->orderImport->prefill($actor, $order->id);
        if ($data === null) {
            throw ValidationException::withMessages(['invoice' => 'This Order is no longer available for invoicing.']);
        }
        foreach ($data['items'] as &$item) {
            $item['description'] = $order->items->find($item['source_order_item_id'])->invoice_description;
        }
        unset($item);
        $data = array_merge($data, [
            'customer_name' => $order->invoice_customer_name, 'customer_address' => $order->invoice_customer_address,
            'customer_trn' => $order->invoice_customer_trn,
            'invoice_date' => $order->order_date->toDateString(), 'supply_date' => $order->fulfillment->fulfilled_at->toDateString(),
            'include_stamp' => true, 'payment_status' => 'paid', 'idempotency_key' => $key,
        ]);

        return $this->issue($data, $actor, $number, $order);
    }

    private function issue(array $data, User $actor, ?string $reservedInvoiceNumber, ?Order $marketplaceOrder = null): TaxInvoice
    {
        if ($marketplaceOrder !== null) {
            app(MarketplaceInvoiceAuthorization::class)->authorize($actor, $marketplaceOrder);
        } else {
            $this->authorization->authorize($actor, InvoicePermission::Create);
        }
        $data['title_mode'] ??= ProductTitleMode::Auto->value;
        $data['terms_profile'] ??= TaxInvoiceTermsProfile::Auto->value;
        if (is_string($data['customer_trn'] ?? null)) {
            $trn = trim($data['customer_trn']);
            $data['customer_trn'] = $trn === '' ? null : $trn;
        }
        $validated = validator($data, [
            'customer_name' => ['required', 'string', 'max:255'], 'customer_address' => ['required', 'string', 'max:2000'],
            'customer_trn' => ['nullable', 'string', 'regex:/^[0-9]{15}$/'],
            'customer_phone' => ['nullable', 'string', 'max:40'], 'order_reference' => ['required', 'string', 'max:100'],
            'source_order_id' => ['nullable', 'integer'],
            'title_mode' => ['required', Rule::enum(ProductTitleMode::class)],
            'terms_profile' => ['required', Rule::enum(TaxInvoiceTermsProfile::class)],
            'invoice_date' => ['required', 'date'], 'supply_date' => ['nullable', 'date'], 'idempotency_key' => ['required', 'uuid'], 'items' => ['required', 'array', 'min:1', 'max:100'],
            'include_stamp' => ['sometimes', 'boolean'],
            'payment_status' => ['sometimes', Rule::in(['paid', 'unpaid'])],
            'payment_received_in_full' => ['sometimes', 'boolean'],
            'items.*.description' => ['required', 'string', 'max:2000'], 'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price_including_vat' => ['required', 'decimal:0,2', 'gt:0'],
            'items.*.source_order_item_id' => ['nullable', 'integer'],
        ])->validate();
        if ($existing = TaxInvoice::query()->where('idempotency_key', $validated['idempotency_key'])->first()) {
            return $existing;
        }
        $source = null;
        if (filled($validated['source_order_id'] ?? null)) {
            $source = $this->orderImport->authorizedOrder($actor, (int) $validated['source_order_id']);
            if ($source === null) {
                throw ValidationException::withMessages(['source_order_id' => 'The selected Order is not available for import.']);
            }
            $allowedItemIds = $source->items->pluck('id')->all();
            foreach ($validated['items'] as $index => $item) {
                if (filled($item['source_order_item_id'] ?? null) && ! in_array((int) $item['source_order_item_id'], $allowedItemIds, true)) {
                    throw ValidationException::withMessages(["items.{$index}.source_order_item_id" => 'The selected Order item is not available for import.']);
                }
            }
        } elseif (collect($validated['items'])->contains(fn (array $item): bool => filled($item['source_order_item_id'] ?? null))) {
            throw ValidationException::withMessages(['source_order_id' => 'Select an Order before linking its items.']);
        }
        $requestedPaymentStatus = $validated['payment_status'] ?? (array_key_exists('payment_received_in_full', $validated)
            ? ((bool) $validated['payment_received_in_full'] ? 'paid' : 'unpaid')
            : null);
        $canManagePayment = $marketplaceOrder !== null || $this->authorization->allows($actor, InvoicePermission::ManagePaymentStatus);
        $paymentConfirmed = $requestedPaymentStatus !== null
            ? $requestedPaymentStatus === 'paid'
            : ($source?->source === OrderSource::Marketplace && $canManagePayment);
        if ($paymentConfirmed && ! $canManagePayment) {
            $paymentErrorKey = array_key_exists('payment_status', $validated) ? 'payment_status' : 'payment_received_in_full';
            throw ValidationException::withMessages([
                $paymentErrorKey => 'You do not have permission to confirm full customer payment on a Tax Invoice.',
            ]);
        }
        $termsProfile = TaxInvoiceTermsProfile::from($validated['terms_profile']);
        $includesRenewedTerms = $termsProfile === TaxInvoiceTermsProfile::Renewed
            || ($termsProfile === TaxInvoiceTermsProfile::Auto
                && $source?->items->contains(fn ($item): bool => $item->product?->condition === ProductCondition::Renewed));
        $includesStandardTerms = ! $includesRenewedTerms;
        $settings = $this->settings->settings();
        $profile = $this->company->snapshot();
        $profile['footer_branding'] = app(InvoiceFooterBrandingService::class)->snapshot($settings->footer_branding);
        $stampPath = $settings->company_stamp_path ?: ($profile['stamp_path'] ?? null);
        $includeStamp = (bool) ($validated['include_stamp'] ?? ($settings->show_stamp_by_default ?? true));
        $profile['invoice_stamp_snapshot'] = ['included' => $includeStamp, 'stamp_path' => $stampPath];
        // Supply date defaults to the invoice date unless the operator records an
        // actual different date. It is captured in the immutable issued snapshot.
        $profile['supply_date_snapshot'] = $validated['supply_date'] ?? $validated['invoice_date'];
        $number = $reservedInvoiceNumber ?? $this->references->nextTaxInvoiceNumber($settings->invoice_prefix, (int) $settings->starting_number);
        $totals = $this->calculateTotals($validated['items'], (string) $settings->vat_rate);
        ['vat_rate' => $vatRate, 'divisor' => $divisor, 'grand_total' => $gross, 'subtotal' => $net, 'vat' => $vat] = $totals;

        $paymentEvidenceReference = $paymentConfirmed && ($marketplaceOrder !== null || $source?->source === OrderSource::Marketplace)
            ? (filled($source->external_order_number) ? trim((string) $source->external_order_number) : 'Marketplace order '.$source->reference)
            : ($paymentConfirmed ? 'Confirmed paid at issuance' : null);

        return DB::transaction(function () use ($validated, $actor, $source, $settings, $profile, $number, $vatRate, $gross, $net, $vat, $divisor, $includesStandardTerms, $includesRenewedTerms, $paymentConfirmed, $paymentEvidenceReference, $marketplaceOrder): TaxInvoice {
            $managedSource = false;
            // Financial disclosure, not an accounting posting. Only the authorized
            // actor's affirmative confirmation can produce a paid-in-full invoice.
            // Old issued invoice snapshots remain unchanged.
            if ($paymentConfirmed) {
                $profile['payment_receipt_snapshot'] = [
                    'status' => 'confirmed_paid_in_full',
                    'amount_received_aed' => $gross,
                    'balance_due_aed' => '0.00',
                    'confirmed_by_user_id' => $actor->id,
                    'confirmed_at' => now()->utc()->toIso8601String(),
                    'evidence_reference' => $paymentEvidenceReference,
                ];
            }
            // Freeze the customer-facing marketplace reference at issuance, while the
            // source order is locked. Its later amendments must not rewrite a PDF.
            if ($source !== null) {
                $orderAtIssue = DB::table('orders')->where('id', $source->id)
                    ->lockForUpdate()->first(['reference', 'external_order_number', 'marketplace_platform_id']);
                if ($orderAtIssue === null) {
                    throw ValidationException::withMessages(['source_order_id' => 'The selected Order is no longer available.']);
                }
                $sourceOrder = Order::query()->findOrFail($source->id);
                $managedSource = app(MarketplaceOrderInvoiceService::class)->managed($sourceOrder);
                if ($managedSource) {
                    $actor->load('employee');
                    if ($actor->employee) {
                        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($actor->employee->id);
                    }
                    throw_unless(app(MarketplaceInvoiceAuthorization::class)->canReadOrder($actor, $sourceOrder), AuthorizationException::class);
                }
                if ($managedSource && $sourceOrder->taxInvoices()->where('status', 'issued')->exists()) {
                    throw ValidationException::withMessages(['source_order_id' => 'This marketplace Order already has an issued Tax Invoice. Open its existing Invoice.']);
                }
                if ($managedSource) {
                    app(MarketplaceOrderInvoiceService::class)->assertNoUnlinkedIssuedInvoice($sourceOrder);
                }
                $platformName = $orderAtIssue->marketplace_platform_id === null
                    ? null
                    : DB::table('marketplace_platforms')->where('id', $orderAtIssue->marketplace_platform_id)->value('name');
                $profile['order_context_snapshot'] = [
                    'source_reference' => (string) $orderAtIssue->reference,
                    'external_reference' => filled($orderAtIssue->external_order_number)
                        ? trim((string) $orderAtIssue->external_order_number) : null,
                    'platform_name' => $platformName,
                ];
            }
            $invoice = TaxInvoice::query()->create([
                'invoice_number' => $number, 'order_reference' => $validated['order_reference'] ?? null, 'source_order_id' => $validated['source_order_id'] ?? null, 'invoice_date' => $validated['invoice_date'],
                'title_mode' => $validated['title_mode'], 'terms_profile' => $validated['terms_profile'],
                'customer_phone' => filled($validated['customer_phone'] ?? null) ? trim($validated['customer_phone']) : null,
                'customer_name' => trim($validated['customer_name']), 'customer_address' => $validated['customer_address'] ?? null, 'customer_trn' => $validated['customer_trn'] ?? null,
                'vat_rate' => $vatRate, 'subtotal_excluding_vat' => $net, 'vat_amount' => $vat, 'grand_total' => $gross,
                'seller_snapshot' => $profile, 'terms_en_snapshot' => $includesStandardTerms ? $settings->terms_en : '', 'terms_ar_snapshot' => $includesStandardTerms ? $settings->terms_ar : null,
                'renewed_terms_en_snapshot' => $includesRenewedTerms ? $settings->renewed_terms_en : null,
                'renewed_terms_ar_snapshot' => $includesRenewedTerms ? $settings->renewed_terms_ar : null,
                'status' => 'issued', 'created_by_user_id' => $actor->id, 'issued_at' => now(), 'idempotency_key' => $validated['idempotency_key'],
                'verification_token' => bin2hex(random_bytes(32)),
            ]);
            $this->recordCustomerRevision($invoice, $actor, 0, 'issued', $this->customerFields($invoice));
            foreach (array_values($validated['items']) as $index => $item) {
                $lineGross = bcmul((string) $item['quantity'], (string) $item['unit_price_including_vat'], 2);
                $lineNet = bcadd(bcdiv($lineGross, $divisor, 4), '0.005', 2);
                $invoice->items()->create(['description' => trim($item['description']), 'quantity' => $item['quantity'], 'unit_price_including_vat' => $item['unit_price_including_vat'], 'source_order_item_id' => $item['source_order_item_id'] ?? null, 'subtotal_excluding_vat' => $lineNet, 'vat_amount' => bcsub($lineGross, $lineNet, 2), 'total_including_vat' => $lineGross, 'line_number' => $index + 1]);
            }
            // New invoices are unpaid by default until full receipt is expressly
            // confirmed. An append-only status event makes the displayed balance
            // auditable without changing the immutable invoice financial rows.
            $invoice->paymentEvents()->create([
                'changed_by_user_id' => $actor->id,
                'status' => $paymentConfirmed ? 'paid' : 'unpaid',
                'payment_received_aed' => $paymentConfirmed ? $gross : '0.00',
                'balance_due_aed' => $paymentConfirmed ? '0.00' : $gross,
                'source' => $paymentConfirmed && ($marketplaceOrder !== null || $source?->source === OrderSource::Marketplace)
                    ? 'marketplace_order' : 'invoice_issuance',
                'evidence_reference' => $paymentEvidenceReference,
            ]);
            $this->activity->log('tax_invoice.issued', $actor, $invoice, [
                'invoice_id' => $invoice->id, 'item_count' => count($validated['items']),
                'actor_id' => $actor->id, 'full_payment_confirmed' => $paymentConfirmed,
            ]);
            if ($managedSource && $marketplaceOrder === null) {
                $link = MarketplaceOrderInvoice::query()->firstOrCreate(['order_id' => $source->id], [
                    'idempotency_key' => $validated['idempotency_key'], 'reserved_invoice_number' => $invoice->invoice_number,
                    'requested_by_user_id' => $actor->id,
                ]);
                $link->update(['tax_invoice_id' => $invoice->id, 'status' => 'generated', 'last_error_code' => null]);
                $this->activity->log('order.marketplace_invoice.manual_link_recorded', $actor, $source, ['invoice_id' => $invoice->id]);
            }

            return $invoice->load(['items', 'createdBy']);
        });
    }

    /**
     * Appends an operational payment-state event. No receipt, refund, journal,
     * original invoice field or VAT amount is written by this action.
     */
    public function markPaymentStatus(TaxInvoice $invoice, string $status, ?string $reference, ?string $reason, User $actor): void
    {
        $this->authorization->authorize($actor, InvoicePermission::ManagePaymentStatus, $invoice);
        $validated = validator([
            'status' => $status, 'evidence_reference' => $reference, 'reason' => $reason,
        ], [
            'status' => ['required', Rule::in(['paid', 'unpaid'])],
            'evidence_reference' => [$status === 'paid' ? 'required' : 'nullable', 'string', 'max:190'],
            'reason' => [$status === 'unpaid' ? 'required' : 'nullable', 'string', 'max:2000'],
        ])->validate();
        $reference = trim((string) ($validated['evidence_reference'] ?? ''));
        $reason = trim((string) ($validated['reason'] ?? ''));
        if ($status === 'paid' && mb_strlen($reference) < 4) {
            throw ValidationException::withMessages(['evidence_reference' => 'Enter actual cash collection or payment evidence (at least 4 characters).']);
        }
        if ($status === 'unpaid' && mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => 'Explain why this invoice is being marked unpaid.']);
        }

        DB::transaction(function () use ($invoice, $actor, $status, $reference, $reason): void {
            $locked = TaxInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->authorization->authorize($actor, InvoicePermission::ManagePaymentStatus, $locked);
            if ($locked->status !== 'issued') {
                throw ValidationException::withMessages(['status' => 'A void Tax Invoice cannot have its payment state changed.']);
            }
            $last = $locked->paymentEvents()->orderByDesc('id')->first();
            if ($last?->status === $status) {
                return;
            }
            if ($status === 'unpaid' && $last !== null
                && bccomp((string) $last->payment_received_aed, '0.00', 2) > 0
                && bccomp((string) $last->payment_received_aed, (string) $locked->grand_total, 2) < 0) {
                throw ValidationException::withMessages([
                    'reason' => 'This Invoice has a recorded payment amount. Do not mark it Unpaid unless the payment has been refunded or reversed through the authorized payment workflow.',
                ]);
            }
            $event = $locked->paymentEvents()->create([
                'changed_by_user_id' => $actor->id, 'status' => $status,
                'payment_received_aed' => $status === 'paid' ? $locked->grand_total : '0.00',
                'balance_due_aed' => $status === 'paid' ? '0.00' : $locked->grand_total,
                'evidence_reference' => $reference !== '' ? $reference : null,
                'reason' => $reason !== '' ? $reason : null,
                'source' => 'manual_status',
            ]);
            $this->activity->log('tax_invoice.payment_status_changed', $actor, $locked, [
                'invoice_id' => $locked->id, 'event_id' => $event->id,
                'previous_status' => $last?->status ?? 'unverified',
                'new_status' => $status,
                'actor_id' => $actor->id,
            ]);
        });
    }

    public function void(TaxInvoice $invoice, string $reason, User $actor): TaxInvoice
    {
        $this->authorization->authorize($actor, InvoicePermission::Void, $invoice);
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }

        return DB::transaction(function () use ($invoice, $reason, $actor): TaxInvoice {
            $locked = TaxInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($locked->status === 'void') {
                throw ValidationException::withMessages(['reason' => 'This Invoice has already been voided.']);
            }
            if (TaxInvoiceAdjustmentDocument::query()->where('original_invoice_id', $locked->id)->exists()) {
                throw ValidationException::withMessages(['reason' => 'This Invoice has posted tax adjustment documents. Void is blocked until a compliant reversal workflow is available.']);
            }
            $previousStatus = $locked->status;
            $locked->forceFill(['status' => 'void', 'void_reason' => trim($reason), 'voided_at' => now(), 'voided_by_user_id' => $actor->id])->save();
            $this->activity->log('tax_invoice.voided', $actor, $locked, [
                'invoice_id' => $locked->id,
                'invoice_reference' => $locked->invoice_number,
                'previous_status' => $previousStatus,
                'new_status' => $locked->status,
                'reason' => trim($reason),
                'actor_id' => $actor->id,
            ]);

            return $locked->refresh();
        });
    }

    public function updateCustomerDetails(TaxInvoice $invoice, array $data, User $actor): TaxInvoice
    {
        $validated = validator($data, [
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_trn' => ['nullable', 'string', 'regex:/^[0-9]{15}$/'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'customer_address' => ['required', 'string', 'max:2000'],
            'amendment_reason' => ['required', 'string', 'max:2000'],
            'amendment_idempotency_key' => ['sometimes', 'required', 'uuid'],
        ])->validate();

        $this->authorization->authorize($actor, InvoicePermission::EditCustomerDetails, $invoice);

        return DB::transaction(function () use ($invoice, $validated, $actor): TaxInvoice {
            $locked = TaxInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->authorization->authorize($actor, InvoicePermission::EditCustomerDetails, $locked);

            if ($locked->status === 'void') {
                throw ValidationException::withMessages([
                    'amendment_reason' => 'Void Invoices cannot be amended.',
                ]);
            }

            $previous = $this->customerFields($locked);
            $updated = [
                'customer_name' => trim($validated['customer_name']),
                'customer_phone' => array_key_exists('customer_phone', $validated)
                    ? (filled($validated['customer_phone']) ? trim($validated['customer_phone']) : null)
                    : $locked->customer_phone,
                'customer_trn' => filled($validated['customer_trn'] ?? null) ? trim($validated['customer_trn']) : null,
                'customer_address' => trim($validated['customer_address']),
                'updated_at' => now(),
            ];

            // Fingerprint the submitted intent, including omission of phone, not
            // the current projection (which may have advanced after a retry).
            $intent = array_intersect_key($updated, array_flip(['customer_name', 'customer_address', 'customer_trn']));
            $intent['phone_supplied'] = array_key_exists('customer_phone', $validated);
            $intent['customer_phone'] = $intent['phone_supplied'] ? $updated['customer_phone'] : null;
            $intent['reason'] = trim($validated['amendment_reason']);
            $fingerprint = hash('sha256', json_encode($intent, JSON_THROW_ON_ERROR));
            $requestKey = isset($validated['amendment_idempotency_key'])
                ? strtolower($validated['amendment_idempotency_key']) : (string) Str::uuid();
            $existing = $locked->customerRevisions()->where('idempotency_key', $requestKey)->first();
            if ($existing !== null) {
                if ($existing->origin_kind !== 'amendment'
                    || (int) $existing->recorded_by_user_id !== (int) $actor->id
                    || ! hash_equals((string) $existing->request_fingerprint, $fingerprint)) {
                    throw ValidationException::withMessages(['amendment_idempotency_key' => 'This amendment key was already used for different content.']);
                }

                // Never roll a later valid projection back to an earlier retry.
                return $locked;
            }

            $last = $locked->customerRevisions()->reorder()->orderByDesc('revision_number')->first();
            if ($last === null) {
                // This is what we observe now, not a reconstructed issued fact.
                $last = $this->recordCustomerRevision($locked, $actor, 0, 'legacy_baseline', $previous);
            } elseif ($this->customerFields($last) !== $previous) {
                throw ValidationException::withMessages(['amendment_reason' => 'Customer details and revision history disagree. Stop and review before another correction.']);
            }
            $revision = $this->recordCustomerRevision($locked, $actor, $last->revision_number + 1,
                'amendment', array_intersect_key($updated, $previous), $intent['reason'], $requestKey, $fingerprint);

            DB::table('tax_invoices')->where('id', $locked->id)->update($updated);
            $locked->refresh();

            $this->activity->log('tax_invoice.customer_details_updated', $actor, $locked, [
                'invoice_id' => $locked->id,
                'invoice_reference' => $locked->invoice_number,
                'customer_revision_id' => $revision->id,
                'customer_revision_number' => $revision->revision_number,
                'previous_customer_name' => $previous['customer_name'],
                'new_customer_name' => $locked->customer_name,
                'previous_customer_phone' => $previous['customer_phone'],
                'new_customer_phone' => $locked->customer_phone,
                'previous_customer_trn' => $previous['customer_trn'],
                'new_customer_trn' => $locked->customer_trn,
                'previous_customer_address' => $previous['customer_address'],
                'new_customer_address' => $locked->customer_address,
                'reason' => trim($validated['amendment_reason']),
                'actor_id' => $actor->id,
            ]);

            return $locked;
        });
    }

    /** @return array{customer_name: string, customer_phone: ?string, customer_trn: ?string, customer_address: ?string} */
    private function customerFields(TaxInvoice|TaxInvoiceCustomerRevision $record): array
    {
        return [
            'customer_name' => $record->customer_name,
            'customer_phone' => $record->customer_phone,
            'customer_trn' => $record->customer_trn,
            'customer_address' => $record->customer_address,
        ];
    }

    /** Called only inside the authorized invoice issuance/amendment transaction. */
    private function recordCustomerRevision(TaxInvoice $invoice, User $actor, int $number, string $origin,
        array $customer, ?string $reason = null, ?string $key = null, ?string $fingerprint = null): TaxInvoiceCustomerRevision
    {
        return $invoice->customerRevisions()->create([
            ...$customer, 'revision_number' => $number, 'origin_kind' => $origin,
            'recorded_by_user_id' => $actor->id, 'recorded_at' => now('UTC'),
            'reason' => $reason, 'idempotency_key' => $key ?? (string) Str::uuid(),
            'request_fingerprint' => $fingerprint,
        ]);
    }

    /** @param array<int|string, array<string, mixed>> $items @return array{subtotal: string, vat: string, grand_total: string, vat_rate: string} */
    public function previewTotals(array $items): array
    {
        $totals = $this->calculateTotals(array_values($items), (string) $this->settings->settings()->vat_rate);

        return array_intersect_key($totals, array_flip(['subtotal', 'vat', 'grand_total', 'vat_rate']));
    }

    /** @param array<int, array<string, mixed>> $items @return array{subtotal: string, vat: string, grand_total: string, vat_rate: string, divisor: string} */
    private function calculateTotals(array $items, string $vatRate): array
    {
        $divisor = bcadd('1', bcdiv($vatRate, '100', 8), 8);
        $gross = '0.00';
        $net = '0.00';
        $vat = '0.00';
        foreach ($items as $item) {
            if (! is_numeric($item['quantity'] ?? null) || ! is_numeric($item['unit_price_including_vat'] ?? null)) {
                continue;
            }
            $lineGross = bcmul((string) $item['quantity'], (string) $item['unit_price_including_vat'], 2);
            // UAE full tax invoices round VAT on each invoice line to the nearest fils.
            // Never round the sum of unrounded lines: it can disagree with printed rows.
            $lineNet = bcadd(bcdiv($lineGross, $divisor, 4), '0.005', 2);
            $gross = bcadd($gross, $lineGross, 2);
            $net = bcadd($net, $lineNet, 2);
            $vat = bcadd($vat, bcsub($lineGross, $lineNet, 2), 2);
        }

        return ['subtotal' => $net, 'vat' => $vat, 'grand_total' => $gross, 'vat_rate' => $vatRate, 'divisor' => $divisor];
    }
}
