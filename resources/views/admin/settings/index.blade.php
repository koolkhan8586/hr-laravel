<x-app-layout>

<div class="max-w-5xl mx-auto py-8 px-4 space-y-6">

    <h2 class="text-2xl font-bold">Settings</h2>

    @if(session('success'))
        <div class="bg-green-100 text-green-700 p-3 rounded">{{ session('success') }}</div>
    @endif

    @if(session('error'))
        <div class="bg-red-100 text-red-700 p-3 rounded">{{ session('error') }}</div>
    @endif

    @if($errors->any())
        <div class="bg-red-100 text-red-700 p-3 rounded">{{ $errors->first() }}</div>
    @endif

    {{-- Connection status --}}
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">

        <div class="bg-white shadow rounded p-5">
            <div class="flex items-center justify-between mb-3">
                <h3 class="text-lg font-semibold">WhatsApp (WAHA)</h3>
                @if($wahaStatus['connected'])
                    <span class="bg-green-100 text-green-700 text-xs font-semibold px-3 py-1 rounded">Connected</span>
                @else
                    <span class="bg-red-100 text-red-700 text-xs font-semibold px-3 py-1 rounded">Not Connected</span>
                @endif
            </div>
            <p class="text-sm text-gray-600 mb-1"><span class="font-semibold">Status:</span> {{ $wahaStatus['status'] }}</p>
            <p class="text-sm text-gray-600 mb-1"><span class="font-semibold">Session:</span> {{ config('services.waha.session', 'default') }}</p>
            @if($wahaStatus['me'])
                <p class="text-sm text-gray-600 mb-1"><span class="font-semibold">Linked account:</span> {{ $wahaStatus['me'] }}</p>
            @endif
            <p class="text-sm text-gray-500 mt-2">{{ $wahaStatus['detail'] }}</p>
            <a href="{{ route('admin.settings.index') }}"
               class="inline-block mt-4 bg-gray-700 hover:bg-gray-800 text-white text-sm px-4 py-2 rounded">
                Refresh Status
            </a>
        </div>

        <div class="bg-white shadow rounded p-5">
            <div class="flex items-center justify-between mb-3">
                <h3 class="text-lg font-semibold">Email Server</h3>
                @if($mailStatus['connected'])
                    <span class="bg-green-100 text-green-700 text-xs font-semibold px-3 py-1 rounded">Connected</span>
                @else
                    <span class="bg-red-100 text-red-700 text-xs font-semibold px-3 py-1 rounded">Not Connected</span>
                @endif
            </div>
            <p class="text-sm text-gray-600 mb-1"><span class="font-semibold">Status:</span> {{ $mailStatus['status'] }}</p>
            <p class="text-sm text-gray-600 mb-1"><span class="font-semibold">Mailer:</span> {{ $mailStatus['config']['mailer'] }}</p>
            <p class="text-sm text-gray-600 mb-1"><span class="font-semibold">Host:</span> {{ $mailStatus['config']['host'] }}:{{ $mailStatus['config']['port'] }}</p>
            <p class="text-sm text-gray-600 mb-1"><span class="font-semibold">From:</span> {{ $mailStatus['config']['from'] }}</p>
            <p class="text-sm text-gray-500 mt-2">{{ $mailStatus['detail'] }}</p>

            <form method="POST" action="{{ route('admin.settings.test.email') }}" class="mt-4 flex flex-wrap gap-2">
                @csrf
                <input type="email"
                       name="test_email"
                       value="{{ old('test_email', auth()->user()->email) }}"
                       placeholder="Test email address"
                       class="border rounded px-3 py-2 text-sm flex-1 min-w-[200px]"
                       required>
                <button class="bg-blue-600 hover:bg-blue-700 text-white text-sm px-4 py-2 rounded">
                    Send Test Email
                </button>
            </form>
        </div>

    </div>

    {{-- Attendance rules: what a short day costs --}}
    <div class="bg-white shadow rounded p-5 mb-6">

        <h3 class="text-lg font-semibold mb-1">Attendance Rules</h3>
        <p class="text-sm text-gray-500 mb-4">
            What a day that was not worked in full costs. It comes off the annual
            leave balance, and when there is none left it is taken without pay,
            which the salary sheet deducts under Extra Leaves. The employee is
            told either way.
        </p>

        <form method="POST" action="{{ route('admin.settings.attendance-rules.save') }}"
              class="grid grid-cols-1 md:grid-cols-2 gap-4 items-start">
            @csrf

            {{-- Which rule is in force. Everything below reads differently
                 depending on this, so it comes first. --}}
            @php $timeRule = $attendanceRules['charge_mode'] === \App\Support\TimeShortfall::MODE_TIME; @endphp

            <div class="md:col-span-2 border rounded p-4 bg-gray-50">

                <h4 class="font-semibold text-sm mb-2">How short time is charged</h4>

                <label class="flex items-start gap-2 text-sm mb-3">
                    <input type="radio" name="charge_mode" value="time" class="mt-1"
                           {{ $timeRule ? 'checked' : '' }}>
                    <span>
                        <strong>Count the time, settle at month end.</strong>
                        Coming late past the shift's grace counts the whole
                        lateness; leaving more than the early grace before the
                        shift ends counts the whole of that; a day with no
                        clock-out counts half the shift. Nothing is deducted on
                        the day. At the end of the month the minutes are added
                        up and turned into days.
                        <span class="block text-xs text-gray-600 mt-1">
                            Fairer, because what is taken is what was missed.
                            Twenty-five minutes costs twenty-five minutes, not
                            four hours of somebody's leave.
                        </span>
                    </span>
                </label>

                <label class="flex items-start gap-2 text-sm">
                    <input type="radio" name="charge_mode" value="half_day" class="mt-1"
                           {{ $timeRule ? '' : 'checked' }}>
                    <span>
                        <strong>Half a day each time (the old rule).</strong>
                        Leaving early by more than the figure below, or never
                        marking a clock-out, costs half a day there and then.
                    </span>
                </label>

                {{-- The figures the time rule uses --}}
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4 pt-4 border-t">

                    <div>
                        <label class="block text-xs text-gray-500 mb-1">
                            Leaving early is ignored under (minutes)
                        </label>
                        <input type="number" name="early_grace" min="0" max="480"
                               value="{{ $attendanceRules['early_grace'] }}"
                               class="border p-2 rounded w-full">
                        <p class="text-xs text-gray-500 mt-1">
                            The mirror of the shift's own grace at the other end
                            of the day. Past it, the whole of the early leaving
                            counts, not just the part beyond this.
                        </p>
                    </div>

                    <div>
                        <label class="block text-xs text-gray-500 mb-1">
                            Count time from this date onwards
                        </label>
                        <input type="date" name="time_rules_from"
                               value="{{ $attendanceRules['time_rules_from'] }}"
                               class="border p-2 rounded w-full">
                        <p class="text-xs text-gray-500 mt-1">
                            Days before this are never counted. Leave it on the
                            day you switch the rule on, so nobody is billed for
                            a month they were never told about.
                        </p>
                    </div>

                </div>

                {{-- How a month of time short becomes days --}}
                <div class="mt-4 pt-4 border-t">
                    <label class="block text-sm font-semibold mb-1">
                        How a month's time short becomes days
                    </label>
                    <p class="text-xs text-gray-500 mb-3">
                        At the end of the month the hours are added up and looked
                        up here: from this many hours short, this many days. Less
                        than the first step costs nothing. Past the last step the
                        table starts again, so with the steps below 17.5 hours is
                        2.5 days and 28 hours is 4. Leave a row blank to drop it.
                    </p>

                    @php
                        $rows = collect($attendanceRules['tiers'])->values();
                        $slots = max(6, $rows->count() + 1);
                    @endphp

                    <div style="display:grid; grid-template-columns: 150px 150px; gap:8px 14px; align-items:center;">
                        <div class="text-xs text-gray-500">From (hours short)</div>
                        <div class="text-xs text-gray-500">Days charged</div>

                        @for($i = 0; $i < $slots; $i++)
                            <input type="number" name="tier_hours[]" step="0.25" min="0.5" max="200"
                                   value="{{ $rows[$i][0] ?? '' }}" placeholder="hours"
                                   class="border p-2 rounded">
                            <input type="number" name="tier_days[]" step="0.5" min="0.5" max="31"
                                   value="{{ $rows[$i][1] ?? '' }}" placeholder="days"
                                   class="border p-2 rounded">
                        @endfor
                    </div>

                    @error('tier_hours')
                        <p class="text-sm text-red-600 mt-2">{{ $message }}</p>
                    @enderror

                    <p class="text-xs text-gray-500 mt-2">
                        Now: {{ \App\Support\TimeShortfall::tiersSentence() }}.
                    </p>
                </div>

                <p class="text-xs text-gray-500 mt-3">
                    Days absent with no leave are a separate rule, further down,
                    and are not counted twice.
                    <a href="{{ route('admin.attendance.shortfall') }}"
                       class="text-blue-600 underline">See where everybody stands this month</a>.
                </p>

            </div>

            <div class="md:col-span-2 {{ $timeRule ? 'opacity-60' : '' }}">
                <p class="text-xs text-gray-500">
                    @if($timeRule)
                        The two figures below belong to the old half day rule and
                        are not in use, except that the second one still decides
                        how long after a shift ends a missing clock-out counts.
                    @else
                        The two figures the half day rule uses.
                    @endif
                </p>
            </div>

            <div>
                <label class="block text-xs text-gray-500 mb-1">
                    Clocking out this many minutes early costs half a day
                </label>
                <input type="number" name="early_minutes" min="1" max="480" required
                       value="{{ $attendanceRules['early_minutes'] }}"
                       class="border p-2 rounded w-full">
            </div>

            <div>
                <label class="block text-xs text-gray-500 mb-1">
                    No clock-out this many minutes after the shift ends costs half a day
                </label>
                <input type="number" name="missing_minutes" min="1" max="480" required
                       value="{{ $attendanceRules['missing_minutes'] }}"
                       class="border p-2 rounded w-full">
            </div>

            <div>
                <label class="block text-xs text-gray-500 mb-1">
                    Remind about a missing clock-out this many minutes after the shift ends
                </label>
                <input type="number" name="remind_minutes" min="1" max="480"
                       value="{{ $attendanceRules['remind_minutes'] }}"
                       class="border p-2 rounded w-full">
                <label class="flex items-center gap-2 text-sm mt-2">
                    <input type="checkbox" name="remind_clock_out" value="1"
                           {{ $attendanceRules['remind_clock_out'] ? 'checked' : '' }}>
                    Send the reminder
                </label>
                <p class="text-xs text-gray-500 mt-1">
                    An email, and a WhatsApp where there is a number on file,
                    saying the shift has ended and when the half day will be
                    charged. Once per day. Always sent before the charge: a
                    number past it is pulled back.
                </p>
            </div>

            <div>
                <label class="block text-xs text-gray-500 mb-1">
                    Charge half days from this date onwards
                </label>
                <input type="date" name="rules_from" required
                       value="{{ $attendanceRules['rules_from'] }}"
                       class="border p-2 rounded w-full">
                <p class="text-xs text-gray-500 mt-1">
                    Days before this are left exactly as they are. These are
                    rules about how people work from now on, not a verdict on
                    days already behind us.
                </p>
            </div>

            <div class="md:col-span-2 space-y-2">

                <div class="text-sm">
                    <strong>These days count only when the date itself is scheduled.</strong>
                    <p class="text-xs text-gray-500 mt-1 mb-2">
                        Sunday is off for everybody, and which Saturdays are
                        worked is decided month by month - so a day ticked here
                        is nobody's absence unless somebody put them on that
                        exact date from the monthly schedule, whatever their
                        weekly schedule happens to say. Anybody who does come in
                        can still clock in, and the day shows as worked.
                    </p>

                    <div style="display:flex; gap:14px; flex-wrap:wrap;">
                        @foreach(\App\Support\AttendanceRules::WEEK as $day)
                            <label class="flex items-center gap-1">
                                <input type="checkbox" name="days_set[]" value="{{ $day }}"
                                       {{ in_array($day, $attendanceRules['days_set'], true) ? 'checked' : '' }}>
                                {{ ucfirst($day) }}
                            </label>
                        @endforeach
                    </div>
                </div>

                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" name="deduct_absences" value="1" class="mt-1"
                           {{ $attendanceRules['deduct_absences'] ? 'checked' : '' }}>
                    <span>
                        <strong>Deduct days absent with no leave.</strong>
                        A day nobody applied for and nobody explained is taken off
                        the pay as a day without pay. Weekly offs, holidays and
                        approved leave are never touched.
                    </span>
                </label>

                <div class="pl-6">
                    <label class="block text-xs text-gray-500 mb-1">
                        Charge absences from this month onwards
                    </label>
                    <input type="month" name="absences_from"
                           value="{{ $attendanceRules['absences_from'] }}"
                           class="border p-2 rounded">
                    <p class="text-xs text-gray-500 mt-1">
                        Months before this are never charged for. Every working day
                        with no attendance record counts as absent, and old months
                        are full of them - days before this system was used, days
                        before somebody joined - so moving this back can put a
                        month's pay against a name. Leave it on the month you
                        switch the rule on.
                    </p>
                </div>

                <label class="flex items-start gap-2 text-sm">
                    <input type="checkbox" name="auto_clock_out" value="1" class="mt-1"
                           {{ $attendanceRules['auto_clock_out'] ? 'checked' : '' }}>
                    <span>
                        <strong>Close open shifts automatically (off).</strong>
                        Stamping a clock-out at the end of every open shift hid the
                        very thing the half day rule catches, so it is switched off
                        and is no longer scheduled. Turning it back on needs the
                        schedule restored as well.
                    </span>
                </label>

                {{-- Marking attendance from somewhere you are not --}}
                <div class="md:col-span-2 border-t pt-4 mt-2">
                    <h4 class="font-semibold text-sm mb-1">What may mark attendance</h4>
                    <p class="text-xs text-gray-500 mb-3">
                        Checking <em>where</em> a mark came from cannot catch somebody
                        who connects to an office computer from home and marks
                        attendance on it: the office machine is standing in the
                        office, so its position and its address are both perfect.
                        What gives it away is the machine itself. Every mark now
                        records the device it came from - see
                        <a href="{{ route('admin.attendance.devices') }}"
                           class="text-blue-600 underline">Attendance Devices</a>
                        - and these two rules can be switched on against it.
                    </p>

                    <label class="flex items-start gap-2 text-sm mb-3">
                        <input type="checkbox" name="require_mobile" value="1" class="mt-1"
                               {{ $attendanceRules['require_mobile'] ? 'checked' : '' }}>
                        <span>
                            <strong>Only allow attendance from a phone.</strong>
                            A remote desktop session is a computer, so it is refused
                            and nothing is recorded. Switch this on only once
                            everybody marks from their own phone - anybody who has
                            to use a shared computer needs the exemption on their
                            staff record first.
                        </span>
                    </label>

                    <label class="flex items-start gap-2 text-sm">
                        <input type="checkbox" name="one_per_device" value="1" class="mt-1"
                               {{ $attendanceRules['one_per_device'] ? 'checked' : '' }}>
                        <span>
                            <strong>One device, one employee a day.</strong>
                            A device that has already marked somebody else today
                            cannot mark again, which is what a shared office
                            computer always has. The employee is told whose
                            attendance that device already marked.
                        </span>
                    </label>

                    <div class="mt-4">
                        <label class="block text-xs text-gray-500 mb-1">
                            Delete clock-in photos after this many days
                        </label>
                        <input type="number" name="selfie_days" min="7" max="3650"
                               value="{{ $attendanceRules['selfie_days'] }}"
                               class="border p-2 rounded" style="width:120px;">
                        <p class="text-xs text-gray-500 mt-1">
                            For the employees who take a photo to clock in. A photo
                            of a person is kept only as long as there is a reason
                            to look at it. Checked every night; the day itself
                            stays on record and says its photo was deleted.
                            Between 7 days and 10 years.
                        </p>
                    </div>
                </div>

            </div>

            <div class="md:col-span-2">
                <button class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded text-sm">
                    Save Attendance Rules
                </button>
            </div>

        </form>

    </div>

    {{-- Daily report timing --}}
    <div class="bg-white shadow rounded p-5 mb-6">

        <h3 class="text-lg font-semibold mb-1">Daily Report Time</h3>
        <p class="text-sm text-gray-500 mb-4">
            When the Absent / Late / Leave report goes out each day (Asia/Karachi).
        </p>

        <form method="POST" action="{{ route('admin.settings.daily-schedule.save') }}"
              class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
            @csrf

            <div>
                <label class="block text-xs text-gray-500 mb-1">Send at</label>
                <input type="time" name="daily_report_time" value="{{ $reportTime }}" required
                       class="border p-2 rounded w-full">
            </div>

            <div>
                <label class="block text-xs text-gray-500 mb-1">Keep trying until</label>
                <input type="time" name="daily_report_retry_until" value="{{ $reportUntil }}" required
                       class="border p-2 rounded w-full">
            </div>

            <div>
                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="daily_report_retry" value="1"
                           {{ $reportRetry ? 'checked' : '' }}>
                    Retry if WhatsApp is down
                </label>
                <p class="text-[11px] text-gray-500 mt-1">
                    Tries again every minute until the report gets through.
                </p>
            </div>

            <div>
                <button class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded w-full">
                    Save Time
                </button>
            </div>
        </form>

        {{-- Today's outcome, and a way to send it by hand --}}
        <div class="mt-5 pt-5 border-t flex flex-wrap items-center justify-between gap-3">

            <div class="text-sm">
                @if($todayRun && $todayRun->wasSent())
                    <span class="text-green-700 font-semibold">
                        ✅ Today's report went out at {{ $todayRun->sent_at?->timezone('Asia/Karachi')->format('h:i A') }}
                    </span>
                    <span class="text-gray-500">
                        to {{ $todayRun->sent_count }} number(s){{ $todayRun->manual ? ' (sent by hand)' : '' }}.
                    </span>
                @elseif($todayRun && $todayRun->status === 'failed')
                    <span class="text-red-700 font-semibold">
                        ⚠️ Today's report has not gone out
                    </span>
                    <span class="text-gray-600">
                        &mdash; {{ $todayRun->attempts }} attempt(s), last at
                        {{ $todayRun->last_attempt_at?->timezone('Asia/Karachi')->format('h:i A') }}.
                    </span>
                    @if($todayRun->last_error)
                    <div class="text-xs text-red-600 mt-1">{{ $todayRun->last_error }}</div>
                    @endif
                @else
                    <span class="text-gray-600">
                        Today's report is due at {{ \App\Support\DailyReportSchedule::label($reportTime) }}.
                    </span>
                @endif
            </div>

            <form method="POST" action="{{ route('admin.settings.daily-report.send') }}">
                @csrf
                <button class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded text-sm">
                    Send Report Now
                </button>
            </form>

        </div>

        <p class="text-xs text-gray-500 mt-3">
            <strong>Send Report Now</strong> works at any time of day and can be used
            as often as you like &mdash; useful when WhatsApp was disconnected at the
            usual time and the report needs to go out once it is back.
        </p>

        @if($recentRuns->isNotEmpty())
        <details class="mt-4">
            <summary class="cursor-pointer text-sm text-gray-600">Last 7 days</summary>
            <table class="w-full text-xs mt-2">
                <tr class="text-left text-gray-500">
                    <th class="py-1 pr-4">Date</th>
                    <th class="py-1 pr-4">Result</th>
                    <th class="py-1 pr-4">Sent</th>
                    <th class="py-1">Attempts</th>
                </tr>
                @foreach($recentRuns as $past)
                <tr class="border-t">
                    <td class="py-1 pr-4">{{ $past->report_date->format('d M Y') }}</td>
                    <td class="py-1 pr-4">
                        @if($past->wasSent())
                            <span class="text-green-700">
                                Sent {{ $past->sent_at?->timezone('Asia/Karachi')->format('h:i A') }}
                            </span>
                        @else
                            <span class="text-red-700">Not sent</span>
                        @endif
                    </td>
                    <td class="py-1 pr-4">{{ $past->sent_count }}</td>
                    <td class="py-1">{{ $past->attempts }}</td>
                </tr>
                @endforeach
            </table>
        </details>
        @endif

    </div>

    {{-- Daily report numbers --}}
    <div class="bg-white shadow rounded p-5">
        <h3 class="text-lg font-semibold mb-1">Daily Report WhatsApp Numbers</h3>
        <p class="text-sm text-gray-500 mb-4">
            These numbers receive the Absent / Late / Leave report every day at
            {{ \App\Support\DailyReportSchedule::label($reportTime) }} (Asia/Karachi).
            You can add multiple numbers.
        </p>

        <form method="POST" action="{{ route('admin.settings.daily-numbers.store') }}" class="grid grid-cols-1 md:grid-cols-3 gap-3 mb-6">
            @csrf
            <input type="text" name="name" placeholder="Name (optional)" class="border p-2 rounded">
            <input type="text" name="mobile" placeholder="WhatsApp number (e.g. 03001234567)" class="border p-2 rounded" required>
            <button class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded">
                Add Number
            </button>
        </form>

        <table class="w-full text-sm">
            <thead class="bg-gray-100">
                <tr>
                    <th class="p-3 text-left">Name</th>
                    <th class="p-3 text-left">Mobile</th>
                    <th class="p-3 text-left">Status</th>
                    <th class="p-3 text-left">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($dailyNumbers as $item)
                    <tr class="border-t">
                        <td class="p-3">{{ $item->name ?? '-' }}</td>
                        <td class="p-3">{{ $item->mobile }}</td>
                        <td class="p-3">
                            @if($item->is_active)
                                <span class="text-green-700 font-semibold">Active</span>
                            @else
                                <span class="text-gray-500">Disabled</span>
                            @endif
                        </td>
                        <td class="p-3 space-x-2">
                            <form method="POST" action="{{ route('admin.settings.daily-numbers.toggle', $item->id) }}" class="inline">
                                @csrf
                                <button class="bg-yellow-500 hover:bg-yellow-600 text-white px-3 py-1 rounded text-xs">
                                    {{ $item->is_active ? 'Disable' : 'Enable' }}
                                </button>
                            </form>
                            <form method="POST"
                                  action="{{ route('admin.settings.daily-numbers.destroy', $item->id) }}"
                                  class="inline"
                                  onsubmit="return confirm('Remove this number?');">
                                @csrf
                                @method('DELETE')
                                <button class="bg-red-500 hover:bg-red-600 text-white px-3 py-1 rounded text-xs">
                                    Delete
                                </button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="p-4 text-gray-500">No numbers added yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        @if(count($envDailyNumbers))
            <p class="text-xs text-gray-500 mt-4">
                Also included from .env (<code>WAHA_DAILY_REPORT_MOBILES</code>):
                {{ implode(', ', $envDailyNumbers) }}
            </p>
        @endif
    </div>

</div>

</x-app-layout>
