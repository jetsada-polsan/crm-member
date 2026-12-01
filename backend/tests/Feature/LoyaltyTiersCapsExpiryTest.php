<?php

namespace Tests\Feature;

use App\Models\StaffUser;
use App\Modules\Loyalty\InvoicePointsSynchronizer;
use App\Modules\Loyalty\MemberTier;
use App\Modules\Loyalty\PointExpiry;
use App\Modules\Loyalty\RewardRedemption;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LoyaltyTiersCapsExpiryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private int $memberId;

    private int $ruleId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $customerId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS', 'erp_customer_code' => 'C1', 'customer_name' => 'Shop', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->memberId = DB::table('member_accounts')->insertGetId([
            'name' => 'Shop', 'phone' => '0800000000', 'password' => Hash::make('x-test-password'), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('member_erp_links')->insert([
            'member_account_id' => $this->memberId, 'erp_customer_id' => $customerId, 'verification_status' => 'verified',
            'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->ruleId = DB::table('loyalty_rules')->insertGetId([
            'rule_code' => 'STD', 'name' => 'std', 'baht_per_point' => 100, 'points_per_unit' => 1, 'min_invoice_amount' => 0,
            'monthly_point_cap' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('loyalty_tiers')->delete();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_monthly_cap_is_applied_in_sale_order_whatever_the_sync_order(): void
    {
        $this->invoice('B', '2026-11-20', 8000);
        $this->sync();
        $this->assertSame(80, $this->balance());

        // An earlier bill arrives later: it takes its share first, the later bill is trimmed to the cap.
        $this->invoice('A', '2026-11-05', 6000);
        $this->syncOne('A');
        $this->assertSame(100, $this->balance());
        $this->assertSame(60, $this->pointsFor('A'));
        $this->assertSame(40, $this->pointsFor('B'));

        // Re-syncing changes nothing; a new month has its own cap.
        $this->sync();
        $this->invoice('C', '2026-12-01', 15000);
        $this->sync();
        $this->assertSame(200, $this->balance());
        $this->assertSame(4, DB::table('loyalty_points_ledger')->count());
    }

    public function test_credit_note_in_a_capped_month_only_takes_back_points_that_were_paid(): void
    {
        $this->invoice('A', '2026-11-05', 30000);
        $this->invoice('R', '2026-11-25', 30000, 'return', 'returned');
        $this->sync();

        $this->assertSame(0, $this->balance());
        $this->assertSame(-100, $this->pointsFor('R'));
    }

    public function test_tier_from_previous_90_days_sets_the_cap_and_gates_rewards(): void
    {
        DB::table('loyalty_tiers')->insert([
            ['code' => 'SILVER', 'name' => 'Silver', 'min_spend_3m' => 20000, 'monthly_point_cap' => 150, 'sort_order' => 1, 'is_active' => true],
            ['code' => 'GOLD', 'name' => 'Gold', 'min_spend_3m' => 60000, 'monthly_point_cap' => 1200, 'sort_order' => 2, 'is_active' => true],
        ]);
        $this->invoice('OCT', '2026-10-10', 25000);
        $this->invoice('NOV', '2026-11-10', 30000);
        $this->sync();

        // October: no spend before it, so the rule's 100 cap. November: Silver from October's spend, cap 150.
        $this->assertSame(100, $this->pointsFor('OCT'));
        $this->assertSame(150, $this->pointsFor('NOV'));

        $standing = MemberTier::forMember($this->memberId);
        $this->assertSame('SILVER', $standing['tier']->code);
        $this->assertSame('GOLD', $standing['next']->code);

        $goldOnly = DB::table('loyalty_rewards')->insertGetId([
            'reward_code' => 'FRIDGE', 'title' => 'Fridge', 'points_cost' => 10, 'is_active' => true, 'min_tier_code' => 'GOLD', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $result = app(RewardRedemption::class)->redeem($this->memberId, $goldOnly);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Gold', $result['error']);

        DB::table('loyalty_rewards')->where('id', $goldOnly)->update(['min_tier_code' => 'SILVER']);
        $this->assertTrue(app(RewardRedemption::class)->redeem($this->memberId, $goldOnly)['ok']);
    }

    public function test_points_expire_first_in_first_out_and_only_once(): void
    {
        DB::table('loyalty_rules')->where('id', $this->ruleId)->update(['points_expire_months' => 12]);
        $this->ledger(100, '2025-10-01');
        $this->ledger(50, '2026-06-01');
        $this->ledger(-30, '2026-07-01');

        $this->assertSame(['members' => 1, 'points' => 70], PointExpiry::run(true));
        $this->assertSame(150 - 30, $this->balance());

        PointExpiry::run(false);
        PointExpiry::run(false);
        $this->assertSame(50, $this->balance());
        $this->assertSame(1, DB::table('loyalty_points_ledger')->where('entry_type', 'expire')->count());

        Carbon::setTestNow('2026-05-15 10:00:00');
        $this->assertNull(PointExpiry::expiringSoon($this->memberId));
        Carbon::setTestNow('2027-05-15 10:00:00');
        $this->assertSame(50, PointExpiry::expiringSoon($this->memberId)['points']);
    }

    public function test_customer_360_shows_tier_spend_and_cap(): void
    {
        DB::table('loyalty_tiers')->insert(['code' => 'SILVER', 'name' => 'Silver', 'min_spend_3m' => 20000, 'monthly_point_cap' => 600, 'sort_order' => 1, 'is_active' => true]);
        $customerId = DB::table('erp_customers')->where('erp_customer_code', 'C1')->value('id');
        $masterId = DB::table('crm_customer_masters')->insertGetId([
            'internal_customer_code' => 'CM-1', 'erp_customer_id' => $customerId, 'erp_source_system' => 'BPLUS', 'erp_customer_code' => 'C1',
            'link_status' => 'linked', 'display_name' => 'Shop', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->invoice('A', '2026-11-05', 12000);
        $admin = StaffUser::query()->create([
            'name' => 'IT', 'email' => 'it@example.test', 'password' => Hash::make('admin-test-password'), 'role' => 'admin', 'is_active' => true,
        ]);

        $this->actingAs($admin, 'staff')->getJson("/api/crm/customer-master/{$masterId}")->assertOk()
            ->assertJsonPath('member_link.tier_name', null)
            ->assertJsonPath('member_link.next_tier_name', 'Silver')
            ->assertJsonPath('member_link.next_tier_gap', 8000)
            ->assertJsonPath('member_link.monthly_point_cap', 100);
    }

    private function invoice(string $no, string $soldAt, float $beforeVat, string $category = 'sale', string $status = 'posted'): void
    {
        DB::table('erp_sales_invoices')->insert([
            'source_system' => 'BPLUS', 'branch_code' => '001', 'doc_type' => 'IV', 'invoice_no' => $no, 'erp_customer_code' => 'C1',
            'sold_at' => $soldAt.' 10:00:00', 'doc_category' => $category, 'status' => $status,
            'before_vat_amount' => $beforeVat, 'net_amount' => $beforeVat, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ledger(int $points, string $at): void
    {
        DB::table('loyalty_points_ledger')->insert([
            'member_account_id' => $this->memberId, 'event_key' => 'fixture-'.$points.'-'.$at, 'points_delta' => $points, 'reason' => 'fixture', 'created_at' => $at.' 09:00:00',
        ]);
    }

    private function sync(): void
    {
        InvoicePointsSynchronizer::syncCustomer('BPLUS', 'C1', now());
    }

    private function syncOne(string $no): void
    {
        InvoicePointsSynchronizer::syncByBusinessKey('BPLUS', ['branch_code' => '001', 'doc_type' => 'IV', 'invoice_no' => $no], now());
    }

    private function balance(): int
    {
        return (int) DB::table('loyalty_points_ledger')->where('member_account_id', $this->memberId)->sum('points_delta');
    }

    private function pointsFor(string $no): int
    {
        return (int) DB::table('loyalty_points_ledger')
            ->where('reference_id', hash('sha256', 'BPLUS|001|IV|'.$no))
            ->sum('points_delta');
    }
}
