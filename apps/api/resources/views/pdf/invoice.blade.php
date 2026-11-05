@php
    /** Amount isolated left-to-right; SAR uses the Saudi Riyal sign, other currencies their code. */
    $amount = fn (array $m) => '<bdi class="amt" dir="ltr">'.($m['currency'] === 'SAR' ? '<span class="riyal">&#x20C1;</span>' : e($m['currency']).' ').e($m['amount']).'</bdi>';
    $label = fn (string $ar, string $en) => '<span class="lbl"><span class="ar">'.e($ar).'</span><span class="en"><bdi>'.e($en).'</bdi></span></span>';
@endphp
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<title>{{ $title['en'] }} {{ $number }}</title>
<style>
    @font-face { font-family: 'Plex Arabic'; font-weight: 400; src: url({{ $fonts['arabic400'] }}) format('woff2'); unicode-range: U+0600-06FF, U+0750-077F, U+0870-088E, U+0890-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
    @font-face { font-family: 'Plex Arabic'; font-weight: 600; src: url({{ $fonts['arabic600'] }}) format('woff2'); unicode-range: U+0600-06FF, U+0750-077F, U+0870-088E, U+0890-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
    @font-face { font-family: 'Plex Arabic'; font-weight: 400; src: url({{ $fonts['latin400'] }}) format('woff2'); unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD; }
    @font-face { font-family: 'Plex Arabic'; font-weight: 600; src: url({{ $fonts['latin600'] }}) format('woff2'); unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD; }
    @font-face { font-family: 'Riyal'; src: url({{ $fonts['riyal'] }}) format('woff2'); unicode-range: U+20C1; }

    @page { size: A4; margin: 14mm 13mm 16mm; }
    * { box-sizing: border-box; }
    html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    body { margin: 0; font-family: 'Riyal', 'Plex Arabic', sans-serif; font-size: 9pt; line-height: 1.45; color: #1f2420; font-variant-numeric: tabular-nums; }
    .riyal { font-family: 'Riyal'; font-weight: 400; margin-inline-end: 1px; }
    .amt { white-space: nowrap; }
    .num { direction: ltr; unicode-bidi: isolate; }
    .muted { color: #6b706a; }

    .lbl { display: block; }
    .lbl .ar { display: block; font-weight: 600; color: #3c423d; }
    .lbl .en { display: block; font-size: 7pt; color: #7d827c; letter-spacing: .01em; }

    header { display: flex; justify-content: space-between; align-items: flex-start; gap: 10mm; padding-bottom: 5mm; border-bottom: 2px solid #11533f; }
    .seller-name { font-size: 15pt; font-weight: 600; color: #11533f; line-height: 1.25; margin: 0; }
    .seller-name-en { font-size: 10pt; color: #3c423d; margin-top: 1mm; }
    .seller-ids { margin-top: 2.5mm; font-size: 8pt; color: #3c423d; }
    .seller-ids div { margin-top: .6mm; }
    .doc { text-align: end; display: flex; gap: 5mm; align-items: flex-start; }
    .doc h1 { margin: 0; font-size: 17pt; font-weight: 600; line-height: 1.2; }
    .doc .title-en { font-size: 10pt; color: #6b706a; margin-top: .5mm; }
    .qr { width: 30mm; height: 30mm; border: 1px solid #dfe2dc; padding: 1mm; border-radius: 1.5mm; background: #fff; }
    .qr svg { width: 100%; height: 100%; display: block; }

    .notice { margin-top: 4mm; padding: 2.2mm 3.5mm; border: 1px solid #d9b45a; background: #fbf4e2; border-radius: 1.5mm; color: #5f4a12; }
    .notice .en { font-size: 7.5pt; color: #7a6223; }

    .meta { display: grid; grid-template-columns: repeat(4, 1fr); margin-top: 5mm; border: 1px solid #dfe2dc; border-radius: 1.5mm; }
    .meta > div { padding: 2.4mm 3mm; border-inline-start: 1px solid #dfe2dc; }
    .meta > div:first-child { border-inline-start: 0; }
    .meta .v { margin-top: 1mm; font-weight: 600; }
    .meta .v small { display: block; font-weight: 400; color: #6b706a; font-size: 7.5pt; }

    .parties { display: grid; grid-template-columns: 1fr 1fr; gap: 4mm; margin-top: 4mm; }
    .party { border: 1px solid #dfe2dc; border-radius: 1.5mm; padding: 3mm 3.5mm; }
    .party h2 { margin: 0 0 1.5mm; font-size: 9pt; display: flex; justify-content: space-between; align-items: baseline; border-bottom: 1px solid #edefe9; padding-bottom: 1.5mm; }
    .party h2 .en { font-weight: 400; color: #7d827c; font-size: 7.5pt; }
    .party .name { font-weight: 600; font-size: 10pt; }
    .party dl { margin: 1.5mm 0 0; display: grid; grid-template-columns: auto 1fr; gap: .6mm 3mm; font-size: 8pt; }
    .party dt { color: #6b706a; }
    .party dd { margin: 0; }

    .refs { margin-top: 4mm; border: 1px solid #dfe2dc; border-radius: 1.5mm; padding: 2.4mm 3.5mm; font-size: 8.5pt; }

    table { width: 100%; border-collapse: collapse; }
    .lines { margin-top: 5mm; }
    .lines th { background: #11533f; color: #fff; font-weight: 600; padding: 1.8mm 1.6mm; text-align: start; vertical-align: bottom; font-size: 8pt; }
    .lines th .en { display: block; font-weight: 400; font-size: 6.5pt; color: #cfe3da; }
    .lines td { padding: 2mm 1.6mm; border-bottom: 1px solid #e6e8e2; vertical-align: top; }
    .lines tr { break-inside: avoid; }
    .lines .n, .lines th.n { text-align: end; white-space: nowrap; }
    .lines .item-en { color: #6b706a; font-size: 7.5pt; }
    .lines tbody tr:nth-child(even) td { background: #f7f8f5; }

    .bottom { display: grid; grid-template-columns: 1fr 78mm; gap: 6mm; margin-top: 5mm; align-items: start; break-inside: avoid; }
    .vat th { text-align: start; font-weight: 600; padding: 1.5mm 1.6mm; border-bottom: 1px solid #c9cdc6; font-size: 8pt; }
    .vat th .en { display: block; font-weight: 400; font-size: 6.5pt; color: #7d827c; }
    .vat td { padding: 1.6mm; border-bottom: 1px solid #edefe9; font-size: 8pt; }
    .vat .n, .vat th.n { text-align: end; }
    .totals td { padding: 1.9mm 2.5mm; border-bottom: 1px solid #edefe9; }
    .totals td.n { text-align: end; white-space: nowrap; font-weight: 600; }
    .totals tr.strong td { background: #11533f; color: #fff; border-bottom: 0; font-size: 10.5pt; }
    .totals tr.strong .lbl .ar { color: #fff; }
    .totals tr.strong .lbl .en { color: #cfe3da; }

    footer { margin-top: 7mm; padding-top: 2.5mm; border-top: 1px solid #dfe2dc; display: flex; justify-content: space-between; font-size: 7pt; color: #7d827c; }
</style>
</head>
<body>

<header>
    <div>
        <p class="seller-name">{{ $seller['nameAr'] ?: $seller['name'] }}</p>
        @if ($seller['nameAr'] && $seller['nameAr'] !== $seller['name'])
            <div class="seller-name-en" dir="ltr" style="text-align: right">{{ $seller['name'] }}</div>
        @endif
        <div class="seller-ids">
            @if ($seller['vat'])<div>الرقم الضريبي · <bdi>VAT No.</bdi> <b class="num">{{ $seller['vat'] }}</b></div>@endif
            @if ($seller['cr'])<div>السجل التجاري · <bdi>CR No.</bdi> <b class="num">{{ $seller['cr'] }}</b></div>@endif
        </div>
    </div>
    <div class="doc">
        <div>
            <h1>{{ $title['ar'] }}</h1>
            <div class="title-en">{{ $title['en'] }}</div>
        </div>
        <div class="qr">{!! $qrSvg !!}</div>
    </div>
</header>

@foreach ($notices as $notice)
    <div class="notice"><b>{{ $notice['ar'] }}</b><div class="en"><bdi>{{ $notice['en'] }}</bdi></div></div>
@endforeach

<section class="meta">
    <div>{!! $label('رقم المستند', 'Document number') !!}<div class="v num">{{ $number }}</div></div>
    <div>{!! $label('تاريخ الإصدار', 'Issue date') !!}<div class="v"><span class="num">{{ $issue['date'] }}</span>@if ($issue['hijri'])<small>{{ $issue['hijri'] }}</small>@endif</div></div>
    <div>{!! $label('وقت الإصدار', 'Issue time') !!}<div class="v num">{{ $issue['time'] }}</div></div>
    <div>{!! $label('تاريخ التوريد', 'Supply date') !!}<div class="v num">{{ $supplyDate ?? '—' }}</div></div>
</section>

<section class="parties">
    @foreach ([['ar' => 'البائع', 'en' => 'Seller', 'p' => $seller], ['ar' => 'المشتري', 'en' => 'Buyer', 'p' => $buyer]] as $box)
        <div class="party">
            <h2><span>{{ $box['ar'] }}</span><span class="en">{{ $box['en'] }}</span></h2>
            @if ($box['p'])
                <div class="name">{{ $box['p']['nameAr'] ?: $box['p']['name'] }}</div>
                @if ($box['p']['nameAr'] && $box['p']['nameAr'] !== $box['p']['name'])<div class="muted" dir="ltr" style="text-align: right">{{ $box['p']['name'] }}</div>@endif
                <dl>
                    @if ($box['p']['vat'])<dt>الرقم الضريبي · VAT</dt><dd class="num" style="text-align: right">{{ $box['p']['vat'] }}</dd>@endif
                    @if ($box['p']['cr'])<dt>السجل التجاري · CR</dt><dd class="num" style="text-align: right">{{ $box['p']['cr'] }}</dd>@endif
                    @if ($box['p']['otherId'])<dt>{{ $box['p']['otherIdScheme'] ?: 'ID' }}</dt><dd class="num" style="text-align: right">{{ $box['p']['otherId'] }}</dd>@endif
                    @if ($box['p']['address'])<dt>العنوان · Address</dt><dd>@foreach ($box['p']['address'] as $line)<div><bdi>{{ $line }}</bdi></div>@endforeach</dd>@endif
                </dl>
            @else
                <div class="muted">—</div>
            @endif
        </div>
    @endforeach
</section>

@if ($references)
    <section class="refs">
        @foreach ($references as $ref)
            <div>
                <b>الفاتورة الأصلية · <bdi>Original invoice:</bdi></b> <span class="num">{{ $ref['number'] }}</span>
                @if ($ref['date']) · <span class="num">{{ $ref['date'] }}</span>@endif
                @if ($ref['reason'])<div class="muted">سبب الإصدار · <bdi>Reason:</bdi> <bdi>{{ $ref['reason'] }}</bdi></div>@endif
            </div>
        @endforeach
    </section>
@endif

<table class="lines">
    <thead>
        <tr>
            <th style="width: 6mm">#</th>
            <th>الوصف<span class="en">Description</span></th>
            <th class="n">الكمية<span class="en">Qty</span></th>
            <th class="n">سعر الوحدة<span class="en">Unit price</span></th>
            <th class="n">الخصم<span class="en">Discount</span></th>
            <th class="n">المبلغ الخاضع للضريبة<span class="en">Taxable amount</span></th>
            <th class="n">نسبة الضريبة<span class="en">VAT rate</span></th>
            <th class="n">مبلغ الضريبة<span class="en">VAT amount</span></th>
            <th class="n">الإجمالي<span class="en">Total incl. VAT</span></th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lines as $line)
            <tr>
                <td class="num">{{ $line['no'] }}</td>
                <td>
                    {{ $line['nameAr'] ?: $line['name'] }}
                    @if ($line['nameAr'] && $line['nameAr'] !== $line['name'])<div class="item-en" dir="ltr" style="text-align: right">{{ $line['name'] }}</div>@endif
                </td>
                <td class="n num">{{ $line['quantity'] }}</td>
                <td class="n">{!! $amount($line['unitPrice']) !!}</td>
                <td class="n">{!! $line['discount'] ? $amount($line['discount']) : '—' !!}</td>
                <td class="n">{!! $amount($line['net']) !!}</td>
                <td class="n num">{{ $line['vatRate'] }}</td>
                <td class="n">{!! $amount($line['vat']) !!}</td>
                <td class="n">{!! $amount($line['total']) !!}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<section class="bottom">
    <table class="vat">
        <thead>
            <tr>
                <th>فئة الضريبة<span class="en">VAT category</span></th>
                <th class="n">النسبة<span class="en">Rate</span></th>
                <th class="n">المبلغ الخاضع<span class="en">Taxable</span></th>
                <th class="n">الضريبة<span class="en">VAT</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($taxSubtotals as $t)
                <tr>
                    <td>{{ $t['category']['ar'] }} <span class="muted">· {{ $t['category']['en'] }}</span>@if ($t['reason'])<div class="muted"><bdi>{{ $t['reason'] }}</bdi></div>@endif</td>
                    <td class="n num">{{ $t['rate'] }}</td>
                    <td class="n">{!! $amount($t['taxable']) !!}</td>
                    <td class="n">{!! $amount($t['tax']) !!}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        @foreach ($totals as $row)
            <tr @class(['strong' => $row['strong'] ?? false])>
                <td>{!! $label($row['ar'], $row['en']) !!}</td>
                <td class="n">{!! $amount($row['value']) !!}</td>
            </tr>
        @endforeach
    </table>
</section>

<footer>
    <span>المعرّف الفريد · UUID <span class="num">{{ $uuid }}</span></span>
    <span>العملة · Currency <span class="num">{{ $currency }}</span></span>
</footer>

</body>
</html>
