<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Leave Transaction Report</title>
<style>
    body { font-family: Arial, sans-serif; font-size: 12px; color: #111; margin: 24px; }
    h1 { font-size: 18px; margin: 0 0 4px; }
    .sub { color: #555; margin-bottom: 14px; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #999; padding: 5px 7px; text-align: left; vertical-align: top; }
    th { background: #eee; }
    .num { text-align: right; }
    .btn { margin-bottom: 14px; padding: 6px 14px; }
    @media print { .btn { display: none; } body { margin: 0; } }
</style>
</head>
<body>
<button class="btn" onclick="window.print()">Print</button>

<h1>Leave Transaction Report</h1>
<div class="sub">
    Employee: {{ $employee->name ?? 'All employees' }}
    &nbsp;|&nbsp; Period: {{ $period ?: 'All dates' }}
    &nbsp;|&nbsp; Printed: {{ now('Asia/Karachi')->format('d M Y H:i') }}
</div>

@if($summary)
<table style="width:auto; margin-bottom:12px;">
    <tr>
        <th>Opening Balance</th><td class="num">{{ $summary['opening'] + 0 }}</td>
        <th>Availed</th><td class="num">{{ $summary['availed'] + 0 }}</td>
        <th>Remaining Balance</th><td class="num">{{ $summary['remaining'] + 0 }}</td>
    </tr>
</table>
@endif

<table>
    <thead>
        <tr>
            <th>Employee</th><th>Leave</th><th class="num">Days</th>
            <th class="num">Before</th><th class="num">After</th>
            <th>Action</th><th>Processed By</th><th>Date</th>
        </tr>
    </thead>
    <tbody>
    @forelse($transactions as $t)
        <tr>
            <td>{{ $t->user->name ?? '-' }}</td>
            <td>
                @if($t->leave)
                    {{ $t->leave->start_date?->format('d M Y') }}
                    @if($t->leave->duration_type === 'half_day') (half day) @endif
                    @if($t->leave->isAutoCharged()) - Auto: {{ $t->leave->autoReasonLabel() }} @endif
                @elseif(filled($t->note))
                    {{ $t->note }}
                @else - @endif
            </td>
            <td class="num">{{ $t->days }}</td>
            <td class="num">{{ $t->balance_before }}</td>
            <td class="num">{{ $t->balance_after }}</td>
            <td>{{ ucfirst($t->action) }}</td>
            <td>
                @if($t->processor) {{ $t->processor->name }}
                @elseif($t->leave?->isAutoCharged() || filled($t->note)) System
                @else - @endif
            </td>
            <td>{{ $t->created_at->format('d M Y') }}</td>
        </tr>
    @empty
        <tr><td colspan="8">No transactions found.</td></tr>
    @endforelse
    </tbody>
</table>
</body>
</html>
