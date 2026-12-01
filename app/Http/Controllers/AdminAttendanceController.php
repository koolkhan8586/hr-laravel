<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Attendance;
use App\Models\User;
use App\Models\Leave;
use App\Exports\StaffMonthlyReportExport;
use Maatwebsite\Excel\Facades\Excel;
use Carbon\Carbon;

class AdminAttendanceController extends Controller
{

public function dashboard()
{
    $date = request('date', now()->toDateString());

/*
|--------------------------------------------------------------------------
| Present
|--------------------------------------------------------------------------
*/

$present = Attendance::whereDate('date',$date)
    ->where('status','present')
    ->distinct('user_id')
    ->count('user_id');

/*
|--------------------------------------------------------------------------
| Late
|--------------------------------------------------------------------------
*/

$late = Attendance::whereDate('date',$date)
    ->where('status','late')
    ->distinct('user_id')
    ->count('user_id');

/*
|--------------------------------------------------------------------------
| Half Day
|--------------------------------------------------------------------------
*/

$halfday = Attendance::whereDate('date',$date)
    ->where('status','half_day')
    ->distinct('user_id')
    ->count('user_id');

/*
|--------------------------------------------------------------------------
| Leave
|--------------------------------------------------------------------------
*/

$leave = Leave::where('status','approved')
    ->whereDate('start_date','<=',$date)
    ->whereDate('end_date','>=',$date)
    ->count();

/*
|--------------------------------------------------------------------------
| Working Employees
|--------------------------------------------------------------------------
*/

$working = Attendance::whereDate('date',$date)
    ->whereNotNull('clock_in')
    ->whereNull('clock_out')
    ->with('user')
    ->get()
    ->unique('user_id');


/* Work From Home Today */

$today = now()->toDateString();

$wfhToday = \App\Models\WorkFromHome::with('user')
->whereDate('start_date','<=',$today)
->whereDate('end_date','>=',$today)
->get();

$wfhCount = $wfhToday->count();
/*
|--------------------------------------------------------------------------
| Attendance Users
|--------------------------------------------------------------------------
*/

$attendanceUsers = Attendance::whereDate('date',$date)
    ->pluck('user_id');

/*
|--------------------------------------------------------------------------
| Leave Users
|--------------------------------------------------------------------------
*/

$leaveUsers = Leave::where('status','approved')
    ->whereDate('start_date','<=',$date)
    ->whereDate('end_date','>=',$date)
    ->pluck('user_id');

/*
|--------------------------------------------------------------------------
| Absent Employees
|--------------------------------------------------------------------------
*/

$today = $date;

/* WFH users */

$wfhUsers = \App\Models\WorkFromHome::whereDate('start_date','<=',$today)
    ->whereDate('end_date','>=',$today)
    ->pluck('user_id')
    ->toArray();

/* Holiday users */

$holidayUsers = [];

$holidays = \App\Models\Holiday::with('users')
    ->whereDate('start_date','<=',$today)
    ->whereDate('end_date','>=',$today)
    ->get();

foreach($holidays as $h){

    if($h->for_all == 1){

        $holidayUsers = User::where('role','employee')
            ->pluck('id')
            ->toArray();

    }else{

        foreach($h->users as $u){
            $holidayUsers[] = $u->id;
        }

    }

}

/* Weekend check */

$isWeekend = \Carbon\Carbon::parse($today)->isWeekend();

/* Absent employees */

$absentEmployees = collect();

if(!$isWeekend){

$absentEmployees = User::where('role','employee')
    ->forAttendanceRoster()
    ->whereNotIn('id',$attendanceUsers)
    ->whereNotIn('id',$leaveUsers)
    ->whereNotIn('id',$wfhUsers)
    ->whereNotIn('id',$holidayUsers)
    ->get();

}

$absent = $absentEmployees->count();

/* Work From Home Today */

$today = now()->toDateString();

$wfhToday = \App\Models\WorkFromHome::with('user')
    ->whereDate('start_date','<=',$today)
    ->whereDate('end_date','>=',$today)
    ->get();

$wfhCount = $wfhToday->count();

return view('admin.attendance-dashboard', compact(
'present',
'late',
'halfday',
'leave',
'absent',
'working',
'wfhToday',
'wfhCount',
'date'
));

}


/*
|--------------------------------------------------------------------------
| Manual Attendance Entry
|--------------------------------------------------------------------------
*/

public function manualMarkAttendance(Request $request)
{
    $request->validate([
        'user_id' => 'required|exists:users,id',
        'date' => 'required|date',
        'clock_in' => 'required',
        'clock_out' => 'nullable'
    ]);

    $date = $request->date;

$clockIn = Carbon::parse($date . ' ' . $request->clock_in)
    ->setTimezone('Asia/Karachi');

$clockOut = $request->clock_out
    ? Carbon::parse($date . ' ' . $request->clock_out)
        ->setTimezone('Asia/Karachi')
    : null;

    $status = 'present';

    // Late after 9:45
    if ($clockIn->gt(Carbon::parse($date.' 09:45:00'))) {
        $status = 'late';
    }

    $totalHours = null;

    if ($clockOut) {

        $minutes = $clockIn->diffInMinutes($clockOut);
        $hours = $minutes / 60;

        $totalHours = round($hours,2);

        if ($hours < 4) {
            $status = 'half_day';
        }
    }

    $existing = Attendance::where('user_id', $request->user_id)
        ->whereDate('date', $date)
        ->first();

    $values = [
        'clock_in' => $clockIn,
        'clock_out' => $clockOut,
        'status' => $status,
        'total_hours' => $totalHours,
    ];

    // Typed in by an admin: no position and no device, so say who did it. A
    // day the employee did mark themselves keeps that, and only records that
    // somebody changed the times afterwards.
    // Rows from before marked_via existed carry a device instead; a day with
    // either was the employee's own, and typing over it is an edit.
    if ($existing && ($existing->marked_via === 'self' || $existing->device_kind)) {
        $values += ['edited_by' => auth()->id(), 'edited_at' => now()];
    } else {
        $values += ['marked_via' => 'manual', 'marked_by' => auth()->id()];
    }

    Attendance::updateOrCreate(
        ['user_id' => $request->user_id, 'date' => $date],
        $values
    );

    return back()->with('success','Attendance marked successfully.');
}


/*
|--------------------------------------------------------------------------
| Live Attendance Table
|--------------------------------------------------------------------------
*/

public function liveAttendance()
{
    $today = Carbon::today('Asia/Karachi');

    $working = Attendance::whereDate('date',$today)
        ->whereNotNull('clock_in')
        ->whereNull('clock_out')
        ->with('user')
        ->get()
        ->unique('user_id');

    return view('admin.partials.live-attendance-table', compact('working'));
}


/*
|--------------------------------------------------------------------------
| Attendance List
|--------------------------------------------------------------------------
*/

public function attendanceList($type)
{

$today = request('date', Carbon::today('Asia/Karachi')->toDateString());

/*
|--------------------------------------------------------------------------
| Leave Records
|--------------------------------------------------------------------------
*/

if ($type === 'leave') {

$records = Leave::where('status','approved')
->whereDate('start_date','<=',$today)
->whereDate('end_date','>=',$today)
->with('user')
->get();

return view('admin.attendance-list', compact('records','type'));
}

/*
|--------------------------------------------------------------------------
| Work From Home
|--------------------------------------------------------------------------
*/

if ($type === 'wfh') {

$records = \App\Models\WorkFromHome::whereDate('start_date','<=',$today)
->whereDate('end_date','>=',$today)
->with('user')
->get();

return view('admin.attendance-list', compact('records','type'));
}

/*
|--------------------------------------------------------------------------
| Working Employees
|--------------------------------------------------------------------------
*/

if ($type === 'working') {

$records = Attendance::whereDate('date',$today)
->whereNotNull('clock_in')
->whereNull('clock_out')
->with('user')
->get()
->unique('user_id');

return view('admin.attendance-list', compact('records','type'));
}

/*
|--------------------------------------------------------------------------
| Absent Employees
|--------------------------------------------------------------------------
*/

if ($type === 'absent') {

$attendanceUsers = Attendance::whereDate('date',$today)->pluck('user_id');

$leaveUsers = Leave::where('status','approved')
->whereDate('start_date','<=',$today)
->whereDate('end_date','>=',$today)
->pluck('user_id');

$wfhUsers = \App\Models\WorkFromHome::whereDate('start_date','<=',$today)
->whereDate('end_date','>=',$today)
->pluck('user_id');

/*
|--------------------------------------------------------------------------
| Holiday Users
|--------------------------------------------------------------------------
*/

$holidayUsers = [];

$holidays = \App\Models\Holiday::with('users')
->whereDate('start_date','<=',$today)
->whereDate('end_date','>=',$today)
->get();

foreach($holidays as $h){

if($h->for_all == 1){

$holidayUsers = User::where('role','employee')
->pluck('id')
->toArray();

}else{

foreach($h->users as $u){
$holidayUsers[] = $u->id;
}

}

}

/*
|--------------------------------------------------------------------------
| Weekend Check
|--------------------------------------------------------------------------
*/

$isWeekend = \Carbon\Carbon::parse($today)->isWeekend();

/*
|--------------------------------------------------------------------------
| Absent Records
|--------------------------------------------------------------------------
*/

if(!$isWeekend){

$records = User::where('role','employee')
->forAttendanceRoster()
->whereNotIn('id',$attendanceUsers)
->whereNotIn('id',$leaveUsers)
->whereNotIn('id',$wfhUsers)
->whereNotIn('id',$holidayUsers)
->get();

}else{

$records = collect();

}

return view('admin.attendance-list', compact('records','type'));

}
/*
|--------------------------------------------------------------------------
| Present / Late / Half Day
|--------------------------------------------------------------------------
*/

$statusMap = [
'present' => 'present',
'late' => 'late',
'halfday' => 'half_day'
];

if (isset($statusMap[$type])) {

$records = Attendance::whereDate('date',$today)
->where('status',$statusMap[$type])
->with('user')
->get();

return view('admin.attendance-list', compact('records','type'));
}

abort(404);

}

public function allowOvertime(Request $request)
{

$attendance = \App\Models\Attendance::findOrFail($request->attendance_id);

$attendance->overtime_allowed_until =
$attendance->date.' '.$request->overtime_until;

$attendance->save();

return back()->with('success','Overtime allowed.');

}

public function calendarEvents()
{

$events = [];

/* Holidays */


$holidays = \App\Models\Holiday::all();

foreach($holidays as $holiday){

    /* If holiday is for all employees */
    if($holiday->employee_id == null){

        $events[] = [
            'title' => 'Holiday: '.$holiday->title,
            'start' => $holiday->start_date,
            'end'   => $holiday->end_date,
            'color' => 'red'
        ];

    }

    /* If holiday is assigned to a specific employee */
    else{

        $employee = \App\Models\User::find($holiday->employee_id);

        $events[] = [
            'title' => $holiday->title.' ('.$employee->name.')',
            'start' => $holiday->start_date,
            'end'   => $holiday->end_date,
            'color' => 'orange'
        ];

    }

}


/* Leave */

$leaves = \App\Models\Leave::where('status','approved')->get();

foreach($leaves as $leave){

$events[] = [
'title' => $leave->user->name.' (Leave)',
'start' => $leave->start_date,
'end' => $leave->end_date,
'color' => 'orange'
];

}

/* Work From Home */

$wfh = \App\Models\WorkFromHome::with('user')->get();

foreach($wfh as $item){

$events[] = [
'title' => $item->user->name.' (WFH)',
'start' => $item->start_date,
'end' => $item->end_date,
'color' => 'blue'
];

}

/* Attendance */

$attendance = \App\Models\Attendance::with('user')
    ->whereDate('date', now()->toDateString())
    ->orderBy('clock_in', 'asc')
    ->get()
    ->unique('user_id');

foreach($attendance as $att){

    $events[] = [
        'title' => $att->user->name.' Present',
        'start' => $att->clock_in,
        'color' => 'green'
    ];
}

return response()->json($events);

}

public function attendanceCalendar(Request $request)
{

    $month = $request->month ?? now()->format('Y-m');

    $start = \Carbon\Carbon::parse($month.'-01')->startOfMonth();
    $end   = \Carbon\Carbon::parse($month.'-01')->endOfMonth();

    /*
    |--------------------------------------------------------------------------
    | Users
    |--------------------------------------------------------------------------
    */

    // Payroll-only staff never mark attendance, so a calendar of theirs would
    // be a wall of crosses. They come back with ?include_payroll_only=1.
    $includePayrollOnly = $request->boolean('include_payroll_only');

    $users = \App\Models\User::where('role','employee')
        ->employed()
        ->when(!$includePayrollOnly, fn ($q) => $q->tracked())
        ->orderBy('name','asc')
        ->get();

    /*
    |--------------------------------------------------------------------------
    | 🔥 NEW: All Employees (for toggle filter)
    |--------------------------------------------------------------------------
    */

    $allEmployees = \App\Models\User::where('role','employee')
        ->employed()
        ->when(!$includePayrollOnly, fn ($q) => $q->tracked())
        ->orderBy('name','asc')
        ->get();

    $payrollOnlyCount = \App\Models\User::where('role','employee')->payrollOnly()->count();

    /*
    |--------------------------------------------------------------------------
    | Attendance (Optimized)
    |--------------------------------------------------------------------------
    */

    $attendances = \App\Models\Attendance::whereBetween('date',[$start,$end])
        ->get()
        ->groupBy(function($item){
            return $item->user_id.'_'.$item->date;
        });

    /*
    |--------------------------------------------------------------------------
    | Leaves
    |--------------------------------------------------------------------------
    */

    $leaves = \App\Models\Leave::where('status','approved')
        ->where(function($q) use ($start,$end){

            $q->whereBetween('start_date',[$start,$end])
              ->orWhereBetween('end_date',[$start,$end]);

        })
        ->get()
        ->groupBy('user_id');

    /*
    |--------------------------------------------------------------------------
    | Holidays
    |--------------------------------------------------------------------------
    */

    $holidays = \App\Models\Holiday::with('users')->get();

    /*
    |--------------------------------------------------------------------------
    | Work From Home
    |--------------------------------------------------------------------------
    */

    $wfhData = \App\Models\WorkFromHome::all()
        ->groupBy('user_id');

    /*
    |--------------------------------------------------------------------------
    | Leave Without Pay
    |--------------------------------------------------------------------------
    | Unpaid days are the ones the salary has to answer for, so the calendar
    | marks them differently and carries the running total and what it comes
    | to at the end of each row.
    */

    $withoutPay = \App\Support\WithoutPayLeave::forMonth($users, $start->copy());

    $wopBasisLabel = \App\Support\WithoutPayLeave::basisLabel($start->copy());

    $deductAbsences = \App\Support\AttendanceRules::deductsAbsences();

    /*
    |--------------------------------------------------------------------------
    | Who was due in, and when
    |--------------------------------------------------------------------------
    | The grid used to grey out every Saturday and Sunday, whoever the
    | employee was, while the unpaid columns counted the roster. Somebody
    | rostered on a Saturday who did not come in therefore read as a quiet
    | dash and still lost a day's pay. Both now come from the same place.
    */
    $roster = \App\Support\DutyRoster::workingDatesFor($users, $start, $end);

    // Nobody has said when these people are due in, so nothing is counted
    // against them - but somebody should set their schedule.
    $withoutRoster = $users->filter(fn ($u) => !$roster[$u->id]['known'])->values();

    $offDayRuleLabel = \App\Support\AttendanceRules::daysNeedingScheduleLabel();

    /*
    |--------------------------------------------------------------------------
    | FINAL RETURN (ONLY ONE)
    |--------------------------------------------------------------------------
    */

    return view('admin.attendance-calendar', compact(
        'users',
        'allEmployees', // 🔥 NEW
        'attendances',
        'leaves',
        'holidays',
        'wfhData',
        'withoutPay',
        'wopBasisLabel',
        'deductAbsences',
        'roster',
        'withoutRoster',
        'offDayRuleLabel',
        'start',
        'end',
        'month',
        'includePayrollOnly',
        'payrollOnlyCount'
    ));
}


public function attendanceDetails($user,$date)
{

$record = \App\Models\Attendance::where('user_id',$user)
    ->whereDate('date',$date)
    ->first();

return response()->json($record);

}

public function monthlySummary(Request $request)
{

$month = $request->month ?? now()->format('Y-m');

$start = \Carbon\Carbon::parse($month.'-01')->startOfMonth();
$end   = \Carbon\Carbon::parse($month.'-01')->endOfMonth();

/* Employees */

$includePayrollOnly = $request->boolean('include_payroll_only');

$users = \App\Models\User::where('role','employee')
->employed()
->when(!$includePayrollOnly, fn ($q) => $q->tracked())
->orderBy('name','asc')
->get();

$payrollOnlyCount = \App\Models\User::where('role','employee')->payrollOnly()->count();

$data = [];

/*
| Counted by walking each employee's month through MonthlyAttendanceSheet,
| the same thing the employee's own monthly report prints. Counting the
| attendance rows directly, as this used to, missed half days taken as
| leave: the day has an approved half day leave on it and an attendance row
| that says Late, so it landed under Leave and the Half Day column read 0
| while the employee's own report showed it as a half day.
|
| It also means a holiday and a weekly off are no longer counted as
| absences - the old absent figure was every weekday of the month that had
| no record, holidays and days not yet reached included.
*/
foreach($users as $user){

$sheet = \App\Support\MonthlyAttendanceSheet::build($user, $start->copy());

$t = $sheet['totals'];

// Days the employee was actually due in: a holiday or their weekly off is
// not one, so neither counts for or against them.
$workingDays = $t['present'] + $t['late'] + $t['half_day']
    + $t['leave'] + $t['wfh'] + $t['absent'];

// A half day is half a day attended.
$attended = $t['present'] + $t['late'] + $t['wfh'] + ($t['half_day'] * 0.5);

$attendancePercent = $workingDays > 0
? round(($attended / $workingDays) * 100)
: 0;

$data[] = [

'user' => $user,
'present' => $t['present'],
'late' => $t['late'],
'halfday' => $t['half_day'],
'leave' => $t['leave'],
'wfh' => $t['wfh'],
'holiday' => $t['holiday'],
'off' => $t['off'],
'absent' => $t['absent'],
'hours' => $t['hours'],
'working_days' => $workingDays,
'percent' => $attendancePercent

];

}

return view('admin.monthly-summary',compact(
'data',
'month',
'includePayrollOnly',
'payrollOnlyCount'
));

}

/*
|--------------------------------------------------------------------------
| Staff-wise Late Arrivals (Month)
|--------------------------------------------------------------------------
*/
public function staffLateReport(Request $request)
{
    $report = $this->buildStaffLateReport(
        $request->month ?? now()->format('Y-m'),
        $request->boolean('include_payroll_only')
    );

    return view('admin.reports.staff-late', $report);
}

public function exportStaffLateReport(Request $request)
{
    $report = $this->buildStaffLateReport(
        $request->month ?? now()->format('Y-m'),
        $request->boolean('include_payroll_only')
    );

    $rows = [];
    foreach ($report['data'] as $index => $row) {
        $details = $row['records']->map(function ($record) {
            $date = Carbon::parse($record->date)->format('d M Y');
            $time = $record->clock_in
                ? Carbon::parse($record->clock_in)->format('h:i A')
                : '-';

            return $date.' '.$time;
        })->implode('; ');

        $rows[] = [
            $index + 1,
            $row['user']->name,
            $row['user']->staff->employee_id ?? '-',
            $row['user']->staff->department ?? '-',
            $row['count'],
            $details ?: 'No late arrivals',
        ];
    }

    $filename = 'staff_late_'.$report['month'].'.xlsx';

    return Excel::download(
        new StaffMonthlyReportExport(
            ['#', 'Employee', 'Employee ID', 'Department', 'Late Count', 'Late Dates / Clock In'],
            $rows
        ),
        $filename
    );
}

/*
|--------------------------------------------------------------------------
| Staff-wise Absences (Month)
|--------------------------------------------------------------------------
*/
public function staffAbsentReport(Request $request)
{
    $report = $this->buildStaffAbsentReport(
        $request->month ?? now()->format('Y-m'),
        $request->boolean('include_payroll_only')
    );

    return view('admin.reports.staff-absent', $report);
}

public function exportStaffAbsentReport(Request $request)
{
    $report = $this->buildStaffAbsentReport(
        $request->month ?? now()->format('Y-m'),
        $request->boolean('include_payroll_only')
    );

    $rows = [];
    foreach ($report['data'] as $index => $row) {
        $details = collect($row['dates'])
            ->map(fn ($d) => Carbon::parse($d)->format('d M Y'))
            ->implode('; ');

        $rows[] = [
            $index + 1,
            $row['user']->name,
            $row['user']->staff->employee_id ?? '-',
            $row['user']->staff->department ?? '-',
            $row['count'],
            $details ?: 'No absences',
        ];
    }

    $filename = 'staff_absence_'.$report['month'].'.xlsx';

    return Excel::download(
        new StaffMonthlyReportExport(
            ['#', 'Employee', 'Employee ID', 'Department', 'Absent Days', 'Absent Dates'],
            $rows
        ),
        $filename
    );
}

/*
|--------------------------------------------------------------------------
| Staff-wise Leave (Month)
|--------------------------------------------------------------------------
*/
public function staffLeaveReport(Request $request)
{
    $report = $this->buildStaffLeaveReport(
        $request->month ?? now()->format('Y-m'),
        $request->boolean('include_payroll_only')
    );

    return view('admin.reports.staff-leave', $report);
}

public function exportStaffLeaveReport(Request $request)
{
    $report = $this->buildStaffLeaveReport(
        $request->month ?? now()->format('Y-m'),
        $request->boolean('include_payroll_only')
    );

    $rows = [];
    foreach ($report['data'] as $index => $row) {
        $details = collect($row['leaves'])->map(function ($item) {
            $leave = $item['leave'];

            return ucfirst(str_replace('_', ' ', $leave->type)).' '.
                Carbon::parse($leave->start_date)->format('d M Y').' to '.
                Carbon::parse($leave->end_date)->format('d M Y').
                ' ('.$item['days_in_month'].' days)';
        })->implode('; ');

        $rows[] = [
            $index + 1,
            $row['user']->name,
            $row['user']->staff->employee_id ?? '-',
            $row['user']->staff->department ?? '-',
            $row['count'],
            $row['days'],
            $details ?: 'No leave',
        ];
    }

    $filename = 'staff_leave_'.$report['month'].'.xlsx';

    return Excel::download(
        new StaffMonthlyReportExport(
            ['#', 'Employee', 'Employee ID', 'Department', 'Applications', 'Days in Month', 'Leave Details'],
            $rows
        ),
        $filename
    );
}

/**
 * Employees an attendance report should cover.
 *
 * Payroll-only staff are left out unless they are asked for, so they stop
 * filling the reports with absences they were never expected to avoid.
 */
protected function reportRoster(bool $includePayrollOnly = false)
{
    $query = User::where('role', 'employee')->with('staff')->employed();

    if (!$includePayrollOnly) {
        $query->tracked();
    }

    return $query->orderBy('name')->get();
}

/** How many employees the payroll-only filter is currently hiding. */
protected function payrollOnlyCount(): int
{
    return User::where('role', 'employee')->payrollOnly()->count();
}

protected function buildStaffLateReport(string $month, bool $includePayrollOnly = false): array
{
    $start = Carbon::parse($month.'-01')->startOfMonth();
    $end   = Carbon::parse($month.'-01')->endOfMonth();

    $users = $this->reportRoster($includePayrollOnly);

    $lateRecords = Attendance::with('user')
        ->whereBetween('date', [$start, $end])
        ->where('status', 'late')
        ->orderBy('date')
        ->get()
        ->groupBy('user_id');

    $data = [];
    $totalLate = 0;

    foreach ($users as $user) {
        $records = $lateRecords->get($user->id, collect());
        $count = $records->count();
        $totalLate += $count;

        $data[] = [
            'user' => $user,
            'count' => $count,
            'records' => $records,
        ];
    }

    usort($data, fn ($a, $b) => $b['count'] <=> $a['count']);

    return [
        'data' => $data,
        'month' => $month,
        'totalLate' => $totalLate,
        'staffWithLate' => collect($data)->where('count', '>', 0)->count(),
        'includePayrollOnly' => $includePayrollOnly,
        'payrollOnlyCount' => $this->payrollOnlyCount(),
    ];
}

protected function buildStaffAbsentReport(string $month, bool $includePayrollOnly = false): array
{
    $start = Carbon::parse($month.'-01')->startOfMonth();
    $end   = Carbon::parse($month.'-01')->endOfMonth();

    // Do not count future weekdays in the current month
    $rangeEnd = $end->copy();
    if ($end->isFuture()) {
        $rangeEnd = now()->copy()->startOfDay();
    }

    $users = $this->reportRoster($includePayrollOnly);

    $employeeIds = $users->pluck('id');

    // Compare plain dates. Handing a datetime to a date column makes the first
    // of the month fall outside the range on some drivers, which then reads as
    // an absence for everybody.
    $attendanceByUserDate = Attendance::whereBetween('date', [
            $start->toDateString(),
            $rangeEnd->toDateString(),
        ])
        ->whereIn('user_id', $employeeIds)
        ->get()
        ->groupBy(fn ($row) => $row->user_id.'_'.Carbon::parse($row->date)->toDateString());

    $leaves = Leave::where('status', 'approved')
        ->whereDate('start_date', '<=', $rangeEnd)
        ->whereDate('end_date', '>=', $start)
        ->whereIn('user_id', $employeeIds)
        ->get();

    $wfhList = \App\Models\WorkFromHome::whereDate('start_date', '<=', $rangeEnd)
        ->whereDate('end_date', '>=', $start)
        ->whereIn('user_id', $employeeIds)
        ->get();

    $holidays = \App\Models\Holiday::with('users')
        ->whereDate('start_date', '<=', $rangeEnd)
        ->whereDate('end_date', '>=', $start)
        ->get();

    $absencesByUser = [];
    foreach ($users as $user) {
        $absencesByUser[$user->id] = [];
    }

    $day = $start->copy();
    while ($day->lte($rangeEnd)) {
        if ($day->isWeekend()) {
            $day->addDay();
            continue;
        }

        $dateStr = $day->toDateString();

        $holidayUsers = [];
        foreach ($holidays as $holiday) {
            $hStart = Carbon::parse($holiday->start_date)->startOfDay();
            $hEnd = Carbon::parse($holiday->end_date)->startOfDay();
            if ($day->lt($hStart) || $day->gt($hEnd)) {
                continue;
            }

            if ((int) $holiday->for_all === 1) {
                $holidayUsers = $employeeIds->all();
                break;
            }

            foreach ($holiday->users as $u) {
                $holidayUsers[] = $u->id;
            }
        }
        $holidayUsers = array_unique($holidayUsers);

        $leaveUsers = $leaves
            ->filter(fn ($leave) =>
                Carbon::parse($leave->start_date)->lte($day) &&
                Carbon::parse($leave->end_date)->gte($day)
            )
            ->pluck('user_id')
            ->all();

        $wfhUsers = $wfhList
            ->filter(fn ($wfh) =>
                Carbon::parse($wfh->start_date)->lte($day) &&
                Carbon::parse($wfh->end_date)->gte($day)
            )
            ->pluck('user_id')
            ->all();

        foreach ($users as $user) {
            if (in_array($user->id, $holidayUsers, true)) {
                continue;
            }
            if (in_array($user->id, $leaveUsers, true)) {
                continue;
            }
            if (in_array($user->id, $wfhUsers, true)) {
                continue;
            }

            $key = $user->id.'_'.$dateStr;
            $attendance = $attendanceByUserDate->get($key);

            if ($attendance && $attendance->isNotEmpty()) {
                $status = $attendance->first()->status;
                // Explicit absent rows count; present/late/half_day do not
                if ($status === 'absent') {
                    $absencesByUser[$user->id][] = $dateStr;
                }
                continue;
            }

            $absencesByUser[$user->id][] = $dateStr;
        }

        $day->addDay();
    }

    $data = [];
    $totalAbsent = 0;

    foreach ($users as $user) {
        $dates = $absencesByUser[$user->id] ?? [];
        $count = count($dates);
        $totalAbsent += $count;

        $data[] = [
            'user' => $user,
            'count' => $count,
            'dates' => $dates,
        ];
    }

    usort($data, fn ($a, $b) => $b['count'] <=> $a['count']);

    return [
        'data' => $data,
        'month' => $month,
        'totalAbsent' => $totalAbsent,
        'staffWithAbsent' => collect($data)->where('count', '>', 0)->count(),
        'includePayrollOnly' => $includePayrollOnly,
        'payrollOnlyCount' => $this->payrollOnlyCount(),
    ];
}

protected function buildStaffLeaveReport(string $month, bool $includePayrollOnly = false): array
{
    $start = Carbon::parse($month.'-01')->startOfMonth();
    $end   = Carbon::parse($month.'-01')->endOfMonth();

    $users = $this->reportRoster($includePayrollOnly);

    $leaves = Leave::with('user')
        ->where('status', 'approved')
        ->whereDate('start_date', '<=', $end)
        ->whereDate('end_date', '>=', $start)
        ->orderBy('start_date')
        ->get()
        ->groupBy('user_id');

    $data = [];
    $totalDays = 0;
    $totalApplications = 0;

    foreach ($users as $user) {
        $userLeaves = $leaves->get($user->id, collect());
        $leaveRows = [];
        $daysInMonth = 0;

        foreach ($userLeaves as $leave) {
            $leaveStart = Carbon::parse($leave->start_date)->startOfDay();
            $leaveEnd = Carbon::parse($leave->end_date)->startOfDay();

            $overlapStart = $leaveStart->greaterThan($start) ? $leaveStart->copy() : $start->copy();
            $overlapEnd = $leaveEnd->lessThan($end) ? $leaveEnd->copy() : $end->copy();

            if ($leave->duration_type === 'half_day') {
                $days = 0.5;
            } else {
                $days = $overlapStart->diffInDays($overlapEnd) + 1;
            }

            $daysInMonth += $days;
            $leaveRows[] = [
                'leave' => $leave,
                'days_in_month' => $days,
            ];
        }

        $totalDays += $daysInMonth;
        $totalApplications += count($leaveRows);

        $data[] = [
            'user' => $user,
            'count' => count($leaveRows),
            'days' => $daysInMonth,
            'leaves' => $leaveRows,
        ];
    }

    usort($data, fn ($a, $b) => $b['days'] <=> $a['days']);

    return [
        'data' => $data,
        'month' => $month,
        'totalDays' => $totalDays,
        'totalApplications' => $totalApplications,
        'staffOnLeave' => collect($data)->where('count', '>', 0)->count(),
        'includePayrollOnly' => $includePayrollOnly,
        'payrollOnlyCount' => $this->payrollOnlyCount(),
    ];
}

