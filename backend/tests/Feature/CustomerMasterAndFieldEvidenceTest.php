<?php

namespace Tests\Feature;

use App\Models\StaffUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerMasterAndFieldEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private function fakePng(string $name = 'photo.png'): File
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

        return UploadedFile::fake()->createWithContent($name, $png);
    }

    private function createStaff(string $role, ?string $salesCode = null): StaffUser
    {
        $id = DB::table('staff_users')->insertGetId([
            'name' => ucfirst($role).' User',
            'email' => $role.uniqid().'@popstar.local',
            'password' => Hash::make('Secret123!'),
            'role' => $role,
            'salesperson_code' => $salesCode,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return StaffUser::query()->findOrFail($id);
    }

    public function test_server_pagination_and_filters_preserve_legacy_array_mode(): void
    {
        $mgr = $this->createStaff('manager');
        $this->actingAs($mgr, 'staff');

        for ($i = 1; $i <= 15; $i++) {
            DB::table('erp_customers')->insert([
                'source_system' => 'BPLUS',
                'erp_customer_code' => sprintf('AR-%03d', $i),
                'customer_name' => sprintf('Shop %02d', $i),
                'phone' => sprintf('08100000%02d', $i),
                'province' => $i <= 5 ? 'กรุงเทพมหานคร' : 'เชียงใหม่',
                'salesperson_code' => 'SL01',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Legacy mode returns flat JSON array
        $legacy = $this->getJson('/api/crm/customers')->assertOk()->json();
        $this->assertCount(15, $legacy);

        // Paginated mode respects per_page & province filter
        $page1 = $this->getJson('/api/crm/customers?paginate=1&per_page=10&page=1')->assertOk()->json();
        $this->assertCount(10, $page1['data']);
        $this->assertSame(15, $page1['meta']['total']);
        $this->assertSame(2, $page1['meta']['last_page']);

        $bkk = $this->getJson('/api/crm/customers?paginate=1&province='.urlencode('กรุงเทพมหานคร'))->assertOk()->json();
        $this->assertSame(5, $bkk['meta']['total']);
    }

    public function test_customer_register_orders_bplus_codes_before_paginating_and_lists_crm_only_shops_last(): void
    {
        $manager = $this->createStaff('manager');
        $this->actingAs($manager, 'staff');
        $codes = array_map(static fn (int $number): string => sprintf('34160-%04d', $number), range(1, 11));

        foreach ([$codes[10], ...array_slice($codes, 0, 10)] as $code) {
            DB::table('erp_customers')->insert([
                'source_system' => 'BPLUS',
                'erp_customer_code' => $code,
                'customer_name' => 'Bplus '.$code,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $this->postJson('/api/crm/leads', ['shop_name' => 'ร้านใหม่ที่ยังไม่มีรหัส'])->assertCreated();

        $page1 = $this->getJson('/api/crm/customer-master?sort=code_asc&per_page=10')->assertOk()->json('data');
        $page2 = $this->getJson('/api/crm/customer-master?sort=code_asc&per_page=10&page=2')->assertOk()->json('data');

        $this->assertSame(array_slice($codes, 0, 10), array_column($page1, 'erp_customer_code'));
        $this->assertSame([$codes[10], null], array_column($page2, 'erp_customer_code'));
    }

    public function test_new_crm_shops_continue_existing_internal_serial_across_creation_methods(): void
    {
        $manager = $this->createStaff('manager');
        $this->actingAs($manager, 'staff');
        DB::table('crm_customer_masters')->insert([
            ['internal_customer_code' => 'POP-LEAD-000120', 'display_name' => 'Existing CRM record'],
            ['internal_customer_code' => 'POP-ERP-000900', 'display_name' => 'Existing ERP record'],
        ]);

        $this->postJson('/api/crm/leads', ['shop_name' => 'ร้านรับซื้อปลานิล'])
            ->assertCreated()->assertJsonPath('internal_customer_code', 'POP-LEAD-000121');
        $quick = $this->postJson('/api/crm/leads/quick', [
            'shop_name' => 'ร้านครัวไม้สัก',
            'phone' => '0820001102',
            'shop_type' => 'ร้านอาหาร',
        ])
            ->assertCreated()->assertJsonPath('internal_customer_code', 'POP-LEAD-000122');
        $this->post('/api/crm/leads/import', [
            'file' => UploadedFile::fake()->createWithContent('shops.csv', "shop_name\nร้านกาแฟดอยเหนือ\n"),
        ])->assertOk()->assertJsonPath('imported', 1);

        $this->assertDatabaseHas('crm_customer_masters', [
            'internal_customer_code' => 'POP-LEAD-000123',
            'display_name' => 'ร้านกาแฟดอยเหนือ',
            'erp_customer_id' => null,
        ]);
        $this->getJson('/api/crm/customer-master/'.$quick->json('customer_master_id'))
            ->assertOk()->assertJsonPath('internal_customer.internal_customer_code', 'POP-LEAD-000122');
        $this->assertDatabaseCount('erp_customers', 0);
    }

    public function test_quick_lead_and_customer_master_never_auto_create_erp_or_phone_verify_member(): void
    {
        Storage::fake('local');
        $rep = $this->createStaff('sales', 'SL01');
        $otherRep = $this->createStaff('sales', 'SL02');
        $mgr = $this->createStaff('manager');

        // Existing ERP customer owned by SL01
        $erpId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS',
            'erp_customer_code' => 'AR-REAL-01',
            'customer_name' => 'ร้านเดิมใน ERP',
            'phone' => '0891112222',
            'province' => 'นนทบุรี',
            'salesperson_code' => 'SL01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Unlinked Member sharing same phone should NEVER auto-verify or link
        DB::table('member_accounts')->insert([
            'name' => 'Phone Match Only',
            'email' => 'member@popstar.local',
            'password' => Hash::make('Secret123!'),
            'phone' => '0891112222',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($rep, 'staff');

        // Duplicate check detects erp_customer_code too
        $dup = $this->postJson('/api/crm/leads/check-duplicate', [
            'shop_name' => 'ร้านเปิดใหม่ไม่ซ้ำชื่อ',
            'erp_customer_code' => 'AR-REAL-01',
        ])->assertOk()->json();
        $this->assertNotEmpty($dup['duplicates']);
        $this->assertSame('AR-REAL-01', $dup['duplicates'][0]['code']);

        // Quick create genuine new lead with extended fields
        $created = $this->post('/api/crm/leads/quick', [
            'shop_name' => 'ร้านสตาร์มาร์ท เปิดใหม่',
            'phone' => '0825556666',
            'shop_type' => 'มินิมาร์ท',
            'contact_name' => 'คุณสมศรี',
            'province' => 'ปทุมธานี',
            'district' => 'คลองหลวง',
            'supplier_source' => 'ยี่ปั๊วตลาดไท',
            'product_categories' => 'เครื่องดื่ม, ขนม',
            'assigned_salesperson_code' => 'SL01',
            'latitude' => 14.0701,
            'longitude' => 100.6123,
            'photo' => $this->fakePng('storefront.png'),
            'compressed_on_client' => '1',
        ])->assertStatus(201)->json();

        $leadId = $created['id'];
        $masterId = $created['customer_master_id'];
        $this->assertNotNull($masterId);

        // Must NOT auto-create ERP customer row
        $this->assertSame(1, DB::table('erp_customers')->count());

        // Customer Master lists separated items & enforces rep RBAC
        $repMaster = $this->getJson('/api/crm/customer-master')->assertOk()->json();
        $this->assertSame(2, $repMaster['meta']['total']);
        foreach ($repMaster['data'] as $row) {
            $this->assertNull($row['member_verification_status']);
        }

        // Other sales rep cannot read SL01's Customer Master detail
        $this->actingAs($otherRep, 'staff');
        $this->getJson("/api/crm/customer-master/{$masterId}")->assertStatus(403);
        $this->assertSame(0, $this->getJson('/api/crm/customer-master')->assertOk()->json('meta.total'));

        // Manager links lead explicitly to existing ERP customer without erasing lead GPS
        $this->actingAs($mgr, 'staff');
        $this->postJson("/api/crm/customer-master/leads/{$leadId}/link-erp", [
            'erp_customer_id' => $erpId,
            'note' => 'Verified new account converted in Bplus',
        ])->assertOk()->assertJsonPath('customer_master.link_status', 'linked');

        $detail = $this->getJson("/api/crm/customer-master/{$masterId}")->assertOk()->json();
        $this->assertSame('AR-REAL-01', $detail['erp_customer']['erp_customer_code']);
        $this->assertNotNull($detail['crm_location']);
        $this->assertTrue($detail['separation_guarantees']['erp_sync_preserves_crm_gps_photos_visits']);
    }

    public function test_long_erp_phone_never_truncates_customer_master(): void
    {
        $mgr = $this->createStaff('manager');
        DB::table('erp_customers')->insert([
            'source_system' => 'BPLUS',
            'erp_customer_code' => 'AR-LONG-PHONE',
            'customer_name' => 'ร้านสาขาหลายเบอร์โทร',
            'phone' => '081-234-5678, 082-345-6789, 083-456-7890, 084-567-8901, 085-678-9012',
            'province' => 'กรุงเทพมหานคร',
            'salesperson_code' => 'SL02',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($mgr, 'staff');
        $longRes = $this->getJson('/api/crm/customer-master?q=AR-LONG-PHONE')->assertOk()->json();
        $this->assertSame(1, $longRes['meta']['total']);
        $this->assertStringContainsString('085-678-9012', $longRes['data'][0]['phone']);
    }

    public function test_visit_evidence_idempotency_photo_consent_and_timestamps(): void
    {
        Storage::fake('local');
        $rep = $this->createStaff('sales', 'SL01');
        $otherRep = $this->createStaff('sales', 'SL02');

        $erpId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS',
            'erp_customer_code' => 'AR-V1',
            'customer_name' => 'ร้านตัวอย่างเข้าพบ',
            'salesperson_code' => 'SL01',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($rep, 'staff');
        $payload = [
            'erp_customer_id' => $erpId,
            'client_draft_id' => 'draft-mobile-uuid-001',
            'visited_at' => '2026-11-15 10:15:00',
            'device_recorded_at' => '2026-11-15 10:14:55',
            'result' => 'follow_up',
            'shop_type' => 'existing',
            'supplier_name' => 'ซัพเดิม A',
            'product_types' => 'Popstar Orange',
            'customer_issues' => 'ตู้แช่เต็ม',
            'customer_feedback' => 'ขอดูโปรเดือนหน้า',
            'follow_up_action' => 'ส่งใบเสนอราคา',
            'follow_up_date' => '2026-11-20',
            'checkin_latitude' => 13.7563,
            'checkin_longitude' => 100.5018,
            'checkin_accuracy_m' => 12,
            'gps_permission_status' => 'granted',
        ];

        $first = $this->postJson('/api/crm/field-visits', $payload)->assertStatus(201)->json();
        $this->assertFalse($first['deduplicated']);
        $this->assertNotEmpty($first['server_recorded_at']);

        // Replay same offline draft returns deduplicated 200 without duplicating DB row
        $replay = $this->postJson('/api/crm/field-visits', $payload)->assertOk()->json();
        $this->assertTrue($replay['deduplicated']);
        $this->assertSame($first['id'], $replay['id']);
        $this->assertSame(1, DB::table('crm_customer_visits')->count());

        $visitId = $first['id'];

        // Photo with customer_discussion requires consent_confirmed = true
        $this->postJson("/api/crm/field-visits/{$visitId}/photos", [
            'category' => 'customer_discussion',
            'consent_confirmed' => false,
            'photo' => $this->fakePng('cust.png'),
        ])->assertStatus(422);

        $photoRes = $this->post("/api/crm/field-visits/{$visitId}/photos", [
            'category' => 'customer_discussion',
            'consent_confirmed' => '1',
            'compressed_on_client' => '1',
            'latitude' => 13.7563,
            'longitude' => 100.5018,
            'accuracy_m' => 12,
            'image_width' => 640,
            'image_height' => 480,
            'photo' => $this->fakePng('cust_ok.png'),
        ])->assertStatus(201)->json();

        // Inline download allowed for owner, forbidden for other rep
        $this->get("/api/crm/photos/{$photoRes['id']}?inline=1")->assertOk();
        $otherErpId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS',
            'erp_customer_code' => 'AR-V2',
            'customer_name' => 'ร้านอีกสายขาย',
            'salesperson_code' => 'SL02',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->actingAs($otherRep, 'staff');
        $this->getJson("/api/crm/field-visits/{$visitId}/photos")->assertStatus(403);
        $this->get("/api/crm/photos/{$photoRes['id']}?inline=1")->assertStatus(403);
        $this->postJson('/api/crm/field-visits', $payload)->assertStatus(403);
        $this->postJson('/api/crm/field-visits', [...$payload, 'erp_customer_id' => $otherErpId])->assertStatus(409);

        // Visit check-in GPS auto-saved to crm_customer_locations and exposed with latest visit & authorized photos on /api/crm/pins
        $this->actingAs($rep, 'staff');
        $repPins = $this->getJson('/api/crm/pins')->assertOk()->json();
        $this->assertCount(1, $repPins);
        $this->assertSame($erpId, (int) $repPins[0]['erp_customer_id']);
        $this->assertSame(13.7563, round((float) $repPins[0]['latitude'], 4));
        $this->assertSame(1, (int) $repPins[0]['visit_count']);
        $this->assertSame($visitId, (int) $repPins[0]['latest_visit']['id']);
        $this->assertSame(1, (int) $repPins[0]['photo_count']);
        $this->assertCount(1, $repPins[0]['photos']);
        $this->assertSame("/api/crm/photos/{$photoRes['id']}?inline=1", $repPins[0]['photos'][0]['url']);

        // Legacy/historical visit rows with GPS (without crm_customer_locations row) also appear for authorized staff
        DB::table('crm_customer_visits')->insert([
            'erp_customer_id' => $otherErpId,
            'staff_user_id' => $otherRep->id,
            'visited_at' => now(),
            'result' => 'visited',
            'shop_type' => 'existing',
            'checkin_latitude' => 15.365976,
            'checkin_longitude' => 104.8080375,
            'gps_permission_status' => 'granted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Own rep still sees only their own scoped pin, while manual pin is preserved against subsequent GPS check-in
        $this->assertCount(1, $this->getJson('/api/crm/pins')->assertOk()->json());
        $this->getJson('/api/crm/pins?staff_id='.$otherRep->id)->assertForbidden();
        $this->getJson('/api/crm/map-staff')->assertForbidden();
        $this->postJson('/api/crm/pins', [
            'erp_customer_id' => $erpId,
            'latitude' => 15.2287,
            'longitude' => 104.8564,
            'source' => 'manual',
        ])->assertOk();
        $this->postJson('/api/crm/field-visits', [
            ...$payload,
            'client_draft_id' => 'draft-mobile-uuid-002',
            'checkin_latitude' => 13.75,
            'checkin_longitude' => 100.51,
        ])->assertStatus(201);
        $updatedPins = $this->getJson('/api/crm/pins')->assertOk()->json();
        $this->assertSame(15.2287, round((float) $updatedPins[0]['latitude'], 4));
        $this->assertSame(2, (int) $updatedPins[0]['visit_count']);

        // Manager sees both pinned locations + visit photos across reps
        $mgr = $this->createStaff('manager');
        $this->actingAs($mgr, 'staff');
        $mgrPins = $this->getJson('/api/crm/pins')->assertOk()->json();
        $this->assertCount(2, $mgrPins);
        $this->getJson('/api/crm/map-staff')->assertOk()->assertJsonCount(2);
        $this->getJson('/api/crm/pins?staff_id='.$rep->id)->assertOk()->assertJsonCount(1)->assertJsonPath('0.erp_customer_id', $erpId);
        $this->getJson('/api/crm/pins?staff_id='.$otherRep->id)->assertOk()->assertJsonCount(1)->assertJsonPath('0.erp_customer_id', $otherErpId);
        $erpPin = collect($mgrPins)->firstWhere('erp_customer_id', $erpId);
        $this->assertSame(1, (int) $erpPin['photo_count']);
        $this->get($erpPin['photos'][0]['url'])->assertOk();
    }

    public function test_reservation_doc_type_binding_scopes_salesperson_customers_and_sales_while_admin_sees_all(): void
    {
        $admin = $this->createStaff('admin');
        $this->actingAs($admin, 'staff');

        // Two ERP debtors whose erp_customers.salesperson_code is '0' (ขายเอง), separated by reservation doc_type B16 vs B33
        $custB16Id = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS',
            'erp_customer_code' => '34000-B16',
            'customer_name' => 'ร้านในสายใบจอง B16',
            'salesperson_code' => '0',
            'salesperson_name' => 'ขายเอง',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $custB33Id = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS',
            'erp_customer_code' => '32000-B33',
            'customer_name' => 'ร้านในสายใบจอง B33',
            'salesperson_code' => '0',
            'salesperson_name' => 'ขายเอง',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Reservation 207 docs and actual 307 sales
        DB::table('erp_sales_invoices')->insert([
            [
                'source_system' => 'BPLUS',
                'branch_code' => '0001',
                'doc_type' => 'B16',
                'dt_properties' => 207,
                'doc_category' => 'reservation',
                'invoice_no' => 'B16-6901/0001',
                'erp_customer_code' => '34000-B16',
                'sold_at' => '2026-06-10 09:00:00',
                'before_vat_amount' => 3200.00,
                'vat_amount' => 0.00,
                'gross_amount' => 3200.00,
                'net_amount' => 3200.00,
                'status' => 'reserved',
                'salesperson_code' => '01',
                'salesperson_name' => 'เก่ง',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'source_system' => 'BPLUS',
                'branch_code' => '0001',
                'doc_type' => 'DS',
                'dt_properties' => 307,
                'doc_category' => 'sale',
                'invoice_no' => 'DS-6901/0001',
                'erp_customer_code' => '34000-B16',
                'sold_at' => '2026-06-11 10:00:00',
                'before_vat_amount' => 5000.00,
                'vat_amount' => 350.00,
                'gross_amount' => 5350.00,
                'net_amount' => 5000.00,
                'status' => 'posted',
                'salesperson_code' => '01',
                'salesperson_name' => 'เก่ง',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'source_system' => 'BPLUS',
                'branch_code' => '0001',
                'doc_type' => 'B33',
                'dt_properties' => 207,
                'doc_category' => 'reservation',
                'invoice_no' => 'B33-6901/0001',
                'erp_customer_code' => '32000-B33',
                'sold_at' => '2026-06-10 09:30:00',
                'before_vat_amount' => 4100.00,
                'vat_amount' => 0.00,
                'gross_amount' => 4100.00,
                'net_amount' => 4100.00,
                'status' => 'reserved',
                'salesperson_code' => '16',
                'salesperson_name' => 'สาขาสุรินทร์',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'source_system' => 'BPLUS',
                'branch_code' => '0001',
                'doc_type' => 'DSN',
                'dt_properties' => 307,
                'doc_category' => 'sale',
                'invoice_no' => 'DSN-6901/0002',
                'erp_customer_code' => '32000-B33',
                'sold_at' => '2026-06-11 11:00:00',
                'before_vat_amount' => 8000.00,
                'vat_amount' => 560.00,
                'gross_amount' => 8560.00,
                'net_amount' => 8000.00,
                'status' => 'posted',
                'salesperson_code' => '16',
                'salesperson_name' => 'สาขาสุรินทร์',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // Admin creates a salesperson bound ONLY to reservation B16 via /api/crm/settings/staff
        $createRes = $this->postJson('/api/crm/settings/staff', [
            'name' => 'เซลล์สาย B16',
            'email' => 'rep-b16@popstar.local',
            'password' => 'SecretPass123!',
            'role' => 'sales',
            'salesperson_code' => null,
            'reservation_doc_types' => ['B16'],
        ])->assertStatus(201)->json();

        // Admin sees both customers and combined 13,000 sales + 2 reservation routes
        $adminDash = $this->getJson('/api/crm/dashboard')->assertOk()->json();
        $this->assertSame(2, (int) $adminDash['customers']);
        $this->assertSame(13000.0, (float) $adminDash['sales_kpis']['net_sales_before_vat']);
        $this->assertCount(2, $adminDash['reservation_by_doc_type']);
        $adminPicker = $this->getJson('/api/crm/customers?picker=1&status=purchasing&q=B33')->assertOk()->json();
        $this->assertSame(1, $adminPicker['meta']['total']);
        $this->assertSame('32000-B33', $adminPicker['data'][0]['erp_customer_code']);
        $adminDay = $this->getJson('/api/crm/dashboard?from=2026-06-11&to=2026-06-11')->assertOk()->json();
        $this->assertSame(13000.0, (float) $adminDay['sales_kpis']['net_sales_before_vat']);
        $this->assertCount(0, $adminDay['reservation_by_doc_type']);
        $this->getJson('/api/crm/dashboard?from=2026-06-12&to=2026-06-11')->assertStatus(422);

        // Salesperson bound to B16 logs in and sees ONLY B16's debtor & 5,000 sales
        $repB16 = StaffUser::findOrFail($createRes['id']);
        $this->actingAs($repB16, 'staff');

        // The admin-chosen password is temporary: the rep must replace it before using the CRM.
        $this->getJson('/api/crm/dashboard')->assertStatus(423);
        $this->postJson('/api/crm/me/password', [
            'current_password' => 'SecretPass123!',
            'password' => 'RepOwnPassword-16',
            'password_confirmation' => 'RepOwnPassword-16',
        ])->assertOk();

        $meRes = $this->getJson('/api/crm/me')->assertOk()->json();
        $this->assertFalse($meRes['must_change_password']);
        $this->assertSame(['B16'], $meRes['reservation_doc_types']);

        $repCustomers = $this->getJson('/api/crm/customers')->assertOk()->json();
        $this->assertCount(1, $repCustomers);
        $this->assertSame('34000-B16', $repCustomers[0]['erp_customer_code']);

        $this->getJson("/api/crm/customers/{$custB16Id}")->assertOk();
        $this->getJson("/api/crm/customers/{$custB33Id}")->assertStatus(404);

        $repMaster = $this->getJson('/api/crm/customer-master')->assertOk()->json();
        $this->assertSame(1, (int) $repMaster['meta']['total']);
        $this->assertSame('34000-B16', $repMaster['data'][0]['erp_customer_code']);

        $repDash = $this->getJson('/api/crm/dashboard')->assertOk()->json();
        $this->assertSame(1, (int) $repDash['customers']);
        $this->assertSame(5000.0, (float) $repDash['sales_kpis']['net_sales_before_vat']);
        $this->assertCount(1, $repDash['reservation_by_doc_type']);
        $this->assertSame('B16', $repDash['reservation_by_doc_type'][0]['doc_type']);
        $this->getJson('/api/crm/customers?picker=1&status=purchasing&q=B33')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/crm/customers?picker=1&status=purchasing&q=B16')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.erp_customer_code', '34000-B16');
        $repDay = $this->getJson('/api/crm/dashboard?from=2026-06-11&to=2026-06-11')->assertOk()->json();
        $this->assertSame(5000.0, (float) $repDay['sales_kpis']['net_sales_before_vat']);
        $this->assertCount(0, $repDay['reservation_by_doc_type']);
        $repEarlier = $this->getJson('/api/crm/dashboard?from=2026-06-10&to=2026-06-10')->assertOk()->json();
        $this->assertSame(0.0, (float) $repEarlier['sales_kpis']['net_sales_before_vat']);
        $this->assertCount(1, $repEarlier['reservation_by_doc_type']);

        // Salesperson cannot access settings staff endpoint
        $this->patchJson("/api/crm/settings/staff/{$repB16->id}", ['role' => 'admin'])->assertStatus(403);

        // Auto-sync from erp_salespersons + 207 bills automatically provisions and binds B33 to salesperson 16
        DB::table('erp_salespersons')->insert([
            'source_system' => 'BPLUS',
            'salesperson_code' => '16',
            'salesperson_name' => 'สาขาสุรินทร์',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin, 'staff');
        $syncRes = $this->postJson('/api/crm/settings/staff/auto-sync', [])->assertOk()->json();
        $this->assertGreaterThanOrEqual(1, (int) $syncRes['created']);

        // Auto-provisioned accounts get no usable password: the old shared default must not work.
        $b33Id = (int) DB::table('staff_users')->where('email', 'b33@popstar.local')->value('id');
        $siaId = (int) DB::table('staff_users')->where('email', 'sia@popstar.local')->value('id');
        $this->assertGreaterThan(0, $b33Id);
        $this->assertGreaterThan(0, $siaId);
        $this->patchJson("/api/crm/settings/staff/{$b33Id}", ['password' => 'TempB33-Reset'])->assertOk();
        $this->patchJson("/api/crm/settings/staff/{$siaId}", ['password' => 'TempSia-Reset'])->assertOk();

        Auth::guard('staff')->logout();
        $this->postJson('/api/crm/login', ['email' => 'B33', 'password' => 'Popstar2026!'])->assertStatus(422);

        // Salesperson 16 signs in with reservation code "B33" and the admin's temporary password, then must replace it
        $this->postJson('/api/crm/login', [
            'email' => 'B33',
            'password' => 'TempB33-Reset',
        ])->assertOk()
            ->assertJsonPath('salesperson_code', '16')
            ->assertJsonPath('reservation_doc_types', ['B33'])
            ->assertJsonPath('must_change_password', true);
        $this->getJson('/api/crm/dashboard')->assertStatus(423);
        $this->postJson('/api/crm/me/password', [
            'current_password' => 'TempB33-Reset',
            'password' => 'B33-OwnPassword',
            'password_confirmation' => 'B33-OwnPassword',
        ])->assertOk();

        $b33Dash = $this->getJson('/api/crm/dashboard')->assertOk()->json();
        $this->assertSame(1, (int) $b33Dash['customers']);
        $this->assertSame(8000.0, (float) $b33Dash['sales_kpis']['net_sales_before_vat']);
        $juneTarget = $this->getJson('/api/crm/targets?month=2026-06')->assertOk()->json();
        $this->assertCount(1, $juneTarget['rows']);
        $this->assertSame(8000.0, (float) $juneTarget['summary']['total_actual_sales']);
        $julyTarget = $this->getJson('/api/crm/targets?month=2026-07')->assertOk()->json();
        $this->assertSame(0.0, (float) $julyTarget['summary']['total_actual_sales']);

        // Executive account (เสี่ย) logs in by alias "เสี่ย", sees ALL 2 customers & 13,000 sales, but CANNOT modify system or data
        Auth::guard('staff')->logout();
        $this->postJson('/api/crm/login', [
            'email' => 'เสี่ย',
            'password' => 'TempSia-Reset',
        ])->assertOk()
            ->assertJsonPath('must_change_password', true);
        // Read-only executives may still change their own password.
        $this->postJson('/api/crm/me/password', [
            'current_password' => 'TempSia-Reset',
            'password' => 'Sia-OwnPassword',
            'password_confirmation' => 'Sia-OwnPassword',
        ])->assertOk();
        $this->getJson('/api/crm/me')->assertOk()
            ->assertJsonPath('role', 'executive');

        $execDash = $this->getJson('/api/crm/dashboard')->assertOk()->json();
        $this->assertSame(2, (int) $execDash['customers']);
        $this->assertSame(13000.0, (float) $execDash['sales_kpis']['net_sales_before_vat']);
        $this->assertCount(2, $this->getJson('/api/crm/customers')->assertOk()->json());

        // Executive write attempts are strictly blocked with 403
        $this->postJson('/api/crm/settings/staff', [
            'name' => 'Hacker',
            'email' => 'hack@popstar.local',
            'password' => 'SecretPass123!',
            'role' => 'admin',
        ])->assertStatus(403);
        $this->postJson('/api/crm/pins', [
            'erp_customer_id' => $custB16Id,
            'latitude' => 15.2,
            'longitude' => 104.8,
            'source' => 'manual',
        ])->assertStatus(403);
        $this->postJson('/api/crm/settings/line', [
            'line_channel_secret' => 'exec-cannot-save',
        ])->assertStatus(403);
        $this->postJson('/api/crm/logout', [])->assertOk();

        // Admin saves LINE OA tokens via /api/crm/settings/line and webhook immediately uses saved secret
        $this->actingAs($admin, 'staff');
        $this->postJson('/api/crm/settings/line', [
            'line_bot_basic_id' => '@popstar',
            'line_channel_id' => '2009998888',
            'line_channel_secret' => 'db_line_secret_123456',
            'line_channel_access_token' => 'db_line_access_token_abcdef',
        ])->assertOk();

        $overview = $this->getJson('/api/crm/settings/overview')->assertOk()->json();
        $this->assertTrue((bool) $overview['line_settings']['secret_configured']);
        $this->assertTrue((bool) $overview['line_settings']['access_token_configured']);
        $this->assertSame('@popstar', $overview['line_settings']['line_bot_basic_id']);
    }

    public function test_salesperson_scope_follows_ar_slmncode_and_sldetail_not_shared_reservation_truck(): void
    {
        $rep09 = $this->createStaff('sales', '09');
        $rep26 = $this->createStaff('sales', '26');
        DB::table('staff_users')->where('id', $rep09->id)->update(['reservation_doc_types' => 'B44']);
        DB::table('staff_users')->where('id', $rep26->id)->update(['reservation_doc_types' => 'B44']);
        $rep09->refresh();
        $rep26->refresh();

        $custOf09 = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS',
            'erp_customer_code' => 'AR-OWNED-09',
            'customer_name' => 'ร้านลูกหนี้ของแบงค์ 09',
            'salesperson_code' => '09',
            'salesperson_name' => 'แบงค์',
            'ar_enable' => 'Y',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Both reps use shared truck B44, and rep 26 sells a 307 bill to rep 09's debtor
        DB::table('erp_sales_invoices')->insert([
            [
                'source_system' => 'BPLUS', 'branch_code' => '0001', 'doc_type' => 'B44', 'dt_properties' => 207,
                'doc_category' => 'reservation', 'invoice_no' => 'B44-0001', 'erp_customer_code' => 'AR-OWNED-09',
                'sold_at' => '2026-12-03 08:00:00', 'before_vat_amount' => 4000.00, 'vat_amount' => 0.00,
                'gross_amount' => 4000.00, 'net_amount' => 4000.00, 'status' => 'reserved',
                'salesperson_code' => '09', 'salesperson_name' => 'แบงค์', 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'source_system' => 'BPLUS', 'branch_code' => '0001', 'doc_type' => 'DS', 'dt_properties' => 307,
                'doc_category' => 'sale', 'invoice_no' => 'DS-CROSS-26', 'erp_customer_code' => 'AR-OWNED-09',
                'sold_at' => '2026-12-03 10:00:00', 'before_vat_amount' => 2500.00, 'vat_amount' => 0.00,
                'gross_amount' => 2500.00, 'net_amount' => 2500.00, 'status' => 'posted',
                'salesperson_code' => '26', 'salesperson_name' => 'มนต์', 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'source_system' => 'BPLUS', 'branch_code' => '0001', 'doc_type' => 'DS', 'dt_properties' => 307,
                'doc_category' => 'sale', 'invoice_no' => 'DS-OWN-09', 'erp_customer_code' => 'AR-OWNED-09',
                'sold_at' => '2026-12-03 11:00:00', 'before_vat_amount' => 1000.00, 'vat_amount' => 0.00,
                'gross_amount' => 1000.00, 'net_amount' => 1000.00, 'status' => 'posted',
                'salesperson_code' => '09', 'salesperson_name' => 'แบงค์', 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        // Rep 26 does NOT own AR-OWNED-09 (owned by 09 in ARFILE), even though both share truck B44
        $this->actingAs($rep26, 'staff');
        $this->getJson('/api/crm/customers')->assertOk()->assertJsonCount(0);
        $this->getJson("/api/crm/customers/{$custOf09}")->assertNotFound();
        // Yet rep 26 gets 100% credit for their SLDETAIL bill (2,500) on dashboard and sales report
        $dash26 = $this->getJson('/api/crm/dashboard')->assertOk()->json();
        $this->assertSame(2500.0, (float) $dash26['sales_kpis']['net_sales_before_vat']);
        $this->assertCount(0, $dash26['reservation_by_doc_type']);
        $matrix26 = $this->getJson('/api/crm/reports/customer-sales-matrix?from=2026-12-03&to=2026-12-03')->assertOk()->json();
        $this->assertSame(2500.0, (float) $matrix26['summary']['net_purchase_before_vat']);
        $recon26 = $this->getJson('/api/crm/reports/reconciliation?from=2026-12-03&to=2026-12-03')->assertOk()->json();
        $this->assertSame(2500.0, (float) $recon26['summary']['net_sales_before_vat']);

        // Rep 09 owns AR-OWNED-09, and sees ONLY their own SLDETAIL sale (1,000), NOT rep 26's 2,500 bill
        $this->actingAs($rep09, 'staff');
        $this->getJson('/api/crm/customers')->assertOk()->assertJsonCount(1);
        $dash09 = $this->getJson('/api/crm/dashboard')->assertOk()->json();
        $this->assertSame(1000.0, (float) $dash09['sales_kpis']['net_sales_before_vat']);
        $this->assertCount(1, $dash09['reservation_by_doc_type']);
        $this->assertSame(4000.0, (float) $dash09['reservation_by_doc_type'][0]['total_before_vat']);
    }
}
