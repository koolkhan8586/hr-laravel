<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\User;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\AttendanceExport;
use Illuminate\Support\Facades\Mail;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;
use App\Models\WeeklySchedule;
use App\Models\Shift;

class AttendanceController extends Controller
{

    public function index(Request $request)
{
    $month = $request->month ?? now('Asia/Karachi')->format('Y-m');

    $monthCarbon = \Carbon\Carbon::parse($month);

    $records = \App\Models\Attendance::where('user_id', auth()->id())
        ->whereMonth('clock_in', $monthCarbon->month)
        ->whereYear('clock_in', $monthCarbon->year)
        ->orderByDesc('clock_in')
        ->get();

    // Today's real clock-in that is still open. Not just "any row without a
    // clock-out": that matched the absent placeholder, and old days left open.
    $todayRow = \App\Models\Attendance::todayFor(auth()->id());

    $active = $todayRow && $todayRow->hasClockedIn() && !$todayRow->clock_out
        ? $todayRow
        : null;

    $today = \Carbon\Carbon::now('Asia/Karachi');
    $day = $today->format('l');

    $todaySchedule = \App\Models\WeeklySchedule::where('user_id', auth()->id())
        ->where('day_of_week', $day)
        ->first();

    $todayShift = null;

    if ($todaySchedule && $todaySchedule->shift_id) {
        $todayShift = \App\Models\Shift::find($todaySchedule->shift_id);
    }

    return view('attendance.index', compact(
        'records',
        'month',
        'active',
        'todayShift'
    ));
}
    /*
    |--------------------------------------------------------------------------
    | Employee Attendance View
    |--------------------------------------------------------------------------
    */
    public function clockIn(Request $request)
{
    $now = \Carbon\Carbon::now('Asia/Karachi');
    $today = $now->toDateString();

    $user = auth()->user();

    if ($user->staff?->hasLeft()) {
        return response()->json([
            'success' => false,
            'message' => 'Your employment has ended. Please contact HR if this is a mistake.',
        ], 403);
    }

    $lat = $request->latitude ?? null;
    $lng = $request->longitude ?? null;

    /*
    |--------------------------------------------------------------------------
    | LOCATION VALIDATION
    |--------------------------------------------------------------------------
    | Only applies to employees who have offices assigned to them. Anyone
    | with none is unrestricted, as before, so holding one person to a site
    | does not lock everybody else out. Checked here rather than in the
    | browser, because the browser can be skipped.
    */

    $location = \App\Support\AttendanceLocation::check($user, $lat, $lng);

    if (!$location['allowed']) {
        return response()->json([
            'success' => false,
            'message' => $location['message'],
        ], 403);
    }

    /*
    |--------------------------------------------------------------------------
    | WHAT IS MARKING IT
    |--------------------------------------------------------------------------
    | Where somebody is cannot catch an office computer being driven from
    | home: the machine is in the office, so the position and the address
    | are both right. What it is can - a desktop browser is not a phone, and
    | an office machine that has already marked somebody else today is not
    | this employee's own device.
    */
    $device = \App\Support\AttendanceDevice::describe($request);

    $deviceCheck = \App\Support\AttendanceDevice::check($user, $device, $now);

    if (!$deviceCheck['allowed']) {

        \Illuminate\Support\Facades\Log::warning('Attendance refused by device rule', [
            'user_id' => $user->id,
            'reason'  => $deviceCheck['reason'],
            'device'  => $device,
        ]);

        return response()->json([
            'success' => false,
            'message' => $deviceCheck['message'],
        ], 403);
    }

    /*
    |--------------------------------------------------------------------------
    | A PHOTO, WHERE THE EMPLOYEE HAS TO GIVE ONE
    |--------------------------------------------------------------------------
    | Checked here, not just in the page: a page can be skipped. Refused before
    | anything is written, so a clock-in without a photo leaves no trace.
    */
    $selfie = \App\Support\AttendanceSelfie::fromRequest($user, $request);

    if (!$selfie['ok']) {
        return response()->json([
            'success' => false,
            'message' => $selfie['message'],
        ], 422);
    }

    $locationStatus = $location['reason'] === 'inside'
        ? 'inside'
        : ($location['reason'] === 'override' ? 'override' : 'anywhere');

    /*
    |--------------------------------------------------------------------------
    | Get Today's Schedule
    |--------------------------------------------------------------------------
    */

    // Via the roster, so a shift set for this one date is honoured. Reading
    // the weekly pattern alone told somebody moved onto a one-off shift that
    // it was their off day, and refused to let them clock in at all.
    $shift = \App\Support\DutyRoster::shiftFor($user, $now);

    if (!$shift) {
        return response()->json([
            'success' => false,
            'message' => 'Today is your OFF day.'
        ], 403);
    }

    $lateAfter = \App\Support\DutyRoster::lateAfter($user, $now);

    $attendance = Attendance::where('user_id', $user->id)
        ->whereDate('date', $today)
        ->first();

    /*
    |--------------------------------------------------------------------------
    | CASE 1: Auto Absent → Convert to Late
    |--------------------------------------------------------------------------
    */

    // Any row for today with no clock-in (the nightly absent placeholder, or
    // one an admin left without a time) is filled in rather than duplicated:
    // inserting a second row hit the one-row-per-day unique key.
    if ($attendance && !$attendance->clock_in) {

        $attendance->clock_in = $now;
        $attendance->clock_in_latitude  = $lat;
        $attendance->clock_in_longitude = $lng;
        $attendance->location_status = $locationStatus;
        $attendance->status = $attendance->status === 'absent' || ($lateAfter && $now->gt($lateAfter)) ? 'late' : 'present';
        $attendance->forceFill(self::deviceColumns($device) + ['marked_via' => 'self'] + self::selfieColumn($user, $selfie, $now))->save();

        return response()->json([
            'success' => true,
            'message' => 'Clock-in recorded. Status updated to Late.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Prevent double clock-in
    |--------------------------------------------------------------------------
    */

    if ($attendance && $attendance->clock_in) {
        return response()->json([
            'success' => false,
            'message' => 'You have already clocked in today.'
        ], 400);
    }

    /*
    |--------------------------------------------------------------------------
    | Determine Status
    |--------------------------------------------------------------------------
    */

    // No start time on the shift means there is nothing to be late for.
    $status = $lateAfter && $now->gt($lateAfter) ? 'late' : 'present';

    $attendance = Attendance::create(self::deviceColumns($device) + self::selfieColumn($user, $selfie, $now) + [
        'marked_via' => 'self',
        'user_id' => $user->id,
        'date' => $today,
        'clock_in' => $now,
        'clock_in_latitude' => $lat,
        'clock_in_longitude' => $lng,
        'location_status' => $locationStatus,
        'status' => $status,
    ]);

    /*
    |--------------------------------------------------------------------------
    | Send Email
    |--------------------------------------------------------------------------
    */

    try {
        Mail::raw(
            "Clock In Successful\n\n".
            "Date: ".$now->toDateString()."\n".
            "Time: ".$attendance->clock_in."\n".
            "Location: ".($lat ?? 'N/A').", ".($lng ?? 'N/A')."\n".
            "Status: ".$status."\n".
            "Location Mode: ".$locationStatus,
            function ($message) {
                $message->to(auth()->user()->email)
                        ->subject('Clock In Confirmation');
            }
        );
    } catch (\Exception $e) {
        Log::error('ClockIn Mail Error: '.$e->getMessage());
    }

    // The attendance page posts this over fetch and reads JSON back. A
    // redirect here made a successful clock-in report "Server did not return
    // valid JSON", even though the attendance had been saved.
    return response()->json([
        'success' => true,
        'message' => 'Clock-in successful! Attendance marked.',
    ]);
}
    /**
     * The device columns to write onto an attendance row.
     *
     * @param  array{id: ?string, kind: string, ip: ?string, agent: ?string}  $device
     * @return array<string, ?string>
     */
    /** The saved photo's path, when there is one to save. */
    protected static function selfieColumn(\App\Models\User $user, array $selfie, \Carbon\Carbon $at): array
    {
        if (!$selfie['bytes']) {
            return [];
        }

        return ['selfie_path' => \App\Support\AttendanceSelfie::store($user, $selfie['bytes'], $at)];
    }

    protected static function deviceColumns(array $device): array
    {
        return [
            'device_id'    => $device['id'],
            'device_kind'  => $device['kind'],
            'device_ip'    => $device['ip'],
            'device_agent' => $device['agent'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Clock Out
    |--------------------------------------------------------------------------
    */
    
    public function clockOut(Request $request)
{
    if (!$request->latitude || !$request->longitude) {
        return response()->json([
            'message' => 'Location not detected. Please enable GPS.'
        ], 400);
    }

    $today = Carbon::now('Asia/Karachi')->toDateString();

$attendance = Attendance::where('user_id', auth()->id())
    ->whereDate('date', $today)
    ->whereNotNull('clock_in')   // not the absent placeholder
    ->whereNull('clock_out')
    ->latest()
    ->first();

if (!$attendance) {
    return response()->json([
        'message' => 'No active clock-in found for today. If you have not clocked in yet, please clock in first.'
    ], 400);

    }

    // 🚨 Prevent clock-out if user never clocked in
    if (!$attendance->clock_in) {
        return response()->json([
            'message' => 'You have not clocked in today, so there is nothing to clock out of. Please clock in first.'
        ], 400);
    }

    $now = Carbon::now('Asia/Karachi');

    /*
    |--------------------------------------------------------------------------
    | WHERE THE CLOCK-OUT IS MARKED
    |--------------------------------------------------------------------------
    | The same location rule as clocking in. Clock-out used to record a
    | position and never look at it, so somebody held to the campus to clock
    | in could clock out from anywhere - a mark made on the way home, or from
    | home, ending a day that was started on site.
    |
    | Only for an employee who has offices assigned and no override, exactly
    | as at clock-in; everybody else is unrestricted, as before.
    */
    $location = \App\Support\AttendanceLocation::check(auth()->user(), $request->latitude, $request->longitude);

    if (!$location['allowed']) {

        Log::warning('Clock-out refused by location rule', [
            'user_id'  => auth()->id(),
            'reason'   => $location['reason'],
            'distance' => $location['distance'] ?? null,
        ]);

        return response()->json([
            'success' => false,
            'message' => $location['message'],
        ], 403);
    }

    // Same question as clocking in: what is marking this?
    $device = \App\Support\AttendanceDevice::describe($request);

    $deviceCheck = \App\Support\AttendanceDevice::check(auth()->user(), $device, $now);

    if (!$deviceCheck['allowed']) {

        Log::warning('Clock-out refused by device rule', [
            'user_id' => auth()->id(),
            'reason'  => $deviceCheck['reason'],
            'device'  => $device,
        ]);

        return response()->json([
            'success' => false,
            'message' => $deviceCheck['message'],
        ], 403);
    }

    $attendance->clock_out = $now;
    $attendance->clock_out_latitude = $request->latitude;
    $attendance->clock_out_longitude = $request->longitude;

    // The device that closed the day, where none was recorded opening it.
    foreach (self::deviceColumns($device) as $column => $value) {
        if (blank($attendance->$column)) {
            $attendance->$column = $value;
        }
    }

    // Safe Carbon calculation
    $clockIn = Carbon::parse($attendance->clock_in);
    $minutes = $clockIn->diffInMinutes($now);
    $hours = $minutes / 60;

    $attendance->total_hours = round($hours, 2);

    // Status logic
    if ($hours < 4) {
        $attendance->status = 'half_day';
    } elseif ($attendance->status === 'half_day') {
        // Marked a half day for never clocking out, and now they have. Work
        // the day out again from when they came in, so a late arrival is not
        // quietly turned into a present one.
        $attendance->status = $this->statusFor(auth()->user(), $clockIn, $hours);
    } elseif ($attendance->status !== 'late') {
        $attendance->status = 'present';
    }

    $attendance->save();

    /*
    |--------------------------------------------------------------------------
    | Leaving early
    |--------------------------------------------------------------------------
    | Clocking out well before the shift ends costs half a day, taken off the
    | annual balance or, with none left, without pay. Clocking out at all -
    | even late - takes back a charge already made for not marking one.
    */
    $endsAt = \App\Support\DutyRoster::endsAt($attendance->user, $attendance->date ?: $now);

    $earlyBy = $endsAt && $now->lt($endsAt)
        ? $now->diffInMinutes($endsAt)
        : 0;

    $charged = null;

    /*
    | With the time rule in force nothing is charged today at all. The
    | minutes go against the day and the month is settled at the end of it,
    | so what the employee is told here is the figure, not a verdict - and
    | they have the rest of the month to make it up.
    */
    $timeRule = \App\Support\TimeShortfall::enabled();

    if ($timeRule) {

        // A charge from before the rule changed is still taken back by
        // clocking out, so nobody is left carrying an old half day for a day
        // they did in fact close.
        \App\Support\HalfDayCharge::reverse(
            $attendance,
            \App\Support\AttendanceRules::MISSING_CLOCK_OUT
        );

    } else {

        // This employee's own allowance where they have one, else the company
        // rule - somebody with a standing arrangement to leave earlier is not
        // charged half a day for keeping to it.
        $earlyLimit = \App\Support\AttendanceRules::earlyMinutesFor($attendance->user);

        if ($earlyBy >= $earlyLimit) {

            $charged = \App\Support\HalfDayCharge::charge(
                $attendance,
                \App\Support\AttendanceRules::EARLY_CLOCK_OUT
            );

        } else {

            \App\Support\HalfDayCharge::reverse(
                $attendance,
                \App\Support\AttendanceRules::MISSING_CLOCK_OUT
            );
        }
    }

    $attendance->refresh();

    $lines = [
        'Clock Out Successful',
        '',
        'Date: '.$now->toDateString(),
        'Clock In: '.$attendance->clock_in,
        'Clock Out: '.$attendance->clock_out,
        'Total Hours: '.$attendance->total_hours,
    ];

    if ($endsAt) {
        $lines[] = 'Shift Ends: '.$endsAt->format('h:i A');
    }

    $reply = 'Clock-out successful!';

    /*
    | Under the time rule: say what today cost in minutes, and where the
    | month stands, so the figure is never a surprise at the end of it.
    */
    if ($timeRule) {

        $today = \App\Support\TimeShortfall::forDay(
            $attendance->user,
            \Carbon\Carbon::parse($attendance->date ?: $now)->startOfDay(),
            $attendance,
            $now
        );

        if ($today['minutes'] > 0) {

            $short = \App\Support\TimeShortfall::label($today['minutes']);

            $month = \App\Support\MonthlyShortfall::forUser(
                $attendance->user,
                $now->copy()->startOfMonth(),
                $now
            );

            $lines[] = '';
            $lines[] = 'Time short today: '.$short.'.';
            $lines[] = 'This month so far: '
                .\App\Support\TimeShortfall::label($month['minutes']).'.';
            $lines[] = 'Nothing is deducted today. At the end of the month the total is '
                .'worked out - '.\App\Support\TimeShortfall::tiersSentence()
                .' - and taken off your leave balance.';

            $reply = 'Clock-out recorded. Time short today: '.$short
                .'. This month so far: '.\App\Support\TimeShortfall::label($month['minutes']).'.';

        } else {
            $lines[] = '';
            $lines[] = 'Full day completed. Nothing short today.';
        }
    }

    if ($charged) {

        $cost = $charged->type === 'annual'
            ? 'Half a day has been taken off your annual leave balance.'
            : 'You have no annual leave left, so this half day is without pay.';

        $lines[] = '';
        $lines[] = 'You clocked out '.$earlyBy.' minutes before your shift ended, so half a day has been charged.';
        $lines[] = $cost;

        $reply = 'Clock-out recorded. You left '.$earlyBy.' minutes early, so half a day has been charged. '.$cost;
    }

    $body = implode("\n", $lines)
        ."\nCheckout Location: ".$request->latitude.", ".$request->longitude;

    // Send Email
    try {
        Mail::raw($body, function ($message) {
            $message->to(auth()->user()->email)
                    ->subject('Clock Out Confirmation');
        });
    } catch (\Exception $e) {
        Log::error('ClockOut Mail Error: '.$e->getMessage());
    }

    // And on WhatsApp, where there is a number on file.
    try {
        if (filled(auth()->user()->mobile)) {
            app(\App\Services\WahaService::class)
                ->sendToMobile(auth()->user()->mobile, implode("\n", $lines)."\n\n- LSAF HR");
        }
    } catch (\Throwable $e) {
        Log::error('ClockOut WhatsApp Error: '.$e->getMessage());
    }

    // Both the dashboard and the attendance page post this over fetch and
    // read JSON back, same as clock-in.
    return response()->json([
        'success' => true,
        'message' => $reply,
    ]);


}   /*
    |--------------------------------------------------------------------------
    | Admin Edit Attendance
    |--------------------------------------------------------------------------
    */
    public function edit($id)
    {
        $attendance = Attendance::with('user')->findOrFail($id);

        // Shown on the form so it is clear what "work it out" will decide.
        $shift = $attendance->user
            ? \App\Support\DutyRoster::shiftFor($attendance->user, $attendance->date ?: $attendance->clock_in)
            : null;

        return view('attendance.edit', compact('attendance', 'shift'));
    }


    public function autoClockOut()
{

$now = \Carbon\Carbon::now('Asia/Karachi');

$attendances = \App\Models\Attendance::whereNull('clock_out')
    ->with('user')
    ->get();

foreach ($attendances as $attendance) {

    $user = $attendance->user;
    /*
    |--------------------------------------------------------------------------
    | Scheduled End Time
    |--------------------------------------------------------------------------
    */

    $scheduleEnd = \Carbon\Carbon::parse(
        $attendance->date.' '.$user->shift_end_time
    );

    $autoClockOut = $scheduleEnd->copy()->addMinutes(30);

    /*
    |--------------------------------------------------------------------------
    | If Admin Allowed Overtime
    |--------------------------------------------------------------------------
    */

    if ($attendance->overtime_allowed_until) {

        $autoClockOut = \Carbon\Carbon::parse(
            $attendance->overtime_allowed_until
        )->addMinutes(30);

    }

    /*
    |--------------------------------------------------------------------------
    | Auto Clock Out
    |--------------------------------------------------------------------------
    */

    if ($now >= $autoClockOut) {

        $clockIn = \Carbon\Carbon::parse($attendance->clock_in);

        // Prevent negative hours
        if ($autoClockOut < $clockIn) {
            $autoClockOut = $clockIn->copy()->addMinutes(1);
        }

        $attendance->clock_out = $autoClockOut;

        $minutes = $clockIn->diffInMinutes($autoClockOut);

        $attendance->total_hours = round($minutes / 60, 2);

        $attendance->save();

        try {

    Mail::raw(
        "Auto Clock-Out Notification\n\n".
        "Date: ".$attendance->date."\n".
        "Clock In: ".$attendance->clock_in."\n".
        "Clock Out: ".$attendance->clock_out."\n".
        "Total Hours: ".$attendance->total_hours."\n\n".
        "Reason: You did not clock out before shift end.",
        function ($message) use ($attendance) {

            $message->to($attendance->user->email)
                ->subject('Auto Clock-Out Recorded');

        }
    );

} catch (\Exception $e) {

    Log::error('Auto ClockOut Mail Error: '.$e->getMessage());

}
    }
}

}
    /*
    |--------------------------------------------------------------------------
    | Admin Update Attendance
    |--------------------------------------------------------------------------
    */

    /**
     * What an arrival on a given day amounts to.
     *
     * Measured against the shift that employee was actually rostered on for
     * that date, including a one-off change, rather than a fixed clock time:
     * somebody on an 11:30 shift arriving at 10:13 is early, not late.
     */
    protected function statusFor(?\App\Models\User $user, Carbon $clockIn, ?float $totalHours): string
    {
        // A short day is a half day whether or not it also started late,
        // otherwise the half day disappears behind the lateness.
        if ($totalHours !== null && $totalHours < 4) {
            return 'half_day';
        }

        if (!$user) {
            return 'present';
        }

        $lateAfter = \App\Support\DutyRoster::lateAfter($user, $clockIn);

        // Not rostered that day, so there is nothing to be late for.
        if (!$lateAfter) {
            return 'present';
        }

        return $clockIn->greaterThan($lateAfter) ? 'late' : 'present';
    }

    public function update(Request $request, $id)
    {
        $attendance = Attendance::with('user')->findOrFail($id);

        $request->validate([
            'clock_in'  => 'required|string',
            'clock_out' => 'nullable|string',
            'status'    => 'nullable|in:auto,present,late,half_day,absent',
        ]);

        $clockIn = Carbon::parse($request->clock_in)->setTimezone('Asia/Karachi');

        $clockOut = $request->clock_out
            ? Carbon::parse($request->clock_out)->setTimezone('Asia/Karachi')
            : null;

        $totalHours = null;

        if ($clockOut && $clockOut->greaterThan($clockIn)) {
            $totalHours = round($clockIn->diffInMinutes($clockOut) / 60, 2);
        }

        $status = $request->input('status', 'auto');

        if ($status === 'auto' || $status === null) {
            $status = $this->statusFor($attendance->user, $clockIn, $totalHours);
        }

        $attendance->update([
            'clock_in'    => $clockIn,
            'clock_out'   => $clockOut,
            'total_hours' => $totalHours,
            'status'      => $status,

            // Said on the record, so a time that was typed in rather than
            // marked can always be told apart, and traced to whoever did it.
            'edited_by'   => auth()->id(),
            'edited_at'   => now(),
        ]);

        return redirect()->route('admin.attendance.index')
            ->with('success', 'Attendance updated successfully');
    }

    /*
    |--------------------------------------------------------------------------
    | Admin Dashboard (Latest on Top)
    |--------------------------------------------------------------------------
    */
    public function adminIndex(Request $request)
    {
        $month = $request->month ?? now('Asia/Karachi')->format('Y-m');
        $monthCarbon = Carbon::parse($month);

        $records = Attendance::with('user')
            ->whereMonth('clock_in', $monthCarbon->month)
            ->whereYear('clock_in', $monthCarbon->year)
            ->orderByDesc('clock_in')
            ->get();

        return view('attendance.admin-index', compact('records','month'));
    }

    /*
    |--------------------------------------------------------------------------
    | Delete Attendance
    |--------------------------------------------------------------------------
    */
    public function destroy($id)
    {
        Attendance::findOrFail($id)->delete();
        return back()->with('success','Attendance deleted');
    }

    /*
    |--------------------------------------------------------------------------
    | Attendance Percentage Calculator
    |--------------------------------------------------------------------------
    */
    public function percentage($userId, $month)
    {
        $monthCarbon = Carbon::parse($month);
        $totalDays = $monthCarbon->daysInMonth;

        $presentDays = Attendance::where('user_id',$userId)
            ->whereMonth('clock_in',$monthCarbon->month)
            ->whereYear('clock_in',$monthCarbon->year)
            ->whereIn('status',['present','late','half_day'])
            ->count();

        return round(($presentDays / $totalDays) * 100,2);
    }

    /*
    |--------------------------------------------------------------------------
    | Export Excel
    |--------------------------------------------------------------------------
    */
    public function export(Request $request)
    {
        return Excel::download(
            new AttendanceExport($request->month),
            'attendance.xlsx'
        );
    }

    /**
     * The month's report as a PDF, one row per calendar day.
     *
     * Listing only the days with a clock-in hid the ones that matter most:
     * leave, absences and days off all showed up as nothing at all.
     */
    protected function monthlyAttendancePdf(User $user, Carbon $month)
    {
        $sheet = \App\Support\MonthlyAttendanceSheet::build($user, $month);

        return Pdf::loadView('attendance.monthly-report', [
            'user'   => $user,
            'days'   => $sheet['days'],
            'totals' => $sheet['totals'],
            'month'  => $month->format('F Y'),
        ]);
    }

    public function sendMonthlyAttendance($userId, $month)
{
    $monthCarbon = Carbon::parse($month);

    $user = User::findOrFail($userId);

    $pdf = $this->monthlyAttendancePdf($user, $monthCarbon);

    Mail::send([], [], function ($message) use ($user, $pdf, $monthCarbon) {
        $message->to($user->email)
            ->subject('Monthly Attendance Report - '.$monthCarbon->format('F Y'))
            ->attachData($pdf->output(), 'attendance.pdf');
    });
}

    public function downloadMonthlyAttendance($userId, $month)
{
    $monthCarbon = Carbon::parse($month);

    $user = User::findOrFail($userId);

    return $this->monthlyAttendancePdf($user, $monthCarbon)->download(
        $user->name.'_attendance_'.$monthCarbon->format('F_Y').'.pdf'
    );
}

    /*
    |--------------------------------------------------------------------------
    | Monthly Analytics API
    |--------------------------------------------------------------------------
    */
    public function analytics($month)
    {
        $monthCarbon = Carbon::parse($month);

        $data = Attendance::selectRaw('status, COUNT(*) as total')
            ->whereMonth('clock_in',$monthCarbon->month)
            ->whereYear('clock_in',$monthCarbon->year)
            ->groupBy('status')
            ->pluck('total','status');

        return response()->json($data);
    }

    public function details(Request $request)
{

$attendance = Attendance::where('user_id',$request->user_id)
->whereDate('clock_in',$request->date)
->first();

if(!$attendance){
return "No attendance record.";
}

return view('admin.partials.attendance-details',compact('attendance'));

}


    /**
     * Live indicator on the attendance page.
     *
     * Decided by the same rules the clock-in itself uses, so what the page
     * shows and what the server will accept cannot disagree.
     */
    public function checkLocation(Request $request)
    {
        $user = auth()->user();

        $result = \App\Support\AttendanceLocation::check(
            $user,
            $request->latitude,
            $request->longitude
        );

        return response()->json([
            'status'   => $result['reason'] === 'inside' ? 'inside'
                        : ($result['allowed'] ? 'override' : 'outside'),
            'office'   => $result['office']?->name,
            'distance' => $result['distance'] !== null
                ? \App\Support\AttendanceLocation::readable($result['distance'])
                : null,
            'message'  => $result['message'],
        ]);
    }

}
