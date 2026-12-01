@php
    $fmt = fn ($n) => number_format((float) $n, 2);
    $total = (float) $quote->total;
    $vat = round($total * $company['vat_rate'] / (100 + $company['vat_rate']), 2);
    $thaiDate = function ($d): string {
        $c = \Illuminate\Support\Carbon::parse($d)->timezone(config('app.timezone'));

        return $c->format('d/m/').($c->year + 543);
    };
@endphp
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>ใบเสนอราคา {{ $quote->quote_no }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Thai:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#f3f7fb;font-family:'IBM Plex Sans Thai','Noto Sans Thai',Tahoma,sans-serif;color:#1d3b52;font-size:14px}
.bar{position:sticky;top:0;display:flex;gap:8px;justify-content:center;padding:10px 16px;background:#0f172a}
.bar button,.bar a{border:0;border-radius:10px;padding:10px 16px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none;background:#fff;color:#0f172a}
.bar .primary{background:linear-gradient(135deg,#1a9bdc,#20a67a);color:#fff}
.sheet{background:#fff;margin:16px auto;max-width:210mm;padding:28px;border-radius:12px;border:1px solid #dbe7ef;box-shadow:0 12px 34px rgba(29,59,82,.08)}
.head{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;border-bottom:2px solid #1d3b52;padding-bottom:14px}
.brand{font-size:20px;font-weight:700;color:#1585c0;letter-spacing:.03em}
.muted{color:#627481;font-size:12px;line-height:1.5}
.title{text-align:right}.title h1{margin:0;font-size:22px}
.meta{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:16px 0}
.box{background:#f7fbfe;border:1px solid #dbe7ef;border-radius:10px;padding:10px 12px}
.box b{display:block;font-size:12px;color:#627481;font-weight:600}
table{width:100%;border-collapse:collapse}
th{background:#f7fbfe;color:#627481;font-weight:600;padding:9px 8px;font-size:12.5px;border-top:1px solid #dbe7ef;border-bottom:1px solid #dbe7ef;white-space:nowrap}
td{padding:9px 8px;border-bottom:1px solid #dbe7ef;vertical-align:top}
.code{font-family:ui-monospace,Consolas,monospace;font-size:11.5px;font-weight:600;color:#147db5;background:#eef4f9;border:1px solid #d6e6f2;border-radius:6px;padding:1px 6px;white-space:nowrap}
.r{text-align:right;white-space:nowrap}.c{text-align:center}
.sum{margin-left:auto;width:min(100%,300px);margin-top:12px}
.sum div{display:flex;justify-content:space-between;padding:4px 0}
.sum .grand{border-top:2px solid #1d3b52;margin-top:4px;padding-top:8px;font-size:18px;font-weight:700}
.sum .grand span:last-child{color:#168a65}
.note{margin-top:16px}
.sign{display:flex;justify-content:space-around;margin-top:48px;text-align:center}
.sign div{width:40%;border-top:1px dotted #64748b;padding-top:6px}
@media (max-width:600px){.sheet{margin:0;border-radius:0;padding:16px}.meta{grid-template-columns:1fr}.title{text-align:left}.hide-sm{display:none}}
@media print{.bar{display:none}body{background:#fff}.sheet{margin:0;padding:0;max-width:none;border-radius:0}th{-webkit-print-color-adjust:exact;print-color-adjust:exact}@page{size:A4;margin:12mm}}
@if ($receipt)
.sheet{max-width:80mm;padding:8px;font-size:12px}.head{display:block;text-align:center;border-bottom:1px dashed #000}.title{text-align:center}
.meta{grid-template-columns:1fr;gap:4px}.box{background:none;padding:0}.hide-sm{display:none}th{background:none;color:#000;border-bottom:1px dashed #000}
.sum{width:100%}.sign{display:none}
@media print{.sheet{max-width:none}@page{size:80mm auto;margin:3mm}}
@endif
</style>
</head>
<body>
<div class="bar">
    <button class="primary" onclick="window.print()">พิมพ์ / บันทึก PDF</button>
    @if ($receipt)<a href="?">ขนาด A4</a>@else<a href="?size=80">ใบเล็ก 80mm</a>@endif
</div>
<div class="sheet">
    <div class="head">
        <div>
            <div class="brand">{{ $company['company_name'] }}</div>
            <div class="muted">
                @if ($company['company_address']){{ $company['company_address'] }}<br>@endif
                @if ($company['company_tax_id'])เลขประจำตัวผู้เสียภาษี {{ $company['company_tax_id'] }}<br>@endif
                @if ($company['company_phone'])โทร {{ $company['company_phone'] }}@endif
            </div>
        </div>
        <div class="title">
            <h1>ใบเสนอราคา</h1>
            <div class="muted">QUOTATION</div>
        </div>
    </div>
    <div class="meta">
        <div class="box"><b>เรียน</b>{{ $quote->customer_name }}@if ($customerCode) <span class="code">{{ $customerCode }}</span>@endif
            @if ($quote->customer_phone)<br>โทร {{ $quote->customer_phone }}@endif
            @if ($quote->customer_address)<br><span class="muted">{{ $quote->customer_address }}</span>@endif
        </div>
        <div class="box"><b>เลขที่</b>{{ $quote->quote_no }}<br>
            วันที่ {{ $thaiDate($quote->created_at) }} · ยืนราคาถึง {{ $thaiDate($quote->valid_until) }}
            @if ($staffName)<br>พนักงานขาย {{ $staffName }}@endif
        </div>
    </div>
    <table>
        <thead><tr><th class="c hide-sm">#</th><th style="text-align:left" class="hide-sm">รหัส</th><th style="text-align:left">รายการ</th><th class="r">จำนวน</th><th class="r">ราคา/หน่วย</th><th class="r">รวม</th></tr></thead>
        <tbody>
        @foreach ($items as $item)
            <tr>
                <td class="c hide-sm">{{ $item->line_no }}</td>
                <td class="hide-sm">@if ($item->erp_product_code)<span class="code">{{ $item->erp_product_code }}</span>@endif</td>
                <td>{{ $item->product_name }}@if ((float) $item->line_discount > 0)<br><span class="muted">ส่วนลด {{ $fmt($item->line_discount) }}</span>@endif</td>
                <td class="r">{{ rtrim(rtrim(number_format((float) $item->qty, 3), '0'), '.') }} {{ $item->unit }}</td>
                <td class="r">{{ $fmt($item->unit_price) }}</td>
                <td class="r">{{ $fmt($item->amount) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <div class="sum">
        <div><span>รวมเป็นเงิน</span><span>{{ $fmt($quote->subtotal) }}</span></div>
        @if ((float) $quote->discount > 0)<div><span>ส่วนลด</span><span>-{{ $fmt($quote->discount) }}</span></div>@endif
        <div class="muted"><span>มูลค่าก่อน VAT</span><span>{{ $fmt($total - $vat) }}</span></div>
        <div class="muted"><span>VAT {{ $company['vat_rate'] }}%</span><span>{{ $fmt($vat) }}</span></div>
        <div class="grand"><span>ยอดสุทธิ</span><span>฿{{ $fmt($total) }}</span></div>
        <div class="muted">ราคานี้รวม VAT แล้ว</div>
    </div>
    @if ($quote->note)<div class="note box"><b>หมายเหตุ</b>{!! nl2br(e($quote->note)) !!}</div>@endif
    <div class="sign"><div>ผู้เสนอราคา</div><div>ผู้อนุมัติสั่งซื้อ (ลูกค้า)</div></div>
</div>
</body>
</html>
