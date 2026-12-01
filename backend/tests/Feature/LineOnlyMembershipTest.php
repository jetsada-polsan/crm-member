<?php

namespace Tests\Feature;

use App\Models\StaffUser;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LineOnlyMembershipTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_customer_web_login_and_registration_are_closed(): void
    {
        config(['popstar.line_only_members' => true]);
        $this->postJson('/api/member/login')->assertNotFound();
        $this->postJson('/api/member/register')->assertNotFound();
        $this->getJson('/api/member/invoices')->assertNotFound();
    }

    public function test_line_only_shows_verified_balance_and_revokes_points_access_on_unlink(): void
    {
        config([
            'popstar.line_only_members' => true,
            'popstar.line_channel_secret' => 'fixture-secret',
            'popstar.line_channel_access_token' => 'fixture-token',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api.line.me/v2/bot/message/reply' => Http::response()]);
        $admin = StaffUser::query()->create([
            'name' => 'IT', 'email' => 'it@example.test', 'password' => Hash::make('admin-test-password'),
            'role' => 'admin', 'is_active' => true,
        ]);
        $customerId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS', 'erp_customer_code' => 'TEST-001', 'customer_name' => 'Test shop',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('erp_sales_invoices')->insert([
            'source_system' => 'BPLUS', 'branch_code' => '001', 'doc_type' => 'IV',
            'invoice_no' => 'MY-SALE', 'erp_customer_code' => 'TEST-001', 'sold_at' => '2026-11-29 10:00:00',
            'doc_category' => 'sale', 'status' => 'posted', 'dt_properties' => 307,
            'before_vat_amount' => 1200, 'net_amount' => 1200, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('loyalty_rules')->insert([
            'rule_code' => 'STD-100', 'name' => '100 baht = 1 point', 'baht_per_point' => 100, 'points_per_unit' => 1,
            'min_invoice_amount' => 500, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->lineMessage('U_CUSTOMER', '081-234-5678', '01')->assertOk();
        $this->assertDatabaseHas('line_chat_threads', ['line_user_id' => 'U_CUSTOMER', 'requested_member_phone' => '0812345678', 'member_account_id' => null]);
        $this->assertDatabaseCount('member_accounts', 0);
        $threadId = DB::table('line_chat_threads')->where('line_user_id', 'U_CUSTOMER')->value('id');
        $linkUrl = "/api/crm/line-chat/threads/{$threadId}/link-customer";

        $this->actingAs($admin, 'staff');
        $this->getJson('/api/crm/line-chat/threads?filter=member_pending')->assertOk()->assertJsonPath('summary.pending_members', 1);
        $this->postJson($linkUrl, ['erp_customer_id' => $customerId])->assertUnprocessable();
        $member = $this->postJson($linkUrl, ['erp_customer_id' => $customerId, 'ownership_note' => 'Verified against shop owner records'])
            ->assertOk()->json('member_account_id');
        DB::table('loyalty_points_ledger')->insert([
            'member_account_id' => $member, 'event_key' => 'line-points-fixture',
            'points_delta' => 125, 'reason' => 'fixture', 'created_at' => now(),
        ]);
        $this->assertDatabaseHas('member_line_accounts', ['line_user_id' => 'U_CUSTOMER', 'binding_status' => 'verified']);
        $this->getJson('/api/crm/line-chat/threads?filter=member_pending')->assertOk()->assertJsonCount(0, 'threads');

        $this->lineMessage('U_CUSTOMER', 'เช็กแต้ม', '02')->assertOk();
        $this->lineMessage('U_OTHER', 'เช็กแต้ม', '03')->assertOk();
        $this->lineMessage('U_CUSTOMER', 'ยอดซื้อ', '05')->assertOk();
        $this->postJson($linkUrl, ['erp_customer_id' => null])->assertOk();
        $this->lineMessage('U_CUSTOMER', 'เช็กแต้ม', '04')->assertOk();

        $replies = Http::recorded()->map(fn (array $pair) => $pair[0]['messages'][0]['text'] ?? $pair[0]['messages'][0]['altText'])->values();
        $firstReply = Http::recorded()->first()[0]['messages'][0];
        $this->assertSame(['แจ้งเบอร์ร้าน', 'เช็กแต้ม'], array_column(array_column($firstReply['quickReply']['items'], 'action'), 'text'));
        // 125 fixture points + 12 credited from the shop's existing 1,200 baht invoice on verification.
        $this->assertSame('แต้มสะสม POPSTAR คงเหลือ 137 แต้ม', $replies[1]);
        $this->assertStringContainsString('ตรวจสอบเจ้าของร้าน', $replies[2]);
        $this->assertStringContainsString('ตรวจแต้มคงเหลือ', $replies[3]);
        $this->assertStringNotContainsString('MY-SALE', $replies[3]);
        $this->assertStringNotContainsString('1,200', $replies[3]);
        $this->assertStringContainsString('ตรวจสอบเจ้าของร้าน', $replies[4]);
        $this->assertDatabaseHas('member_line_accounts', ['line_user_id' => 'U_CUSTOMER', 'binding_status' => 'revoked']);
    }

    public function test_every_rich_menu_button_gets_its_own_reply(): void
    {
        config([
            'popstar.line_only_members' => true,
            'popstar.line_channel_secret' => 'fixture-secret',
            'popstar.line_channel_access_token' => 'fixture-token',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api.line.me/*' => Http::response()]);
        DB::table('loyalty_rewards')->insert([
            'reward_code' => 'CUP', 'title' => 'แก้วน้ำ POPSTAR', 'points_cost' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->lineMessage('U_MENU', 'ของรางวัล', 'rewards')->assertOk();
        Http::assertSent(function ($request): bool {
            $message = $request['messages'][0] ?? [];
            $bubble = $message['contents']['contents'][0] ?? [];

            return ($message['type'] ?? '') === 'flex'
                && ($message['contents']['type'] ?? '') === 'carousel'
                && ($bubble['body']['contents'][0]['text'] ?? '') === 'แก้วน้ำ POPSTAR'
                && str_contains(json_encode($bubble, JSON_UNESCAPED_UNICODE), '100 แต้ม')
                && ! isset($bubble['hero']);
        });

        $expected = [
            'วิธีใช้' => 'รอทีมงานยืนยันเจ้าของร้าน',
            'สั่งสินค้า' => 'ส่งต่อให้เซลส์',
            'ติดต่อแอดมิน' => 'จะตอบกลับในแชทนี้',
            'แจ้งเบอร์ร้าน' => 'ส่งเบอร์โทรร้านค้า',
            'เช็กแต้ม' => 'ส่งเบอร์โทรร้านค้า',
        ];
        foreach ($expected as $button => $replyPart) {
            $this->lineMessage('U_MENU', $button, md5($button))->assertOk();
            Http::assertSent(fn ($request) => str_contains((string) ($request['messages'][0]['text'] ?? ''), $replyPart));
        }
    }

    public function test_verified_shop_redeems_a_reward_in_line_after_confirming(): void
    {
        config([
            'popstar.line_only_members' => true,
            'popstar.line_channel_secret' => 'fixture-secret',
            'popstar.line_channel_access_token' => 'fixture-token',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api.line.me/*' => Http::response()]);
        $admin = StaffUser::query()->create([
            'name' => 'IT', 'email' => 'it@example.test', 'password' => Hash::make('admin-test-password'),
            'role' => 'admin', 'is_active' => true,
        ]);
        $customerId = DB::table('erp_customers')->insertGetId([
            'source_system' => 'BPLUS', 'erp_customer_code' => 'TEST-001', 'customer_name' => 'Test shop',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $rewardId = DB::table('loyalty_rewards')->insertGetId([
            'reward_code' => 'CUP', 'title' => 'แก้วน้ำ POPSTAR', 'points_cost' => 100, 'stock_qty' => 2,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->lineMessage('U_SHOP', '0812345678', 'phone')->assertOk();
        $threadId = DB::table('line_chat_threads')->where('line_user_id', 'U_SHOP')->value('id');
        $memberId = $this->actingAs($admin, 'staff')
            ->postJson("/api/crm/line-chat/threads/{$threadId}/link-customer", ['erp_customer_id' => $customerId, 'ownership_note' => 'Verified against shop owner records'])
            ->assertOk()->json('member_account_id');
        DB::table('loyalty_points_ledger')->insert([
            'member_account_id' => $memberId, 'event_key' => 'fixture', 'points_delta' => 150, 'reason' => 'fixture', 'created_at' => now(),
        ]);

        $this->lineMessage('U_STRANGER', 'ยืนยันแลก CUP', 'stranger')->assertOk();
        $this->lineMessage('U_SHOP', 'แลก CUP', 'ask')->assertOk();
        $this->assertDatabaseCount('loyalty_redemptions', 0);
        $this->lineMessage('U_SHOP', 'ยืนยันแลก CUP', 'confirm')->assertOk();
        $this->lineMessage('U_SHOP', 'ยืนยันแลก CUP', 'again')->assertOk();
        $this->lineMessage('U_SHOP', 'ประวัติแลก', 'history')->assertOk();

        $this->assertDatabaseCount('loyalty_redemptions', 1);
        $this->assertDatabaseHas('loyalty_redemptions', ['member_account_id' => $memberId, 'reward_id' => $rewardId, 'status' => 'pending', 'points_spent' => 100]);
        $this->assertSame(50, (int) DB::table('loyalty_points_ledger')->where('member_account_id', $memberId)->sum('points_delta'));
        $this->assertSame(1, (int) DB::table('loyalty_rewards')->where('id', $rewardId)->value('stock_qty'));

        $replies = Http::recorded()->map(fn (array $pair) => $pair[0]['messages'][0])->values();
        $voucher = DB::table('loyalty_redemptions')->value('voucher_code');
        $this->assertStringContainsString('ตรวจสอบเจ้าของร้าน', $replies[1]['text']);
        $this->assertSame('ยืนยันแลก แก้วน้ำ POPSTAR', $replies[2]['altText']);
        $this->assertStringContainsString($voucher, $replies[3]['altText']);
        $this->assertStringContainsString('แต้มไม่พอ', $replies[4]['text']);
        $this->assertStringContainsString($voucher, $replies[5]['text']);
    }

    private function lineMessage(string $lineId, string $message, string $eventId): TestResponse
    {
        $body = json_encode(['events' => [[
            'webhookEventId' => 'event-'.$eventId, 'type' => 'message', 'replyToken' => 'reply-'.$eventId,
            'source' => ['type' => 'user', 'userId' => $lineId],
            'message' => ['id' => 'message-'.$eventId, 'type' => 'text', 'text' => $message],
        ]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return $this->call('POST', '/api/line/webhook', [], [], [], [
            'HTTP_X_LINE_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, 'fixture-secret', true)),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }
}
