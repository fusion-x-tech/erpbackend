<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AgriLocation;
use App\Models\AgriService;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\Treasury;
use Database\Seeders\ChartOfAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AgriRefundPlanTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Treasury $treasury;
    private AgriLocation $location;

    private function workspace(string $slug): void
    {
        $this->tenant = Tenant::withoutGlobalScopes()->create([
            'name' => $slug, 'slug' => $slug, 'status' => 'active', 'subscription_status' => 'active', 'plan' => 'pro', 'business_type' => 'agri_investment',
        ]);
        $role = Role::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'name' => 'Admin']);
        $admin = new Admin();
        $admin->forceFill(['name' => $slug, 'email' => "{$slug}@example.test", 'password' => 'x', 'tenant_id' => $this->tenant->id, 'role_id' => $role->id])->saveQuietly();
        $this->actAs($admin);
        $this->treasury = Treasury::create(['name' => "Cash {$slug}", 'balance' => 0]);
        $this->location = AgriLocation::create(['name' => 'North', 'total_feddan' => 100, 'active' => true]);
    }

    private function actAs($user): void
    {
        app('auth')->forgetGuards();
        app()->forgetInstance('currentTenantId');
        app()->forgetInstance('currentBranchId');
        Sanctum::actingAs($user, ['*'], 'sanctum');
    }

    /** 1200 محاصيل (مقدم 200) + 300 خدمات (مقدم 100) */
    private function contract(string $plot = '1', array $extra = []): array
    {
        static $receipt = 0;
        $customer = Customer::create(['name' => 'Investor', 'phone' => '0100']);
        $product = new Product();
        $product->forceFill(['name' => 'Wheat', 'tenant_id' => $this->tenant->id])->saveQuietly();
        $service = AgriService::create(['name' => 'Irrigation', 'active' => true]);

        return $this->postJson('/api/agri/contracts', $extra + [
            'customer_id' => $customer->id, 'treasury_id' => $this->treasury->id, 'budget' => 2000, 'start_date' => '2026-01-31',
            'plots' => [['agri_location_id' => $this->location->id, 'plot_number' => $plot, 'feddan' => 5,
                'crops' => [['product_id' => $product->id, 'feddan' => 5, 'total_price' => 1200]]]],
            'services' => [['agri_service_id' => $service->id, 'price' => 300]],
            'payment_frequency' => 'quarterly', 'services_payment_frequency' => 'yearly',
            'paid_amount' => 200, 'down_payment' => ['method' => 'cash', 'receipt_number' => 'D' . ++$receipt],
            'services_paid_amount' => 100, 'services_down_payment' => ['method' => 'cash', 'receipt_number' => 'S' . $receipt],
        ])->assertCreated()->json('data');
    }

    private function assertBooksBalance(): void
    {
        foreach (JournalEntry::with('lines')->get() as $journal) {
            $this->assertEqualsWithDelta($journal->lines->sum('debit'), $journal->lines->sum('credit'), 0.001);
        }
    }

    public function test_each_tenant_numbers_its_contracts_independently(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);
        $year = now()->format('Y');
        $this->workspace('one');
        $this->assertSame("AGRI-{$year}-00001", $this->contract('1')['contract_number']);
        $this->assertSame("AGRI-{$year}-00002", $this->contract('2')['contract_number']);
        $this->workspace('two');
        $this->assertSame("AGRI-{$year}-00001", $this->contract('1')['contract_number']);
    }

    public function test_refund_plan_pays_in_installments_then_closes_the_contract_and_frees_the_land(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);
        $this->workspace('one');
        $c = $this->contract();
        $first = $c['installments'][0];
        $this->postJson("/api/agri/contracts/{$c['id']}/installments/pay", [
            'installment_id' => $first['id'], 'amount' => 100, 'payment_method' => 'cash', 'receipt_number' => 'P1',
        ])->assertOk();
        $this->assertEquals(400, $this->treasury->fresh()->balance);

        $url = "/api/agri/contracts/{$c['id']}/refund-plan";
        $plan = ['closes_contract' => true, 'frequency' => 'monthly', 'count' => 3, 'first_due_date' => '2027-01-31'];
        $this->postJson($url, ['amount' => 401] + $plan)->assertStatus(422);
        $this->postJson($url, ['amount' => 300] + $plan)->assertStatus(422); // closing needs everything back

        $data = $this->postJson($url, ['amount' => 400, 'reason' => 'سفر'] + $plan)->assertCreated()->json('data');
        $rows = $data['refund_plan']['installments'];
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], array_column($rows, 'due_date'));
        $this->assertEquals([133.33, 133.33, 133.34], array_column($rows, 'amount'));
        $this->assertEquals(0, $data['remaining_amount']);
        $this->postJson($url, ['amount' => 1] + $plan)->assertStatus(422); // one open plan at a time
        $this->postJson("/api/agri/contracts/{$c['id']}/refund", ['amount' => 1])->assertStatus(422); // all of it is planned

        // التحصيل واقف، والعقد خارج أجندة التحصيل
        $this->postJson("/api/agri/contracts/{$c['id']}/installments/pay", [
            'installment_id' => $first['id'], 'amount' => 10, 'payment_method' => 'cash', 'receipt_number' => 'P2',
        ])->assertStatus(422);
        $summary = $this->getJson('/api/agri/summary')->assertOk()->json('data');
        $this->assertSame([0, 1, 0, 3], [$summary['active_contracts'], $summary['refunding_contracts'], $summary['outstanding']['count'], $summary['refunds_due']['count']]);

        $pay = fn (int $row, float $amount, array $more = []) => $this->postJson("{$url}/pay", $more + ['refund_installment_id' => $rows[$row]['id'], 'amount' => $amount]);
        $partial = $pay(0, 100)->assertOk()->json('data');
        $this->assertSame('partial', $partial['refund_plan']['installments'][0]['status']);
        $this->assertSame($c['contract_number'] . '-R01', $partial['refunds'][0]['receipt_number']);
        $pay(0, 50)->assertStatus(422);
        $pay(0, 33.33, ['payment_method' => 'cheque'])->assertStatus(422); // cheque details are missing
        $pay(0, 33.33)->assertOk();
        $pay(1, 133.33)->assertOk();
        $this->assertSame('active', $this->getJson("/api/agri/contracts/{$c['id']}")->json('data.status'));

        $done = $pay(2, 133.34)->assertOk()->json('data');
        $this->assertSame('cancelled', $done['status']);
        $this->assertCount(4, $done['refunds']);
        $this->assertEquals(0, $this->treasury->fresh()->balance);
        $this->assertEquals(100, $this->getJson('/api/agri/locations')->json('data.0.available_feddan'));
        $this->assertBooksBalance();
    }

    public function test_stopping_a_plan_resumes_the_contract_with_the_refunded_money_owed_again(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);
        $this->workspace('one');
        $c = $this->contract();
        $url = "/api/agri/contracts/{$c['id']}/refund-plan";
        $rows = $this->postJson($url, ['amount' => 300, 'closes_contract' => true, 'schedule' => [
            ['due_date' => '2027-01-01', 'amount' => 150], ['due_date' => '2027-02-01', 'amount' => 150],
        ]])->assertCreated()->json('data.refund_plan.installments');
        $this->postJson("{$url}/pay", ['refund_installment_id' => $rows[0]['id'], 'amount' => 70])->assertOk();
        $this->postJson("{$url}/pay", ['refund_installment_id' => $rows[0]['id'], 'amount' => 80])->assertOk();

        $data = $this->postJson("{$url}/cancel")->assertOk()->json('data');
        $this->assertFalse($data['refund_plan']['open']);
        $this->assertSame('active', $data['status']);
        $this->assertEquals(1350, $data['remaining_amount']); // 1500 - (300 - 150)
        $this->assertEquals(1350, round(array_sum(array_column($data['installments'], 'remaining')), 2));

        // أول 100 من مقدم الخدمات والباقي من المحاصيل، حتى لو الصرف على مرات
        $extra = collect($data['installments'])->where('is_extension', true)->pluck('amount', 'type');
        $this->assertEquals(['services' => 100, 'crops' => 50], $extra->all());
        $this->assertBooksBalance();
    }

    public function test_report_counts_down_payments_collections_and_refunds_for_this_tenant_only(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);
        $this->workspace('other');
        $this->contract();
        $this->workspace('mine');
        $c = $this->contract();
        $this->postJson("/api/agri/contracts/{$c['id']}/installments/pay", [
            'installment_id' => $c['installments'][0]['id'], 'amount' => 50, 'payment_method' => 'cash', 'receipt_number' => 'P1',
        ])->assertOk();
        $this->postJson("/api/agri/contracts/{$c['id']}/refund", ['amount' => 30])->assertOk();

        $report = $this->getJson('/api/agri/reports?from=2026-01-01&to=' . now()->toDateString())->assertOk()->json('data');
        $this->assertEquals([1, 1500, 350, 30, 320], [
            $report['totals']['contracts'], $report['totals']['contract_value'], $report['totals']['collected'], $report['totals']['refunded'], $report['totals']['net'],
        ]);
        $this->assertCount(3, $report['collections']);
        $this->assertEquals(1180, $report['totals']['outstanding']['amount']);
        $this->assertEquals(1180, round(array_sum(array_column($report['aging'], 'amount')), 2));
        $this->assertEquals(1180, $report['receivables'][0]['remaining']);
        $this->assertEquals($report['totals']['overdue']['amount'], $report['receivables'][0]['overdue']);
        $this->assertEquals(350, array_sum(array_column($report['monthly'], 'collected')));
        $this->assertSame('2026-02', $report['monthly'][1]['month']);
        $this->getJson("/api/agri/contracts?view=list")->assertOk()->assertJsonPath('data.0.net_paid_amount', 320);
    }

    public function test_employees_need_the_matching_agri_permission(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);
        $this->workspace('one');
        $c = $this->contract();
        $role = Role::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'name' => 'Cashier']);
        $employee = new Employee();
        $employee->forceFill(['name' => 'e', 'email' => 'e@example.test', 'password' => 'x', 'tenant_id' => $this->tenant->id, 'role_id' => $role->id])->saveQuietly();
        $grant = fn (array $keys) => $role->permissions()->sync(Permission::whereIn(Permission::identifierColumn(), $keys)->pluck('id'));

        $this->actAs($employee->fresh());
        $this->getJson('/api/agri/contracts')->assertForbidden();
        $grant(['agri_investment.view']);
        $this->actAs($employee->fresh());
        $this->getJson('/api/agri/contracts')->assertOk();
        $this->postJson('/api/treasury/index', [])->assertOk();
        $this->postJson("/api/agri/contracts/{$c['id']}/refund-plan", [])->assertForbidden();
        $grant(['agri_investment.view', 'agri_investment.refund']);
        $this->actAs($employee->fresh());
        $this->postJson("/api/agri/contracts/{$c['id']}/refund-plan", [])->assertStatus(422);
        $this->postJson("/api/agri/contracts/{$c['id']}/cancel")->assertForbidden();
    }

    public function test_permission_list_only_offers_modules_open_to_the_tenant(): void
    {
        $this->workspace('one');
        $modules = fn () => collect($this->getJson('/api/access-control/permissions')->assertOk()->json('data'))->pluck('module')->unique();
        $agri = $modules();
        foreach (['agri_investment', 'hr', 'finance', 'treasury', 'inventory'] as $shown) $this->assertContains($shown, $agri);
        foreach (['manufacturing', 'automotive', 'projects', 'whatsapp', 'sales', 'recipe_production'] as $hidden) $this->assertNotContains($hidden, $agri);

        \App\Models\TenantModule::withoutGlobalScopes()->updateOrCreate(['tenant_id' => $this->tenant->id, 'module_key' => 'finance'], ['is_enabled' => false]);
        $this->assertNotContains('treasury', $modules());

        $this->tenant->update(['business_type' => 'general']);
        $general = $modules();
        $this->assertContains('sales', $general);
        $this->assertNotContains('agri_investment', $general);
        $this->assertNotContains('agri_investment', $this->getJson('/api/me/enabled-modules')->json('data'));
    }
}
