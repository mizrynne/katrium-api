@php
    $peso = fn ($v): string => $v === null ? '' : (((float) $v < 0 ? '-' : '').'₱'.number_format(abs((float) $v), 2));
    $pct = fn ($v): string => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    $partner = $b['kind'] === 'partner';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $b['heading'] }}</title>
<style>
    @page { margin: 34pt 46pt 36pt 46pt; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #111111; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 2pt 0; vertical-align: top; }
    .r { text-align: right; white-space: nowrap; }
    .b { font-weight: bold; }
    .sec { font-weight: bold; font-style: italic; padding-top: 10pt; }
    .title { font-weight: bold; font-size: 11pt; text-align: center; }
    .sub { font-weight: bold; font-size: 10pt; text-align: center; padding-bottom: 6pt; }
    .total td { font-weight: bold; border-top: 0.6pt solid #555555; }
    .net td { font-weight: bold; font-size: 10.5pt; padding-top: 10pt; }
    .owner td { font-weight: bold; font-size: 10.5pt; background-color: #c6f6c6; padding: 3pt 2pt; }
    .km td { font-weight: bold; font-size: 10.5pt; padding: 3pt 2pt; }
    .add { color: #1d4ed8; }
    .less { color: #b91c1c; }
    .final td { font-weight: bold; font-size: 10.5pt; border-top: 0.6pt solid #555555; padding-top: 5pt; }
    .note { font-size: 7.5pt; color: #444444; }
</style>
</head>
<body>
<table>
    <tr>
        <td style="width: 22%;">@if ($logo)<img src="{{ $logo }}" style="height: 44pt;">@endif</td>
        <td class="title">{{ $b['heading'] }}</td>
        <td style="width: 22%;">&nbsp;</td>
    </tr>
    <tr><td></td><td class="sub">{{ $b['subheading'] }}</td><td></td></tr>
</table>

<table>
    <tr><td colspan="2" class="sec">Rental Income:</td></tr>
    @foreach ($b['rental_lines'] as $l)
        <tr><td>{{ $l['label'] }}</td><td class="r">{{ $peso($l['amount']) }}</td></tr>
    @endforeach
    @foreach ($b['other_income_lines'] as $l)
        <tr><td>{{ $l['label'] }}</td><td class="r">{{ $peso($l['amount']) }}</td></tr>
    @endforeach
    <tr class="total"><td>Total Gross Rental Income:</td><td class="r">{{ $peso($b['gross_income']) }}</td></tr>
</table>

<table>
    <tr><td class="sec">Total # of Check-Ins:</td><td class="r b sec">{{ $b['check_ins'] }}</td></tr>
    <tr><td class="sec" style="padding-top: 2pt;">Total # of Nights Booked:</td><td class="r b sec" style="padding-top: 2pt;">{{ $b['nights'] }}</td></tr>
</table>

<table>
    <tr><td colspan="2" class="sec">Expenses:</td></tr>
    @foreach ($b['expense_lines'] as $l)
        <tr><td>{{ $l['label'] }}</td><td class="r">{{ $peso($l['amount']) }}</td></tr>
    @endforeach
    <tr class="total"><td>Total Expenses:</td><td class="r">{{ $peso($b['total_expenses']) }}</td></tr>
</table>

<table>
    <tr class="net"><td>{{ $partner ? 'Net Income:' : 'Net Profit:' }}</td><td class="r">{{ $peso($b['net_profit']) }}</td></tr>
</table>

@if ($partner)
    <table>
        <tr><td colspan="2" class="sec">Shared Income Summary:</td></tr>
        <tr class="owner"><td>Owner ({{ $pct($b['partner_share_percent']) }}%)</td><td class="r">{{ $peso($b['partner_share']) }}</td></tr>
        <tr class="km"><td>KM Staycations ({{ $pct(100 - (float) $b['partner_share_percent']) }}%)</td><td class="r">{{ $peso($b['km_share']) }}</td></tr>
    </table>

    <table style="margin-top: 12pt;">
        @foreach ($b['settlement_lines'] as $l)
            @php($cls = in_array($l['kind'], ['addback', 'credit'], true) ? 'add' : ($l['kind'] === 'debit' ? 'less' : ''))
            <tr>
                <td class="b {{ $cls }}">{{ $l['label'] }}</td>
                <td class="r {{ $cls }}">{{ $peso($l['amount']) }}</td>
            </tr>
        @endforeach
        <tr class="final"><td>{{ $b['remittance_label'] }}</td><td class="r">{{ $peso($b['remittance']) }}</td></tr>
    </table>
@else
    <table>
        <tr class="km"><td>KM Staycations (100%)</td><td class="r">{{ $peso($b['km_share']) }}</td></tr>
    </table>
@endif

@foreach ($b['expense_lines'] as $l)
    @if ($l['items'] !== [])
        <table style="margin-top: 10pt;">
            <tr><td colspan="2" class="b" style="font-style: italic;">* {{ $l['base_label'] }} Expenses</td></tr>
            @foreach ($l['items'] as $item)
                <tr><td style="font-style: italic;">{{ $item['name'] }}</td><td class="r">{{ $peso($item['amount']) }}</td></tr>
            @endforeach
        </table>
    @endif
@endforeach

@if ($b['adjustment_notes'] !== [])
    <table style="margin-top: 10pt;">
        <tr><td colspan="2" class="note b">Includes adjustments to prior months (already counted above):</td></tr>
        @foreach ($b['adjustment_notes'] as $n)
            <tr><td class="note">{{ $n['label'] }}</td><td class="r note">{{ $peso($n['amount']) }}</td></tr>
        @endforeach
    </table>
@endif

<table style="margin-top: 22pt;">
    <tr><td>Prepared by:</td></tr>
    <tr><td style="padding-top: 10pt;">KM Staycations</td></tr>
</table>
</body>
</html>