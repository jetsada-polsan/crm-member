<?php

namespace App\Modules\LINE;

use App\Modules\Loyalty\MemberTier;
use App\Modules\Loyalty\PointExpiry;
use App\Modules\Loyalty\RewardRedemption;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class LineWebhookController
{
    private function linkInstructions(): string
    {
        if (config('popstar.line_only_members')) {
            return 'ส่งเบอร์โทรร้านค้าในแชทนี้ ทีมงานจะตรวจสอบเจ้าของร้านก่อนเปิดให้เช็กแต้มครับ';
        }

        $url = trim((string) config('popstar.member_portal_url', 'https://crm.popstarmember.com/m/'));
        if ($url === '') {
            $url = 'https://crm.popstarmember.com/m/';
        }

        return 'ผูกบัญชี LINE ได้ที่ '.$url.' เข้าสู่ระบบแล้วกด "สร้างรหัสเชื่อม LINE" จากนั้นพิมพ์ LINK-รหัส ในแชทนี้';
    }

    public function __invoke(Request $request): JsonResponse
    {
        $secret = LineConfig::channelSecret();
        $signature = (string) $request->header('x-line-signature', '');
        $body = $request->getContent();

        if ($secret === '' || $signature === '' || ! hash_equals(
            base64_encode(hash_hmac('sha256', $body, $secret, true)),
            $signature
        )) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'Invalid JSON'], 400);
        }

        $accessToken = LineConfig::channelAccessToken();
        $boundCount = 0;
        $lineOnly = config('popstar.line_only_members');

        foreach (($payload['events'] ?? []) as $event) {
            if (! is_array($event)) {
                continue;
            }

            $eventId = isset($event['webhookEventId']) ? trim((string) $event['webhookEventId']) : null;
            $lineUserId = isset($event['source']['userId']) ? trim((string) $event['source']['userId']) : null;
            $eventType = (string) ($event['type'] ?? 'unknown');
            if ($lineOnly && ($event['source']['type'] ?? '') !== 'user') {
                continue;
            }

            if ($eventId !== null && $eventId !== '' && DB::table('line_webhook_events')->where('webhook_event_id', $eventId)->exists()) {
                continue; // Idempotent webhook replay protection
            }

            $replyMessage = null;
            $isPointOrBindAction = false;
            $requestedPhone = null;

            if ($lineOnly && $eventType === 'follow' && $lineUserId) {
                $replyMessage = ['type' => 'text', 'text' => $this->linkInstructions()];
            } elseif ($eventType === 'message' && ($event['message']['type'] ?? '') === 'text' && $lineUserId) {
                $text = trim((string) ($event['message']['text'] ?? ''));
                if ($lineOnly && preg_match('/^LINK[:\-\s]+/i', $text)) {
                    $isPointOrBindAction = true;
                    $replyMessage = ['type' => 'text', 'text' => $this->linkInstructions()];
                } elseif (! $lineOnly && preg_match('/^LINK[:\-\s]+([A-Za-z0-9\-]+)$/i', $text, $m)) {
                    $isPointOrBindAction = true;
                    $rawCode = strtoupper(trim($m[1]));
                    $bound = $this->consumeLinkCode($rawCode, $lineUserId);
                    if ($bound) {
                        $boundCount++;
                        $replyMessage = ['type' => 'text', 'text' => 'ผูกบัญชี LINE กับ Popstar Member สำเร็จแล้ว'];
                    } else {
                        $replyMessage = ['type' => 'text', 'text' => 'รหัสเชื่อมบัญชีไม่ถูกต้องหรือหมดอายุ กรุณาสร้างรหัสใหม่จากหน้าสมาชิก'];
                    }
                } elseif ($this->isCheckPointsCommand($text)) {
                    $isPointOrBindAction = true;
                    $member = $this->findMemberByLineUserId($lineUserId);
                    if ($member !== null) {
                        $replyMessage = $lineOnly ? $this->pointsOnlyMessage($member) : $this->buildPointsFlexMessage($member);
                    } else {
                        $replyMessage = [
                            'type' => 'text',
                            'text' => $this->linkInstructions(),
                        ];
                    }
                } else {
                    $phoneDigits = $this->extractTenDigitPhone($text);
                    if ($phoneDigits !== null && $this->findMemberByLineUserId($lineUserId) === null) {
                        $isPointOrBindAction = true;
                        $requestedPhone = $lineOnly ? $phoneDigits : null;
                        $replyMessage = ['type' => 'text', 'text' => $lineOnly
                            ? 'ได้รับเบอร์ร้านแล้วครับ ทีมงานจะตรวจสอบและยืนยันสิทธิ์ก่อนเปิดให้เช็กแต้ม'
                            : $this->linkInstructions()];
                    } elseif (($redeemReply = $this->redeemCommandReply($text, $lineUserId)) !== null) {
                        $isPointOrBindAction = true;
                        $replyMessage = $redeemReply;
                    } elseif ($this->isRewardsCommand($text) && ($rewardsCard = $this->rewardsFlexMessage()) !== null) {
                        $replyMessage = $rewardsCard;
                    } else {
                        $replyMessage = [
                            'type' => 'text',
                            'text' => $this->customerReply($text, $lineUserId),
                        ];
                    }
                }
            }

            DB::table('line_webhook_events')->insert([
                'webhook_event_id' => $eventId ?: null,
                'event_type' => $eventType,
                'line_user_id' => $lineUserId ?: null,
                'signature_valid' => true,
                'payload' => json_encode($event, JSON_UNESCAPED_UNICODE),
                'processed_at' => now(),
                'created_at' => now(),
            ]);

            $isFirstThreadMessage = false;
            if ($lineUserId && $eventType === 'message') {
                $isFirstThreadMessage = $this->recordIncomingChat(
                    $lineUserId,
                    $event,
                    $isPointOrBindAction ? '' : $accessToken
                );
                if ($requestedPhone !== null) {
                    DB::table('line_chat_threads')->where('line_user_id', $lineUserId)->update([
                        'requested_member_phone' => $requestedPhone,
                        'member_link_requested_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            if ($eventType !== 'message' && ! ($lineOnly && $eventType === 'follow' && $replyMessage)) {
                continue;
            }

            if ($eventType === 'message' && ($event['message']['type'] ?? '') !== 'text' && $lineUserId) {
                $replyMessage = [
                    'type' => 'text',
                    'text' => 'ได้รับข้อความแล้วครับ ทีมงาน POPSTAR จะตอบกลับในแชทนี้',
                ];
            }

            if ($replyMessage === null && $isFirstThreadMessage) {
                $replyMessage = [
                    'type' => 'text',
                    'text' => LineConfig::welcomeMessage(),
                ];
            }

            if ($replyMessage === null) {
                $replyMessage = [
                    'type' => 'text',
                    'text' => $lineOnly
                        ? 'พิมพ์ “เช็กแต้ม” เพื่อดูแต้มคงเหลือ หรือพิมพ์ “ติดต่อเรา” เพื่อฝากข้อความถึงทีมงาน'
                        : 'พิมพ์ “เช็คแต้ม” เพื่อดูคะแนนและของรางวัล หรือพิมพ์ “ติดต่อเรา” เพื่อฝากข้อความถึงทีมงาน',
                ];
            }

            $replyToken = $event['replyToken'] ?? null;
            if ($replyToken && $replyMessage !== null && $accessToken !== '') {
                if ($lineOnly) {
                    $replyMessage['quickReply'] = [
                        'items' => array_map(
                            fn (string $label): array => [
                                'type' => 'action',
                                'action' => ['type' => 'message', 'label' => $label, 'text' => $label],
                            ],
                            ['แจ้งเบอร์ร้าน', 'เช็กแต้ม'],
                        ),
                    ];
                }
                $deliveryStatus = 'failed';
                $deliveryError = null;

                try {
                    $response = Http::withToken($accessToken)->acceptJson()->timeout(8)
                        ->post('https://api.line.me/v2/bot/message/reply', [
                            'replyToken' => $replyToken,
                            'messages' => [$replyMessage],
                        ]);
                    $deliveryStatus = $response->successful() ? 'sent' : 'failed';
                    if (! $response->successful()) {
                        $deliveryError = 'LINE reply failed with HTTP '.$response->status();
                    }
                } catch (Throwable $e) {
                    $deliveryError = 'LINE reply request failed: '.mb_substr($e->getMessage(), 0, 160);
                }

                if ($lineUserId && Schema::hasTable('line_chat_threads')) {
                    $thread = DB::table('line_chat_threads')->where('line_user_id', $lineUserId)->first();
                    if ($thread) {
                        $outgoingBody = ($replyMessage['type'] ?? 'text') === 'flex'
                            ? (string) ($replyMessage['altText'] ?? '[การ์ดคะแนนสะสม]')
                            : (string) ($replyMessage['text'] ?? '');

                        DB::table('line_chat_messages')->insert([
                            'thread_id' => $thread->id,
                            'direction' => 'outgoing',
                            'message_type' => (string) ($replyMessage['type'] ?? 'text'),
                            'body' => $outgoingBody,
                            'delivery_status' => $deliveryStatus,
                            'delivery_error' => $deliveryError,
                            'created_at' => now(),
                        ]);
                    }
                }
            }
        }

        return response()->json(['ok' => true, 'bound' => $boundCount]);
    }

    private function isCheckPointsCommand(string $text): bool
    {
        $normalized = mb_strtolower(preg_replace('/[\s\p{P}\p{S}]+/u', '', trim($text)) ?? trim($text));

        return in_array($normalized, ['เช็คแต้ม', 'เช็กแต้ม', 'แต้ม', 'คะแนน', 'เช็คคะแนน', 'เช็กคะแนน', 'คะแนนสะสม'], true);
    }

    /**
     * Points balance as a card: shop name, balance and progress towards the next reward.
     *
     * @return array<string, mixed>
     */
    private function pointsOnlyMessage(object $member): array
    {
        $ledger = DB::table('loyalty_points_ledger')->where('member_account_id', $member->id)
            ->selectRaw('COUNT(*) as entries, COALESCE(SUM(points_delta), 0) as balance')
            ->first();
        $balance = (int) ($ledger->entries > 0 ? $ledger->balance : ($member->erp_point_balance ?? 0));

        $now = now();
        $nextReward = DB::table('loyalty_rewards')
            ->where('is_active', true)
            ->where('points_cost', '>', $balance)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $now))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $now))
            ->orderBy('points_cost')
            ->first(['title', 'points_cost']);

        $body = [
            ['type' => 'text', 'text' => 'แต้มคงเหลือ', 'size' => 'sm', 'color' => '#64748B'],
            ['type' => 'box', 'layout' => 'baseline', 'spacing' => 'sm', 'contents' => [
                ['type' => 'text', 'text' => number_format($balance), 'size' => '3xl', 'weight' => 'bold', 'color' => '#0284C7', 'flex' => 0],
                ['type' => 'text', 'text' => 'แต้ม', 'size' => 'md', 'color' => '#0284C7', 'flex' => 0],
            ]],
        ];

        $standing = MemberTier::activeTiers()->isEmpty() ? null : MemberTier::forMember((int) $member->id);
        if ($standing !== null) {
            $body[] = ['type' => 'text', 'text' => 'ระดับ '.($standing['tier']->name ?? 'สมาชิกทั่วไป'), 'size' => 'sm', 'weight' => 'bold', 'color' => '#0F172A', 'margin' => 'md'];
            if ($standing['next'] !== null) {
                $gap = max(0, (float) $standing['next']->min_spend_3m - $standing['spend']);
                $body[] = ['type' => 'text', 'text' => 'ซื้ออีก '.number_format($gap).' บาท ใน 90 วัน ขึ้นระดับ '.$standing['next']->name, 'size' => 'xs', 'color' => '#64748B', 'wrap' => true];
            }
        }
        $expiring = PointExpiry::expiringSoon((int) $member->id);
        if ($expiring !== null) {
            $body[] = ['type' => 'text', 'text' => number_format($expiring['points']).' แต้มจะหมดอายุภายใน '.$expiring['by']->format('d/m/').($expiring['by']->year + 543), 'size' => 'xs', 'color' => '#E11D48', 'wrap' => true, 'margin' => 'sm'];
        }

        if ($nextReward !== null) {
            $cost = max(1, (int) $nextReward->points_cost);
            $percent = max(3, min(100, (int) floor(max(0, $balance) * 100 / $cost)));
            $body[] = ['type' => 'separator', 'margin' => 'lg'];
            $body[] = ['type' => 'text', 'text' => 'อีก '.number_format($cost - max(0, $balance)).' แต้ม แลก '.$nextReward->title, 'size' => 'xs', 'color' => '#475569', 'wrap' => true, 'margin' => 'lg'];
            $body[] = ['type' => 'box', 'layout' => 'vertical', 'margin' => 'sm', 'height' => '8px', 'cornerRadius' => '4px', 'backgroundColor' => '#E2E8F0', 'contents' => [
                ['type' => 'box', 'layout' => 'vertical', 'width' => $percent.'%', 'height' => '8px', 'cornerRadius' => '4px', 'backgroundColor' => '#0EA5E9', 'contents' => []],
            ]];
        }

        return [
            'type' => 'flex',
            'altText' => 'แต้มสะสม POPSTAR คงเหลือ '.number_format($balance).' แต้ม',
            'contents' => [
                'type' => 'bubble',
                'header' => ['type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#0284C7', 'paddingAll' => '18px', 'contents' => [
                    ['type' => 'text', 'text' => 'POPSTAR MEMBER', 'size' => 'xs', 'weight' => 'bold', 'color' => '#BAE6FD'],
                    ['type' => 'text', 'text' => trim((string) ($member->customer_name ?? '')) ?: 'สมาชิก POPSTAR', 'size' => 'lg', 'weight' => 'bold', 'color' => '#FFFFFF', 'wrap' => true, 'margin' => 'sm'],
                ]],
                'body' => ['type' => 'box', 'layout' => 'vertical', 'paddingAll' => '18px', 'contents' => $body],
                'footer' => ['type' => 'box', 'layout' => 'vertical', 'contents' => [
                    ['type' => 'button', 'style' => 'primary', 'color' => '#0284C7', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'ดูของรางวัล', 'text' => 'ของรางวัล']],
                ]],
            ],
        ];
    }

    private function extractTenDigitPhone(string $text): ?string
    {
        $trimmed = trim($text);
        if (! preg_match('/^0[\d\-\s]{9,12}$/', $trimmed)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        return preg_match('/^0\d{9}$/', $digits) === 1 ? $digits : null;
    }

    private function findMemberByLineUserId(string $lineUserId): ?object
    {
        if ($lineUserId === '') {
            return null;
        }

        if (config('popstar.line_only_members')) {
            return DB::table('member_line_accounts as la')
                ->join('member_accounts as m', 'm.id', '=', 'la.member_account_id')
                ->join('line_chat_threads as t', function ($join): void {
                    $join->on('t.line_user_id', '=', 'la.line_user_id')->on('t.member_account_id', '=', 'm.id');
                })
                ->join('member_erp_links as l', function ($join): void {
                    $join->on('l.member_account_id', '=', 'm.id')->on('l.erp_customer_id', '=', 't.erp_customer_id');
                })
                ->join('erp_customers as c', 'c.id', '=', 'l.erp_customer_id')
                ->leftJoin('erp_members as em', function ($join): void {
                    $join->on('em.source_system', '=', 'c.source_system')->on('em.member_code', '=', 'l.erp_member_code');
                })
                ->where('la.line_user_id', $lineUserId)
                ->where('la.binding_status', 'verified')->whereNotNull('la.verified_at')->whereNull('la.revoked_at')
                ->where('l.verification_status', 'verified')->whereNotNull('l.verified_at')
                ->where('m.status', 'active')
                ->select('m.id', 'em.erp_point_balance', 'c.customer_name')
                ->first();
        }

        if (Schema::hasColumn('member_accounts', 'line_user_id')) {
            $direct = DB::table('member_accounts')
                ->where('line_user_id', $lineUserId)
                ->first();
            if ($direct) {
                return $direct;
            }
        }

        if (Schema::hasTable('member_line_accounts')) {
            $linked = DB::table('member_line_accounts as mla')
                ->join('member_accounts as m', 'm.id', '=', 'mla.member_account_id')
                ->where('mla.line_user_id', $lineUserId)
                ->where('mla.binding_status', 'verified')
                ->whereNull('mla.revoked_at')
                ->select('m.*')
                ->first();
            if ($linked) {
                return $linked;
            }
        }

        return null;
    }

    public static function maskMemberName(string $name): string
    {
        $clean = trim($name);
        if ($clean === '') {
            return 'สมาชิก***';
        }

        $firstPart = preg_split('/\s+/u', $clean)[0] ?? $clean;
        preg_match_all('/.[\x{0E31}\x{0E34}-\x{0E3A}\x{0E47}-\x{0E4E}]*/u', $firstPart, $matches);
        $clusters = $matches[0] ?? [];

        if ($clusters === []) {
            return 'สมาชิก***';
        }

        if (count($clusters) === 1) {
            return $clusters[0].'***';
        }

        return $clusters[0].$clusters[1].'***';
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPointsFlexMessage(object $member): array
    {
        $memberId = (int) $member->id;
        $maskedName = self::maskMemberName((string) ($member->name ?? ''));

        $hasLedger = DB::table('loyalty_points_ledger')
            ->where('member_account_id', $memberId)
            ->exists();
        $ledgerBalance = (int) DB::table('loyalty_points_ledger')
            ->where('member_account_id', $memberId)
            ->sum('points_delta');

        $erpMember = null;
        if (Schema::hasTable('member_erp_links') && Schema::hasTable('erp_members')) {
            $erpMember = DB::table('member_erp_links as l')
                ->join('erp_customers as c', 'c.id', '=', 'l.erp_customer_id')
                ->leftJoin('erp_members as em', function ($join): void {
                    $join->on('em.source_system', '=', 'c.source_system')
                        ->on('em.member_code', '=', 'l.erp_member_code');
                })
                ->where('l.member_account_id', $memberId)
                ->where('l.verification_status', 'verified')
                ->whereNotNull('l.verified_at')
                ->select('em.erp_point_balance', 'em.member_expire')
                ->first();
        }

        $balance = $hasLedger
            ? $ledgerBalance
            : ($erpMember && $erpMember->erp_point_balance !== null ? (int) $erpMember->erp_point_balance : 0);

        $expiringPoints = null;
        $expiryDateFormatted = null;

        if (Schema::hasColumn('loyalty_points_ledger', 'expires_at')) {
            $now = now();
            $earliestExpiry = DB::table('loyalty_points_ledger')
                ->where('member_account_id', $memberId)
                ->where('points_delta', '>', 0)
                ->whereNotNull('expires_at')
                ->where('expires_at', '>=', $now)
                ->orderBy('expires_at')
                ->value('expires_at');

            if ($earliestExpiry !== null) {
                $expDate = Carbon::parse($earliestExpiry)->timezone('Asia/Bangkok');
                $expiringSum = (int) DB::table('loyalty_points_ledger')
                    ->where('member_account_id', $memberId)
                    ->where('points_delta', '>', 0)
                    ->whereDate('expires_at', $expDate->toDateString())
                    ->sum('points_delta');
                $expiringPoints = $balance > 0 ? min($balance, $expiringSum) : $expiringSum;
                $expiryDateFormatted = $expDate->format('d/m/Y');
            }
        }

        if ($expiringPoints === null && $erpMember && ! empty($erpMember->member_expire) && $balance > 0) {
            $expiringPoints = $balance;
            $expiryDateFormatted = Carbon::parse($erpMember->member_expire)->timezone('Asia/Bangkok')->format('d/m/Y');
        }

        $recentEntries = DB::table('loyalty_points_ledger')
            ->where('member_account_id', $memberId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['points_delta', 'reason', 'created_at']);

        $bodyContents = [
            [
                'type' => 'box',
                'layout' => 'horizontal',
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => 'สมาชิก',
                        'size' => 'sm',
                        'color' => '#64748B',
                    ],
                    [
                        'type' => 'text',
                        'text' => $maskedName,
                        'size' => 'sm',
                        'weight' => 'bold',
                        'color' => '#0F172A',
                        'align' => 'end',
                    ],
                ],
            ],
            [
                'type' => 'box',
                'layout' => 'vertical',
                'margin' => 'md',
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => 'แต้มคงเหลือ',
                        'size' => 'xs',
                        'color' => '#64748B',
                    ],
                    [
                        'type' => 'text',
                        'text' => number_format($balance).' แต้ม',
                        'size' => 'xxl',
                        'weight' => 'bold',
                        'color' => '#0284C7',
                    ],
                ],
            ],
        ];

        if ($expiringPoints !== null && $expiringPoints > 0 && $expiryDateFormatted !== null) {
            $bodyContents[] = [
                'type' => 'box',
                'layout' => 'horizontal',
                'margin' => 'sm',
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => 'แต้มที่จะหมดอายุ',
                        'size' => 'xs',
                        'color' => '#D97706',
                        'flex' => 0,
                    ],
                    [
                        'type' => 'text',
                        'text' => number_format($expiringPoints).' แต้ม ('.$expiryDateFormatted.')',
                        'size' => 'xs',
                        'weight' => 'bold',
                        'color' => '#D97706',
                        'align' => 'end',
                    ],
                ],
            ];
        }

        $bodyContents[] = [
            'type' => 'separator',
            'margin' => 'md',
        ];

        $bodyContents[] = [
            'type' => 'text',
            'text' => 'รายการแต้มล่าสุด',
            'size' => 'xs',
            'weight' => 'bold',
            'color' => '#475569',
            'margin' => 'md',
        ];

        if ($recentEntries->isEmpty()) {
            $bodyContents[] = [
                'type' => 'text',
                'text' => 'ยังไม่มีประวัติรายการแต้ม',
                'size' => 'xs',
                'color' => '#94A3B8',
                'margin' => 'sm',
            ];
        } else {
            foreach ($recentEntries as $entry) {
                $dateStr = $entry->created_at
                    ? Carbon::parse($entry->created_at)->timezone('Asia/Bangkok')->format('d/m/Y')
                    : '-';
                $delta = (int) $entry->points_delta;
                $sign = $delta >= 0 ? '+' : '-';
                $formattedDelta = $sign.number_format(abs($delta));

                $bodyContents[] = [
                    'type' => 'box',
                    'layout' => 'horizontal',
                    'margin' => 'sm',
                    'contents' => [
                        [
                            'type' => 'text',
                            'text' => $dateStr,
                            'size' => 'xs',
                            'color' => '#64748B',
                        ],
                        [
                            'type' => 'text',
                            'text' => $formattedDelta,
                            'size' => 'xs',
                            'weight' => 'bold',
                            'align' => 'end',
                            'color' => $delta >= 0 ? '#059669' : '#E11D48',
                        ],
                    ],
                ];
            }
        }

        return [
            'type' => 'flex',
            'altText' => 'แต้มสะสมของ '.$maskedName.': '.number_format($balance).' แต้ม',
            'contents' => [
                'type' => 'bubble',
                'header' => [
                    'type' => 'box',
                    'layout' => 'vertical',
                    'contents' => [
                        [
                            'type' => 'text',
                            'text' => 'POPSTAR MEMBER',
                            'weight' => 'bold',
                            'size' => 'xs',
                            'color' => '#0284C7',
                        ],
                        [
                            'type' => 'text',
                            'text' => 'บัตรคะแนนสมาชิก',
                            'weight' => 'bold',
                            'size' => 'lg',
                            'color' => '#0F172A',
                        ],
                    ],
                ],
                'body' => [
                    'type' => 'box',
                    'layout' => 'vertical',
                    'contents' => $bodyContents,
                ],
            ],
        ];
    }

    private function customerReply(string $text, string $lineUserId): string
    {
        $normalized = mb_strtolower(preg_replace('/[\s\p{P}\p{S}]+/u', '', trim($text)) ?? trim($text));

        if (config('popstar.line_only_members')) {
            if (in_array($normalized, ['แจ้งเบอร์ร้าน', 'สมัครสมาชิก', 'ผูกสมาชิก', 'ผูกบัญชี'], true)) {
                return $this->findMemberByLineUserId($lineUserId)
                    ? 'บัญชี LINE นี้ยืนยันแล้วครับ พิมพ์ “เช็กแต้ม” เพื่อดูแต้มคงเหลือ'
                    : $this->linkInstructions();
            }
            if (in_array($normalized, ['ติดต่อเรา', 'ติดต่อแอดมิน', 'แอดมิน', 'เจ้าหน้าที่'], true)) {
                return 'รับข้อความแล้วครับ ทีมงาน POPSTAR จะตอบกลับในแชทนี้';
            }
            if (in_array($normalized, ['ของรางวัล', 'ของขวัญ', 'รางวัล', 'โปรโมชั่น', 'โปรโมชัน'], true)) {
                return $this->activeRewardsReply();
            }
            if (in_array($normalized, ['วิธีใช้', 'ช่วยเหลือ', 'help', 'เมนู'], true)) {
                return "วิธีใช้ POPSTAR LINE\n1. กด “แจ้งเบอร์ร้าน” แล้วส่งเบอร์โทรร้าน\n2. รอทีมงานยืนยันเจ้าของร้าน\n3. กด “เช็กแต้ม” ดูแต้มคงเหลือได้ทุกเวลา\nดูของที่แลกได้ที่ “ของรางวัล” หรือกด “ติดต่อแอดมิน”";
            }
            if (in_array($normalized, ['สั่งสินค้า', 'สั่งของ', 'สั่งซื้อ'], true)) {
                return 'พิมพ์ชื่อสินค้าและจำนวนที่ต้องการในแชทนี้ได้เลยครับ ทีมงาน POPSTAR จะส่งต่อให้เซลส์ดูแลร้านของคุณ';
            }

            return 'POPSTAR LINE OA ใช้ตรวจแต้มคงเหลือครับ กด “เช็กแต้ม” หรือ “แจ้งเบอร์ร้าน”';
        }

        if (in_array($normalized, ['ของรางวัล', 'ของขวัญ', 'รางวัล', 'โปรโมชั่น', 'โปรโมชัน'], true)) {
            return $this->activeRewardsReply();
        }

        if (in_array($normalized, ['ติดต่อ', 'ติดต่อเรา', 'แอดมิน', 'ติดต่อแอดมิน', 'ติดต่อแอดมินpopstar', 'เจ้าหน้าที่', 'คุยกับเจ้าหน้าที่'], true)) {
            return 'รับข้อความแล้วครับ ทีมงาน POPSTAR จะตอบกลับในแชทนี้';
        }

        if (in_array($normalized, ['ผูกสมาชิก', 'ผูกบัญชี', 'สมัครสมาชิก', 'แจ้งเบอร์ร้าน'], true)) {
            if ($this->findMemberByLineUserId($lineUserId) !== null) {
                return 'บัญชี LINE ของคุณผูกกับสมาชิก POPSTAR แล้วครับ พิมพ์ “เช็คแต้ม” เพื่อดูคะแนนสะสมได้เลย';
            }

            return config('popstar.line_only_members')
                ? $this->linkInstructions()
                : $this->linkInstructions()."\nหากยังไม่เคยสมัครสมาชิก พิมพ์ชื่อร้านค้าและเบอร์โทรศัพท์ในแชทนี้เพื่อให้แอดมินลงทะเบียนให้ครับ";
        }

        if (in_array($normalized, ['วิธีใช้', 'ช่วยเหลือ', 'help', 'start', 'เมนู'], true)) {
            return 'พิมพ์ “เช็คแต้ม” เพื่อดูคะแนนและของรางวัล พิมพ์ “ของรางวัล” เพื่อดูรายการ หรือ “ติดต่อเรา” เพื่อฝากข้อความถึงทีมงาน';
        }

        return 'ขออภัย ยังไม่เข้าใจข้อความนี้ครับ พิมพ์ “เช็คแต้ม”, “ของรางวัล”, “วิธีใช้” หรือ “ติดต่อเรา” ได้เลย';
    }

    private function isRewardsCommand(string $text): bool
    {
        $normalized = mb_strtolower(preg_replace('/[\s\p{P}\p{S}]+/u', '', trim($text)) ?? trim($text));

        return in_array($normalized, ['ของรางวัล', 'ของขวัญ', 'รางวัล', 'โปรโมชั่น', 'โปรโมชัน'], true);
    }

    /**
     * Rewards as a swipeable card carousel; each card shows a picture when one is published for its reward code.
     *
     * @return array<string, mixed>|null
     */
    private function rewardsFlexMessage(): ?array
    {
        $now = now();
        $rewards = DB::table('loyalty_rewards')
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $now))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', $now))
            ->orderBy('points_cost')
            ->limit(12)
            ->get(['*']);

        if ($rewards->isEmpty()) {
            return null;
        }

        $imageBase = rtrim((string) config('popstar.public_web_url', 'https://crm.popstarmember.com'), '/').'/line-rewards/';
        $imageDir = base_path('../web/crm/public/line-rewards/');

        $bubbles = $rewards->map(function (object $reward) use ($imageBase, $imageDir): array {
            $code = (string) $reward->reward_code;
            $outOfStock = $reward->stock_qty !== null && (int) $reward->stock_qty <= 0;
            $body = [
                ['type' => 'text', 'text' => (string) $reward->title, 'weight' => 'bold', 'size' => 'md', 'wrap' => true, 'color' => '#0F172A'],
            ];
            if (trim((string) $reward->description) !== '') {
                $body[] = ['type' => 'text', 'text' => (string) $reward->description, 'size' => 'xs', 'wrap' => true, 'color' => '#64748B', 'margin' => 'sm'];
            }
            if (! empty($reward->min_tier_code)) {
                $body[] = ['type' => 'text', 'text' => 'เฉพาะสมาชิกระดับ '.MemberTier::tierName($reward->min_tier_code).' ขึ้นไป', 'size' => 'xs', 'weight' => 'bold', 'color' => '#B45309', 'margin' => 'sm', 'wrap' => true];
            }
            $body[] = [
                'type' => 'box', 'layout' => 'horizontal', 'margin' => 'lg', 'alignItems' => 'center',
                'contents' => [
                    ['type' => 'text', 'text' => number_format((int) $reward->points_cost).' แต้ม', 'weight' => 'bold', 'size' => 'xl', 'color' => '#0284C7', 'flex' => 0],
                    ['type' => 'text', 'text' => $outOfStock ? 'หมดแล้ว' : ($reward->stock_qty === null ? '' : 'เหลือ '.number_format((int) $reward->stock_qty)), 'size' => 'xs', 'color' => $outOfStock ? '#E11D48' : '#94A3B8', 'align' => 'end'],
                ],
            ];

            $bubble = [
                'type' => 'bubble', 'size' => 'kilo',
                'body' => ['type' => 'box', 'layout' => 'vertical', 'contents' => $body],
            ];
            if (! $outOfStock && preg_match('/^[A-Za-z0-9\-]+$/', $code) === 1) {
                $bubble['footer'] = ['type' => 'box', 'layout' => 'vertical', 'contents' => [
                    ['type' => 'button', 'style' => 'primary', 'color' => '#0284C7', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'แลกเลย', 'text' => 'แลก '.$code]],
                ]];
            }
            if (preg_match('/^[A-Za-z0-9\-]+$/', $code) === 1 && is_file($imageDir.$code.'.png')) {
                $bubble['hero'] = ['type' => 'image', 'url' => $imageBase.$code.'.png', 'size' => 'full', 'aspectRatio' => '20:13', 'aspectMode' => 'cover'];
            }

            return $bubble;
        })->values()->all();

        return [
            'type' => 'flex',
            'altText' => 'ของรางวัล POPSTAR '.count($bubbles).' รายการ',
            'contents' => ['type' => 'carousel', 'contents' => $bubbles],
        ];
    }

    /**
     * Handles "แลก CODE" (asks to confirm), "ยืนยันแลก CODE" (spends the points) and "ประวัติแลก" (lists past redemptions).
     *
     * @return array<string, mixed>|null null when the text is not a redeem command
     */
    private function redeemCommandReply(string $text, string $lineUserId): ?array
    {
        $compact = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        $isHistory = in_array(str_replace(' ', '', $compact), ['ประวัติแลก', 'ประวัติการแลก', 'ประวัติแลกของ'], true);
        $isRedeem = preg_match('/^(ยืนยันแลก|แลก)\s*([A-Za-z0-9\-]+)$/u', $compact, $match) === 1;
        if (! $isHistory && ! $isRedeem) {
            return null;
        }

        $member = $this->findMemberByLineUserId($lineUserId);
        if ($member === null) {
            return ['type' => 'text', 'text' => $this->linkInstructions()];
        }

        if ($isHistory) {
            return ['type' => 'text', 'text' => $this->redemptionHistoryText((int) $member->id)];
        }

        $reward = DB::table('loyalty_rewards')->where('reward_code', strtoupper($match[2]))->first();
        if ($reward === null || ! $reward->is_active) {
            return ['type' => 'text', 'text' => 'ไม่พบของรางวัลนี้ หรือปิดให้แลกแล้วครับ พิมพ์ “ของรางวัล” เพื่อดูรายการล่าสุด'];
        }

        if ($match[1] === 'แลก') {
            if (! empty($reward->min_tier_code) && ! MemberTier::meets(MemberTier::forMember((int) $member->id)['tier'] ?? null, $reward->min_tier_code)) {
                return ['type' => 'text', 'text' => 'ของรางวัลนี้สำหรับสมาชิกระดับ '.MemberTier::tierName($reward->min_tier_code).' ขึ้นไปครับ พิมพ์ “เช็กแต้ม” เพื่อดูระดับของร้าน'];
            }
            $balance = (int) DB::table('loyalty_points_ledger')->where('member_account_id', $member->id)->sum('points_delta');
            $cost = (int) $reward->points_cost;
            if ($balance < $cost) {
                return ['type' => 'text', 'text' => 'แต้มยังไม่พอแลก '.$reward->title.' ครับ (ใช้ '.number_format($cost).' แต้ม มีอยู่ '.number_format($balance).' แต้ม ขาดอีก '.number_format($cost - $balance).' แต้ม)'];
            }

            return [
                'type' => 'flex',
                'altText' => 'ยืนยันแลก '.$reward->title,
                'contents' => [
                    'type' => 'bubble', 'size' => 'kilo',
                    'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => [
                        ['type' => 'text', 'text' => 'ยืนยันการแลกของรางวัล', 'size' => 'xs', 'weight' => 'bold', 'color' => '#0284C7'],
                        ['type' => 'text', 'text' => (string) $reward->title, 'size' => 'lg', 'weight' => 'bold', 'wrap' => true, 'color' => '#0F172A'],
                        ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'xs', 'contents' => [
                            $this->labelValueRow('ใช้แต้ม', number_format($cost).' แต้ม'),
                            $this->labelValueRow('แต้มหลังแลก', number_format($balance - $cost).' แต้ม'),
                        ]],
                    ]],
                    'footer' => ['type' => 'box', 'layout' => 'horizontal', 'spacing' => 'sm', 'contents' => [
                        ['type' => 'button', 'style' => 'secondary', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'ยกเลิก', 'text' => 'ของรางวัล']],
                        ['type' => 'button', 'style' => 'primary', 'color' => '#0284C7', 'height' => 'sm', 'action' => ['type' => 'message', 'label' => 'ยืนยัน', 'text' => 'ยืนยันแลก '.$reward->reward_code]],
                    ]],
                ],
            ];
        }

        $result = app(RewardRedemption::class)->redeem((int) $member->id, (int) $reward->id);
        if (! $result['ok']) {
            $reason = match ($result['status']) {
                409 => 'ของรางวัลนี้หมดแล้ว',
                422 => $result['error'] === 'Insufficient points balance' ? 'แต้มไม่พอ' : 'ของรางวัลนี้หมดช่วงเวลาแลกแล้ว',
                403 => str_starts_with($result['error'], 'ของรางวัลนี้สำหรับ') ? $result['error'] : 'ยังแลกไม่ได้ในตอนนี้',
                default => 'ยังแลกไม่ได้ในตอนนี้',
            };

            return ['type' => 'text', 'text' => 'แลกไม่สำเร็จครับ: '.$reason.' แต้มของคุณยังไม่ถูกหัก'];
        }

        return [
            'type' => 'flex',
            'altText' => 'แลก '.$result['reward_title'].' สำเร็จ รหัส '.$result['voucher_code'],
            'contents' => [
                'type' => 'bubble', 'size' => 'kilo',
                'header' => ['type' => 'box', 'layout' => 'vertical', 'backgroundColor' => '#059669', 'paddingAll' => '16px', 'contents' => [
                    ['type' => 'text', 'text' => 'แลกของรางวัลสำเร็จ', 'weight' => 'bold', 'color' => '#FFFFFF'],
                ]],
                'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'md', 'contents' => [
                    ['type' => 'text', 'text' => $result['reward_title'], 'size' => 'md', 'weight' => 'bold', 'wrap' => true, 'color' => '#0F172A'],
                    ['type' => 'text', 'text' => $result['voucher_code'], 'size' => 'xl', 'weight' => 'bold', 'align' => 'center', 'color' => '#059669'],
                    ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'xs', 'contents' => [
                        $this->labelValueRow('ใช้ไป', number_format($result['points_spent']).' แต้ม'),
                        $this->labelValueRow('แต้มคงเหลือ', number_format($result['remaining_balance']).' แต้ม'),
                        $this->labelValueRow('สถานะ', 'รอทีมงานยืนยัน'),
                    ]],
                    ['type' => 'text', 'text' => 'ทีมงานจะติดต่อเรื่องการส่งของรางวัลในแชทนี้ เก็บรหัสนี้ไว้อ้างอิงครับ', 'size' => 'xs', 'wrap' => true, 'color' => '#64748B'],
                ]],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function labelValueRow(string $label, string $value): array
    {
        return ['type' => 'box', 'layout' => 'horizontal', 'contents' => [
            ['type' => 'text', 'text' => $label, 'size' => 'sm', 'color' => '#64748B'],
            ['type' => 'text', 'text' => $value, 'size' => 'sm', 'color' => '#0F172A', 'align' => 'end', 'weight' => 'bold'],
        ]];
    }

    private function redemptionHistoryText(int $memberId): string
    {
        $rows = DB::table('loyalty_redemptions as rd')
            ->join('loyalty_rewards as rw', 'rw.id', '=', 'rd.reward_id')
            ->where('rd.member_account_id', $memberId)
            ->orderByDesc('rd.id')
            ->limit(5)
            ->get(['rw.title', 'rd.points_spent', 'rd.status', 'rd.voucher_code', 'rd.created_at']);
        if ($rows->isEmpty()) {
            return 'ยังไม่มีประวัติการแลกของรางวัลครับ พิมพ์ “ของรางวัล” เพื่อดูรายการที่แลกได้';
        }

        $statusLabels = ['pending' => 'รอยืนยัน', 'approved' => 'อนุมัติแล้ว', 'fulfilled' => 'ส่งแล้ว', 'completed' => 'ส่งแล้ว', 'cancelled' => 'ยกเลิก', 'rejected' => 'ไม่อนุมัติ'];
        $lines = $rows->map(fn (object $row): string => '• '.Carbon::parse($row->created_at)->format('d/m').' '.$row->title
            .' ('.number_format((int) $row->points_spent).' แต้ม) '.($statusLabels[$row->status] ?? $row->status).' รหัส '.$row->voucher_code);

        return "ประวัติการแลก 5 รายการล่าสุด\n".$lines->implode("\n");
    }

    private function activeRewardsReply(): string
    {
        $now = now();
        $rewards = DB::table('loyalty_rewards')
            ->where('is_active', true)
            ->where(function ($q) use ($now): void {
                $q->whereNull('valid_from')->orWhere('valid_from', '<=', $now);
            })
            ->where(function ($q) use ($now): void {
                $q->whereNull('valid_until')->orWhere('valid_until', '>=', $now);
            })
            ->select('title', 'points_cost', 'stock_qty')
            ->orderBy('points_cost')
            ->limit(6)
            ->get();

        if ($rewards->isEmpty()) {
            return 'ตอนนี้ยังไม่มีรายการของรางวัลที่เปิดให้แลกครับ';
        }

        $lines = ['ของรางวัลที่เปิดให้แลก:'];
        foreach ($rewards as $reward) {
            $line = '• '.$reward->title.' — '.number_format((int) $reward->points_cost).' คะแนน';
            if ($reward->stock_qty !== null) {
                $line .= ' (คงเหลือ '.number_format((int) $reward->stock_qty).')';
            }
            $lines[] = $line;
        }

        if ($rewards->count() === 6) {
            $lines[] = 'ดูรายการทั้งหมดได้ในหน้าสมาชิก';
        }

        return implode("\n", $lines);
    }

    private function recordIncomingChat(string $lineUserId, array $event, string $accessToken): bool
    {
        if (! Schema::hasTable('line_chat_threads') || ! Schema::hasTable('line_chat_messages')) {
            return false;
        }

        $now = now();
        $msgType = (string) ($event['message']['type'] ?? 'text');
        $msgId = isset($event['message']['id']) ? (string) $event['message']['id'] : null;
        $body = match ($msgType) {
            'text' => (string) ($event['message']['text'] ?? ''),
            'image' => '[รูปภาพจากลูกค้า]',
            'sticker' => '[สติกเกอร์]',
            'location' => '[ตำแหน่งพิกัด] '.($event['message']['address'] ?? ''),
            'file' => '[ไฟล์แนบ] '.($event['message']['fileName'] ?? ''),
            default => "[ข้อความประเภท {$msgType}]",
        };

        $lineAccount = config('popstar.line_only_members') ? null : DB::table('member_line_accounts')
            ->where('line_user_id', $lineUserId)
            ->whereNull('revoked_at')
            ->first();
        $boundMember = $this->findMemberByLineUserId($lineUserId);
        $memberId = $boundMember?->id
            ? (int) $boundMember->id
            : ($lineAccount?->member_account_id ? (int) $lineAccount->member_account_id : null);
        $erpCustomerId = null;
        if ($memberId !== null) {
            $erpLink = DB::table('member_erp_links')->where('member_account_id', $memberId)->first();
            $erpCustomerId = $erpLink?->erp_customer_id ? (int) $erpLink->erp_customer_id : null;
        }

        $thread = DB::table('line_chat_threads')->where('line_user_id', $lineUserId)->first();
        $isFirst = ! $thread;
        $displayName = $thread->display_name ?? ($lineAccount->line_display_name ?? ($boundMember->name ?? null));
        $pictureUrl = $thread->picture_url ?? null;

        if (($displayName === null || $displayName === '') && $accessToken !== '') {
            try {
                $prof = Http::withToken($accessToken)->acceptJson()->timeout(3)
                    ->get('https://api.line.me/v2/bot/profile/'.urlencode($lineUserId));
                if ($prof->successful()) {
                    $pJson = $prof->json() ?? [];
                    $displayName = $pJson['displayName'] ?? $displayName;
                    $pictureUrl = $pJson['pictureUrl'] ?? $pictureUrl;
                }
            } catch (Throwable) {
                // Keep fallback display name if LINE profile endpoint is unreachable
            }
        }

        if ($isFirst) {
            $threadId = DB::table('line_chat_threads')->insertGetId([
                'line_user_id' => $lineUserId,
                'display_name' => $displayName ?: ('ลูกค้า LINE '.substr($lineUserId, -6)),
                'picture_url' => $pictureUrl,
                'erp_customer_id' => $erpCustomerId,
                'member_account_id' => $memberId,
                'status' => 'open',
                'unread_count' => 1,
                'last_message_preview' => mb_substr($body, 0, 280),
                'last_message_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $threadId = (int) $thread->id;
            DB::table('line_chat_threads')->where('id', $threadId)->update([
                'display_name' => $displayName ?: $thread->display_name,
                'picture_url' => $pictureUrl ?: $thread->picture_url,
                'erp_customer_id' => $thread->erp_customer_id ?: $erpCustomerId,
                'member_account_id' => $thread->member_account_id ?: $memberId,
                'status' => 'open',
                'unread_count' => (int) $thread->unread_count + 1,
                'last_message_preview' => mb_substr($body, 0, 280),
                'last_message_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('line_chat_messages')->insert([
            'thread_id' => $threadId,
            'line_message_id' => $msgId,
            'direction' => 'incoming',
            'message_type' => $msgType,
            'body' => $body,
            'delivery_status' => 'received',
            'raw_payload' => json_encode($event, JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
        ]);

        return $isFirst;
    }

    private function consumeLinkCode(string $rawCode, string $lineUserId): bool
    {
        $hash = hash('sha256', $rawCode);
        $now = now();

        return DB::transaction(function () use ($hash, $lineUserId, $now): bool {
            $token = DB::table('line_link_tokens')
                ->where('token_hash', $hash)
                ->whereNull('consumed_at')
                ->where('expires_at', '>', $now)
                ->lockForUpdate()
                ->first();

            if (! $token) {
                return false;
            }

            if (Schema::hasColumn('member_accounts', 'line_user_id')) {
                DB::table('member_accounts')
                    ->where('id', $token->member_account_id)
                    ->update([
                        'line_user_id' => $lineUserId,
                        'updated_at' => $now,
                    ]);
            }

            $existsLine = DB::table('member_line_accounts')->where('line_user_id', $lineUserId)->exists();
            DB::table('member_line_accounts')->updateOrInsert(
                ['line_user_id' => $lineUserId],
                array_merge($existsLine ? [] : ['created_at' => $now], [
                    'member_account_id' => $token->member_account_id,
                    'binding_status' => 'verified',
                    'verified_at' => $now,
                    'revoked_at' => null,
                    'last_webhook_at' => $now,
                    'updated_at' => $now,
                ])
            );

            DB::table('line_link_tokens')->where('id', $token->id)->update([
                'consumed_at' => $now,
                'line_user_id' => $lineUserId,
            ]);

            return true;
        });
    }
}
