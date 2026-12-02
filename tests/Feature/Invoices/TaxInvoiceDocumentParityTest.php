<?php

namespace Tests\Feature\Invoices;

use App\Enums\EmployeeRole;
use App\Filament\Resources\TaxInvoices\Pages\CreateTaxInvoice;
use App\Filament\Resources\TaxInvoices\Pages\ViewTaxInvoice;
use App\Models\Employee;
use App\Models\MarketplacePlatform;
use App\Models\Order;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CompanyProfileService;
use App\Services\Invoices\InvoiceSettingsService;
use App\Services\Invoices\InvoiceVerificationService;
use App\Services\Invoices\TaxInvoiceDocumentService;
use App\Services\Invoices\TaxInvoiceService;
use App\Support\ArabicPdfText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class TaxInvoiceDocumentParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_confirmed_customer_payment_automatically_uses_invoice_total_and_zero_balance(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = app(TaxInvoiceService::class)->create([
            'customer_name' => 'Paid customer', 'customer_address' => 'Dubai, UAE',
            'order_reference' => 'PAID-ORDER', 'invoice_date' => '2026-11-27',
            'payment_received_in_full' => true, 'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Laptop', 'quantity' => 2, 'unit_price_including_vat' => '2500.00']],
        ], $owner);

        $this->assertSame('5000.00', $invoice->grand_total);
        $payment = $invoice->fresh()->seller_snapshot['payment_receipt_snapshot'];
        $this->assertSame('confirmed_paid_in_full', $payment['status']);
        $this->assertSame('5000.00', $payment['amount_received_aed']);
        $this->assertSame('0.00', $payment['balance_due_aed']);
        $this->assertSame($owner->id, $payment['confirmed_by_user_id']);

        $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()
            ->assertSee('Payment received')
            ->assertSee('5,000.00')
            ->assertDontSee('Balance due')
            ->assertSee('Supply date')
            ->assertSee('27 Nov 2026')
            ->assertDontSee('Full customer payment was confirmed when this invoice was issued.')
            ->assertDontSee('Unit prices include 5.00% VAT')
            ->assertSee('Total VAT');

        $download = $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice]));
        $download->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $download->getContent());
    }

    public function test_legacy_and_unconfirmed_invoices_do_not_claim_receipt_or_zero_balance(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = $this->invoice($owner);
        // Simulate a pre-payment-status/supply-date legacy invoice in this disposable DB.
        DB::table('tax_invoice_payment_events')->where('tax_invoice_id', $invoice->id)->delete();
        $legacySnapshot = $invoice->seller_snapshot;
        unset($legacySnapshot['supply_date_snapshot']);
        DB::table('tax_invoices')->where('id', $invoice->id)->update([
            'seller_snapshot' => json_encode($legacySnapshot, JSON_THROW_ON_ERROR),
        ]);
        $invoice->refresh();

        $this->assertArrayNotHasKey('supply_date_snapshot', $invoice->seller_snapshot);
        $this->assertArrayNotHasKey('payment_receipt_snapshot', $invoice->seller_snapshot);
        $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()
            ->assertSee('Payment received')
            ->assertSee('Not recorded')
            ->assertSee('Balance due')
            ->assertSee('Not verified')
            ->assertDontSee('Customer payment is not recorded on this invoice.');
    }

    public function test_new_unpaid_invoice_shows_full_balance_and_default_same_day_supply_date(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = app(TaxInvoiceService::class)->create([
            'customer_name' => 'Unpaid Customer', 'customer_address' => 'Dubai, UAE',
            'order_reference' => 'UNPAID-ORDER', 'invoice_date' => '2026-11-27',
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Laptop', 'quantity' => 1, 'unit_price_including_vat' => '5000.00']],
        ], $owner);

        $this->assertSame('unpaid', $invoice->fresh()->payment_status);
        $event = $invoice->fresh()->latestPaymentEvent;
        $this->assertSame('invoice_issuance', $event->source);
        $this->assertSame('0.00', $event->payment_received_aed);
        $this->assertSame('5000.00', $event->balance_due_aed);
        $this->assertSame('2026-11-27', $invoice->seller_snapshot['supply_date_snapshot']);

        $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()
            ->assertSee('Supply date')
            ->assertSee('27 Nov 2026')
            ->assertSee('Payment received')
            ->assertSee('Balance due')
            ->assertSee('5,000.00')
            ->assertDontSee('Not verified')
            ->assertDontSee('Not recorded')
            ->assertDontSee('Customer payment is not recorded on this invoice.')
            ->assertDontSee('Unit prices include 5.00% VAT');
    }

    public function test_marketplace_orders_default_to_paid_and_manual_invoices_accept_both_statuses(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $order = Order::query()->create([
            'reference' => 'SO-224-MARKETPLACE', 'external_order_number' => 'AMZ-224-PAID',
            'marketplace_platform_id' => MarketplacePlatform::factory()->create(['name' => 'Amazon'])->id,
            'source' => 'marketplace', 'status' => 'reserved', 'warehouse_id' => Warehouse::factory()->create()->id,
            'order_date' => today()->toDateString(), 'created_by_user_id' => $owner->id,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $items = [['description' => 'Marketplace laptop', 'quantity' => 1, 'unit_price_including_vat' => '530.00']];
        $marketplaceInvoice = app(TaxInvoiceService::class)->create([
            'source_order_id' => $order->id, 'customer_name' => 'Marketplace customer', 'customer_address' => 'Dubai',
            'order_reference' => 'AMZ-224-PAID', 'invoice_date' => '2026-11-27',
            'idempotency_key' => (string) Str::uuid(), 'items' => $items,
        ], $owner);

        $marketplaceEvent = $marketplaceInvoice->fresh()->latestPaymentEvent;
        $this->assertSame('paid', $marketplaceInvoice->fresh()->payment_status);
        $this->assertSame('marketplace_order', $marketplaceEvent->source);
        $this->assertSame('AMZ-224-PAID', $marketplaceEvent->evidence_reference);
        $this->assertSame('530.00', $marketplaceEvent->payment_received_aed);
        $this->assertSame('0.00', $marketplaceEvent->balance_due_aed);

        $manualPaid = app(TaxInvoiceService::class)->create([
            'customer_name' => 'Manual customer', 'customer_address' => 'Dubai', 'order_reference' => 'MANUAL-PAID',
            'invoice_date' => '2026-11-27', 'payment_status' => 'paid', 'idempotency_key' => (string) Str::uuid(), 'items' => $items,
        ], $owner);
        $manualUnpaid = app(TaxInvoiceService::class)->create([
            'customer_name' => 'Accounts customer', 'customer_address' => 'Dubai', 'order_reference' => 'ACCOUNTS-UNPAID',
            'invoice_date' => '2026-11-27', 'payment_status' => 'unpaid', 'idempotency_key' => (string) Str::uuid(), 'items' => $items,
        ], $owner);

        $this->assertSame('paid', $manualPaid->fresh()->payment_status);
        $this->assertSame('unpaid', $manualUnpaid->fresh()->payment_status);
        $html = view('invoices.tax-invoice', app(TaxInvoiceDocumentService::class)->printViewData($marketplaceInvoice))->render();
        $this->assertStringContainsString('AMZ-224-PAID', $html);
        $this->assertStringContainsString('AMAZON.AE ORDER', $html);
    }

    public function test_invoice_creation_uses_stamp_and_paid_unpaid_segmented_controls(): void
    {
        $owner = $this->owner();

        Livewire::actingAs($owner)->test(CreateTaxInvoice::class)
            ->assertSee('Include Stamp')
            ->assertSee('Payment Status')
            ->assertSee('Paid')
            ->assertSee('Unpaid')
            ->assertDontSee('I confirm full customer payment has already been received');
    }

    public function test_stamp_choice_is_snapshotted_and_controls_print_and_pdf_consistently(): void
    {
        Storage::fake('public');
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $settings = app(InvoiceSettingsService::class);
        $settings->saveInvoiceStamp(UploadedFile::fake()->image('company-stamp.png', 600, 200), true, $owner);
        $included = app(TaxInvoiceService::class)->create([
            'customer_name' => 'Stamped customer', 'customer_address' => 'Dubai', 'order_reference' => 'STAMP-ON',
            'invoice_date' => '2026-11-27', 'include_stamp' => true, 'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Laptop', 'quantity' => 1, 'unit_price_including_vat' => '530.00']],
        ], $owner);

        $settings->saveInvoiceStamp(null, false, $owner);
        $excluded = app(TaxInvoiceService::class)->create([
            'customer_name' => 'Unstamped customer', 'customer_address' => 'Dubai', 'order_reference' => 'STAMP-OFF',
            'invoice_date' => '2026-11-27', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Laptop', 'quantity' => 1, 'unit_price_including_vat' => '530.00']],
        ], $owner);

        $includedData = app(TaxInvoiceDocumentService::class)->printViewData($included->fresh());
        $excludedData = app(TaxInvoiceDocumentService::class)->printViewData($excluded->fresh());
        $this->assertNotNull($includedData['stampDataUri']);
        $this->assertNull($excludedData['stampDataUri']);
        $this->assertSame($included->seller_snapshot['invoice_stamp_snapshot']['stamp_path'], $excluded->seller_snapshot['invoice_stamp_snapshot']['stamp_path']);
        $this->assertTrue($included->seller_snapshot['invoice_stamp_snapshot']['included']);
        $this->assertFalse($excluded->seller_snapshot['invoice_stamp_snapshot']['included']);

        $printed = view('invoices.tax-invoice', $includedData)->render();
        $this->assertStringContainsString('class="stamp"', $printed);
        $this->assertStringContainsString('max-width: 25mm', $printed);
        $this->assertStringContainsString('max-height: 16mm', $printed);
        $this->assertStringContainsString('object-fit: contain', $printed);
        $this->assertStringContainsString('border-left: 1.5mm solid #fff', $printed);
        $this->assertStringNotContainsString('class="stamp"', view('invoices.tax-invoice', $excludedData)->render());
        $download = app(TaxInvoiceDocumentService::class)->pdf($included->fresh())->output();
        $this->assertStringStartsWith('%PDF-', $download);
    }

    public function test_partial_payment_amounts_remain_visible_and_cannot_be_reset_to_unpaid(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = $this->invoice($owner);
        $partial = $invoice->paymentEvents()->create([
            'changed_by_user_id' => $owner->id, 'status' => 'partial',
            'payment_received_aed' => '200.00', 'balance_due_aed' => '330.00',
            'source' => 'marketplace_order', 'evidence_reference' => 'PARTIAL-SETTLEMENT-224',
        ]);

        try {
            app(TaxInvoiceService::class)->markPaymentStatus($invoice, 'unpaid', null, 'No remaining funds received.', $owner);
            $this->fail('A partial payment was reset by the Unpaid action.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $this->assertSame($partial->id, $invoice->fresh()->latestPaymentEvent->id);
        $this->assertDatabaseCount('tax_invoice_payment_events', 2);
        $html = view('invoices.tax-invoice', app(TaxInvoiceDocumentService::class)->printViewData($invoice->fresh()))->render();
        $this->assertStringContainsString('200.00', $html);
        $this->assertStringContainsString('330.00', $html);
    }

    public function test_real_supply_date_can_differ_without_changing_invoice_date(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = app(TaxInvoiceService::class)->create([
            'customer_name' => 'Customer', 'customer_address' => 'Dubai, UAE',
            'order_reference' => 'DELIVERED-LATER', 'invoice_date' => '2026-11-27',
            'supply_date' => '2026-11-28',
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Laptop', 'quantity' => 1, 'unit_price_including_vat' => '105.00']],
        ], $owner);

        $this->assertSame('2026-11-28', $invoice->seller_snapshot['supply_date_snapshot']);
        $this->assertSame('2026-11-27', $invoice->invoice_date->toDateString());

        $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()
            ->assertSee('27 Nov 2026')
            ->assertSee('28 Nov 2026');
    }

    public function test_staff_cannot_mark_an_invoice_paid_even_when_able_to_issue_it(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $staff = User::factory()->create();
        Employee::factory()->for($staff)->role(EmployeeRole::Staff)->create([
            'email' => $staff->email, 'status' => true,
        ]);

        try {
            app(TaxInvoiceService::class)->create([
                'customer_name' => 'Customer', 'customer_address' => 'Dubai',
                'order_reference' => 'NOT-PAID', 'invoice_date' => '2026-11-27',
                'payment_received_in_full' => true, 'idempotency_key' => (string) Str::uuid(),
                'items' => [['description' => 'Laptop', 'quantity' => 1, 'unit_price_including_vat' => '105.00']],
            ], $staff);
            $this->fail('Staff member was allowed to confirm customer payment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_received_in_full', $exception->errors());
        }
        $this->assertDatabaseCount('tax_invoices', 0);
    }

    public function test_print_document_matches_reference_structure_bilingual_content_logo_and_prices(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('company-profile/logo.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZQmcAAAAASUVORK5CYII=',
        ));
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(), $owner);
        $invoice = $this->invoice($owner);

        $response = $this->actingAs($owner)->get(route('tax-invoices.pdf', [
            'invoice' => $invoice,
            'print' => 1,
        ]));

        $response->assertOk()
            ->assertSeeInOrder([
                'Sample Tech Zone',
                'Electronics Trading L.L.C',
                'منطقة التقنية النموذجية للتجارة الإلكترونية ذ.م.م',
                'TAX INVOICE',
                'فاتورة ضريبية',
                'Trade License No:',
                'BILL TO',
                'ORDER ID',
                'Description / Serial no.',
                '530.00',
                'Terms &amp; Conditions',
                '1 Year Manufacturer Warranty.',
                'ضمان الشركة المصنعة لمدة سنة واحدة.',
                'Subtotal (excl. VAT)',
                '504.76',
                'Invoice total (AED)',
                'Legal company statement.',
                'بيان الشركة القانوني.',
            ], false)
            ->assertSee('data:image/png;base64,', false)
            ->assertSee('@page { size: A4 portrait;', false)
            ->assertSee('window.print()', false)
            ->assertDontSee('GRAND TOTAL AED AED')
            ->assertDontSee('Customer TRN:');
    }

    public function test_customer_trn_is_rendered_only_when_present(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $withoutTrn = $this->invoice($owner);
        $withTrn = $this->invoice($owner, customerTrn: '100200300400500', orderReference: 'ORDER-2');

        $this->actingAs($owner)
            ->get(route('tax-invoices.pdf', ['invoice' => $withoutTrn, 'print' => 1]))
            ->assertOk()
            ->assertDontSee('Customer TRN:');

        $this->actingAs($owner)
            ->get(route('tax-invoices.pdf', ['invoice' => $withTrn, 'print' => 1]))
            ->assertOk()
            ->assertSee('Customer TRN:')
            ->assertSee('class="value invoice-trn" dir="ltr">100200300400500</td>', false);
    }

    public function test_dompdf_receives_connected_visual_order_arabic_and_generates_one_item_pdf(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = $this->invoice($owner);
        $arabic = app(ArabicPdfText::class);
        $shapedHeading = $arabic->forDompdf('فاتورة ضريبية');

        $this->assertSame(
            'efba94efbbb4efba92efbbb3efbaaeefbabf20efba93efbaadefbbaeefba97efba8eefbb93',
            bin2hex($shapedHeading),
        );
        $this->assertMatchesRegularExpression('/[\x{FE70}-\x{FEFF}]/u', $shapedHeading);

        $html = view('invoices.tax-invoice', [
            'invoice' => $invoice,
            'arabic' => $arabic,
            'logoDataUri' => null,
            'verificationUrl' => app(InvoiceVerificationService::class)->url($invoice),
            'documentMode' => 'pdf',
        ])->render();

        $this->assertStringContainsString($shapedHeading, $html);
        $this->assertStringContainsString($arabic->forDompdf('بيان الشركة القانوني.'), $html);

        $response = $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice]));
        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_print_action_uses_official_document_route_and_void_remains_visible(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = $this->invoice($owner);

        Livewire::actingAs($owner)
            ->test(ViewTaxInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertActionHasUrl('print', route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertActionShouldOpenUrlInNewTab('print');

        app(TaxInvoiceService::class)->void($invoice, 'Focused document parity test.', $owner);

        $this->actingAs($owner)
            ->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()
            ->assertSee('<div class="void">VOID</div>', false);
    }

    public function test_stamp_is_snapshotted_and_shared_by_pdf_and_print_without_changing_old_invoices(): void
    {
        Storage::fake('public');
        $firstStamp = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9ZQmcAAAAASUVORK5CYII=');
        $secondStamp = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAACklEQVR4nGNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==');
        Storage::disk('public')->put('company-profile/stamp-first.png', $firstStamp);
        Storage::disk('public')->put('company-profile/stamp-second.png', $secondStamp);

        $owner = $this->owner();
        app(CompanyProfileService::class)->save([
            ...$this->profileData(logoPath: null),
            'stamp_path' => 'company-profile/stamp-first.png',
        ], $owner);
        $invoice = $this->invoice($owner);

        app(CompanyProfileService::class)->save([
            ...$this->profileData(logoPath: null),
            'stamp_path' => 'company-profile/stamp-second.png',
        ], $owner);

        $this->assertSame('company-profile/stamp-first.png', $invoice->fresh()->seller_snapshot['stamp_path']);

        $print = $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]));
        $print->assertOk()
            ->assertSeeInOrder(['Invoice total (AED)', 'Payment received', 'class="stamp"', 'class="footer"'], false)
            ->assertSee('class="document-page bottom-footer"', false)
            ->assertDontSee('class="footer-spacer"', false)
            ->assertSee(base64_encode($firstStamp), false)
            ->assertDontSee(base64_encode($secondStamp), false)
            ->assertSee('Trade License No:')
            ->assertSee('بيان الشركة القانوني.');

        $pdf = $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice]));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page(?!s)/', $pdf->getContent()));
    }

    public function test_invoice_without_stamp_has_a_clean_bottom_footer(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = $this->invoice($owner);

        $this->actingAs($owner)
            ->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()
            ->assertSee('class="document-page bottom-footer"', false)
            ->assertSee('class="footer"', false)
            ->assertDontSee('class="footer-spacer"', false)
            ->assertDontSee('class="stamp-area"', false)
            ->assertDontSee('Company stamp');
    }

    public function test_three_normal_items_generate_one_page_without_separating_the_closing_section(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $items = collect(range(1, 3))->map(fn (int $line): array => [
            'description' => "Laptop product {$line} - normal invoice line",
            'quantity' => 1,
            'unit_price_including_vat' => '530.00',
        ])->all();
        $invoice = $this->invoice($owner, orderReference: 'ORDER-THREE', items: $items);

        $this->actingAs($owner)
            ->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()
            ->assertSee('class="document-page bottom-footer"', false)
            ->assertDontSee('class="footer-spacer"', false);

        $response = $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice]));

        $response->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page(?!s)/', $response->getContent()));
    }

    public function test_long_multi_item_invoice_flows_to_multiple_pages_with_one_ordered_closing_section(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $items = collect(range(1, 10))->map(fn (int $line): array => [
            'description' => str_pad("Long product description {$line}: laptop with extended processor, memory, storage, display, warranty and configuration details.", 250, ' details'),
            'quantity' => 1,
            'unit_price_including_vat' => '530.00',
        ])->all();
        $invoice = $this->invoice($owner, orderReference: 'ORDER-LONG', items: $items);

        $print = $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]));
        $print->assertOk()
            ->assertSee('display: table-header-group', false)
            ->assertSee('page-break-inside: avoid', false)
            ->assertSeeInOrder(['class="items"', 'class="closing-section long-layout"', 'Invoice total (AED)', 'class="company-footer"', 'Verify this invoice:'], false)
            ->assertDontSee('class="footer-spacer"', false);

        $pdf = $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice]));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertGreaterThanOrEqual(2, preg_match_all('/\/Type\s*\/Page(?!s)/', $pdf->getContent()));
    }

    public function test_issue_224_visual_samples_cover_stamp_payment_marketplace_and_multi_page(): void
    {
        $owner = $this->owner();
        Storage::fake('public');
        Storage::disk('public')->put('company-profile/logo.png', file_get_contents(public_path('branding/tech-point-zone-logo.png')));
        app(CompanyProfileService::class)->save($this->profileData(), $owner);

        // This is a clearly labelled synthetic image, not a legal company stamp.
        $image = imagecreatetruecolor(360, 100);
        imagefilledrectangle($image, 0, 0, 359, 99, imagecolorallocate($image, 255, 255, 255));
        $ink = imagecolorallocate($image, 140, 35, 35);
        imagerectangle($image, 3, 3, 356, 96, $ink);
        imagestring($image, 5, 15, 20, 'SAMPLE - NOT ISSUED', $ink);
        imagestring($image, 5, 15, 52, 'TEST STAMP ONLY', $ink);
        ob_start();
        imagepng($image);
        $stamp = ob_get_clean();
        app(InvoiceSettingsService::class)->saveInvoiceStamp(UploadedFile::fake()->createWithContent('sample-stamp.png', $stamp), true, $owner);

        $order = Order::query()->create([
            'reference' => 'SO-SAMPLE-224',
            'external_order_number' => 'AMZ-SAMPLE-224-000123',
            'marketplace_platform_id' => MarketplacePlatform::factory()->create(['name' => 'Amazon UAE'])->id,
            'source' => 'marketplace', 'status' => 'reserved', 'warehouse_id' => Warehouse::factory()->create()->id,
            'order_date' => today()->toDateString(), 'created_by_user_id' => $owner->id,
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $description = 'SAMPLE - NOT ISSUED: Laptop with Intel Core Ultra 9 processor, 16-inch QHD display, 32 GB DDR5 memory, 1 TB NVMe SSD, Wi-Fi 7, Windows 11 Pro and 1-year manufacturer warranty.';
        $documents = app(TaxInvoiceDocumentService::class);
        foreach ([
            ['paid_with_stamp', 'paid', true, 1, false],
            ['paid_without_stamp', 'paid', false, 1, false],
            ['unpaid_with_stamp', 'unpaid', true, 1, false],
            ['unpaid_without_stamp', 'unpaid', false, 1, false],
            ['multiple_products', 'unpaid', false, 5, false],
            ['marketplace_order_id', 'paid', true, 1, true],
        ] as [$name, $status, $includeStamp, $count, $marketplace]) {
            $items = collect(range(1, $count))->map(fn (int $line): array => [
                'description' => $count > 1 ? $description.' Sample item '.$line.'. Includes the original power adapter and manufacturer packaging.' : $description,
                'quantity' => 1,
                'unit_price_including_vat' => '9150.00',
            ])->all();
            $invoice = app(TaxInvoiceService::class)->create([
                'source_order_id' => $marketplace ? $order->id : null,
                'order_reference' => $marketplace ? $order->reference : 'SAMPLE-224-'.$name,
                'customer_name' => 'SAMPLE - NOT ISSUED',
                'customer_address' => 'SYNTHETIC TEST DATA ONLY, Dubai',
                'customer_trn' => '100000000000001',
                'invoice_date' => today()->toDateString(),
                'payment_status' => $status,
                'include_stamp' => $includeStamp,
                'idempotency_key' => (string) Str::uuid(),
                'items' => $items,
            ], $owner);
            $data = $documents->printViewData($invoice);
            $html = view('invoices.tax-invoice', $data)->render();
            $this->assertSame($includeStamp, $data['stampDataUri'] !== null);
            $this->assertSame($status === 'unpaid', str_contains($html, '>Balance due<'));
            $this->assertStringNotContainsString('Unit prices include 5.00% VAT', $html);
            $this->assertStringNotContainsString('VAT included (AED)', $html);
            $this->assertStringContainsString('Total VAT', $html);
            if ($marketplace) {
                $this->assertStringContainsString('AMZ-SAMPLE-224-000123', $html);
            }
            $pdf = $documents->pdf($invoice);
            $pdf->render();
            if (getenv('CI') === 'true') {
                $directory = storage_path('app/ci-invoice-pdf-previews');
                File::ensureDirectoryExists($directory);
                file_put_contents($directory.'/ISSUE224_'.$name.'.pdf', $pdf->output());
            }
            $this->assertSame($count === 1 ? 1 : 2, $pdf->getDomPDF()->getCanvas()->get_page_count(), $name);
        }
    }

    public function test_recorded_supply_date_before_invoice_date_remains_in_the_issued_snapshot(): void
    {
        $owner = $this->owner();
        app(CompanyProfileService::class)->save($this->profileData(logoPath: null), $owner);
        $invoice = app(TaxInvoiceService::class)->create([
            'customer_name' => 'SAMPLE CUSTOMER - NOT ISSUED', 'customer_address' => 'Sample billing address, Dubai, UAE',
            'order_reference' => 'SAMPLE-DELIVERY-BEFORE-INVOICE', 'invoice_date' => '2026-11-30',
            'supply_date' => '2026-11-25',
            'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Sample laptop', 'quantity' => 1, 'unit_price_including_vat' => '105.00']],
        ], $owner);

        $this->assertSame('2026-11-25', $invoice->seller_snapshot['supply_date_snapshot']);
        $this->assertSame('2026-11-30', $invoice->invoice_date->toDateString());
        $this->assertSame('2026-11-25', $invoice->fresh()->seller_snapshot['supply_date_snapshot']);
        $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()
            ->assertSee('30 Nov 2026')
            ->assertSee('25 Nov 2026');
    }

    /** @param array<int, array<string, mixed>>|null $items */
    private function invoice(User $actor, ?string $customerTrn = null, string $orderReference = 'ORDER-1', ?array $items = null): TaxInvoice
    {
        return app(TaxInvoiceService::class)->create([
            'customer_name' => 'Sample customer',
            'customer_address' => 'Dubai, United Arab Emirates',
            'customer_trn' => $customerTrn,
            'order_reference' => $orderReference,
            'invoice_date' => '2026-08-24',
            'idempotency_key' => (string) Str::uuid(),
            'items' => $items ?? [[
                'description' => 'Apple MacBook Air 13.3-inch 2017',
                'quantity' => 1,
                'unit_price_including_vat' => '530.00',
            ]],
        ], $actor);
    }

    /** @return array<string, mixed> */
    private function profileData(?string $logoPath = 'company-profile/logo.png'): array
    {
        return [
            'company_name_en' => 'Sample Tech Zone Electronics Trading L.L.C',
            'company_name_ar' => 'منطقة التقنية النموذجية للتجارة الإلكترونية ذ.م.م',
            'logo_path' => $logoPath,
            'trn' => '000000000000000',
            'trade_license_number' => 'SAMPLE-LICENSE-001',
            'ded_registration_number' => 'SAMPLE-REG-001',
            'address_en' => 'Sample Business Building - Shop 8, Dubai, UAE',
            'address_ar' => 'مبنى تجاري نموذجي - محل رقم 8، دبي، الإمارات العربية المتحدة',
            'phone' => '+971-50-000-0000',
            'mobile' => '+971-55-000-0000',
            'email' => 'billing@example.test',
            'legal_statement_en' => 'Legal company statement.',
            'legal_statement_ar' => 'بيان الشركة القانوني.',
        ];
    }

    private function owner(): User
    {
        $user = User::factory()->create();
        Employee::factory()->for($user)->role(EmployeeRole::Owner)->create([
            'email' => $user->email,
            'status' => true,
        ]);

        return $user->refresh();
    }
}
