<?php

namespace Tests\Feature\Invoices;

use App\Enums\EmployeeRole;
use App\Models\Employee;
use App\Models\TaxInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Committed synthetic fixtures only, in the existing isolated CI MySQL job. */
class TaxInvoiceCustomerRevisionConcurrencyTest extends TestCase
{
    public static function requestModes(): array
    {
        return ['different amendments' => [false], 'same request retry' => [true]];
    }

    #[DataProvider('requestModes')]
    public function test_independent_connections_preserve_one_baseline_and_serialized_history(bool $retry): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('tpz_b7_workspace_qa2_test', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('8.4.', DB::selectOne('SELECT VERSION() AS version')->version);
        $this->assertSame(0, DB::transactionLevel());
        $owner = User::factory()->create();
        Employee::factory()->for($owner)->role(EmployeeRole::Owner)->create(['email' => $owner->email, 'status' => true]);
        $invoice = TaxInvoice::query()->create([
            'invoice_number' => 'R01-RACE-'.Str::uuid(), 'order_reference' => 'SYNTHETIC',
            'invoice_date' => '2026-12-21', 'customer_name' => 'Observed legacy customer',
            'customer_address' => 'Observed legacy address', 'vat_rate' => '5.00',
            'subtotal_excluding_vat' => '100.00', 'vat_amount' => '5.00', 'grand_total' => '105.00',
            'seller_snapshot' => ['company_name_en' => 'Synthetic only'], 'terms_en_snapshot' => 'Synthetic only',
            'status' => 'issued', 'created_by_user_id' => $owner->id, 'issued_at' => now(),
            'idempotency_key' => (string) Str::uuid(), 'verification_token' => bin2hex(random_bytes(32)),
        ]);
        $this->assertSame(0, $invoice->customerRevisions()->count());
        $workers = $signals = [];
        $key = (string) Str::uuid();
        DB::beginTransaction();
        try {
            TaxInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            for ($i = 0; $i < 2; $i++) {
                $signals[$i] = sys_get_temp_dir().'/tpz-r01-ready-'.Str::uuid();
                $worker = new Process([PHP_BINARY, base_path('tests/Support/TaxInvoiceCustomerRevisionWorker.php'),
                    (string) $invoice->id, (string) $owner->id, $retry ? 'Same correction' : 'Correction '.$i,
                    $retry ? $key : (string) Str::uuid(), $signals[$i]], base_path(), null, null, 60);
                $worker->start();
                $workers[] = $worker;
            }
            $deadline = microtime(true) + 30;
            while (! is_file($signals[0]) || ! is_file($signals[1])) {
                $this->assertLessThan($deadline, microtime(true), 'Both synthetic workers must reach the locked parent.');
                foreach ($workers as $worker) {
                    $this->assertTrue($worker->isRunning(), $worker->getErrorOutput());
                }
                usleep(50000);
            }
            usleep(200000);
            foreach ($workers as $worker) {
                $this->assertTrue($worker->isRunning(), 'Workers must wait while the parent lock is held.');
                $this->assertSame('', $worker->getOutput());
            }
            DB::commit();
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
                $this->assertSame((string) $invoice->id, trim($worker->getOutput()));
            }
            $revisions = $invoice->customerRevisions()->get();
            $this->assertSame($retry ? [0, 1] : [0, 1, 2], $revisions->pluck('revision_number')->all());
            $this->assertSame('legacy_baseline', $revisions->first()->origin_kind);
            $this->assertSame('Observed legacy customer', $revisions->first()->customer_name);
            $this->assertSame($revisions->last()->customer_name, $invoice->fresh()->customer_name);
            $this->assertSame($retry ? 1 : 2, $invoice->customerDetailAmendments()->count());
            if (! $retry) {
                $this->assertEqualsCanonicalizing(['Correction 0', 'Correction 1'], $revisions->skip(1)->pluck('customer_name')->all());
            }
            $this->assertSame('105.00', $invoice->fresh()->grand_total);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            foreach ($signals as $signal) {
                if (is_file($signal)) {
                    unlink($signal); // Only this test's exact, synthetic signal.
                }
            }
        }
    }
}
