<?php

namespace App\Modules\LINE;

use App\Modules\CRM\CustomerAccess;
use App\Modules\ERPIntegration\SalesRules;
use App\Modules\Loyalty\InvoicePointsSynchronizer;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * CRM Web Inbox for LINE Official Account (LINE OA) customer conversations.
 * Supports live incoming/outgoing LINE Messaging API chat, direct Bplus AR Debtor
 * binding, Customer 360 quick summary, and local simulation testing before tokens are set.
 */
final class LineChatController
{
    private function visibleThreads(object $user): Builder
    {
        $query = DB::table('line_chat_threads as t');
        if (CustomerAccess::isManager($user)) {
            return $query;
        }

        $customers = CustomerAccess::applyCustomerScope(DB::table('erp_customers as scoped')->select('scoped.id'), 'scoped', $user);

        return $query->where(function (Builder $visible) use ($customers, $user): void {
            $visible->whereIn('t.erp_customer_id', $customers)
                ->orWhere(fn (Builder $unlinked) => $unlinked->whereNull('t.erp_customer_id')->where('t.assigned_staff_id', $user->id));
        });
    }

    public function threads(Request $request): JsonResponse
    {
        $user = Auth::guard('staff')->user();
        abort_unless($user, 401);

        $search = trim((string) $request->query('q', ''));
        $filter = trim((string) $request->query('filter', 'all')); // all | open | resolved | unlinked | unread
        $likeOp = SalesRules::likeOperator();

        $q = $this->visibleThreads($user)
            ->leftJoin('erp_customers as c', 'c.id', '=', 't.erp_customer_id')
            ->leftJoin('member_accounts as m', 'm.id', '=', 't.member_account_id')
            ->leftJoin('staff_users as st', 'st.id', '=', 't.assigned_staff_id');

        if ($filter === 'open') {
            $q->where('t.status', 'open');
        } elseif ($filter === 'resolved') {
            $q->where('t.status', 'resolved');
        } elseif ($filter === 'unlinked') {
            $q->whereNull('t.erp_customer_id');
        } elseif ($filter === 'member_pending') {
            $q->whereNotNull('t.requested_member_phone')->whereNull('t.member_account_id');
        } elseif ($filter === 'unread') {
            $q->where('t.unread_count', '>', 0);
        }

        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $q->where(function ($w) use ($likeOp, $like): void {
                $w->where('t.display_name', $likeOp, $like)
                    ->orWhere('t.requested_member_phone', $likeOp, $like)
                    ->orWhere('t.line_user_id', $likeOp, $like)
                    ->orWhere('t.last_message_preview', $likeOp, $like)
                    ->orWhere('c.erp_customer_code', $likeOp, $like)
                    ->orWhere('c.customer_name', $likeOp, $like)
                    ->orWhere('c.phone', $likeOp, $like)
                    ->orWhere('m.name', $likeOp, $like);
            });
        }

        $threads = $q->select(
            't.id',
            't.line_user_id',
            't.display_name',
            't.picture_url',
            't.erp_customer_id',
            't.member_account_id',
            't.requested_member_phone',
            't.member_link_requested_at',
            't.assigned_staff_id',
            't.status',
            't.unread_count',
            't.last_message_preview',
            't.last_message_at',
            't.notes',
            't.updated_at',
            'c.erp_customer_code',
            'c.customer_name as erp_customer_name',
            'c.phone as erp_phone',
            'c.province as erp_province',
            'c.salesperson_name as erp_salesperson_name',
            'm.name as member_name',
            'm.phone as member_phone',
            'st.name as assigned_staff_name',
            DB::raw('(SELECT COALESCE(SUM(lpl.points_delta), 0) FROM loyalty_points_ledger lpl WHERE lpl.member_account_id = t.member_account_id) as points_balance')
        )
            ->orderByDesc('t.last_message_at')
            ->orderByDesc('t.id')
            ->limit(150)
            ->get();

