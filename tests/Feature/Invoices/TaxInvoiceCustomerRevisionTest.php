<?php

namespace Tests\Feature\Invoices;

use App\Contracts\EmployeePermissionOverrideResolver;
use App\Enums\EmployeePermissionEffect;
use App\Enums\EmployeeRole;
use App\Enums\InvoicePermission;
use App\Models\Employee;
use App\Models\EmployeePermissionOverride;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CompanyProfileService;
use App\Services\Invoices\TaxInvoiceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class TaxInvoiceCustomerRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_issuance_records_exact_customer_facts_once_without_exposing_history(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $this->profile($owner);
        $key = (string) Str::uuid();
        $extra = ['idempotency_key' => $key, 'customer_trn' => '000000000000015', 'customer_phone' => '0501234567'];
        $invoice = $this->invoice($owner, $extra);
        $revision = $invoice->customerRevisions()->sole();
        $this->assertSame(0, $revision->revision_number);
        $this->assertSame('issued', $revision->origin_kind);
        $this->assertSame('000000000000015', $revision->customer_trn);
        $this->assertSame('0501234567', $revision->customer_phone);
        $this->assertSame('Original Customer', $revision->customer_name);
        $this->assertNull($revision->reason);
        $this->assertSame($owner->id, $revision->recorded_by_user_id);
        $this->assertTrue($revision->recorded_at->greaterThanOrEqualTo($invoice->issued_at));
        $this->assertTrue($revision->recorded_at->lessThanOrEqualTo(now()));
        $this->assertSame($invoice->id, $this->invoice($owner, $extra)->id);
        $this->assertSame(1, $invoice->customerRevisions()->count());
        $this->assertArrayNotHasKey('customer_revisions', $invoice->toArray());
        $this->assertArrayNotHasKey('request_fingerprint', $revision->toArray());
    }

    public function test_corrections_append_history_and_keep_current_pdf_and_financial_snapshots(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $this->profile($owner);
        $invoice = $this->invoice($owner);
        $before = $this->immutableInvoice($invoice);
        $historyCounts = $this->businessHistoryCounts();
        $original = $invoice->customerRevisions()->sole()->getRawOriginal();
        $this->amend($invoice, $owner, ['customer_name' => 'First Correction', 'customer_phone' => '0501234567']);
        $this->amend($invoice, $owner, ['customer_name' => 'Final Correction']);
        $rows = $invoice->customerRevisions()->get();
        $this->assertSame([0, 1, 2], $rows->pluck('revision_number')->all());
        $this->assertSame(['issued', 'amendment', 'amendment'], $rows->pluck('origin_kind')->all());
        $this->assertSame($original, $rows->first()->getRawOriginal());
        $this->assertSame(['Original Customer', 'First Correction', 'Final Correction'], $rows->pluck('customer_name')->all());
        $this->assertSame('0501234567', $rows->last()->customer_phone);
        $this->assertSame('Final Correction', $invoice->fresh()->customer_name);
        $this->assertSame($before, $this->immutableInvoice($invoice->fresh()));
        $this->assertSame($historyCounts, $this->businessHistoryCounts());
        $logs = $invoice->customerDetailAmendments()->get();
        $this->assertCount(2, $logs);
        $this->assertSame($rows->last()->id, $logs->first()->properties['customer_revision_id']);
        $this->actingAs($owner)->get(route('tax-invoices.pdf', ['invoice' => $invoice, 'print' => 1]))
            ->assertOk()->assertSee('Final Correction')->assertDontSee('Original Customer');
    }

    public function test_keyed_retries_are_idempotent_and_never_rewind_a_later_projection(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $this->profile($owner);
        $invoice = $this->invoice($owner);
        $request = ['customer_name' => 'First Correction', 'amendment_idempotency_key' => (string) Str::uuid()];
        $this->amend($invoice, $owner, $request);
        $first = $invoice->customerRevisions()->where('revision_number', 1)->sole()->getRawOriginal();
        $this->amend($invoice, $owner, $request);
        $this->assertSame(2, $invoice->customerRevisions()->count());
        $this->assertSame(1, $invoice->customerDetailAmendments()->count());
        $this->amend($invoice, $owner, ['customer_name' => 'Later Correction', 'customer_phone' => '0509999999']);
        $replayed = $this->amend($invoice, $owner, $request);
        $this->assertSame('Later Correction', $replayed->customer_name);
        $this->assertSame('0509999999', $replayed->customer_phone);
        $this->assertSame(3, $invoice->customerRevisions()->count());
        $this->assertSame(2, $invoice->customerDetailAmendments()->count());
        $this->assertSame($first, $invoice->customerRevisions()->where('revision_number', 1)->sole()->getRawOriginal());
        try {
            $this->amend($invoice, $owner, [...$request, 'customer_name' => 'Conflicting Retry']);
            $this->fail('A key must not be reused with different intent.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amendment_idempotency_key', $error->errors());
        }
        $this->assertSame(3, $invoice->customerRevisions()->count());
    }

    public function test_another_actor_cannot_adopt_an_existing_request_key(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $otherOwner = $this->user(EmployeeRole::Owner);
        $this->profile($owner);
        $invoice = $this->invoice($owner);
        $request = ['amendment_idempotency_key' => (string) Str::uuid()];
        $this->amend($invoice, $owner, $request);
        $this->expectException(ValidationException::class);
        $this->amend($invoice, $otherOwner, $request);
    }

    public function test_legacy_capture_is_forward_only_and_preserves_unvalidated_observed_values(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $this->profile($owner);
        $legacy = $this->legacyInvoice($owner);
        $untouched = $this->legacyInvoice($owner);
        $before = $this->immutableInvoice($legacy);
        $legacyRaw = $untouched->getRawOriginal();
        $this->assertSame(0, $legacy->customerRevisions()->count());
        $this->amend($legacy, $owner);
        $rows = $legacy->customerRevisions()->get();
        $this->assertSame(['legacy_baseline', 'amendment'], $rows->pluck('origin_kind')->all());
        $this->assertSame(str_repeat('0', 30), $rows->first()->customer_trn);
        $this->assertNull($rows->first()->customer_address);
        $this->assertSame($owner->id, $rows->first()->recorded_by_user_id);
        $this->assertTrue($rows->first()->recorded_at->greaterThan($legacy->issued_at));
        $this->assertSame($before, $this->immutableInvoice($legacy->fresh()));
        $this->assertSame($legacyRaw, $untouched->fresh()->getRawOriginal());
        $this->assertSame(0, $untouched->customerRevisions()->count());
    }

    public function test_projection_history_disagreement_fails_closed_without_rewriting_facts(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $this->profile($owner);
        $invoice = $this->invoice($owner);
        DB::table('tax_invoices')->where('id', $invoice->id)->update(['customer_name' => 'Synthetic older writer']);
        try {
            $this->amend($invoice, $owner);
            $this->fail('An unrecorded projection update must be reviewed.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('amendment_reason', $error->errors());
        }
        $this->assertSame(1, $invoice->customerRevisions()->count());
        $this->assertSame('Original Customer', $invoice->customerRevisions()->sole()->customer_name);
        $this->assertSame('Synthetic older writer', $invoice->fresh()->customer_name);
        $this->assertSame(0, $invoice->customerDetailAmendments()->count());
    }

    public function test_audit_failure_rolls_back_history_projection_and_lazy_legacy_capture(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $this->profile($owner);
        foreach ([$this->invoice($owner), $this->legacyInvoice($owner)] as $invoice) {
            $before = $invoice->refresh()->getRawOriginal();
            $count = $invoice->customerRevisions()->count();
            $logger = app(ActivityLogger::class);
            $this->mock(ActivityLogger::class)->shouldReceive('log')->once()->andThrow(new RuntimeException('Synthetic audit failure'));
            try {
                $this->amend($invoice, $owner);
                $this->fail('Audit failure must roll back the complete correction.');
            } catch (RuntimeException $error) {
                $this->assertSame('Synthetic audit failure', $error->getMessage());
            } finally {
                $this->app->instance(ActivityLogger::class, $logger);
            }
            $this->assertSame($before, $invoice->fresh()->getRawOriginal());
            $this->assertSame($count, $invoice->customerRevisions()->count());
            $this->assertSame(0, $invoice->customerDetailAmendments()->count());
        }
    }

    public function test_permissions_record_scopes_and_void_rejections_write_no_revision(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $staff = $this->user(EmployeeRole::Staff);
        $other = $this->user(EmployeeRole::Staff);
        $this->profile($owner);
        $mine = $this->invoice($staff);
        $notMine = $this->invoice($other);
        try {
            $this->amend($mine, $staff);
            $this->fail('Dedicated permission is required.');
        } catch (AuthorizationException) {
            $this->assertSame(1, $mine->customerRevisions()->count());
        }
        $this->allow($staff, InvoicePermission::EditCustomerDetails, $owner);
        try {
            $this->amend($notMine, $staff);
            $this->fail('Existing record scope is required.');
        } catch (AuthorizationException) {
            $this->assertSame(1, $notMine->customerRevisions()->count());
        }
        app(TaxInvoiceService::class)->void($mine, 'Synthetic scope test void.', $owner);
        try {
            $this->amend($mine, $staff);
            $this->fail('Void invoices must remain unchanged.');
        } catch (ValidationException) {
            $this->assertSame(1, $mine->customerRevisions()->count());
        }
        $this->assertSame(0, $mine->customerDetailAmendments()->count());
        $this->assertSame(0, $notMine->customerDetailAmendments()->count());
    }

    public function test_revision_updates_deletes_and_populated_schema_rollback_are_rejected(): void
    {
        $owner = $this->user(EmployeeRole::Owner);
        $this->profile($owner);
        $invoice = $this->invoice($owner);
        $this->amend($invoice, $owner);
        foreach ($invoice->customerRevisions()->get() as $revision) {
            $before = $revision->getRawOriginal();
            try {
                $revision->update(['customer_name' => 'History overwrite']);
                $this->fail('Historical revisions cannot be edited.');
            } catch (LogicException) {
                $this->assertSame($before, $revision->fresh()->getRawOriginal());
            }
            try {
                $revision->delete();
                $this->fail('Historical revisions cannot be removed.');
            } catch (LogicException) {
                $this->assertNotNull($revision->fresh());
            }
        }
        $migration = require database_path('migrations/2026_12_21_150000_create_tax_invoice_customer_revisions.php');
        try {
            $migration->down();
            $this->fail('A populated history table must not be dropped.');
        } catch (LogicException) {
            $this->assertTrue(Schema::hasTable('tax_invoice_customer_revisions'));
            $this->assertSame(2, $invoice->customerRevisions()->count());
        }
    }

    private function immutableInvoice(TaxInvoice $invoice): array
    {
        $invoice->refresh();

        return [array_diff_key($invoice->getRawOriginal(), array_flip(['customer_name', 'customer_address', 'customer_trn', 'customer_phone', 'updated_at'])),
            $invoice->items()->get()->map->getRawOriginal()->all()];
    }

    private function businessHistoryCounts(): array
    {
        return collect(['stock_movements', 'stock_movement_bucket_changes', 'accounting_journals', 'accounting_journal_lines'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    private function amend(TaxInvoice $invoice, User $actor, array $extra = []): TaxInvoice
    {
        return app(TaxInvoiceService::class)->updateCustomerDetails($invoice, array_replace([
            'customer_name' => 'Corrected Customer', 'customer_address' => 'Corrected Address',
            'customer_trn' => null, 'amendment_reason' => 'Customer requested a correction.',
        ], $extra), $actor);
    }

    private function invoice(User $actor, array $extra = []): TaxInvoice
    {
        return app(TaxInvoiceService::class)->create(array_replace([
            'customer_name' => 'Original Customer', 'customer_address' => 'Original Address',
            'customer_trn' => null, 'order_reference' => 'R01-'.Str::uuid(),
            'invoice_date' => '2026-09-17', 'idempotency_key' => (string) Str::uuid(),
            'items' => [['description' => 'Laptop', 'quantity' => 2, 'unit_price_including_vat' => '525.00']],
        ], $extra), $actor);
    }

    private function legacyInvoice(User $actor): TaxInvoice
    {
        // Simulate an old binary inserting a separate synthetic invoice. Never
        // delete new history or reconstruct a legacy original from a current master.
        $template = $this->invoice($actor);
        $attributes = $template->getRawOriginal();
        unset($attributes['id']);
        $attributes['invoice_number'] = 'LEGACY-'.Str::uuid();
        $attributes['idempotency_key'] = (string) Str::uuid();
        $attributes['verification_token'] = bin2hex(random_bytes(32));
        $attributes['customer_trn'] = str_repeat('0', 30);
        $attributes['customer_address'] = null;
        $attributes['issued_at'] = '2026-01-01 00:00:00';
        $id = DB::table('tax_invoices')->insertGetId($attributes);
        foreach ($template->items as $item) {
            $line = $item->getRawOriginal();
            unset($line['id']);
            $line['tax_invoice_id'] = $id;
            DB::table('tax_invoice_items')->insert($line);
        }

        return TaxInvoice::query()->findOrFail($id);
    }

    private function allow(User $user, InvoicePermission $permission, User $owner): void
    {
        EmployeePermissionOverride::query()->create([
            'employee_id' => $user->employee->id,
            'permission_key' => $permission->value,
            'effect' => EmployeePermissionEffect::Allow,
            'granted_by_user_id' => $owner->id,
            'reason' => 'Focused Invoice customer amendment test.',
        ]);
        app(EmployeePermissionOverrideResolver::class)->forgetEmployee($user->employee->id);
    }

    private function profile(User $owner): void
    {
        app(CompanyProfileService::class)->save([
            'company_name_en' => 'Tech Point Zone',
            'company_name_ar' => 'تك بوينت زون',
            'trn' => '100000000000001',
            'trade_license_number' => 'TL-1',
            'ded_registration_number' => 'DED-1',
            'address_en' => 'Dubai, UAE',
            'address_ar' => 'دبي، الإمارات',
            'phone' => '+9714000000',
            'mobile' => '+9715000000',
            'email' => 'accounts@example.test',
            'legal_statement_en' => 'Registered company statement.',
            'legal_statement_ar' => 'بيان الشركة المسجلة.',
        ], $owner);
    }

    private function user(EmployeeRole $role): User
    {
        $user = User::factory()->create();
        Employee::factory()->for($user)->role($role)->create([
            'email' => $user->email,
            'status' => true,
        ]);

        return $user->refresh();
    }
}
