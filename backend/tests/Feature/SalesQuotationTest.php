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

    public function test_store_and_show_preserve_fields_embed_url_and_vat_breakdown(): void
    {
        config(['popstar.member_portal_url' => 'https://portal.example.test/m/']);
        $sales = $this->staff('sales@example.test', 'sales');
        $erpId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS',
            'erp_customer_code' => 'AR-1001',
            'customer_name' => 'ร้านครัวสุรินทร์',
            'phone' => '081-234-5678',
            'province' => 'สุรินทร์',
            'address' => '99 ถ.หลักเมือง อ.เมือง',
            'salesperson_code' => 'SL01',
        ]);
        $sales->salesperson_code = 'SL01';
        $sales->save();

        // Expected math:
        // line 1: 2.5 * 100 - 10 = 240.00
        // line 2: 3 * 50.25 - 0 = 150.75
        // subtotal = 390.75, discount = 15.50, total = 375.25
        // vat = round(375.25 * 7 / 107, 2) = 24.55, before_vat = 350.70
        $created = $this->actingAs($sales, 'staff')->postJson('/api/crm/quotations', [
            'erp_customer_id' => $erpId,
            'customer_name' => 'ร้านครัวสุรินทร์',
            'customer_phone' => '081-234-5678',
            'customer_address' => '99 ถ.หลักเมือง อ.เมือง',
            'note' => 'ส่งเช้า 8 โมง',
            'discount' => 15.5,
            'valid_days' => 14,
            'items' => [
                ['erp_product_code' => '208226', 'product_name' => 'ชามใส 750ml', 'unit' => 'แพ็ค', 'qty' => 2.5, 'unit_price' => 100, 'line_discount' => 10],
                ['erp_product_code' => '104001', 'product_name' => 'อกไก่สด', 'unit' => 'กก.', 'qty' => 3, 'unit_price' => 50.25, 'line_discount' => 0],
            ],
        ])->assertCreated();

        $embedUrl = $created->json('embed_url');
        $this->assertMatchesRegularExpression('#^/api/q/[A-Za-z0-9]{40}\?embed=1$#', $embedUrl);
        $this->assertStringStartsWith('https://portal.example.test/api/q/', $created->json('share_url'));

        $created->assertJsonPath('customer_phone', '081-234-5678')
            ->assertJsonPath('customer_address', '99 ถ.หลักเมือง อ.เมือง')
            ->assertJsonPath('note', 'ส่งเช้า 8 โมง')
            ->assertJsonPath('subtotal', 390.75)
            ->assertJsonPath('discount', 15.5)
            ->assertJsonPath('total', 375.25)
            ->assertJsonPath('vat_rate', 7)
            ->assertJsonPath('vat', 24.55)
            ->assertJsonPath('before_vat', 350.7)
            ->assertJsonPath('total_text', 'สามร้อยเจ็ดสิบห้าบาทยี่สิบห้าสตางค์')
            ->assertJsonPath('items.0.erp_product_code', '208226')
            ->assertJsonPath('items.0.unit', 'แพ็ค');
        $this->assertSame(2.5, (float) $created->json('items.0.qty'));
        $this->assertSame(100.0, (float) $created->json('items.0.unit_price'));
        $this->assertSame(10.0, (float) $created->json('items.0.line_discount'));
        $this->assertSame(240.0, (float) $created->json('items.0.amount'));

        $shown = $this->actingAs($sales, 'staff')->getJson('/api/crm/quotations/'.$created->json('id'))->assertOk();
        $shown->assertJsonPath('embed_url', $embedUrl)
            ->assertJsonPath('customer_address', '99 ถ.หลักเมือง อ.เมือง')
            ->assertJsonPath('vat', 24.55)
            ->assertJsonPath('before_vat', 350.7);

        // Mobile screen hides .hide-sm while @media print keeps full A4 columns, and 80mm receipt stays clean
        $embedHtml = $this->actingAs($sales, 'staff')->get($embedUrl)->assertOk()->getContent();
        $this->assertStringContainsString('@media screen and (max-width:820px)', $embedHtml);
        $this->assertStringContainsString('.hide-sm{display:none}', $embedHtml);
        $this->assertStringContainsString('@media print', $embedHtml);
        $this->assertSame(0, (int) DB::table('sales_quotations')->value('view_count'));

        $receiptHtml = $this->actingAs($sales, 'staff')->get($embedUrl.'&size=80')->assertOk()->getContent();
        $this->assertStringContainsString('@page{size:80mm auto;margin:3mm}', $receiptHtml);
    }

    public function test_index_returns_extended_fields_and_filters_by_q_and_status_before_limit(): void
    {
        $sales = $this->staff('sales@example.test', 'sales');
        $sales->name = 'สมชาย ขายดี';
        $sales->save();

        $erpId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS', 'erp_customer_code' => 'C-77', 'customer_name' => 'ร้านเจ็ดสิบเจ็ด',
        ]);

        // Seed an older target quote first so 205 newer quotes push it past limit(200)
        $olderId = DB::table('sales_quotations')->insertGetId([
            'quote_no' => 'QT-2601-0001',
            'share_token' => str_repeat('a', 40),
            'staff_user_id' => $sales->id,
            'erp_customer_id' => $erpId,
            'customer_name' => 'ร้านเก่าแก่พิเศษ',
            'customer_phone' => '089-999-8888',
            'subtotal' => 500,
            'discount' => 25,
            'total' => 475,
            'valid_until' => now()->addDays(7)->toDateString(),
            'created_at' => now()->subMonths(2),
            'updated_at' => now()->subMonths(2),
        ]);
        DB::table('sales_quotation_items')->insert([
            'quotation_id' => $olderId, 'line_no' => 1, 'product_name' => 'ของเก่า', 'qty' => 1, 'unit_price' => 500, 'line_discount' => 0, 'amount' => 500,
        ]);

        // Expired quote
        DB::table('sales_quotations')->insert([
            'quote_no' => 'QT-2602-0001',
            'share_token' => str_repeat('b', 40),
            'staff_user_id' => $sales->id,
            'customer_name' => 'ร้านหมดอายุ',
            'customer_phone' => '082-222-3333',
            'subtotal' => 100,
            'discount' => 0,
            'total' => 100,
            'valid_until' => now()->subDay()->toDateString(),
            'created_at' => now()->subDays(10),
            'updated_at' => now()->subDays(10),
        ]);

        // Revoked quote
        DB::table('sales_quotations')->insert([
            'quote_no' => 'QT-2602-0002',
            'share_token' => str_repeat('c', 40),
            'staff_user_id' => $sales->id,
            'customer_name' => 'ร้านยกเลิก',
            'customer_phone' => '083-333-4444',
            'subtotal' => 200,
            'discount' => 10,
            'total' => 190,
            'valid_until' => now()->addDays(5)->toDateString(),
            'revoked_at' => now(),
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ]);

        // Insert 205 newer active quotes so the older target quote is pushed past limit(200)
        $bulk = [];
        for ($i = 1; $i <= 205; $i++) {
            $bulk[] = [
                'quote_no' => 'QT-2612-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'share_token' => str_pad((string) $i, 40, 'x', STR_PAD_LEFT),
                'staff_user_id' => $sales->id,
                'customer_name' => 'ร้านทั่วไป '.$i,
                'customer_phone' => '080-000-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'subtotal' => 100,
                'discount' => 0,
                'total' => 100,
                'valid_until' => now()->addDays(7)->toDateString(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('sales_quotations')->insert($bulk);

        $this->actingAs($sales, 'staff');

        // Default list returns up to 200 with extended fields
        $list = $this->getJson('/api/crm/quotations')->assertOk();
        $list->assertJsonCount(200, 'quotations')
            ->assertJsonPath('quotations.0.staff_name', 'สมชาย ขายดี')
            ->assertJsonPath('quotations.0.subtotal', 100)
            ->assertJsonPath('quotations.0.discount', 0)
            ->assertJsonPath('quotations.0.customer_phone', '080-000-0205');

        // Status filtering happens before limit
        $this->getJson('/api/crm/quotations?status=expired')->assertOk()
            ->assertJsonCount(1, 'quotations')
            ->assertJsonPath('quotations.0.quote_no', 'QT-2602-0001')
            ->assertJsonPath('quotations.0.status', 'expired');

        $this->getJson('/api/crm/quotations?status=revoked')->assertOk()
            ->assertJsonCount(1, 'quotations')
            ->assertJsonPath('quotations.0.quote_no', 'QT-2602-0002')
            ->assertJsonPath('quotations.0.status', 'revoked')
            ->assertJsonPath('quotations.0.discount', 10);

        // Search (?q=) by customer_name, phone, or quote_no finds the older quote past row 200
        foreach (['ร้านเก่าแก่พิเศษ', '089-999-8888', 'QT-2601-0001'] as $query) {
            $this->getJson('/api/crm/quotations?q='.urlencode($query))->assertOk()
                ->assertJsonCount(1, 'quotations')
                ->assertJsonPath('quotations.0.id', $olderId)
                ->assertJsonPath('quotations.0.erp_customer_id', $erpId)
                ->assertJsonPath('quotations.0.customer_phone', '089-999-8888')
                ->assertJsonPath('quotations.0.subtotal', 500)
                ->assertJsonPath('quotations.0.discount', 25)
                ->assertJsonPath('quotations.0.staff_name', 'สมชาย ขายดี')
                ->assertJsonPath('quotations.0.items_count', 1)
                ->assertJsonPath('quotations.0.embed_url', '/api/q/'.str_repeat('a', 40).'?embed=1');
        }
    }

    public function test_customer_picker_returns_province_and_address_and_optional_leads(): void
    {
        $sales = $this->staff('sales@example.test', 'sales');
        $sales->salesperson_code = 'SL01';
        $sales->save();
        $other = $this->staff('other@example.test', 'sales');

        DB::table('erp_customers')->insert([
            'source_system' => 'BPLUS',
            'erp_customer_code' => 'AR-500',
            'customer_name' => 'ร้านหมูกระทะคุณเอ',
            'phone' => '081-965-0042',
            'province' => 'บุรีรัมย์',
            'address' => '123 หมู่ 4 ต.ในเมือง',
            'salesperson_code' => 'SL01',
        ]);

        DB::table('crm_leads')->insert([
            [
                'shop_name' => 'ร้านมุ่งหวังคุณเอ',
                'phone' => '089-111-2222',
                'province' => 'สุรินทร์',
                'address' => '45 ถ.เทศบาล',
                'owner_staff_id' => $sales->id,
                'converted_erp_customer_id' => null,
            ],
            [
                'shop_name' => 'ร้านของคนอื่นคุณเอ',
                'phone' => '089-333-4444',
                'province' => 'สุรินทร์',
                'address' => '99 ถ.ลับ',
                'owner_staff_id' => $other->id,
                'converted_erp_customer_id' => null,
            ],
        ]);

        $this->actingAs($sales, 'staff');

        $picker = $this->getJson('/api/crm/customers?picker=1&q=คุณเอ')->assertOk();
        $picker->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.erp_customer_code', 'AR-500')
            ->assertJsonPath('data.0.province', 'บุรีรัมย์')
            ->assertJsonPath('data.0.address', '123 หมู่ 4 ต.ในเมือง')
            ->assertJsonMissingPath('leads');

        $withLeads = $this->getJson('/api/crm/customers?picker=1&include_leads=1&q=คุณเอ')->assertOk();
        $withLeads->assertJsonCount(1, 'data')
            ->assertJsonCount(1, 'leads')
            ->assertJsonPath('leads.0.customer_name', 'ร้านมุ่งหวังคุณเอ')
            ->assertJsonPath('leads.0.province', 'สุรินทร์')
            ->assertJsonPath('leads.0.address', '45 ถ.เทศบาล');
    }

    public function test_product_catalog_search_ranks_exact_sku_and_barcode_before_prefix_and_substring(): void
    {
        $sales = $this->staff('sales@example.test', 'sales');
        DB::table('erp_price_snapshots')->insert([
            'source_system' => 'BPLUS', 'price_book_code' => '0', 'synced_at' => now(), 'row_count' => 7,
        ]);

        $rows = [
            ['P1', '999208226', '999208226', 'ของแถม 208226', 10],
            ['P2', '2082260', '2082260', 'กล่องใส 2082260', 20],
            ['P3', '208226', '208226', 'ชามใส 750ml', 30],
            ['P4', '104556', '104556', 'เมนู 8851234567890 พิเศษ', 40],
            ['P5', '104555', '8851234567890', 'ซอสปรุงรสแท้อีสาน', 50],
            ['P6', '104100', '104100', 'ไก่ทอดกรอบ (อกไก่)', 60],
            ['P7', '104200', '104200', 'อกไก่สไลด์ ข', 70],
            ['P8', '104300', '104300', 'อกไก่ลอกหนัง ก', 80],
        ];
        foreach ($rows as [$key, $sku, $goods, $name, $price]) {
            DB::table('erp_product_prices')->insert([
                'source_system' => 'BPLUS',
                'price_book_code' => '0',
                'erp_price_key' => $key,
                'erp_product_code' => $sku,
                'goods_code' => $goods,
                'product_name' => $name,
                'unit' => 'แพ็ค',
                'unit_qty' => 1,
                'price' => $price,
            ]);
        }

        $this->actingAs($sales, 'staff');

        // Exact SKU > SKU prefix > substring
        $skuRes = $this->getJson('/api/crm/product-catalog?q=208226')->assertOk();
        $this->assertSame(
            ['208226', '2082260', '999208226'],
            array_column($skuRes->json('grouped_products'), 'erp_product_code')
        );

        // Exact barcode (goods_codes) > substring match in product name
        $barcodeRes = $this->getJson('/api/crm/product-catalog?q=8851234567890')->assertOk();
        $this->assertSame(
            ['104555', '104556'],
            array_column($barcodeRes->json('grouped_products'), 'erp_product_code')
        );

        // Prefix matches sorted alphabetically before substring matches
        $thaiRes = $this->getJson('/api/crm/product-catalog?q='.urlencode('อกไก่'))->assertOk();
        $this->assertSame(
            ['104300', '104200', '104100'],
            array_column($thaiRes->json('grouped_products'), 'erp_product_code')
        );
    }

    private function staff(string $email, string $role): StaffUser
    {
        return StaffUser::query()->create([
            'name' => $email, 'email' => $email, 'password' => Hash::make('test-password-123'), 'role' => $role, 'is_active' => true,
        ]);
    }
}
