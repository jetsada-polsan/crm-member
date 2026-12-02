@php
    $fmt = fn ($n) => number_format((float) $n, 2);
    $thaiDate = function ($d): string {
        $months = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
        $c = \Illuminate\Support\Carbon::parse($d)->timezone(config('app.timezone'));

        return $c->day.' '.$months[$c->month - 1].' '.($c->year + 543);
    };
    $created = \Illuminate\Support\Carbon::parse($quote->created_at)->timezone(config('app.timezone'));
    $companyName = $company['company_name'] ?: 'POPSTAR';
@endphp
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>ใบเสนอราคา {{ $quote->quote_no }} - {{ $companyName }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Sarabun:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#e5e7eb;font-family:'Sarabun','Noto Sans Thai',Tahoma,sans-serif;color:#0f172a;font-size:13px}
.bar{position:sticky;top:0;z-index:2;display:flex;gap:8px;justify-content:center;padding:10px 16px;background:#0f172a}
.bar button,.bar a{border:0;border-radius:8px;padding:9px 16px;font:inherit;font-size:14px;font-weight:700;cursor:pointer;text-decoration:none;background:#fff;color:#0f172a}
.bar .primary{background:#0284c7;color:#fff}
.page{background:#fff;width:210mm;min-height:297mm;margin:16px auto;padding:12mm;box-shadow:0 6px 24px rgba(15,23,42,.18)}
.run{display:flex;align-items:center;justify-content:space-between;gap:12px;border-bottom:2px solid #0f172a;padding-bottom:6px;margin-bottom:10mm;font-size:11px;font-weight:600}
.run .mini{display:flex;align-items:center;gap:6px;font-weight:800;font-size:13px}
.logo{flex:none}
.head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;border:1.5px solid #0f172a;padding:10px 12px}
.company{display:flex;gap:10px;align-items:flex-start;min-width:0}
.cname{font-size:15px;font-weight:800}
.muted{color:#475569;font-size:11.5px;line-height:1.5}
.title{text-align:right;font-size:12px;line-height:1.55;white-space:nowrap}
.title h1{margin:0 0 2px;font-size:22px;font-weight:800}
.to{padding:10px 0 8px;border-bottom:1px solid #cbd5e1;font-size:13px}
table{width:100%;border-collapse:collapse;margin-top:8px}
th{font-weight:700;font-size:11.5px;text-align:left;padding:6px 6px;border-top:1px solid #0f172a;border-bottom:1px solid #0f172a;white-space:nowrap}
td{padding:6px;border-bottom:1px solid #e2e8f0;vertical-align:top;font-size:12px}
.r{text-align:right;white-space:nowrap}.c{text-align:center}.b{font-weight:700}
tfoot td{border-bottom:0;font-weight:700}
.total td{border-top:1px solid #0f172a;border-bottom:2px solid #0f172a;font-size:13.5px;font-weight:800}
.total td:last-child{color:#16a34a;font-size:15px}
.note{margin-top:10px;font-size:12px}
.sign{display:flex;justify-content:space-around;margin-top:22mm;text-align:center;font-size:12px}
.sign div{width:38%;border-top:1px dashed #64748b;padding-top:6px}
@media (max-width:820px){body{background:#fff}.page{width:auto;min-height:0;margin:0;padding:16px;box-shadow:none}.head{flex-direction:column}.title{text-align:left}.wrap{overflow-x:auto}}
@media print{body{background:#fff}.bar{display:none}.page{width:auto;min-height:0;margin:0;padding:0;box-shadow:none}@page{size:A4 portrait;margin:10mm}th,.total td{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
@if ($receipt)
.page{width:80mm;min-height:0;padding:4mm;font-size:12px}.run{display:none}.head{display:block;border:0;border-bottom:1px dashed #000;padding:0 0 6px;text-align:center}
.company{justify-content:center}.title{text-align:center}.hide-sm{display:none}.sign{display:none}
@media print{.page{width:auto;padding:0}@page{size:80mm auto;margin:3mm}}
@endif
</style>
</head>
<body>
<div class="bar">
    <button class="primary" onclick="window.print()">🖨 พิมพ์ / บันทึก PDF</button>
    @if ($receipt)<a href="?">ขนาด A4</a>@else<a href="?size=80">ใบเล็ก 80mm</a>@endif
</div>

<div class="page">
    <div class="run">
        <span class="mini">
            @if ($company['company_logo_url'] ?? null)<img class="logo" src="{{ $company['company_logo_url'] }}" alt="" style="height:22px;max-width:70px;object-fit:contain">@else<svg class="logo" width="22" height="22" viewBox="0 0 64 64" aria-hidden="true"><defs><linearGradient id="lg1" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#19b7e8"/><stop offset="1" stop-color="#1256bd"/></linearGradient></defs><rect x="2" y="2" width="60" height="60" rx="17" fill="url(#lg1)"/><path fill="#fff" d="M18 15h16c9 0 14 4.4 14 12.3S43 40 34 40h-6v10H18zm10 8v9h5.4c3.4 0 5.3-1.6 5.3-4.5S36.8 23 33.4 23z"/><path fill="#ffd45a" d="m49 9 1.5 3.1 3.5.5-2.5 2.4.6 3.4-3.1-1.6-3.1 1.6.6-3.4-2.5-2.4 3.5-.5z"/></svg>@endif
            {{ $companyName }}
        </span>
        <span>ใบเสนอราคา {{ $quote->quote_no }} · {{ $created->format('d/m/Y H:i') }}</span>
    </div>

    <div class="head">
        <div class="company">
            @if ($company['company_logo_url'] ?? null)<img class="logo" src="{{ $company['company_logo_url'] }}" alt="" style="max-height:56px;max-width:150px;object-fit:contain">@else<svg class="logo" width="54" height="54" viewBox="0 0 64 64" aria-hidden="true"><defs><linearGradient id="lg2" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#19b7e8"/><stop offset="1" stop-color="#1256bd"/></linearGradient></defs><rect x="2" y="2" width="60" height="60" rx="17" fill="url(#lg2)"/><path fill="#fff" d="M18 15h16c9 0 14 4.4 14 12.3S43 40 34 40h-6v10H18zm10 8v9h5.4c3.4 0 5.3-1.6 5.3-4.5S36.8 23 33.4 23z"/><path fill="#ffd45a" d="m49 9 1.5 3.1 3.5.5-2.5 2.4.6 3.4-3.1-1.6-3.1 1.6.6-3.4-2.5-2.4 3.5-.5z"/></svg>@endif
            <div>
                <div class="cname">{{ $companyName }}</div>
                @if ($company['company_address'])<div class="muted">{{ $company['company_address'] }}</div>@endif
                @if ($company['company_tax_id'] || $company['company_phone'])
                    <div class="muted">
                        @if ($company['company_tax_id'])เลขประจำตัวผู้เสียภาษี {{ $company['company_tax_id'] }}@endif
                        @if ($company['company_tax_id'] && $company['company_phone']) · @endif
                        @if ($company['company_phone'])โทร {{ $company['company_phone'] }}@endif
                    </div>
                @endif
            </div>
        </div>
        <div class="title">
            <h1>ใบเสนอราคา</h1>
            <div>เลขที่: <b>{{ $quote->quote_no }}</b></div>
            <div>วันที่: {{ $thaiDate($quote->created_at) }}</div>
            <div>ยืนราคาถึง: {{ $thaiDate($quote->valid_until) }}</div>
        </div>
    </div>

    <div class="to">
        <div><b>เรียน:</b> {{ $quote->customer_name }}@if ($customerCode) ({{ $customerCode }})@endif</div>
        @if ($quote->customer_address)<div class="muted">{{ $quote->customer_address }}</div>@endif
        @if ($quote->customer_phone)<div class="muted">โทร {{ $quote->customer_phone }}</div>@endif
        @if ($staffName)<div class="muted">พนักงานขาย: {{ $staffName }}</div>@endif
    </div>

    <div class="wrap">
        <table>
            <thead>
                <tr>
                    <th class="c hide-sm">ลำดับ</th>
                    <th class="hide-sm">รหัส</th>
                    <th>รายการ</th>
                    <th class="hide-sm">หน่วย</th>
                    <th class="r">จำนวน</th>
                    <th class="r">ราคา/หน่วย</th>
                    <th class="r">จำนวนเงิน</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($items as $item)
                <tr>
                    <td class="c hide-sm">{{ $item->line_no }}</td>
                    <td class="b hide-sm">{{ $item->erp_product_code ?: '-' }}</td>
                    <td>{{ $item->product_name }}@if ((float) $item->line_discount > 0)<div class="muted">ส่วนลด {{ $fmt($item->line_discount) }}</div>@endif</td>
                    <td class="hide-sm">{{ $item->unit ?: '-' }}</td>
                    <td class="r">{{ $fmt($item->qty) }}</td>
                    <td class="r">{{ $fmt($item->unit_price) }}</td>
                    <td class="r b">{{ $fmt($item->amount) }}</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot>
                @if ((float) $quote->discount > 0)
                    <tr><td colspan="6" class="r">ส่วนลดท้ายบิล</td><td class="r">-{{ $fmt($quote->discount) }}</td></tr>
                @endif
                <tr class="total"><td colspan="6" class="r">รวมทั้งสิ้น (ราคานี้รวม VAT แล้ว)</td><td class="r">฿{{ $fmt($quote->total) }}</td></tr>
            </tfoot>
        </table>
    </div>

    @if ($quote->note)<div class="note">หมายเหตุ: {!! nl2br(e($quote->note)) !!}</div>@endif

    <div class="sign"><div>ผู้เสนอราคา</div><div>ผู้อนุมัติสั่งซื้อ (ลูกค้า)</div></div>
</div>
</body>
</html>