    public function liveMap()
{
    $employees = \App\Models\Attendance::with('user')
        ->whereDate('date', now()->toDateString())
        ->whereNotNull('clock_in_latitude')
        ->get();

    $locations = \App\Models\OfficeLocation::all(); // ✅ ADD THIS

    return view('admin.attendance.live-map', compact('employees','locations'));
}

    /**
     * What marked the attendance.
     *
     * Every location rule passes for somebody who connects to an office
     * computer from home and marks attendance on it: the machine is standing
     * in the office, so its position and its address are both right. What
     * gives it away is the machine - a desktop browser rather than a phone,
     * and usually one that several employees have marked from.
     *
     * This is that list. One row per device, with the employees it has marked
     * for; the ones to look at are the devices with more than one name on
     * them and the marks that came from a computer.
     */
    public function devices(Request $request)
    {
        $month = $request->month ?? \Carbon\Carbon::now(\App\Support\AttendanceRules::TIMEZONE)->format('Y-m');

        $start = \Carbon\Carbon::parse($month.'-01')->startOfMonth();
        $end   = \Carbon\Carbon::parse($month.'-01')->endOfMonth();

        $marks = \App\Models\Attendance::with('user:id,name,employee_code,attendance_device_exempt')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->where(function ($q) {
                $q->whereNotNull('device_id')->orWhereNotNull('device_kind');
            })
            ->orderByDesc('date')
            ->get();

        // Marks from before this was recorded have nothing to show, so say so
        // rather than drawing an empty table and letting it read as "clean".
        $recorded = $marks->count();

        $unrecorded = \App\Models\Attendance::whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->whereNull('device_id')
            ->whereNull('device_kind')
            ->count();

        $devices = $marks
            ->filter(fn ($mark) => filled($mark->device_id))
            ->groupBy('device_id')
            ->map(function ($rows, $deviceId) {

                $people = $rows->pluck('user')->filter()->unique('id')->values();

                return [
                    'id'       => $deviceId,
                    'kind'     => $rows->first()->device_kind,
                    'agent'    => $rows->sortByDesc('date')->first()->device_agent,
                    'ips'      => $rows->pluck('device_ip')->filter()->unique()->values(),
                    'people'   => $people,
                    'marks'    => $rows->count(),
                    'first'    => $rows->min('date'),
                    'last'     => $rows->max('date'),
                    // The thing worth looking at: one device, several names.
                    'shared'   => $people->count() > 1,
                    'days'     => $rows->groupBy(fn ($row) => (string) $row->date)
                        ->map(fn ($dayRows) => $dayRows->pluck('user.name')->filter()->unique()->values())
                        ->filter(fn ($names) => $names->count() > 1),
                ];
            })
            // Shared devices first, then the busiest.
            ->sortBy([
                fn ($a, $b) => ($b['shared'] <=> $a['shared']),
                fn ($a, $b) => ($b['marks'] <=> $a['marks']),
            ])
            ->values();

        // Everybody who has marked from something that is not a phone, with
        // how many of their marks came from one.
        $fromComputer = $marks
            ->filter(fn ($mark) => $mark->device_kind === 'computer')
            ->groupBy('user_id')
            ->map(fn ($rows) => [
                'user'  => $rows->first()->user,
                'marks' => $rows->count(),
                'last'  => $rows->max('date'),
                'agent' => $rows->sortByDesc('date')->first()->device_agent,
            ])
            ->sortByDesc('marks')
            ->values();

        /*
        | One employee, mark by mark: how it was made, what it came from, where
        | it was, and where they are allowed to be. This is the answer to "he
        | was not on campus, so how did he mark".
        */
        $everyone = \App\Models\User::where('role', 'employee')->employed()->orderBy('name')->get(['id', 'name', 'employee_code']);

        $selected = $request->filled('user_id')
            ? \App\Models\User::where('role', 'employee')->find((int) $request->user_id)
            : null;

        $recordedSince = \App\Support\AttendanceDevice::recordedSince();

        $adminNames = \App\Models\User::whereIn('id',
                \App\Models\Attendance::whereBetween('date', [$start->toDateString(), $end->toDateString()])
                    ->pluck('marked_by')->merge(
                        \App\Models\Attendance::whereBetween('date', [$start->toDateString(), $end->toDateString()])->pluck('edited_by')
                    )->filter()->unique()
            )->pluck('name', 'id')->all();

        $offices = \App\Models\OfficeLocation::all();

        $enrich = function ($mark) use ($recordedSince, $adminNames, $offices) {

            $nearest = null;

            if (is_numeric($mark->clock_in_latitude) && is_numeric($mark->clock_in_longitude)) {

                foreach ($offices as $office) {

                    if (! is_numeric($office->latitude) || ! is_numeric($office->longitude)) {
                        continue;
                    }

                    $metres = \App\Support\AttendanceLocation::distance(
                        $mark->clock_in_latitude, $mark->clock_in_longitude,
                        $office->latitude, $office->longitude
                    );

                    if (! $nearest || $metres < $nearest['metres']) {
                        $nearest = ['office' => $office->name, 'metres' => $metres];
                    }
                }
            }

            return [
                'mark'    => $mark,
                'how'     => \App\Support\AttendanceDevice::how($mark, $recordedSince, $adminNames),
                'nearest' => $nearest,
            ];
        };

        $lookup = $selected
            ? \App\Models\Attendance::where('user_id', $selected->id)
                ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
                ->whereNotNull('clock_in')
                ->orderByDesc('date')
                ->get()
                ->map($enrich)
            : collect();

        // Marks nobody made from the clock-in button, for the whole month:
        // the ones typed in by an admin, with the name where there is one.
        $byHand = \App\Models\Attendance::with('user:id,name,employee_code')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->whereNotNull('clock_in')
            ->where(function ($q) use ($recordedSince) {
                $q->where('marked_via', 'manual')
                  ->orWhere(function ($q) use ($recordedSince) {
                      $q->whereNull('device_kind')
                        ->whereNull('clock_in_latitude')
                        ->when($recordedSince, fn ($q) => $q->whereDate('date', '>=', $recordedSince),
                               fn ($q) => $q->whereRaw('1 = 0'));
                  });
            })
            ->orderByDesc('date')
            ->get()
            ->map($enrich);

        return view('admin.attendance.devices', [
            'everyone'     => $everyone,
            'selected'     => $selected,
            'lookup'       => $lookup,
            'byHand'       => $byHand,
            'whereAllowed' => $selected ? \App\Support\AttendanceDevice::whereAllowed($selected) : null,
            'month'        => $month,
            'devices'      => $devices,
            'fromComputer' => $fromComputer,
            'recorded'     => $recorded,
            'unrecorded'   => $unrecorded,
            'sharedCount'  => $devices->where('shared', true)->count(),
            'requireMobile' => \App\Support\AttendanceDevice::requiresMobile(),
            'onePerDevice'  => \App\Support\AttendanceDevice::onePerDevice(),
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Time short over the month
    |--------------------------------------------------------------------------
    */

    /**
     * Where everybody stands on time this month.
     *
     * Minutes are counted every day but charged only once the month closes,
     * so this screen has two jobs: during the month it is a warning anybody
     * can still act on, and after it, it is the figure that was charged.
     */
    public function shortfall(Request $request)
    {
        return view('admin.attendance.shortfall', $this->buildShortfall($request));
    }

    /**
     * A clock-in photo, for an admin.
     *
     * Streamed from the private disk rather than linked, so the file is never
     * reachable by its address and never cached by a browser or a proxy.
     */
    public function selfie(\App\Models\Attendance $attendance)
    {
        $path = $attendance->selfie_path;

        abort_unless(
            $path && \Illuminate\Support\Facades\Storage::disk(\App\Support\AttendanceSelfie::DISK)->exists($path),
            404
        );

        return \Illuminate\Support\Facades\Storage::disk(\App\Support\AttendanceSelfie::DISK)
            ->response($path, null, [
                'Content-Type'  => 'image/jpeg',
                'Cache-Control' => 'private, no-store',
            ]);
    }

    /**
     * Charge a finished month again by the steps now in Settings.
     */
    public function recalculateShortfall(Request $request)
    {
        $month = \Carbon\Carbon::parse(
            $request->validate(['month' => 'required|date_format:Y-m'])['month'].'-01',
            \App\Support\AttendanceRules::TIMEZONE
        )->startOfMonth();

        $now = \Carbon\Carbon::now(\App\Support\AttendanceRules::TIMEZONE);

        if (! \App\Support\TimeShortfall::enabled()) {
            return back()->with('error', 'Time is not being counted. Switch it on under Settings first.');
        }

        if ($month->copy()->endOfMonth()->gte($now->copy()->startOfDay())) {
            return back()->with('error', $month->format('F Y').' is not over yet, so there is nothing to recalculate.');
        }

        $users = \App\Models\User::where('role', 'employee')->employed()->tracked()->get();

        $changed = [];

        foreach ($users as $user) {

            $result = \App\Support\MonthlyShortfall::resettle($user, $month->copy(), $now);

            if (in_array($result['status'], ['recharged', 'cleared', 'charged'], true)) {
                $changed[] = $user->name.' ('.\App\Support\LeaveEntitlement::days($result['before'])
                    .' to '.\App\Support\LeaveEntitlement::days($result['after']).')';
            }
        }

        return back()->with('success', $changed
            ? $month->format('F Y').' recalculated. Changed: '.implode(', ', $changed).'. Each was told what changed.'
            : $month->format('F Y').' already matches the current steps. Nothing changed.');
    }

    /** One employee's own page, as the office sees it. */
    public function shortfallEmployee(Request $request, \App\Models\User $user)
    {
        return view('attendance.my-timing', MyTimingController::data($user, $request, true));
    }

    public function exportShortfallEmployee(Request $request, \App\Models\User $user)
    {
        return MyTimingController::download($user, $request);
    }

    /**
     * The same figures as an Excel sheet, for the month and employee on screen.
     * One row per employee, with the days that cost time spelled out in the
     * last column the way the other staff reports do it.
     */
    public function exportShortfall(Request $request)
    {
        $data = $this->buildShortfall($request);

        $rows = [];

        foreach ($data['rows'] as $index => $row) {

            $details = collect($row['days'])->map(function ($day) {

                $parts = [];

                if ($day['late'] > 0) {
                    $parts[] = 'late '.\App\Support\TimeShortfall::label($day['late']);
                }
                if ($day['early'] > 0) {
                    $parts[] = 'left early '.\App\Support\TimeShortfall::label($day['early']);
                }
                if ($day['missing'] > 0) {
                    $parts[] = 'no clock-out';
                }

                return $day['date']->format('d M').' ('.implode(', ', $parts).')';

            })->implode('; ');

            $rows[] = [
                $index + 1,
                $row['user']->name,
                $row['user']->employee_code ?? '-',
                $row['user']->staff->department ?? '-',
                \App\Support\TimeShortfall::label($row['late']),
                \App\Support\TimeShortfall::label($row['early']),
                \App\Support\TimeShortfall::label($row['missing']),
                \App\Support\TimeShortfall::label($row['minutes']),
                $row['days_charged'],
                $row['from_balance'],
                $row['without_pay'],
                $row['charge'] ? 'Charged' : ($data['closed'] ? 'Not settled' : 'Month running'),
                $details,
            ];
        }

        $filename = 'time_short_'.$data['month']->format('Y-m')
            .($data['selected'] ? '_'.\Illuminate\Support\Str::slug($data['selected']->name) : '')
            .'.xlsx';

        return Excel::download(
            new StaffMonthlyReportExport(
                ['#', 'Employee', 'Employee ID', 'Department', 'Late', 'Left Early',
                 'No Clock-out', 'Total Short', 'Days', 'From Leave Balance',
                 'Without Pay', 'Status', 'Days That Cost Time'],
                $rows
            ),
            $filename
        );
    }

    /**
     * Everything the screen, the print view and the export share.
     *
     * @return array<string, mixed>
     */
    protected function buildShortfall(Request $request): array
    {
        $now = \Carbon\Carbon::now(\App\Support\AttendanceRules::TIMEZONE);

        $month = \Carbon\Carbon::parse(
            ($request->month ?? $now->format('Y-m')).'-01',
            \App\Support\AttendanceRules::TIMEZONE
        )->startOfMonth();

        $everyone = \App\Models\User::where('role', 'employee')
            ->employed()
            ->tracked()
            ->orderBy('name')
            ->get();

        // One employee, or all of them. An id that is not a tracked employee
        // is ignored rather than showing an empty page.
        $selected = $request->filled('user_id')
            ? $everyone->firstWhere('id', (int) $request->user_id)
            : null;

        $users = $selected ? collect([$selected]) : $everyone;

        $sheets = \App\Support\MonthlyShortfall::forUsers($users, $month->copy(), $now);

        // Worst first: the point of the screen is who needs a word.
        $rows = $users
            ->map(fn ($user) => ['user' => $user] + $sheets[$user->id])
            ->filter(fn ($row) => $row['minutes'] > 0 || $row['charge'])
            ->sortByDesc('minutes')
            ->values();

        return [
            'month'      => $month,
            'rows'       => $rows,
            'now'        => $now,
            'closed'     => $month->copy()->endOfMonth()->lt($now->copy()->startOfDay()),
            'enabled'    => \App\Support\TimeShortfall::enabled(),
            'charged'    => $rows->filter(fn ($r) => (bool) $r['charge'])->count(),
            'staffCount' => $everyone->count(),
            'everyone'   => $everyone,
            'selected'   => $selected,
        ];
    }

    /**
     * Settle a closed month by hand, rather than waiting for the first.
     */
    public function chargeShortfall(Request $request)
    {
        $month = \Carbon\Carbon::parse(
            $request->validate(['month' => 'required|date_format:Y-m'])['month'].'-01',
            \App\Support\AttendanceRules::TIMEZONE
        )->startOfMonth();

        if (! \App\Support\TimeShortfall::enabled()) {
            return back()->with('error',
                'Time is not being counted. Switch it on under Settings first.');
        }

        $now = \Carbon\Carbon::now(\App\Support\AttendanceRules::TIMEZONE);

        if ($month->copy()->endOfMonth()->gte($now->copy()->startOfDay())) {
            return back()->with('error',
                $month->format('F Y').' is not over yet, so there is nothing to settle.');
        }

        $users = \App\Models\User::where('role', 'employee')
            ->employed()
            ->tracked()
            ->get();

        $charged = 0;

        foreach ($users as $user) {

            $charge = \App\Support\MonthlyShortfall::charge($user, $month->copy(), $now);

            // A month already settled is left exactly as it was.
            if ($charge && $charge->wasRecentlyCreated) {
                $charged++;
            }
        }

        return back()->with('success', $charged > 0
            ? $charged.' employee(s) charged for '.$month->format('F Y').'. Everybody has been told.'
            : 'Nothing to charge for '.$month->format('F Y').' - either it was already settled, or nobody was short.');
    }

}
