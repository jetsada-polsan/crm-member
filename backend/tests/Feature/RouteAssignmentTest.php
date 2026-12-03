<?php

namespace Tests\Feature;

use App\Models\StaffUser;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RouteAssignmentTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_routes_suggest_their_main_salesperson_and_admin_can_confirm(): void
    {
        $admin = $this->staff('admin@example.test', 'admin', null);
        $rep = $this->staff('rep@example.test', 'sales', '05');
        $this->staff('other@example.test', 'sales', '07');

        $this->reservations('B17', '05', 9);
        $this->reservations('B17', '07', 1);
        $this->reservations('B33', '05', 5);
        $this->reservations('B33', '07', 5);

        $res = $this->actingAs($admin, 'staff')->getJson('/api/crm/settings/route-assignments')->assertOk();
        $routes = collect($res->json('routes'))->keyBy('doc_type');
        $this->assertSame('suggested', $routes['B17']['status']);
        $this->assertSame($rep->id, $routes['B17']['suggested_staff']['id']);
        $this->assertEqualsWithDelta(0.9, $routes['B17']['top_share'], 0.001);
        $this->assertSame('shared', $routes['B33']['status']);
        $this->assertNull($routes['B33']['suggested_staff']);

        $after = $this->actingAs($admin, 'staff')
            ->putJson('/api/crm/settings/route-assignments/b17', ['staff_ids' => [$rep->id]])->assertOk();
        $this->assertSame('confirmed', collect($after->json('routes'))->firstWhere('doc_type', 'B17')['status']);
        $this->assertSame('B17', DB::table('staff_users')->where('id', $rep->id)->value('reservation_doc_types'));

        $this->actingAs($admin, 'staff')->putJson('/api/crm/settings/route-assignments/B17', ['staff_ids' => []])->assertOk();
        $this->assertNull(DB::table('staff_users')->where('id', $rep->id)->value('reservation_doc_types'));
        $this->assertSame(2, DB::table('crm_audit_logs')->where('entity_id', $rep->id)->count());
    }

    public function test_sales_reps_cannot_see_or_change_route_assignments(): void
    {
        $rep = $this->staff('rep@example.test', 'sales', '05');
        $this->actingAs($rep, 'staff')->getJson('/api/crm/settings/route-assignments')->assertForbidden();
        $this->actingAs($rep, 'staff')->putJson('/api/crm/settings/route-assignments/B17', ['staff_ids' => [$rep->id]])->assertForbidden();
    }

    public function test_confirmed_route_shops_are_plannable_but_their_bills_stay_private(): void
    {
        $rep = $this->staff('rep@example.test', 'sales', '05');
        $own = $this->customer('C-OWN', '05');
        $routeShop = $this->customer('C-ROUTE', '07');
        $elsewhere = $this->customer('C-ELSE', '07');
        $this->reservation('B17', '07', 'C-ROUTE');
        $this->reservation('B99', '07', 'C-ELSE');
        $plan = DB::table('crm_visit_plans')->insertGetId([
            'route_name' => 'แผน', 'visit_date' => now()->toDateString(), 'assigned_to' => $rep->id,
            'created_by' => $rep->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Before the route is confirmed only the rep's own shop is plannable.
        $ids = collect($this->actingAs($rep, 'staff')->getJson('/api/crm/field/customers')->assertOk()->json('customers'))->pluck('id');
        $this->assertEquals([$own], $ids->all());
        $this->actingAs($rep, 'staff')->postJson("/api/crm/plans/{$plan}/stops", ['erp_customer_id' => $routeShop])->assertForbidden();

        DB::table('staff_users')->where('id', $rep->id)->update(['reservation_doc_types' => 'B17']);
        $rep->refresh();

        $res = $this->actingAs($rep, 'staff')->getJson('/api/crm/field/customers')->assertOk();
        $byId = collect($res->json('customers'))->keyBy('id');
        $this->assertTrue($byId->has($routeShop));
        $this->assertFalse($byId->has($elsewhere));
        $this->assertFalse($byId[$routeShop]['is_own']);
        $this->assertSame(['B17'], $byId[$routeShop]['routes']);
        $this->assertArrayNotHasKey('actual_before_vat', $byId[$routeShop]);

        $this->actingAs($rep, 'staff')->postJson("/api/crm/plans/{$plan}/stops", ['erp_customer_id' => $routeShop])->assertCreated();
        $this->actingAs($rep, 'staff')->postJson("/api/crm/plans/{$plan}/stops", ['erp_customer_id' => $elsewhere])->assertForbidden();
        $owned = collect($this->actingAs($rep, 'staff')->getJson('/api/crm/customers')->assertOk()->json())->pluck('id');
        $this->assertTrue($owned->contains($own));
        $this->assertFalse($owned->contains($routeShop));
    }

    private function customer(string $code, string $sp): int
    {
        return DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS', 'erp_customer_code' => $code, 'customer_name' => "ร้าน {$code}", 'salesperson_code' => $sp,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function reservation(string $route, string $sp, string $customerCode): void
    {
        DB::table('erp_sales_invoices')->insert([
            'source_system' => 'BPLUS', 'branch_code' => '0001', 'doc_type' => $route, 'dt_properties' => 207,
            'doc_category' => 'reservation', 'invoice_no' => "{$route}-{$customerCode}", 'erp_customer_code' => $customerCode,
            'sold_at' => now()->subDays(3), 'before_vat_amount' => 100, 'vat_amount' => 0, 'gross_amount' => 100,
            'net_amount' => 100, 'status' => 'reserved', 'salesperson_code' => $sp, 'salesperson_name' => "เซลล์ {$sp}",
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function reservations(string $route, string $sp, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('erp_sales_invoices')->insert([
                'source_system' => 'BPLUS', 'branch_code' => '0001', 'doc_type' => $route, 'dt_properties' => 207,
                'doc_category' => 'reservation', 'invoice_no' => "{$route}-{$sp}-{$i}", 'erp_customer_code' => "C{$sp}{$i}",
                'sold_at' => now()->subDays(3), 'before_vat_amount' => 100, 'vat_amount' => 0, 'gross_amount' => 100,
                'net_amount' => 100, 'status' => 'reserved', 'salesperson_code' => $sp, 'salesperson_name' => "เซลล์ {$sp}",
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function staff(string $email, string $role, ?string $sp): StaffUser
    {
        return StaffUser::query()->create([
            'name' => $email, 'email' => $email, 'password' => Hash::make('test-password-123'), 'role' => $role,
            'is_active' => true, 'salesperson_code' => $sp,
        ]);
    }
}
