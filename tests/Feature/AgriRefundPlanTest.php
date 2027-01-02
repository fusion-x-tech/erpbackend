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

    public function test_every_agri_payment_shows_in_treasury_movements_and_journal(): void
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

        $list = fn () => $this->postJson('/api/treasury-movement/index', ['perPage' => 50])->assertOk();
        $check = function () use ($list, $c) {
            $rows = collect($list()->json('data'));
            $this->assertSame([
                ['treasury_deposit', 300.0, 'مقدم عقد زراعي', $c['contract_number']],
                ['treasury_deposit', 50.0, 'تحصيل قسط زراعي', 'P1'],
                ['treasury_withdraw', 30.0, 'استرجاع لعميل زراعي', $c['contract_number'] . '-R01'],
            ], $rows->sortBy('amount')->sortBy(fn ($r) => ['AgriContract' => 0, 'AgriInstallmentPayment' => 1, 'AgriContractRefund' => 2][$r['reference_type']])
                ->map(fn ($r) => [$r['type'], (float) $r['amount'], $r['reference_label'], $r['reference_number']])->values()->all());
            $list()->assertJsonPath('meta.in', 350)->assertJsonPath('meta.out', 30);
        };
        $check();
        $this->assertEquals(320, $this->treasury->fresh()->balance);

        // العقود اللي قبل التحديث: الحركات بترجع من القيود، ومن غير تكرار لو اتشغل مرتين
        \Illuminate\Support\Facades\DB::table('treasury_transactions')->delete();
        $migration = require database_path('migrations/2026_12_30_220000_backfill_agri_treasury_transactions.php');
        $migration->up();
        $migration->up();
        $check();
        $this->assertEquals(320, $this->treasury->fresh()->balance);

        $entries = $this->postJson('/api/journal-entries/index', ['perPage' => 50, 'filters' => ['search' => $c['contract_number']]])->assertOk()->json('data');
        $this->getJson('/api/journal-entries/reports')->assertOk()->assertJsonPath('total_entries', 4)->assertJsonPath('total_debit', 1880);
        $this->assertCount(4, $entries); // إثبات العقد + المقدم + القسط + الاسترجاع
        $this->assertBooksBalance();
    }

    public function test_customer_board_tells_who_owes_paid_and_finishes_in_a_month(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);
        $this->workspace('other');
        $this->contract();
        $this->workspace('mine');
        $this->travelTo('2026-03-15');
        Customer::create(['name' => 'No contract']);
        $c = $this->contract('1', ['first_due_date' => '2026-03-10', 'services_first_due_date' => '2026-03-20']);
        $board = fn (string $month) => collect($this->getJson("/api/agri/customers?month={$month}")->assertOk()->json('data.customers'))->keyBy('id');

        $rows = $board('2026-03');
        $this->assertCount(2, $rows);
        $me = $rows[$c['customer']['id']];
        // 1000 محاصيل على 4 أقساط (10 مارس) + 200 خدمات (20 مارس)
        $this->assertEquals([450, 0, 450, 250, 0, 300], [$me['month_amount'], $me['month_paid'], $me['month_remaining'], $me['month_missed'], $me['overdue_before'], $me['month_collected']]);
        $this->assertFalse($me['ends_this_month']);

        $this->postJson("/api/agri/contracts/{$c['id']}/installments/pay", [
            'installment_id' => $c['installments'][0]['id'], 'amount' => 100, 'payment_method' => 'cash', 'receipt_number' => 'P1',
        ])->assertOk();
        $me = $board('2026-03')[$me['id']];
        $this->assertEquals([100, 350, 150, 400], [$me['month_paid'], $me['month_remaining'], $me['month_missed'], $me['month_collected']]);

        $april = $board('2026-04')[$me['id']];
        $this->assertEquals([0, 150, '2026-03-20'], [$april['month_amount'], $april['overdue_before'], $april['next_due']]);
        $this->assertTrue($board('2026-12')[$me['id']]['ends_this_month']);

        $this->deleteJson('/api/customer/delete', ['items' => [$me['id']]])->assertStatus(422);
        $free = Customer::where('name', 'No contract')->value('id');
        $foreign = Customer::withoutGlobalScopes()->where('tenant_id', '!=', $this->tenant->id)->value('id');
        $this->deleteJson('/api/customer/delete', ['items' => [$free, $foreign]])->assertOk();
        $this->assertCount(1, $board('2026-03'));
        $this->assertNull(Customer::withoutGlobalScopes()->find($foreign)->deleted_at); // شركة تانية
    }

    /** قمح 3 فدان بـ 900، برسيم 2 فدان بـ 300. المقدم 200 والأقساط 4 × 250 */
    public function test_partial_return_takes_only_the_chosen_crops_and_posts_everything(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);
        $this->workspace('one');
        $ids = collect(['Wheat', 'Clover'])->map(function ($name) {
            $product = new Product();
            $product->forceFill(['name' => $name, 'tenant_id' => $this->tenant->id])->saveQuietly();
            return $product->id;
        });
        $c = $this->contract('7', ['plots' => [['agri_location_id' => $this->location->id, 'plot_number' => '7', 'feddan' => 5, 'crops' => [
            ['product_id' => $ids[0], 'feddan' => 3, 'total_price' => 900], ['product_id' => $ids[1], 'feddan' => 2, 'total_price' => 300],
        ]]]]);
        $plot = $c['plots'][0];
        [$wheat, $clover] = array_column($plot['crops'], 'id');
        $url = "/api/agri/contracts/{$c['id']}/refund-plan";
        $body = fn (array $crops, float $refund) => ['amount' => $refund, 'closes_contract' => false, 'count' => 2, 'first_due_date' => '2027-01-01',
            'plots' => [['id' => $plot['id'], 'crops' => $crops, 'refund_amount' => $refund]]];

        $this->postJson($url, $body([['id' => $clover, 'feddan' => 2.5]], 50))->assertStatus(422);           // أكتر من المزروع
        $this->postJson($url, $body([['id' => 999999, 'feddan' => 1]], 50))->assertStatus(422);               // مش من القطعة
        $this->postJson($url, $body([['id' => $clover, 'feddan' => 1], ['id' => $clover, 'feddan' => 1]], 50))->assertStatus(422);
        $this->postJson($url, $body([['id' => $clover, 'feddan' => 2]], 301))->assertStatus(422);             // أكتر من قيمته
        $this->postJson($url, $body([['id' => $wheat, 'feddan' => 3], ['id' => $clover, 'feddan' => 2]], 50))->assertStatus(422); // ده إلغاء كامل

        // البرسيم كله + فدان قمح = 300 + 300، والعميل ياخد 100
        $data = $this->postJson($url, $body([['id' => $clover, 'feddan' => 2], ['id' => $wheat, 'feddan' => 1]], 100))->assertCreated()->json('data');
        $this->assertSame([['Wheat', 2, 600]], array_map(fn ($x) => [$x['product_name'], $x['feddan'] + 0, $x['total_price'] + 0], $data['plots'][0]['crops']));
        $this->assertEquals([3, 600, 100, 600], [$data['land_returns'][0]['feddan'], $data['land_returns'][0]['value'], $data['land_returns'][0]['refund_amount'], $data['land_returns'][0]['discount']]);
        $this->assertEqualsCanonicalizing(['Wheat', 'Clover'], array_column($data['land_returns'][0]['crops'], 'product_name'));
        $this->assertEquals([900, 700], [$data['grand_total'], $data['remaining_amount']]); // كان 1200، نزل 500
        $crops = collect($data['installments'])->where('type', 'crops');
        $this->assertEquals([125, 125, 125, 125], $crops->pluck('amount')->all());
        $this->assertEquals(700, round(collect($data['installments'])->sum('remaining'), 2));

        $entry = JournalEntry::with('lines')->where('entry_number', "AGRI-LR-{$c['id']}-1")->firstOrFail();
        $this->assertEquals([600, 600], [$entry->lines->sum('debit'), $entry->lines->sum('credit')]);
        $this->assertStringContainsString('Clover 2', $entry->description_ar);
        $list = $this->getJson('/api/agri/contracts?view=list')->json('data.0');
        $this->assertEquals([5, 3, 'partial'], [$list['land_total_feddan'], $list['land_returned_feddan'], $list['land_status']]);

        // العميل ياخد أول دفعة: تخرج من الخزنة وتظهر في حركاتها وفي القيود
        $row = $data['refund_plan']['installments'][0];
        $this->postJson("{$url}/pay", ['refund_installment_id' => $row['id'], 'amount' => 50])->assertOk();
        $this->assertEquals(250, $this->treasury->fresh()->balance);
        $this->postJson('/api/treasury-movement/index', [])->assertJsonPath('meta.out', 50);
        $this->assertBooksBalance();

        // إيقاف الارتجاع يرجّع المحصول اللي كان اتصفر، والأقساط لقيمتها، واللي اتصرف يبقى مديونية
        $back = $this->postJson("{$url}/cancel")->assertOk()->json('data');
        $this->assertEquals([[3, 900], [2, 300]], array_map(fn ($x) => [$x['feddan'], $x['total_price']], $back['plots'][0]['crops']));
        $this->assertEquals([1500, 1250], [$back['grand_total'], $back['remaining_amount']]);
        $this->assertSame([], $back['land_returns']);
        $this->assertBooksBalance();
    }

    public function test_partial_return_finishes_and_the_contract_keeps_collecting(): void
    {
        $this->seed(ChartOfAccountsSeeder::class);
        $this->workspace('one');
        $c = $this->contract();
        $url = "/api/agri/contracts/{$c['id']}/refund-plan";
        $rows = $this->postJson($url, ['amount' => 60, 'closes_contract' => false, 'count' => 1, 'first_due_date' => '2027-01-01', 'plots' => [
            ['id' => $c['plots'][0]['id'], 'feddan' => 1, 'refund_amount' => 60], // الطريقة القديمة: فدادين بس
        ]])->assertCreated()->json('data.refund_plan.installments');
        $done = $this->postJson("{$url}/pay", ['refund_installment_id' => $rows[0]['id'], 'amount' => 60])->assertOk()->json('data');
        $this->assertSame('active', $done['status']);
        // 1500 - 240 ارتجاع - (300 - 60) مدفوع
        $this->assertEquals(1020, $done['remaining_amount']);
        $this->assertEquals(1020, round(collect($done['installments'])->sum('remaining'), 2));
        $open = collect($done['installments'])->firstWhere('status', 'pending');
        $this->postJson("/api/agri/contracts/{$c['id']}/installments/pay", [
            'installment_id' => $open['id'], 'amount' => $open['remaining'], 'payment_method' => 'cash', 'receipt_number' => 'AFTER-1',
        ])->assertOk();
        $this->assertBooksBalance();
    }
}