        $summary = $this->visibleThreads($user)->selectRaw("
            COUNT(*) as total_threads,
            COALESCE(SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END), 0) as open_threads,
            COALESCE(SUM(unread_count), 0) as total_unread,
            COALESCE(SUM(CASE WHEN erp_customer_id IS NULL THEN 1 ELSE 0 END), 0) as unlinked_threads,
            COALESCE(SUM(CASE WHEN requested_member_phone IS NOT NULL AND member_account_id IS NULL THEN 1 ELSE 0 END), 0) as pending_members
        ")->first();

        $lineSecret = LineConfig::channelSecret();
        $lineToken = LineConfig::channelAccessToken();
        $lineRaw = LineConfig::allRaw();

        return response()->json([
            'line_status' => [
                'configured' => $lineSecret !== '' && $lineToken !== '',
                'access_token_configured' => $lineToken !== '',
                'secret_configured' => $lineSecret !== '',
                'secret_masked' => LineConfig::maskSecret($lineSecret),
                'access_token_masked' => LineConfig::maskSecret($lineToken),
                'line_channel_id' => $lineRaw['line_channel_id'] ?? '',
                'bot_basic_id' => $lineRaw['line_bot_basic_id'] ?? '',
                'line_liff_id' => $lineRaw['line_liff_id'] ?? '',
                'line_welcome_message' => LineConfig::welcomeMessage(),
                'webhook_path' => '/api/line/webhook',
            ],
            'summary' => [
                'total_threads' => (int) ($summary->total_threads ?? 0),
                'open_threads' => (int) ($summary->open_threads ?? 0),
                'total_unread' => (int) ($summary->total_unread ?? 0),
                'unlinked_threads' => (int) ($summary->unlinked_threads ?? 0),
                'pending_members' => (int) ($summary->pending_members ?? 0),
            ],
            'threads' => $threads,
        ]);
    }

    public function messages(int $threadId): JsonResponse
    {
        $user = Auth::guard('staff')->user();
        abort_unless($user, 401);

        $thread = $this->visibleThreads($user)
            ->leftJoin('erp_customers as c', 'c.id', '=', 't.erp_customer_id')
            ->leftJoin('crm_customer_masters as cm', 'cm.erp_customer_id', '=', 'c.id')
            ->leftJoin('member_accounts as m', 'm.id', '=', 't.member_account_id')
            ->leftJoin('staff_users as st', 'st.id', '=', 't.assigned_staff_id')
            ->where('t.id', $threadId)
            ->select(
                't.*',
                'c.source_system as erp_source_system',
                'c.erp_customer_code',
                'c.customer_name as erp_customer_name',
                'c.phone as erp_phone',
                'c.province as erp_province',
                'c.address as erp_address',
                'c.credit_limit as erp_credit_limit',
                'c.salesperson_code as erp_salesperson_code',
                'c.salesperson_name as erp_salesperson_name',
                'cm.id as customer_master_id',
                'cm.internal_customer_code',
                'm.name as member_name',
                'm.phone as member_phone',
                'm.email as member_email',
                'st.name as assigned_staff_name'
            )
            ->first();

        abort_unless($thread, 404, 'Chat thread not found');

        if ((int) $thread->unread_count > 0 && ! CustomerAccess::isReadOnlyExecutive($user)) {
            DB::table('line_chat_threads')->where('id', $threadId)->update([
                'unread_count' => 0,
                'updated_at' => now(),
            ]);
            $thread->unread_count = 0;
        }

        $messages = DB::table('line_chat_messages as msg')
            ->leftJoin('staff_users as s', 's.id', '=', 'msg.sender_staff_id')
            ->where('msg.thread_id', $threadId)
            ->select(
                'msg.id',
                'msg.thread_id',
                'msg.line_message_id',
                'msg.direction',
                'msg.sender_staff_id',
                's.name as sender_staff_name',
                'msg.message_type',
                'msg.body',
                'msg.delivery_status',
                'msg.delivery_error',
                'msg.created_at'
            )
            ->orderBy('msg.id')
            ->limit(250)
            ->get();

        $phoneMatchCandidates = [];
        if (in_array($user->role, ['admin', 'manager'], true) && $thread->requested_member_phone) {
            $requestedPhone = $this->normalizeThaiPhone((string) $thread->requested_member_phone);
            if ($requestedPhone !== null) {
                $phoneMatchCandidates = DB::table('erp_customers')
                    ->where('phone', 'like', '%'.substr($requestedPhone, -4))
                    ->select('id', 'source_system', 'erp_customer_code', 'customer_name', 'phone')
                    ->orderBy('source_system')
                    ->orderBy('erp_customer_code')
                    ->limit(100)
                    ->get()
                    ->filter(fn (object $customer): bool => $this->normalizeThaiPhone((string) $customer->phone) === $requestedPhone)
                    ->map(fn (object $customer): array => [
                        'id' => (int) $customer->id,
                        'source_system' => $customer->source_system,
                        'erp_customer_code' => $customer->erp_customer_code,
                        'customer_name' => $customer->customer_name,
                        'phone' => $customer->phone,
                    ])
                    ->values()
                    ->all();
            }
        }

        $customerSnapshot = null;
        if ($thread->erp_customer_id && $thread->erp_customer_code) {
            $source = $thread->erp_source_system ?: 'BPLUS';
            $code = (string) $thread->erp_customer_code;
            $invAgg = SalesRules::customerActualInvoiceSubquery([$code])
                ->where('inv.source_system', $source)
                ->first();
            $recentInvoices = SalesRules::applyActualSalesScope(
                DB::table('erp_sales_invoices')
                    ->where('source_system', $source)
                    ->where('erp_customer_code', $code)
            )
                ->select('doc_type', 'invoice_no', 'sold_at', 'doc_category', DB::raw('COALESCE(before_vat_amount, net_amount) as before_vat_amount'))
                ->orderByDesc('sold_at')
                ->limit(5)
                ->get();

            $pointsBalance = $thread->member_account_id
                ? (int) DB::table('loyalty_points_ledger')->where('member_account_id', $thread->member_account_id)->sum('points_delta')
                : 0;

            $customerSnapshot = [
                'erp_customer_id' => (int) $thread->erp_customer_id,
                'customer_master_id' => $thread->customer_master_id ? (int) $thread->customer_master_id : null,
                'internal_customer_code' => $thread->internal_customer_code,
                'erp_customer_code' => $code,
                'customer_name' => $thread->erp_customer_name,
                'phone' => $thread->erp_phone,
                'province' => $thread->erp_province,
                'address' => $thread->erp_address,
                'credit_limit' => $thread->erp_credit_limit,
                'salesperson_name' => $thread->erp_salesperson_name,
                'sale_invoice_count' => (int) ($invAgg->sale_invoice_count ?? 0),
                'net_sales_before_vat' => (float) ($invAgg->actual_before_vat ?? 0),
                'last_purchase_at' => $invAgg->last_purchase_at ?? null,
                'points_balance' => $pointsBalance,
                'recent_invoices' => $recentInvoices,
            ];
        }

        return response()->json([
            'thread' => $thread,
            'messages' => $messages,
            'phone_match_candidates' => $phoneMatchCandidates,
            'customer_snapshot' => $customerSnapshot,
        ]);
    }

    private function normalizeThaiPhone(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($digits) === 11 && str_starts_with($digits, '66')) {
            $digits = '0'.substr($digits, 2);
        }

        return strlen($digits) === 10 && str_starts_with($digits, '0') ? $digits : null;
    }

    public function reply(Request $request, int $threadId): JsonResponse
    {
        $user = Auth::guard('staff')->user();
        abort_unless($user, 401);
        abort_if(CustomerAccess::isReadOnlyExecutive($user), 403, 'Executive role is read-only');

        $d = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);
        $body = trim($d['body']);
        abort_if($body === '', 422, 'กรุณาพิมพ์ข้อความก่อนส่ง');

        $thread = $this->visibleThreads($user)->where('t.id', $threadId)->first();
        abort_unless($thread, 404, 'Chat thread not found');

        $accessToken = LineConfig::channelAccessToken();
        $isSimulatedUser = str_starts_with((string) $thread->line_user_id, 'DEMO_');
        $deliveryStatus = 'simulated';
        $deliveryError = null;

        if ($accessToken !== '' && ! $isSimulatedUser) {
            try {
                $res = Http::withToken($accessToken)
                    ->acceptJson()
                    ->timeout(8)
                    ->post('https://api.line.me/v2/bot/message/push', [
                        'to' => $thread->line_user_id,
                        'messages' => [[
                            'type' => 'text',
                            'text' => $body,
                        ]],
                    ]);
                if ($res->successful()) {
                    $deliveryStatus = 'sent';
                } else {
                    $deliveryStatus = 'failed';
                    $deliveryError = 'LINE HTTP '.$res->status().': '.mb_substr((string) $res->body(), 0, 260);
                }
            } catch (Throwable $e) {
                $deliveryStatus = 'failed';
                $deliveryError = mb_substr($e->getMessage(), 0, 260);
            }
        }

        $now = now();
        $msgId = DB::table('line_chat_messages')->insertGetId([
            'thread_id' => $threadId,
            'direction' => 'outgoing',
            'sender_staff_id' => $user->id,
            'message_type' => 'text',
            'body' => $body,
            'delivery_status' => $deliveryStatus,
            'delivery_error' => $deliveryError,
            'created_at' => $now,
        ]);

        DB::table('line_chat_threads')->where('id', $threadId)->update([
            'assigned_staff_id' => $thread->assigned_staff_id ?: $user->id,
            'unread_count' => 0,
            'last_message_preview' => mb_substr('เรา: '.$body, 0, 280),
            'last_message_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'ok' => $deliveryStatus !== 'failed',
            'id' => $msgId,
            'delivery_status' => $deliveryStatus,
            'delivery_error' => $deliveryError,
        ], 201);
    }

    public function linkCustomer(Request $request, int $threadId): JsonResponse
    {
        $user = $request->user('staff');
        abort_unless(in_array($user?->role, ['admin', 'manager'], true), 403);
        $data = $request->validate([
            'erp_customer_id' => ['present', 'nullable', 'integer', 'exists:erp_customers,id'],
            'ownership_note' => ['nullable', 'string', 'min:8', 'max:500'],
        ]);

        return DB::transaction(function () use ($data, $threadId, $user): JsonResponse {
            $thread = DB::table('line_chat_threads')->where('id', $threadId)->lockForUpdate()->first();
            abort_unless($thread, 404, 'Chat thread not found');
            $customerId = isset($data['erp_customer_id']) ? (int) $data['erp_customer_id'] : null;
            $memberId = null;
            $now = now();

            if ($customerId !== null) {
                abort_if($thread->member_account_id && (int) $thread->erp_customer_id !== $customerId, 409, 'ถอนการผูกร้านเดิมก่อน');
                $customer = DB::table('erp_customers')->where('id', $customerId)->lockForUpdate()->first();
                abort_unless($customer, 404);
                if ($thread->requested_member_phone) {
                    abort_unless(trim($data['ownership_note'] ?? '') !== '', 422, 'ระบุหลักฐานที่ใช้ยืนยันเจ้าของร้าน');
                    abort_if(str_starts_with($thread->line_user_id, 'DEMO_'), 422, 'แชทจำลองยืนยันสิทธิ์สมาชิกไม่ได้');
                    $memberId = $this->verifyMember($thread, $customer, trim($data['ownership_note']), $user->id);
                }
            } else {
                DB::table('member_line_accounts')->where('line_user_id', $thread->line_user_id)->update([
                    'binding_status' => 'revoked', 'revoked_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('member_accounts')->where('line_user_id', $thread->line_user_id)->update([
                    'line_user_id' => null, 'updated_at' => $now,
                ]);
            }

            DB::table('line_chat_threads')->where('id', $threadId)->update([
                'erp_customer_id' => $customerId,
                'member_account_id' => $memberId,
                'requested_member_phone' => $customerId === null ? null : $thread->requested_member_phone,
                'member_link_requested_at' => $customerId === null ? null : $thread->member_link_requested_at,
                'updated_at' => $now,
            ]);
            DB::table('line_chat_messages')->insert([
                'thread_id' => $threadId,
                'direction' => 'system',
                'sender_staff_id' => $user->id,
                'message_type' => 'text',
                'body' => $customerId === null ? 'ถอนการผูกลูกหนี้และสิทธิ์สมาชิก LINE' : ($memberId ? 'ยืนยันสิทธิ์สมาชิก LINE และผูกลูกหนี้แล้ว' : 'ผูกแชทกับลูกหนี้แล้ว'),
                'delivery_status' => 'received',
                'created_at' => $now,
            ]);
            DB::table('crm_audit_logs')->insert([
                'entity_type' => 'line_chat_thread',
                'entity_id' => $threadId,
                'actor_staff_id' => $user->id,
                'action' => $customerId === null ? 'unlinked_erp_customer' : 'linked_erp_customer',
                'changes' => json_encode([
                    'previous_erp_customer_id' => $thread->erp_customer_id,
                    'previous_member_account_id' => $thread->member_account_id,
                    'erp_customer_id' => $customerId,
                    'member_account_id' => $memberId,
                    'ownership_note' => $data['ownership_note'] ?? null,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
            ]);

            return response()->json(['ok' => true, 'erp_customer_id' => $customerId, 'member_account_id' => $memberId]);
        });
    }

    private function verifyMember(object $thread, object $customer, string $note, int $actorId): int
    {
        $now = now();
        $phone = $thread->requested_member_phone;
        $link = DB::table('member_erp_links')->where('erp_customer_id', $customer->id)->first();
        $members = DB::table('member_accounts');
        $byPhone = (clone $members)->where('phone', $phone)->limit(2)->get();
        abort_if($byPhone->count() > 1, 409, 'พบเบอร์ในหลายบัญชี โปรดตรวจสอบทะเบียนสมาชิก');
        $member = $link ? (clone $members)->where('id', $link->member_account_id)->lockForUpdate()->first() : $byPhone->first();
        abort_if($member && ($member->status !== 'active' || ($member->phone && $member->phone !== $phone)), 409, 'เบอร์หรือสถานะไม่ตรงกับบัญชีเดิม โปรดตรวจทะเบียนสมาชิก');
        abort_if($member && $byPhone->isNotEmpty() && (int) $byPhone->first()->id !== (int) $member->id, 409, 'เบอร์นี้อยู่กับสมาชิกอีกบัญชี');

        $memberId = $member?->id ?? $members->insertGetId([
            'name' => mb_substr($customer->customer_name, 0, 120),
            'phone' => $phone,
            'password' => Hash::make(Str::random(64)),
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $currentLine = DB::table('member_line_accounts')->where('line_user_id', $thread->line_user_id)->first();
        abort_if($currentLine && $currentLine->binding_status === 'verified' && $currentLine->revoked_at === null && (int) $currentLine->member_account_id !== (int) $memberId, 409, 'LINE นี้ผูกกับสมาชิกอื่นอยู่');
        abort_if(DB::table('member_line_accounts')->where('member_account_id', $memberId)->where('line_user_id', '!=', $thread->line_user_id)->where('binding_status', 'verified')->whereNull('revoked_at')->exists(), 409, 'สมาชิกนี้มี LINE ที่ยืนยันแล้ว ให้ถอนการผูกเดิมก่อน');
        abort_if(DB::table('member_erp_links')->where('member_account_id', $memberId)->whereNotNull('erp_customer_id')->where('erp_customer_id', '!=', $customer->id)->exists(), 409, 'สมาชิกนี้ผูกกับลูกหนี้รายอื่นอยู่');

        $masterId = DB::table('crm_customer_masters')->where('erp_customer_id', $customer->id)->value('id');
        $attributes = [
            'member_account_id' => $memberId,
            'erp_customer_id' => $customer->id,
            'verification_status' => 'verified',
            'verified_at' => $now,
            'verified_by' => $actorId,
            'verification_note' => $note,
            'updated_at' => $now,
        ];
        $pendingLink = $link ?? ($masterId ? DB::table('member_erp_links')->where('crm_customer_master_id', $masterId)->first() : null);
        abort_if($pendingLink && (int) $pendingLink->member_account_id !== (int) $memberId, 409, 'ร้านนี้มีบัญชีสมาชิกเดิม โปรดตรวจสอบทะเบียนสมาชิก');
        if ($pendingLink) {
            DB::table('member_erp_links')->where('id', $pendingLink->id)->update($attributes);
        } else {
            DB::table('member_erp_links')->insert($attributes + ['crm_customer_master_id' => $masterId, 'created_at' => $now]);
        }

        DB::table('member_line_accounts')->updateOrInsert(['line_user_id' => $thread->line_user_id], [
            'member_account_id' => $memberId,
            'line_display_name' => mb_substr((string) $thread->display_name, 0, 120),
            'binding_status' => 'verified',
            'verified_at' => $now,
            'revoked_at' => null,
            'updated_at' => $now,
            'created_at' => $currentLine->created_at ?? $now,
        ]);

        // Credit the shop's existing invoices, as the other verification paths do.
        InvoicePointsSynchronizer::syncCustomer((string) $customer->source_system, (string) $customer->erp_customer_code, $now);

        return (int) $memberId;
    }

    public function updateThread(Request $request, int $threadId): JsonResponse
    {
        $user = Auth::guard('staff')->user();
        abort_unless($user, 401);
        abort_if(CustomerAccess::isReadOnlyExecutive($user), 403, 'Executive role is read-only');

        $d = $request->validate([
            'status' => ['sometimes', 'in:open,resolved'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'assigned_staff_id' => ['sometimes', 'nullable', 'integer', 'exists:staff_users,id'],
        ]);

        $thread = $this->visibleThreads($user)->where('t.id', $threadId)->first();
        abort_unless($thread, 404, 'Chat thread not found');
        abort_if(array_key_exists('assigned_staff_id', $d) && ! CustomerAccess::isManager($user), 403);

        $updates = ['updated_at' => now()];
        if (array_key_exists('status', $d)) {
            $updates['status'] = $d['status'];
        }
        if (array_key_exists('notes', $d)) {
            $updates['notes'] = $d['notes'];
        }
        if (array_key_exists('assigned_staff_id', $d)) {
            $updates['assigned_staff_id'] = $d['assigned_staff_id'];
        }

        DB::table('line_chat_threads')->where('id', $threadId)->update($updates);

        return response()->json(['ok' => true]);
    }

    public function simulateIncoming(Request $request): JsonResponse
    {
        $user = Auth::guard('staff')->user();
        abort_unless($user && in_array($user->role, ['admin', 'manager'], true), 403, 'Admin or manager role required');

        $d = $request->validate([
            'display_name' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:1500'],
            'line_user_id' => ['nullable', 'string', 'max:120'],
            'erp_customer_id' => ['nullable', 'integer', 'exists:erp_customers,id'],
        ]);

        $now = now();
        $lineUserId = isset($d['line_user_id']) && trim((string) $d['line_user_id']) !== ''
            ? trim((string) $d['line_user_id'])
            : ('DEMO_'.substr(md5(strtolower(trim($d['display_name']))), 0, 12));

        $erpId = ! empty($d['erp_customer_id']) ? (int) $d['erp_customer_id'] : null;
        $thread = DB::table('line_chat_threads')->where('line_user_id', $lineUserId)->first();
        if (! $thread) {
            $threadId = DB::table('line_chat_threads')->insertGetId([
                'line_user_id' => $lineUserId,
                'display_name' => trim($d['display_name']),
                'erp_customer_id' => $erpId,
                'status' => 'open',
                'unread_count' => 1,
                'last_message_preview' => mb_substr(trim($d['body']), 0, 280),
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $threadId = (int) $thread->id;
            DB::table('line_chat_threads')->where('id', $threadId)->update([
                'display_name' => trim($d['display_name']),
                'erp_customer_id' => $erpId ?? $thread->erp_customer_id,
                'status' => 'open',
                'unread_count' => (int) $thread->unread_count + 1,
                'last_message_preview' => mb_substr(trim($d['body']), 0, 280),
                'last_message_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $msgId = DB::table('line_chat_messages')->insertGetId([
            'thread_id' => $threadId,
            'direction' => 'incoming',
            'message_type' => 'text',
            'body' => trim($d['body']),
            'delivery_status' => 'received',
            'created_at' => $now,
        ]);

        return response()->json([
            'ok' => true,
            'thread_id' => $threadId,
            'message_id' => $msgId,
        ], 201);
    }
}
