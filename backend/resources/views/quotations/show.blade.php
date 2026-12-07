@php
    $fmt = fn ($n) => number_format((float) $n, 2);
    $qty = fn ($n) => rtrim(rtrim(number_format((float) $n, 3), '0'), '.');
    $thaiDate = function ($d): string {
        $months = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
        $c = \Illuminate\Support\Carbon::parse($d)->timezone(config('app.timezone'));

        return $c->day.' '.$months[$c->month - 1].' '.($c->year + 543);
    };
    $companyName = $company['company_name'] ?: 'POPSTAR';
    $logo = $company['company_logo_url'] ?? null;
    $money = \App\Modules\Sales\QuotationController::vatBreakdown((float) $quote->total);
    $lineDiscounts = $items->sum(fn ($i) => (float) $i->line_discount);
    $fillerRows = $receipt ? 0 : max(0, 12 - $items->count());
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
body{margin:0;background:#d4d8de;font-family:'Sarabun','Noto Sans Thai',Tahoma,sans-serif;color:#111827;font-size:12.5px;line-height:1.45}
.bar{position:sticky;top:0;z-index:2;display:flex;gap:8px;justify-content:center;padding:10px 16px;background:#111827}
.bar button,.bar a{border:0;border-radius:8px;padding:9px 16px;font:inherit;font-size:14px;font-weight:700;cursor:pointer;text-decoration:none;background:#fff;color:#111827}
.bar .primary{background:#0284c7;color:#fff}
/* A4 portrait: 210 × 297 mm */
.page{background:#fff;width:210mm;min-height:297mm;margin:16px auto;padding:12mm 12mm 10mm;display:flex;flex-direction:column;box-shadow:0 6px 24px rgba(15,23,42,.2)}
.top{display:flex;justify-content:space-between;align-items:flex-start;gap:14px}
.company{display:flex;gap:12px;align-items:flex-start;min-width:0;flex:1}
.company img,.company svg{flex:none;max-height:60px;max-width:140px;object-fit:contain}
.cname{font-size:16px;font-weight:800}
.muted{color:#4b5563;font-size:11.5px}
.doc{border:1.5px solid #111827;border-radius:6px;min-width:62mm;text-align:center}
.doc h1{margin:0;padding:6px 10px 2px;font-size:20px;font-weight:800;letter-spacing:.02em}
.doc .en{font-size:12px;font-weight:700;letter-spacing:.18em;padding-bottom:6px;border-bottom:1.5px solid #111827}
.doc table{margin:0;width:100%;border-collapse:collapse;font-size:11.5px}
.doc td{border:0;padding:3px 10px;text-align:left}
.doc td:first-child{color:#4b5563;white-space:nowrap}
.doc td:last-child{text-align:right;font-weight:700}
.parties{display:grid;grid-template-columns:1.4fr 1fr;gap:0;margin-top:5mm;border:1px solid #111827;border-radius:6px;overflow:hidden}
.parties > div{padding:7px 10px}
.parties > div + div{border-left:1px solid #111827}
.label{font-size:11px;color:#4b5563}
.cust{font-size:13.5px;font-weight:700}
table.items{width:100%;border-collapse:collapse;margin-top:4mm;border:1px solid #111827}
.items th{background:#f1f5f9;font-weight:700;font-size:11px;line-height:1.25;padding:5px 6px;border:1px solid #111827;text-align:center}
.items th small{display:block;font-weight:600;color:#4b5563;font-size:9.5px}
.items td{padding:4px 6px;border-left:1px solid #111827;border-right:1px solid #111827;vertical-align:top;font-size:12px}
.items tbody tr.filler td{height:7mm}
.r{text-align:right;white-space:nowrap}.c{text-align:center}.b{font-weight:700}
.bottom{display:grid;grid-template-columns:1fr 74mm;border:1px solid #111827;border-top:0}
.words{padding:6px 10px;border-right:1px solid #111827}
.words .text{background:#f1f5f9;border-radius:4px;padding:5px 8px;font-weight:700;text-align:center;margin:3px 0 6px}
.sums{width:100%;border-collapse:collapse}
.sums td{padding:4px 8px;border-bottom:1px solid #d1d5db;font-size:12px}
.sums td:first-child small{display:block;color:#4b5563;font-size:9.5px;line-height:1.1}
.sums td:last-child{text-align:right;white-space:nowrap;font-weight:600}
.sums tr.grand td{background:#111827;color:#fff;font-weight:800;font-size:13.5px;border-bottom:0}
.sums tr.grand small{color:#d1d5db !important}
.terms{margin-top:4mm;font-size:11.5px}
.terms ol{margin:2px 0 0;padding-left:18px}
.sign{display:grid;grid-template-columns:1fr 1fr;gap:10mm;margin-top:auto;padding-top:10mm}
.sign > div{border:1px solid #111827;border-radius:6px;padding:8px 10px 6px;text-align:center;font-size:11.5px}
.sign .line{border-bottom:1px dotted #111827;height:14mm;margin-bottom:4px}
.sign .who{font-weight:700}
.sign .date{display:flex;justify-content:space-between;margin-top:6px;color:#4b5563}
.foot{margin-top:4mm;text-align:center;font-size:10px;color:#6b7280}
@media screen and (max-width:820px){body{background:#fff}.page{width:auto;min-height:0;margin:0;padding:14px;box-shadow:none}.top{flex-direction:column}.doc{width:100%;min-width:0}.parties,.bottom{grid-template-columns:1fr}.parties > div + div{border-left:0;border-top:1px solid #111827}.words{border-right:0;border-bottom:1px solid #111827}.wrap{overflow-x:auto}.items th{width:auto !important}.hide-sm{display:none}.items tbody tr.filler{display:none}}
@media print{body{background:#fff}.bar{display:none}.page{width:auto;min-height:277mm;margin:0;padding:0;box-shadow:none}@page{size:A4 portrait;margin:10mm}.items th,.words .text,.sums tr.grand td{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
@if ($embed ?? false)
.bar{display:none}body{background:#e5e7eb;padding:10px 0}.page{margin:0 auto}
@media screen and (max-width:820px){body{background:#fff;padding:0}}
@endif
@if ($receipt)
.page{width:80mm;min-height:0;padding:4mm;font-size:12px}.top{flex-direction:column;align-items:center;text-align:center}.company{flex-direction:column;align-items:center}
.doc{width:100%;min-width:0}.parties,.bottom{grid-template-columns:1fr}.parties > div + div{border-left:0;border-top:1px solid #111827}.words{border-right:0;border-bottom:1px solid #111827}
.items th{width:auto !important}.hide-sm,.sign,.terms,.foot{display:none}
@media print{.page{width:auto;padding:0}@page{size:80mm auto;margin:3mm}}
@endif
</style>
</head>
<body>
@unless ($embed ?? false)
<div class="bar">
    <button class="primary" onclick="window.print()">🖨 พิมพ์ / บันทึก PDF</button>
    @if ($receipt)<a href="?">ขนาด A4</a>@else<a href="?size=80">ใบเล็ก 80mm</a>@endif
</div>
@endunless

<div class="page">
    <div class="top">
        <div class="company">
            @if ($logo)
                <img src="{{ $logo }}" alt="">
            @else
                <svg width="56" height="56" viewBox="0 0 64 64" aria-hidden="true"><defs><linearGradient id="lg" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#19b7e8"/><stop offset="1" stop-color="#1256bd"/></linearGradient></defs><rect x="2" y="2" width="60" height="60" rx="17" fill="url(#lg)"/><path fill="#fff" d="M18 15h16c9 0 14 4.4 14 12.3S43 40 34 40h-6v10H18zm10 8v9h5.4c3.4 0 5.3-1.6 5.3-4.5S36.8 23 33.4 23z"/><path fill="#ffd45a" d="m49 9 1.5 3.1 3.5.5-2.5 2.4.6 3.4-3.1-1.6-3.1 1.6.6-3.4-2.5-2.4 3.5-.5z"/></svg>
            @endif
            <div>
                <div class="cname">{{ $companyName }}</div>
                @if ($company['company_address'])<div class="muted">{{ $company['company_address'] }}</div>@endif
                @if ($company['company_phone'])<div class="muted">โทร / Tel. {{ $company['company_phone'] }}</div>@endif
                @if ($company['company_tax_id'])<div class="muted">เลขประจำตัวผู้เสียภาษี / Tax ID {{ $company['company_tax_id'] }}</div>@endif
            </div>
        </div>
        <div class="doc">
            <h1>ใบเสนอราคา</h1>
            <div class="en">QUOTATION</div>
            <table>
                <tr><td>เลขที่ / No.</td><td>{{ $quote->quote_no }}</td></tr>
                <tr><td>วันที่ / Date</td><td>{{ $thaiDate($quote->created_at) }}</td></tr>
                <tr><td>ยืนราคาถึง / Valid until</td><td>{{ $thaiDate($quote->valid_until) }}</td></tr>
            </table>
        </div>
    </div>

    <div class="parties">
        <div>
            <div class="label">ลูกค้า / Customer</div>
            <div class="cust">{{ $quote->customer_name }}@if ($customerCode) <span class="muted">({{ $customerCode }})</span>@endif</div>
            @if ($quote->customer_address)<div class="muted">{{ $quote->customer_address }}</div>@endif
            @if ($quote->customer_phone)<div class="muted">โทร / Tel. {{ $quote->customer_phone }}</div>@endif
        </div>
        <div>
            <div class="label">พนักงานขาย / Salesperson</div>
            <div class="b">{{ $staffName ?: '-' }}</div>
            <div class="label" style="margin-top:4px">เงื่อนไขราคา / Price terms</div>
            <div>ราคารวมภาษีมูลค่าเพิ่มแล้ว</div>
        </div>
    </div>

    <div class="wrap">
        <table class="items">
            <thead>
                <tr>
                    <th style="width:9mm">ลำดับ<small>No.</small></th>
                    <th class="hide-sm" style="width:22mm">รหัสสินค้า<small>Code</small></th>
                    <th>รายการ<small>Description</small></th>
                    <th style="width:16mm">จำนวน<small>Qty</small></th>
                    <th class="hide-sm" style="width:16mm">หน่วย<small>Unit</small></th>
                    <th style="width:22mm">ราคา/หน่วย<small>Unit Price</small></th>
                    @if ($lineDiscounts > 0)<th class="hide-sm" style="width:17mm">ส่วนลด<small>Disc.</small></th>@endif
                    <th style="width:25mm">จำนวนเงิน<small>Amount</small></th>
                </tr>
            </thead>
            <tbody>
            @foreach ($items as $item)
                <tr>
                    <td class="c">{{ $item->line_no }}</td>
                    <td class="hide-sm">{{ $item->erp_product_code ?: '-' }}</td>
                    <td>{{ $item->product_name }}</td>
                    <td class="r">{{ $qty($item->qty) }}</td>
                    <td class="c hide-sm">{{ $item->unit ?: '-' }}</td>
                    <td class="r">{{ $fmt($item->unit_price) }}</td>
                    @if ($lineDiscounts > 0)<td class="r hide-sm">{{ (float) $item->line_discount > 0 ? $fmt($item->line_discount) : '-' }}</td>@endif
                    <td class="r b">{{ $fmt($item->amount) }}</td>
                </tr>
            @endforeach
            @for ($i = 0; $i < $fillerRows; $i++)
                <tr class="filler"><td></td><td class="hide-sm"></td><td></td><td></td><td class="hide-sm"></td><td></td>@if ($lineDiscounts > 0)<td class="hide-sm"></td>@endif<td></td></tr>
            @endfor
            </tbody>
        </table>
    </div>

    <div class="bottom">
        <div class="words">
            <div class="label">จำนวนเงินตัวอักษร / Amount in words</div>
            <div class="text">({{ $money['total_text'] }})</div>
            @if ($quote->note)
                <div class="label">หมายเหตุ / Remarks</div>
                <div>{!! nl2br(e($quote->note)) !!}</div>
            @endif
        </div>
        <table class="sums">
            <tr><td>รวมเงิน<small>Subtotal</small></td><td>{{ $fmt($quote->subtotal) }}</td></tr>
            @if ((float) $quote->discount > 0)
                <tr><td>ส่วนลด<small>Discount</small></td><td>-{{ $fmt($quote->discount) }}</td></tr>
            @endif
            <tr><td>มูลค่าก่อนภาษี<small>Amount before VAT</small></td><td>{{ $fmt($money['before_vat']) }}</td></tr>
            <tr><td>ภาษีมูลค่าเพิ่ม {{ rtrim(rtrim(number_format($money['vat_rate'], 2), '0'), '.') }}%<small>VAT</small></td><td>{{ $fmt($money['vat']) }}</td></tr>
            <tr class="grand"><td>จำนวนเงินรวมทั้งสิ้น<small>Grand Total</small></td><td>฿{{ $fmt($quote->total) }}</td></tr>
        </table>
    </div>

    <div class="terms">
        <b>เงื่อนไข / Terms</b>
        <ol>
            <li>ราคาข้างต้นรวมภาษีมูลค่าเพิ่มแล้ว</li>
            <li>ใบเสนอราคานี้มีผลถึงวันที่ {{ $thaiDate($quote->valid_until) }}</li>
            <li>กรุณาลงนามอนุมัติและส่งกลับเพื่อยืนยันการสั่งซื้อ</li>
        </ol>
    </div>

    <div class="sign">
        <div>
            <div class="line"></div>
            <div class="who">ผู้เสนอราคา / Quoted by</div>
            <div>{{ $staffName ?: '' }}</div>
            <div class="date"><span>วันที่ / Date</span><span>____/____/______</span></div>
        </div>
        <div>
            <div class="line"></div>
            <div class="who">ผู้อนุมัติสั่งซื้อ / Accepted by</div>
            <div>(ลูกค้า / Customer)</div>
            <div class="date"><span>วันที่ / Date</span><span>____/____/______</span></div>
        </div>
    </div>
    <div class="foot">{{ $companyName }} · ใบเสนอราคา {{ $quote->quote_no }}</div>
</div>
</body>
</html>
