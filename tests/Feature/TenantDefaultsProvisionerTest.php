<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\TenantDefaultsProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantDefaultsProvisionerTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_admin_signup_automatically_provisions_defaults(): void
    {
        $response = $this->postJson('/api/admin', [
            'name' => 'Signup Workspace',
            'email' => 'signup@example.test',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertSuccessful();
        $tenantId = $response->json('data.tenant_id');
        $this->assertNotNull($tenantId);
        $this->assertDatabaseHas('admins', [
            'email' => 'signup@example.test',
            'currency' => TenantDefaultsProvisioner::DEFAULT_CURRENCY_CODE,
        ]);
        $this->assertDatabaseHas('branches', ['tenant_id' => $tenantId, 'code' => 'MAIN', 'main_branch' => true]);
        $this->assertDatabaseHas('warehouses', ['tenant_id' => $tenantId, 'code' => 'MAIN', 'main_branch' => true]);
        $this->assertDatabaseHas('treasuries', [
            'tenant_id' => $tenantId,
            'balance' => '1000000.00',
            'currency' => 'EGP',
            'is_main' => true,
        ]);
        $this->assertDatabaseHas('taxes', ['tenant_id' => $tenantId, 'rate' => '0', 'default' => true]);
        $this->assertDatabaseHas('categories', ['tenant_id' => $tenantId, 'name' => 'عام', 'parent_id' => null]);
        $this->assertDatabaseHas('colors', ['tenant_id' => $tenantId, 'code' => 'DEFAULT', 'name' => 'افتراضي']);
        $this->assertDatabaseHas('sizes', ['tenant_id' => $tenantId, 'code' => 'FREE', 'name' => 'مقاس افتراضي']);
        $this->assertDatabaseHas('units', ['tenant_id' => $tenantId, 'code' => 'PCS', 'name' => 'قطعة']);
        $this->assertDatabaseHas('units', ['tenant_id' => $tenantId, 'code' => 'KG', 'name' => 'كيلو جرام']);
        $this->assertDatabaseHas('units', ['tenant_id' => $tenantId, 'code' => 'BOX', 'name' => 'عبوة']);
        $this->assertDatabaseHas('customers', ['tenant_id' => $tenantId, 'name' => 'عميل افتراضي', 'is_default' => true]);
        $this->assertDatabaseHas('suppliers', ['tenant_id' => $tenantId, 'name' => 'مورد افتراضي']);
        $this->assertDatabaseHas('products', ['tenant_id' => $tenantId, 'sku' => 'DEFAULT', 'stock' => 10]);
        $this->assertDatabaseHas('product_warehouse', ['tenant_id' => $tenantId, 'stock' => 10]);
    }

    public function test_each_tenant_gets_default_branch_warehouse_egp_zero_tax_and_one_million_treasury(): void
    {
        $provisioner = app(TenantDefaultsProvisioner::class);
        $firstTenant = $this->makeTenant('first-workspace');
        $first = $provisioner->provision($firstTenant);

        $this->assertSame('MAIN', $first['branch']->code);
        $this->assertTrue($first['branch']->main_branch);
        $this->assertSame($first['branch']->id, $first['warehouse']->branch_id);
        $this->assertTrue($first['warehouse']->main_branch);
        $this->assertSame('EGP', $first['currency']->code);
        $this->assertSame('م.ج', $first['currency']->symbol);
        $this->assertTrue($first['currency']->default);
        $this->assertEquals(0, $first['tax']->rate);
        $this->assertTrue($first['tax']->default);
        $this->assertEquals(1_000_000, $first['treasury']->balance);
        $this->assertSame('EGP', $first['treasury']->currency);
        $this->assertSame($first['branch']->id, $first['treasury']->branch_id);
        $this->assertNotNull($first['treasury']->account_id);

        $again = $provisioner->provision($firstTenant);
        $this->assertSame($first['branch']->id, $again['branch']->id);
        $this->assertSame($first['warehouse']->id, $again['warehouse']->id);
        $this->assertSame($first['treasury']->id, $again['treasury']->id);
        $this->assertSame($first['product']->id, $again['product']->id);
        $this->assertDatabaseHas('customers', ['tenant_id' => $firstTenant->id, 'name' => 'عميل افتراضي', 'is_default' => true]);
        $this->assertDatabaseHas('suppliers', ['tenant_id' => $firstTenant->id, 'name' => 'مورد افتراضي']);

        DB::table('product_warehouse')->where('tenant_id', $firstTenant->id)->update(['stock' => 7]);
        $provisioner->provision($firstTenant);
        $this->assertSame(7, (int) DB::table('product_warehouse')->where('tenant_id', $firstTenant->id)->value('stock'));

        $second = $provisioner->provision($this->makeTenant('second-workspace'));
        $this->assertNotSame($first['currency']->id, $second['currency']->id);
        $this->assertNotSame($first['tax']->id, $second['tax']->id);
        $this->assertDatabaseHas('currencies', [
            'id' => $second['currency']->id,
            'tenant_id' => $second['currency']->tenant_id,
            'code' => 'EGP',
            'default' => true,
        ]);
    }

    private function makeTenant(string $slug): Tenant
    {
        return Tenant::withoutGlobalScopes()->create([
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'status' => 'trial',
            'plan' => 'trial',
        ]);
    }
}
