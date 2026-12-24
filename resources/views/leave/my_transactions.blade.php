<x-app-layout>
<div class="max-w-5xl mx-auto py-6 px-4">

    <h2 class="text-2xl font-bold mb-4 text-gray-800">My Leave Transactions</h2>

    <div class="bg-white shadow rounded-lg p-4 mb-4">
        <form method="GET" class="flex flex-wrap items-center gap-3">
            <select name="month" class="border rounded px-3 py-2">
                <option value="">Month</option>
                @for($m=1;$m<=12;$m++)
                    <option value="{{ $m }}" {{ request('month') == $m ? 'selected' : '' }}>
                        {{ \Carbon\Carbon::create()->month($m)->format('F') }}
                    </option>
                @endfor
            </select>

            <select name="year" class="border rounded px-3 py-2">
                <option value="">Year</option>
                @for($y=2025;$y<=2035;$y++)
                    <option value="{{ $y }}" {{ request('year') == $y ? 'selected' : '' }}>{{ $y }}</option>
                @endfor
            </select>

            <button class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded shadow">Filter</button>

            <a href="{{ route('leave.my.transactions.print', request()->all()) }}" target="_blank"
               class="bg-gray-700 hover:bg-gray-800 text-white px-4 py-2 rounded shadow">Print</a>
        </form>
    </div>

    @if($summary)
        <div class="grid grid-cols-3 gap-3 mb-4">
            <div class="bg-white shadow rounded-lg p-3">
                <div class="text-xs uppercase text-gray-500">Opening</div>
                <div class="text-2xl font-bold text-gray-800">{{ $summary['opening'] + 0 }}</div>
            </div>
            <div class="bg-white shadow rounded-lg p-3">
                <div class="text-xs uppercase text-gray-500">Availed</div>
                <div class="text-2xl font-bold text-red-600">{{ $summary['availed'] + 0 }}</div>
            </div>
            <div class="bg-white shadow rounded-lg p-3">
                <div class="text-xs uppercase text-gray-500">Remaining</div>
                <div class="text-2xl font-bold text-green-600">{{ $summary['remaining'] + 0 }}</div>
            </div>
        </div>
    @endif

    <div class="bg-white shadow rounded-lg overflow-x-auto">
        <table class="w-full text-sm text-left">
            <thead class="bg-gray-100 text-gray-700 uppercase text-xs">
                <tr>
                    <th class="p-3">Leave</th>
                    <th class="p-3">Days</th>
                    <th class="p-3">Before</th>
                    <th class="p-3">After</th>
                    <th class="p-3">Action</th>
                    <th class="p-3">Date</th>
                </tr>
            </thead>
            <tbody class="divide-y">
            @forelse($transactions as $t)
                <tr>
                    <td class="p-3">
                        @if($t->leave)
                            {{ $t->leave->start_date?->format('d M Y') }}
                            @if($t->leave->duration_type === 'half_day')
                                <span class="text-xs text-gray-500">(half day)</span>
                            @endif
                        @elseif(filled($t->note))
                            {{ $t->note }}
                        @else
                            -
                        @endif
                    </td>
                    <td class="p-3">{{ $t->days }}</td>
                    <td class="p-3">{{ $t->balance_before }}</td>
                    <td class="p-3">{{ $t->balance_after }}</td>
                    <td class="p-3 capitalize">{{ $t->action }}</td>
                    <td class="p-3">{{ $t->created_at->format('d M Y') }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="p-4 text-center text-gray-500">No leave transactions found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
</x-app-layout>
