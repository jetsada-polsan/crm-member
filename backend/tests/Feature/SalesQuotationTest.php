<?php

namespace Tests\Feature;

use App\Models\StaffUser;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SalesQuotationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_sales_creates_quote_and_shares_a_read_only_link_until_revoked(): void
    {
        $sales = $this->staff('sales@example.test', 'admin');
        $other = $this->staff('other@example.test', 'sales');

        $created = $this->actingAs($sales, 'staff')->postJson('/api/crm/quotations', [
            'customer_name' => 'ร้านทดสอบ',
            'discount' => 10,
            'items' => [
                ['product_name' => 'น้ำปลา', 'unit' => 'ขวด', 'qty' => 3, 'unit_price' => 50],
                ['product_name' => 'น้ำตาล', 'unit' => 'ถุง', 'qty' => 2, 'unit_price' => 25, 'line_discount' => 5],
            ],
        ])->assertCreated();

        $created->assertJsonPath('total', 185)->assertJsonPath('status', 'active')->assertJsonPath('staff_name', 'sales@example.test')
            ->assertJsonPath('vat', 12.1)->assertJsonPath('before_vat', 172.9)->assertJsonPath('total_text', 'หนึ่งร้อยแปดสิบห้าบาทถ้วน');
        $this->actingAs($sales, 'staff')->getJson('/api/crm/quotations')->assertJsonPath('quotations.0.items_count', 2);
        $this->assertMatchesRegularExpression('/^QT-\d{4}-0001$/', $created->json('quote_no'));
        $path = parse_url($created->json('share_url'), PHP_URL_PATH);
        $this->assertMatchesRegularExpression('#^/api/q/[A-Za-z0-9]{40}$#', $path);

        $this->actingAs($other, 'staff')->getJson('/api/crm/quotations/'.$created->json('id'))->assertNotFound();

        auth('staff')->logout();
        $this->get($path)->assertOk()->assertSee('น้ำปลา')->assertSee('185.00')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/api/q/'.str_repeat('a', 40))->assertNotFound();
        $this->assertSame(1, (int) DB::table('sales_quotations')->value('view_count'));

        $this->actingAs($sales, 'staff')->postJson('/api/crm/quotations/'.$created->json('id').'/revoke')->assertOk();
        auth('staff')->logout();
        $this->get($path)->assertStatus(410)->assertDontSee('น้ำปลา');
        $this->get($path.'?embed=1')->assertStatus(410);
    }

    public function test_staff_preview_inside_the_crm_is_not_counted_and_survives_revoke(): void
    {
        $sales = $this->staff('sales@example.test', 'sales');
        $other = $this->staff('other@example.test', 'sales');
        $created = $this->actingAs($sales, 'staff')->postJson('/api/crm/quotations', [
            'customer_name' => 'ร้านทดสอบ',
            'items' => [['product_name' => 'น้ำปลา', 'unit' => 'ขวด', 'qty' => 1, 'unit_price' => 360]],
        ])->assertCreated();
        $path = parse_url($created->json('share_url'), PHP_URL_PATH);

        $this->actingAs($sales, 'staff')->get($path.'?embed=1')->assertOk()->assertSee('สามร้อยหกสิบบาทถ้วน');
        $this->assertSame(0, (int) DB::table('sales_quotations')->value('view_count'));

        $this->actingAs($sales, 'staff')->postJson('/api/crm/quotations/'.$created->json('id').'/revoke')->assertOk();
        $this->actingAs($sales, 'staff')->get($path.'?embed=1')->assertOk();
        $this->actingAs($other, 'staff')->get($path.'?embed=1')->assertStatus(410);
    }

    public function test_quote_detail_returns_the_linked_erp_customer_so_it_can_be_copied(): void
    {
        $sales = $this->staff('sales@example.test', 'admin');
        $erpId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS', 'erp_customer_code' => 'C-0042', 'customer_name' => 'ร้านมีรหัส',
        ]);

        $linked = $this->actingAs($sales, 'staff')->postJson('/api/crm/quotations', [
            'erp_customer_id' => $erpId,
            'customer_name' => 'ร้านมีรหัส',
            'items' => [['product_name' => 'น้ำปลา', 'unit' => 'ขวด', 'qty' => 1, 'unit_price' => 50]],
        ])->assertCreated();
        $linked->assertJsonPath('erp_customer_id', $erpId)->assertJsonPath('erp_customer_code', 'C-0042');

        $walkIn = $this->actingAs($sales, 'staff')->postJson('/api/crm/quotations', [
            'customer_name' => 'ร้านใหม่',
            'items' => [['product_name' => 'น้ำปลา', 'unit' => 'ขวด', 'qty' => 1, 'unit_price' => 50]],
        ])->assertCreated();
        $walkIn->assertJsonPath('erp_customer_id', null)->assertJsonPath('erp_customer_code', null);
    }

    private function staff(string $email, string $role): StaffUser
    {
        return StaffUser::query()->create([
            'name' => $email, 'email' => $email, 'password' => Hash::make('test-password-123'), 'role' => $role, 'is_active' => true,
        ]);
    }
}
