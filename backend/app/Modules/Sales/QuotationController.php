<?php

namespace App\Modules\Sales;

use App\Modules\CRM\CustomerAccess;
use App\Modules\ERPIntegration\SalesRules;
use App\Modules\LINE\LineConfig;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sales quotations made in the field: staff create them, print them, and share an unguessable read-only link.
 */
final class QuotationController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->staff();
        $rawSearch = $request->query('q');
        $search = is_string($rawSearch) ? trim($rawSearch) : '';
        $rawStatus = $request->query('status', 'all');
        $status = is_string($rawStatus) ? strtolower(trim($rawStatus)) : 'all';

        $query = $this->visibleQuotes($user)
            ->leftJoin('staff_users as s', 's.id', '=', 'q.staff_user_id');

        if ($search !== '') {
            $likeOp = SalesRules::likeOperator();
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function (Builder $w) use ($likeOp, $like): void {
                $w->where('q.quote_no', $likeOp, $like)
                    ->orWhere('q.customer_name', $likeOp, $like)
                    ->orWhere('q.customer_phone', $likeOp, $like);
            });
        }

        $today = now()->toDateString();
        if ($status === 'revoked') {
            $query->whereNotNull('q.revoked_at');
        } elseif ($status === 'expired') {
            $query->whereNull('q.revoked_at')->where('q.valid_until', '<', $today);
        } elseif ($status === 'active') {
            $query->whereNull('q.revoked_at')->where('q.valid_until', '>=', $today);
        }

        $quotes = $query
            ->orderByDesc('q.id')
            ->limit(200)
            ->select([
                'q.id',
                'q.quote_no',
                'q.erp_customer_id',
                'q.customer_name',
                'q.customer_phone',
                'q.subtotal',
                'q.discount',
                'q.total',
                'q.valid_until',
                'q.revoked_at',
                'q.view_count',
                'q.last_viewed_at',
                'q.created_at',
                'q.share_token',
                's.name as staff_name',
            ])
            ->selectSub(DB::table('sales_quotation_items as i')->selectRaw('count(*)')->whereColumn('i.quotation_id', 'q.id'), 'items_count')
            ->get();

        return response()->json(['quotations' => $quotes->map(fn (object $q): array => [
            ...$this->summary($q, $request),
            'erp_customer_id' => $q->erp_customer_id ? (int) $q->erp_customer_id : null,
            'customer_phone' => $q->customer_phone,
            'subtotal' => (float) $q->subtotal,
            'discount' => (float) $q->discount,
            'staff_name' => $q->staff_name,
            'items_count' => (int) $q->items_count,
        ])->values()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $quote = $this->visibleQuotes($this->staff())->where('q.id', $id)->first(['q.*']);
        abort_unless($quote, 404, 'Quotation not found');

        return response()->json([
            ...$this->summary($quote, $request),
            'erp_customer_id' => $quote->erp_customer_id ? (int) $quote->erp_customer_id : null,
            'erp_customer_code' => $quote->erp_customer_id
                ? DB::table('erp_customers')->where('id', $quote->erp_customer_id)->value('erp_customer_code')
                : null,
            'customer_phone' => $quote->customer_phone,
            'customer_address' => $quote->customer_address,
            'note' => $quote->note,
            'subtotal' => (float) $quote->subtotal,
            'discount' => (float) $quote->discount,
            ...self::vatBreakdown((float) $quote->total),
            'can_send_line' => $this->lineUserIdFor($quote) !== null,
            'staff_name' => DB::table('staff_users')->where('id', $quote->staff_user_id)->value('name'),
            'company' => [
                'name' => config('popstar.quotation.company_name'),
                'address' => config('popstar.quotation.company_address'),
                'tax_id' => config('popstar.quotation.company_tax_id'),
                'phone' => config('popstar.quotation.company_phone'),
                'logo_url' => config('popstar.quotation.company_logo_url'),
            ],
            'items' => DB::table('sales_quotation_items')->where('quotation_id', $id)->orderBy('line_no')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->staff();
        abort_if(CustomerAccess::isReadOnlyExecutive($user), 403, 'Executive role is read-only');
        $data = $request->validate([
            'erp_customer_id' => ['nullable', 'integer', 'exists:erp_customers,id'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:40'],
            'customer_address' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:1000'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'valid_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.erp_product_code' => ['nullable', 'string', 'max:64'],
            'items.*.product_name' => ['required', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:60'],
            'items.*.qty' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'items.*.line_discount' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (! empty($data['erp_customer_id'])) {
            $allowed = CustomerAccess::applyCustomerScope(DB::table('erp_customers'), 'erp_customers', $user)
                ->where('erp_customers.id', $data['erp_customer_id'])->exists();
            abort_unless($allowed, 403, 'ไม่มีสิทธิ์ออกใบเสนอราคาให้ร้านนี้');
        }

        $nullableTrim = static function (mixed $v): ?string {
            $s = trim((string) ($v ?? ''));

            return $s !== '' ? $s : null;
        };

        $lines = [];
        $subtotal = 0.0;
        foreach (array_values($data['items']) as $i => $item) {
            $gross = round((float) $item['qty'] * (float) $item['unit_price'], 2);
            $lineDiscount = min($gross, round((float) ($item['line_discount'] ?? 0), 2));
            $amount = round($gross - $lineDiscount, 2);
            $subtotal += $amount;
            $lines[] = [
                'line_no' => $i + 1,
                'erp_product_code' => $nullableTrim($item['erp_product_code'] ?? null),
                'product_name' => trim($item['product_name']),
                'unit' => $nullableTrim($item['unit'] ?? null),
                'qty' => round((float) $item['qty'], 3),
                'unit_price' => round((float) $item['unit_price'], 2),
                'line_discount' => $lineDiscount,
                'amount' => $amount,
            ];
        }
        $subtotal = round($subtotal, 2);
        $discount = min($subtotal, round((float) ($data['discount'] ?? 0), 2));
        $validDays = (int) ($data['valid_days'] ?? config('popstar.quotation.valid_days', 7));

        $id = DB::transaction(function () use ($data, $user, $lines, $subtotal, $discount, $validDays, $nullableTrim): int {
            $now = now();
            $prefix = 'QT-'.$now->format('ym').'-';
            $this->lockQuoteNumbering();
            $last = DB::table('sales_quotations')->where('quote_no', 'like', $prefix.'%')->max('quote_no');
            $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

            $id = DB::table('sales_quotations')->insertGetId([
                'quote_no' => $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT),
                'share_token' => Str::random(40),
                'staff_user_id' => $user->id,
                'erp_customer_id' => $data['erp_customer_id'] ?? null,
                'customer_name' => trim($data['customer_name']),
                'customer_phone' => $nullableTrim($data['customer_phone'] ?? null),
                'customer_address' => $nullableTrim($data['customer_address'] ?? null),
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => round($subtotal - $discount, 2),
                'note' => $nullableTrim($data['note'] ?? null),
                'valid_until' => $now->copy()->addDays($validDays)->toDateString(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('sales_quotation_items')->insert(array_map(fn (array $l): array => ['quotation_id' => $id, ...$l], $lines));

            return $id;
        });

        return $this->show($request, $id)->setStatusCode(201);
    }

    public function revoke(int $id): JsonResponse
    {
        $user = $this->staff();
        abort_if(CustomerAccess::isReadOnlyExecutive($user), 403, 'Executive role is read-only');
        $updated = $this->visibleQuotes($user)->where('q.id', $id)->whereNull('q.revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        abort_unless($updated, 404, 'Quotation not found');

        return response()->json(['ok' => true]);
    }

    public function sendLine(Request $request, int $id): JsonResponse
    {
        $user = $this->staff();
        abort_if(CustomerAccess::isReadOnlyExecutive($user), 403, 'Executive role is read-only');
        $quote = $this->visibleQuotes($user)->where('q.id', $id)->whereNull('q.revoked_at')->first(['q.*']);
        abort_unless($quote, 404, 'Quotation not found');
        $lineUserId = $this->lineUserIdFor($quote);
        abort_unless($lineUserId, 422, 'ร้านนี้ยังไม่ได้ผูก LINE กับ POPSTAR Member');

        $url = $this->publicUrl($quote->share_token, $request);
        $total = number_format((float) $quote->total, 2);
        try {
            $res = Http::withToken(LineConfig::channelAccessToken())->acceptJson()->timeout(8)
                ->post('https://api.line.me/v2/bot/message/push', ['to' => $lineUserId, 'messages' => [[
                    'type' => 'flex',
                    'altText' => "ใบเสนอราคา {$quote->quote_no} ยอด {$total} บาท",
                    'contents' => [
                        'type' => 'bubble',
                        'body' => ['type' => 'box', 'layout' => 'vertical', 'spacing' => 'sm', 'contents' => [
                            ['type' => 'text', 'text' => 'ใบเสนอราคา', 'size' => 'xs', 'color' => '#2563EB', 'weight' => 'bold'],
                            ['type' => 'text', 'text' => $quote->quote_no, 'weight' => 'bold', 'size' => 'lg'],
                            ['type' => 'text', 'text' => $quote->customer_name, 'size' => 'sm', 'color' => '#555555', 'wrap' => true],
                            ['type' => 'text', 'text' => "฿{$total}", 'weight' => 'bold', 'size' => 'xxl', 'margin' => 'md'],
                            ['type' => 'text', 'text' => 'ยืนราคาถึง '.date('d/m/Y', strtotime((string) $quote->valid_until)), 'size' => 'xs', 'color' => '#888888'],
                        ]],
                        'footer' => ['type' => 'box', 'layout' => 'vertical', 'contents' => [
                            ['type' => 'button', 'style' => 'primary', 'color' => '#2563EB', 'action' => ['type' => 'uri', 'label' => 'เปิดใบเสนอราคา', 'uri' => $url]],
                        ]],
                    ],
                ]]]);
        } catch (Throwable $e) {
            abort(502, 'ส่ง LINE ไม่สำเร็จ: '.mb_substr($e->getMessage(), 0, 120));
        }
        abort_unless($res->successful(), 502, 'ส่ง LINE ไม่สำเร็จ (HTTP '.$res->status().')');

        return response()->json(['ok' => true]);
    }

    /**
     * Read-only page behind the share link; no login, no CRM navigation, never indexed.
     *
     * With ?embed=1 a signed-in staff member who can see the quote gets the same A4 page inside the CRM:
     * it is not counted as a customer view and stays readable after the quote expires or is cancelled.
     */
    public function publicView(Request $request, string $token): Response
    {
        $headers = ['X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'private, no-store'];
        $quote = strlen($token) === 40 ? DB::table('sales_quotations')->where('share_token', $token)->first() : null;
        $viewer = Auth::guard('staff')->user();
        $staffPreview = $quote && $viewer && $request->boolean('embed')
            && $this->visibleQuotes($viewer)->where('q.id', $quote->id)->exists();

        if (! $quote || (! $staffPreview && ($quote->revoked_at || now()->startOfDay()->gt($quote->valid_until)))) {
            return response()->view('quotations.unavailable', ['expired' => (bool) $quote], $quote ? 410 : 404, $headers);
        }

        if (! $staffPreview) {
            DB::table('sales_quotations')->where('id', $quote->id)->update([
                'view_count' => DB::raw('view_count + 1'),
                'first_viewed_at' => $quote->first_viewed_at ?? now(),
                'last_viewed_at' => now(),
            ]);
        }

        $staff = DB::table('staff_users')->where('id', $quote->staff_user_id)->first(['name']);

        return response()->view('quotations.show', [
            'quote' => $quote,
            'items' => DB::table('sales_quotation_items')->where('quotation_id', $quote->id)->orderBy('line_no')->get(),
            'company' => config('popstar.quotation'),
            'staffName' => $staff->name ?? '',
            'customerCode' => $quote->erp_customer_id ? DB::table('erp_customers')->where('id', $quote->erp_customer_id)->value('erp_customer_code') : null,
            'receipt' => $request->query('size') === '80',
            'embed' => $staffPreview,
        ], 200, $headers);
    }

    /**
     * Prices already include VAT, so the tax is backed out of the total for the printed breakdown.
     *
     * @return array{vat_rate: float, before_vat: float, vat: float, total_text: string}
     */
    public static function vatBreakdown(float $total): array
    {
        $rate = (float) config('popstar.quotation.vat_rate', 7);
        $vat = round($total * $rate / (100 + $rate), 2);

        return [
            'vat_rate' => $rate,
            'before_vat' => round($total - $vat, 2),
            'vat' => $vat,
            'total_text' => ThaiBahtText::convert($total),
        ];
    }

    /**
     * Serializes quote numbering until the surrounding transaction ends.
     * PostgreSQL rejects FOR UPDATE on an aggregate such as max(), so a transaction-scoped advisory lock is used instead.
     */
    private function lockQuoteNumbering(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(?)', [crc32('sales_quotations.quote_no')]);
        }
    }

    private function staff(): object
    {
        $user = Auth::guard('staff')->user();
        abort_unless($user, 401);

        return $user;
    }

    private function visibleQuotes(object $user): Builder
    {
        $query = DB::table('sales_quotations as q');

        return CustomerAccess::isManager($user) ? $query : $query->where('q.staff_user_id', $user->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(object $q, Request $request): array
    {
        $expired = now()->startOfDay()->gt($q->valid_until);

        return [
            'id' => (int) $q->id,
            'quote_no' => $q->quote_no,
            'customer_name' => $q->customer_name,
            'total' => (float) $q->total,
            'valid_until' => $q->valid_until,
            'status' => $q->revoked_at ? 'revoked' : ($expired ? 'expired' : 'active'),
            'view_count' => (int) $q->view_count,
            'last_viewed_at' => $q->last_viewed_at,
            'created_at' => $q->created_at,
            'share_url' => $this->publicUrl($q->share_token, $request),
            'embed_url' => '/api/q/'.$q->share_token.'?embed=1',
        ];
    }

    private function publicUrl(string $token, Request $request): string
    {
        $portal = parse_url((string) config('popstar.member_portal_url'));
        $origin = isset($portal['host']) ? ($portal['scheme'] ?? 'https').'://'.$portal['host'].(isset($portal['port']) ? ':'.$portal['port'] : '') : $request->getSchemeAndHttpHost();

        return $origin.'/api/q/'.$token;
    }

    private function lineUserIdFor(object $quote): ?string
    {
        if (! $quote->erp_customer_id) {
            return null;
        }

        return DB::table('member_line_accounts as la')
            ->join('member_erp_links as l', 'l.member_account_id', '=', 'la.member_account_id')
            ->where('l.erp_customer_id', $quote->erp_customer_id)
            ->where('l.verification_status', 'verified')
            ->where('la.binding_status', 'verified')
            ->whereNull('la.revoked_at')
            ->orderByDesc('la.id')
            ->value('la.line_user_id');
    }
}
