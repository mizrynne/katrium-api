<!DOCTYPE html>
<html>
<body style="font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #111111;">
<p>Hi {{ $partner->name }},</p>
<p>
    {{ $statements->count() === 1 ? 'Attached is the income statement' : 'Attached are the income statements' }}
    for <strong>{{ $monthLabel }}</strong>.
</p>

<table cellpadding="6" cellspacing="0" style="border-collapse: collapse; width: 100%; max-width: 560px;">
    <tr style="background: #f3f4f6; text-align: left;">
        <th>Unit</th>
        <th style="text-align: right;">Net income</th>
        <th style="text-align: right;">Remittance</th>
    </tr>
    @foreach ($statements as $s)
        <tr style="border-top: 1px solid #e5e7eb;">
            <td>{{ $s->unit->display_code }} — {{ $s->unit->name }}</td>
            <td style="text-align: right;">₱{{ number_format((float) $s->net_profit, 2) }}</td>
            <td style="text-align: right;">{{ (float) $s->remittance < 0 ? '-' : '' }}₱{{ number_format(abs((float) $s->remittance), 2) }}</td>
        </tr>
    @endforeach
    @if ($statements->count() > 1)
        <tr style="border-top: 2px solid #111111; font-weight: bold;">
            <td colspan="2">Total remittance</td>
            <td style="text-align: right;">{{ $totalRemittance < 0 ? '-' : '' }}₱{{ number_format(abs($totalRemittance), 2) }}</td>
        </tr>
    @endif
</table>

<p style="margin-top: 20px;">Thank you,<br>KM Staycations</p>
</body>
</html>