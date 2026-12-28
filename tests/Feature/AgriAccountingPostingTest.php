<?php

namespace Tests\Feature;

use App\Models\AgriContract;
use App\Models\AgriInstallment;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Treasury;
use App\Services\AccountLedgerService;
use App\Services\AgriAccountingPostingService;
use App\Services\AgriInvestmentService;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AgriAccountingPostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_contract_collections_and_refunds_post_balanced_entries_and_block_unfunded_cancellation(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);

        $customer = Customer::create(['name' => 'Agriculture investor', 'phone' => '123456789']);
        $treasury = Treasury::create(['name' => 'Agriculture cash', 'balance' => 0]);
        $contract = AgriContract::create([
            'contract_number' => 'AGRI-TEST-1',
            'customer_id' => $customer->id,
            'treasury_id' => $treasury->id,
            'budget' => 80,
            'paid_amount' => 20,
            'crops_total' => 80,
            'services_total' => 20,
            'grand_total' => 100,
            'payment_frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'status' => 'active',
        ]);

        $posting = app(AgriAccountingPostingService::class);
        $accrual = $posting->postContract($contract);
        $this->assertSame($accrual->id, $posting->postContract($contract->fresh())->id);
        $credits = $accrual->lines->where('credit', '>', 0)->values();
        $this->assertEquals([80.0, 20.0], $credits->pluck('credit')->map(fn ($amount) => (float) $amount)->all());

        app(AccountLedgerService::class)->initializeTreasuryAccount($treasury);
        $treasury->increment('balance', 20);
        $contract->setRelation('treasury', $treasury);
        $initialCollection = $posting->postInitialCollection($contract, 20);
        $this->assertEquals(20, $initialCollection->lines->sum('debit'));
        $this->assertEquals(20, $initialCollection->lines->sum('credit'));

        $installment = AgriInstallment::create([
            'agri_contract_id' => $contract->id,
            'sequence' => 1,
            'due_date' => now()->addMonth()->toDateString(),
            'amount' => 80,
            'paid_amount' => 0,
            'status' => 'pending',
        ]);
        app(AgriInvestmentService::class)->payInstallment($contract->id, $installment->id, 50, ['method' => 'cash', 'receipt_number' => 'R-1']);

        $this->assertEquals(70, $treasury->fresh()->balance);

        try {
            app(AgriInvestmentService::class)->cancel($contract->id);
            $this->fail('A collected contract must not be cancelled before the refund is recorded.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('رد جميع المبالغ', $exception->getMessage());
        }

        app(AgriInvestmentService::class)->refund($contract->id, 70);
        $cancelled = app(AgriInvestmentService::class)->cancel($contract->id);

        $this->assertSame('cancelled', $cancelled->status);
        $this->assertEquals(0, $treasury->fresh()->balance);
        $this->assertDatabaseCount('journal_entries', 5);
        $this->assertDatabaseHas('workflow_transactions', [
            'event_key' => 'agri-contract-refund:' . $cancelled->refunds()->first()->id,
            'event' => 'agri_contract_refund_posted',
        ]);

        foreach (JournalEntry::with('lines')->get() as $journal) {
            $this->assertEquals($journal->lines->sum('debit'), $journal->lines->sum('credit'));
        }

        $this->assertDatabaseHas('workflow_transactions', [
            'event_key' => 'agri-contract:' . $contract->id . ':cancellation',
            'event' => 'agri_contract_cancelled',
        ]);
    }
}
