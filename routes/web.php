<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\LoanApproverController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\SalaryController;
use App\Http\Controllers\AdminAttendanceController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\EmployeeScheduleController;
use App\Http\Controllers\WeeklyScheduleController;
use App\Http\Controllers\MyScheduleController;
use App\Http\Controllers\MonthlyScheduleController;
use App\Http\Controllers\LocationChangeRequestController;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\HolidayController;
use App\Http\Controllers\WorkFromHomeController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\OfficeLocationController;
use App\Http\Controllers\LeaveApprovalEmailController;
use App\Http\Controllers\LeaveApprovalWhatsappController;
use App\Http\Controllers\SalarySettingController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\CafeController;


/*
|--------------------------------------------------------------------------
| Public Route
|--------------------------------------------------------------------------
*/
Route::get('/', function () {

    if (Auth::check()) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('login');

});

/*
|--------------------------------------------------------------------------
| Leave Approve/Reject via Email Link (no login required)
|--------------------------------------------------------------------------
*/
Route::get('/leave/email-decision/{id}/{decision}', [LeaveController::class, 'emailDecision'])
    ->name('leave.email.decision')
    ->middleware('signed');

Route::post('/leave/email-decision/{id}/{decision}', [LeaveController::class, 'emailDecisionSubmit'])
    ->name('leave.email.decision.submit')
    ->middleware('signed');

/*
|--------------------------------------------------------------------------
| Loan Approve/Reject via WhatsApp Link (no login required)
|--------------------------------------------------------------------------
| The GET only shows a confirmation page, so a link preview cannot decide a
| loan; the POST behind the Confirm button does.
*/
Route::get('/loan/whatsapp-decision/{id}/{decision}', [LoanController::class, 'whatsappDecision'])
    ->name('loan.whatsapp.decision')
    ->middleware('signed');

Route::post('/loan/whatsapp-decision/{id}/{decision}', [LoanController::class, 'whatsappDecisionSubmit'])
    ->name('loan.whatsapp.decision.submit')
    ->middleware('signed');

/*|                                                                          |
| -------------------------------------------------------------------------- |
| Dashboard                                                                  |
| -------------------------------------------------------------------------- |
| */                                                                         
Route::middleware(['auth', 'verified'])->group(function () {               


Route::get('/dashboard', function () {

$nextHoliday = \App\Models\Holiday::whereDate('start_date','>=',now())
->orderBy('start_date','asc')
->first();

return view('dashboard', compact('nextHoliday'));

})->name('dashboard');



});

require __DIR__.'/auth.php';

 /* |                                                                        |
| -------------------------------------------------------------------------- |
| AUTHENTICATED USER ROUTES                                                  |
| -------------------------------------------------------------------------- |
| */                                                                         
 Route::middleware(['auth'])->group(function () {                           


/* Profile */
/* Choose your own password - the only page a new or reset account can reach */
Route::get('/change-password', [\App\Http\Controllers\Auth\ForcedPasswordController::class, 'show'])->name('password.force');
Route::post('/change-password', [\App\Http\Controllers\Auth\ForcedPasswordController::class, 'update'])->name('password.force.update');

Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

/* Attendance (Employee) */
Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance.index');
Route::post('/attendance/clock-in', [AttendanceController::class, 'clockIn'])->name('attendance.clockin');
Route::post('/attendance/clock-out', [AttendanceController::class, 'clockOut'])->name('attendance.clockout');
Route::post('/check-location', [AttendanceController::class, 'checkLocation']) ->name('attendance.check.location');

/* Leave (Employee) */
Route::get('/leave', [LeaveController::class, 'index'])->name('leave.index');
Route::get('/leave/apply', [LeaveController::class, 'create'])->name('leave.create');
Route::post('/leave/store', [LeaveController::class, 'store'])->name('leave.store');
Route::get('/leave/history', [LeaveController::class, 'history'])->name('leave.history');
Route::get('/my-leave-transactions', [LeaveController::class, 'myTransactions'])->name('leave.my.transactions');
Route::get('/my-leave-transactions/print', [LeaveController::class, 'printMyTransactions'])->name('leave.my.transactions.print');

/* Loans (Employee) */
Route::get('/my-loans', [LoanController::class, 'myLoan'])->name('loan.my');
Route::get('/loan/apply', [LoanController::class, 'apply'])->name('loan.apply');
Route::post('/loan/store-request', [LoanController::class, 'storeRequest'])->name('loan.store.request');
Route::get('/loan/application/{id}/print', [LoanController::class,'printApplication'])->name('loan.application.print');
Route::delete('/loan/application/{id}', [LoanController::class,'cancelApplication'])->name('loan.application.cancel');
Route::get('/loan/{id}/ledger', [LoanController::class,'employeeLedger'])->name('loan.ledger');

/* Cafe LSAF (SSO into cafe.khanmusa.com) */
Route::get('/cafe', [CafeController::class, 'launch'])->name('cafe.launch');

/* Employees Directory - the listing is for everybody, read only */
Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');

/* Salary (Employee) */
Route::get('/salary', [SalaryController::class,'employeeIndex'])->name('salary.index');
Route::get('/salary/download/{id}', [SalaryController::class,'download'])->name('salary.download');

/* My Schedule (Employee) - the signed-in user's own duty timings */
Route::get('/my-schedule', [MyScheduleController::class, 'index'])->name('schedule.my');

/* My Timing (Employee) - the month's time short, while there is still time
   to make it up. The same figure the office sees. */
Route::get('/my-timing', [\App\Http\Controllers\MyTimingController::class, 'index'])->name('timing.my');
Route::get('/my-timing/export', [\App\Http\Controllers\MyTimingController::class, 'export'])->name('timing.my.export');

/* My Work Locations (Employee) - see where they may clock in, and ask to change it */
Route::get('/my-locations', [LocationChangeRequestController::class, 'mine'])->name('location-requests.mine');
Route::post('/my-locations', [LocationChangeRequestController::class, 'store'])->name('location-requests.store');
Route::delete('/my-locations/{id}', [LocationChangeRequestController::class, 'cancel'])->name('location-requests.cancel');

/* Holidays (Employee View Only) */
Route::get('/holidays', [HolidayController::class,'index'])->name('holidays.index');

/* Work From Home (Employee View Only) */
Route::get('/my-wfh', [WorkFromHomeController::class,'employeeWFH'])->name('employee.wfh');


});


/*
|--------------------------------------------------------------------------
| Shift & Schedule Management (ADMIN)
|--------------------------------------------------------------------------
| These decide everybody's duty timings, so they are admin only. The nav
| already hid them from employees, but the routes themselves were open:
| anyone signed in could open the grid editor and rewrite the whole roster.
|
| Paths and route names are deliberately unchanged, so existing links and
| redirects keep working - only who may reach them has changed. Employees
| see their own timings at /my-schedule instead.
*/
Route::middleware(['auth', 'admin'])->group(function () {

    /*
    | Editing an employee sets their attendance locations and whether they are
    | exempt from them, so it cannot sit in the plain auth group: any employee
    | could open it by URL and free themselves, or edit a colleague.
    */
    Route::get('/employees/{id}/edit', [EmployeeController::class, 'edit'])->name('employees.edit');
    Route::post('/employees/{id}/update', [EmployeeController::class, 'update'])->name('employees.update');

    Route::resource('shifts', ShiftController::class);
    Route::resource('schedules', EmployeeScheduleController::class);

    Route::get('/weekly-schedule', [WeeklyScheduleController::class,'create'])->name('weekly.schedule');
    Route::post('/weekly-schedule', [WeeklyScheduleController::class,'store']);

    Route::get('/weekly-schedules', [WeeklyScheduleController::class, 'index'])->name('weekly.schedules');
    Route::get('/weekly-schedule/{user}/edit', [WeeklyScheduleController::class,'edit'])->name('weekly.edit');
    Route::delete('/weekly-schedule/{user}', [WeeklyScheduleController::class,'delete'])->name('weekly.delete');

    Route::get('/schedule-calendar', [WeeklyScheduleController::class, 'calendar'])->name('schedule.calendar');
    Route::get('/monthly-schedule', [MonthlyScheduleController::class,'index'])->name('schedule.monthly');
    Route::post('/monthly-schedule', [MonthlyScheduleController::class,'update'])->name('schedule.monthly.update');

    Route::get('/schedule-editor', [WeeklyScheduleController::class,'editor'])->name('schedule.editor');
    Route::post('/schedule-editor', [WeeklyScheduleController::class,'updateGrid'])->name('schedule.editor.update');

});

/*
|--------------------------------------------------------------------------
| ADMIN SECTION
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Staff Management (UNCHANGED)
    |--------------------------------------------------------------------------
    */
    Route::get('/staff', [StaffController::class, 'index'])->name('staff.index');
    Route::get('/staff/create', [StaffController::class, 'create'])->name('staff.create');
    Route::post('/staff/store', [StaffController::class, 'store'])->name('staff.store');
    Route::post('/staff/import', [StaffController::class, 'import'])->name('staff.import');
    Route::get('/staff/edit/{id}', [StaffController::class, 'edit'])->name('staff.edit');
    Route::put('/staff/update/{id}', [StaffController::class, 'update'])->name('staff.update');
    Route::delete('/staff/delete/{id}', [StaffController::class, 'destroy'])->name('staff.destroy');
    Route::post('/staff/reset-password/{id}', [StaffController::class, 'resetPassword'])->name('staff.reset.password');
    Route::get('/staff/sample', [StaffController::class,'downloadSample'])->name('staff.sample');
    Route::post('/staff/bulk-delete',[StaffController::class,'bulkDelete'])->name('staff.bulk.delete');
    Route::post('/staff/bulk-tracking',[StaffController::class,'bulkTracking'])->name('staff.bulk.tracking');
    Route::post('/staff/bulk-email',[StaffController::class,'bulkEmail'])->name('staff.bulk.email');
    Route::post('/staff/toggle/{id}',[StaffController::class,'toggleStatus'])->name('staff.toggle');
    Route::get('/staff/{id}/view',[StaffController::class,'view'])->name('staff.view');
    Route::get('/staff/export',[StaffController::class, 'export'])->name('staff.export');

  /*
|--------------------------------------------------------------------------
| Admin Attendance Management
|--------------------------------------------------------------------------
*/

Route::get('/attendance',
    [AttendanceController::class,'adminIndex']
)->name('attendance.index');

Route::get('/attendance/export',
    [AttendanceController::class,'export']
)->name('attendance.export');

Route::get('/attendance/analytics/{month}',
    [AttendanceController::class,'analytics']
)->name('attendance.analytics');

Route::get('/attendance/create',
    [AttendanceController::class,'create']
)->name('attendance.create');

Route::post('/attendance/store',
    [AttendanceController::class,'store']
)->name('attendance.store');

Route::get('/attendance/{id}/edit',
    [AttendanceController::class,'edit']
)->name('attendance.edit');

Route::put('/attendance/{id}',
    [AttendanceController::class,'update']
)->name('attendance.update');

Route::delete('/attendance/{id}',
    [AttendanceController::class,'destroy']
)->name('attendance.destroy');

Route::get('/hr-calendar-events',
    [AdminAttendanceController::class,'calendarEvents']
)->name('calendar.events');

Route::get('/attendance/monthly/{user}/{month}',
    [AttendanceController::class,'downloadMonthlyAttendance']
)->name('attendance.monthly.download');


Route::get('/attendance-summary',
[AdminAttendanceController::class,'monthlySummary'])
->name('attendance.summary');

Route::get('/reports/late-arrivals',
    [AdminAttendanceController::class, 'staffLateReport']
)->name('reports.late');

Route::get('/reports/late-arrivals/export',
    [AdminAttendanceController::class, 'exportStaffLateReport']
)->name('reports.late.export');

Route::get('/reports/absences',
    [AdminAttendanceController::class, 'staffAbsentReport']
)->name('reports.absent');

Route::get('/reports/absences/export',
    [AdminAttendanceController::class, 'exportStaffAbsentReport']
)->name('reports.absent.export');

Route::get('/reports/leaves',
    [AdminAttendanceController::class, 'staffLeaveReport']
)->name('reports.leave');

Route::get('/reports/leaves/export',
    [AdminAttendanceController::class, 'exportStaffLeaveReport']
)->name('reports.leave.export');

Route::get('/attendance-details/{user}/{date}',
[AdminAttendanceController::class,'attendanceDetails']);

Route::get('/attendance/details',[AttendanceController::class,'details']);
    


/*
|--------------------------------------------------------------------------
| Admin Attendance Dashboard
|--------------------------------------------------------------------------
*/

Route::get('/attendance-dashboard',
    [AdminAttendanceController::class,'dashboard']
)->name('attendance.dashboard');

/*
|--------------------------------------------------------------------------
| Attendance List (Present, Late, Half Day, Leave, WFH, Absent)
|--------------------------------------------------------------------------
*/

Route::get('/attendance-list/{type}',[AdminAttendanceController::class,'attendanceList'])->name('attendance.list');

Route::get('/office-locations', [OfficeLocationController::class,'index'])->name('office-locations.index');
Route::post('/office-locations', [OfficeLocationController::class,'store'])->name('office-locations.store');
Route::put('/office-locations/{id}', [OfficeLocationController::class,'update'])->name('office-locations.update');
Route::delete('/office-locations/{id}', [OfficeLocationController::class,'destroy'])->name('office-locations.destroy');

Route::get('/location-requests', [LocationChangeRequestController::class,'index'])->name('location-requests.index');
Route::post('/location-requests/{id}/approve', [LocationChangeRequestController::class,'approve'])->name('location-requests.approve');
Route::post('/location-requests/{id}/reject', [LocationChangeRequestController::class,'reject'])->name('location-requests.reject');
Route::get('/live-map', [AdminAttendanceController::class, 'liveMap'])->name('live.map');
/*
|--------------------------------------------------------------------------
| Live Attendance
|--------------------------------------------------------------------------
*/

Route::get('/live-attendance',
    [AdminAttendanceController::class,'liveAttendance']
);

Route::post('/attendance/manual-mark',
    [AdminAttendanceController::class,'manualMarkAttendance']
)->name('attendance.manual');

Route::get('/attendance-calendar',
    [AdminAttendanceController::class,'attendanceCalendar']
)->name('attendance.calendar');

Route::post('/allow-overtime',
    [AdminAttendanceController::class,'allowOvertime']
)->name('allow.overtime');

/*
|--------------------------------------------------------------------------
| Attendance Devices
|--------------------------------------------------------------------------
|
| What marked the attendance, not just where it was marked from. The one
| screen that shows an office computer marking for five different people.
|
*/

Route::get('/attendance-selfie/{attendance}',
    [AdminAttendanceController::class,'selfie']
)->name('attendance.selfie');

Route::get('/attendance-devices',
    [AdminAttendanceController::class,'devices']
)->name('attendance.devices');

/*
|--------------------------------------------------------------------------
| Time Short Over the Month
|--------------------------------------------------------------------------
|
| Minutes counted every day, settled once the month has closed. During the
| month this is a warning anybody can still act on; afterwards it is the
| record of what was charged.
|
*/

Route::get('/time-short',
    [AdminAttendanceController::class,'shortfall']
)->name('attendance.shortfall');

Route::get('/time-short/employee/{user}',
    [AdminAttendanceController::class,'shortfallEmployee']
)->name('attendance.shortfall.employee');

Route::get('/time-short/employee/{user}/export',
    [AdminAttendanceController::class,'exportShortfallEmployee']
)->name('attendance.shortfall.employee.export');

Route::get('/time-short/export',
    [AdminAttendanceController::class,'exportShortfall']
)->name('attendance.shortfall.export');

Route::post('/time-short/recalculate',
    [AdminAttendanceController::class,'recalculateShortfall']
)->name('attendance.shortfall.recalculate');

Route::post('/time-short/charge',
    [AdminAttendanceController::class,'chargeShortfall']
)->name('attendance.shortfall.charge');

/*
|--------------------------------------------------------------------------
| Dashboard
|--------------------------------------------------------------------------
*/

//Route::get('/dashboard',
  //  [DashboardController::class,'index']
//)->name('dashboard');

/*
|--------------------------------------------------------------------------
| Holiday Management
|--------------------------------------------------------------------------
*/

Route::get('/holidays',[HolidayController::class,'index'])->name('holidays.index');

Route::post('/holidays',[HolidayController::class,'store'])->name('holidays.store');

Route::get('/holidays/{id}/edit',
[HolidayController::class,'edit'])->name('holidays.edit');

Route::put('/holidays/{id}',
[HolidayController::class,'update'])->name('holidays.update');

Route::delete('/holidays/{id}',
[HolidayController::class,'destroy'])->name('holidays.delete');
/*
|--------------------------------------------------------------------------
| Work From Home Management
|--------------------------------------------------------------------------
*/

Route::get('/work-from-home',
    [WorkFromHomeController::class,'index']
)->name('wfh.index');

Route::post('/work-from-home',
    [WorkFromHomeController::class,'store']
)->name('wfh.store');

Route::delete('/work-from-home/{id}',
    [WorkFromHomeController::class,'destroy']
)->name('wfh.delete');

Route::get('/work-from-home/{id}/edit',
    [WorkFromHomeController::class,'edit']
)->name('wfh.edit');

Route::put('/work-from-home/{id}',
    [WorkFromHomeController::class,'update']
)->name('wfh.update');
    


    /*
    |--------------------------------------------------------------------------
    | Leave Management (Admin) (UNCHANGED)
    |--------------------------------------------------------------------------
    */
Route::get('/leaves', [LeaveController::class, 'adminIndex'])->name('leave.index');
// GET is allowed so a re-login redirect (Laravel stores the approve URL and
// resumes with GET) does not 405. Admin auth still protects these routes.
Route::match(['get', 'post'], '/leave/approve/{id}', [LeaveController::class, 'approve'])->name('leave.approve');
Route::match(['get', 'post'], '/leave/reject/{id}', [LeaveController::class, 'reject'])->name('leave.reject');
Route::post('/leave/resend-whatsapp/{id}', [LeaveController::class, 'resendWhatsApp'])->name('leave.resend.whatsapp');
Route::post('/leave/revert/{id}', [LeaveController::class, 'revert'])->name('leave.revert');
Route::delete('/leave/delete/{id}', [LeaveController::class, 'destroy'])->name('leave.delete');

Route::get('/leave-transactions', [LeaveController::class, 'adminTransactions'])->name('leave.transactions');
Route::get('/leave-transactions/print', [LeaveController::class, 'printTransactions'])->name('leave.transactions.print');
Route::get('/leave-transactions/export', [LeaveController::class, 'exportTransactions'])->name('leave.transactions.export');

Route::get('/leave-calendar',[LeaveController::class,'calendar'])->name('leave.calendar');

Route::get('/leave-allocation', [LeaveController::class, 'allocationIndex'])->name('leave.allocation.index');
Route::post('/leave-allocation/update/{id}', [LeaveController::class, 'updateAllocation'])->name('leave.allocation.update');

Route::post('/leave/recalculate', [LeaveController::class, 'recalculateBalances'])->name('leave.recalculate');
Route::post('/leave/reset-year',[LeaveController::class, 'resetYearlyBalance'])->name('leave.reset.year');

Route::get('/payroll-summary', [LeaveController::class, 'payrollSummary'])->name('payroll.summary');

Route::post('/leave/store', [LeaveController::class, 'store'])->name('leave.store');
    Route::get('/leave/{id}/edit', [LeaveController::class, 'adminEdit'])->name('leave.edit');
        Route::put('/leave/{id}', [LeaveController::class, 'adminUpdate'])->name('leave.update');
Route::post('/leave/bulk-allocation',[LeaveController::class, 'bulkAllocate'])->name('leave.bulk.allocate');

Route::get('/leave-approval-emails', [LeaveApprovalEmailController::class, 'index'])->name('leave.approval.emails.index');
Route::post('/leave-approval-emails', [LeaveApprovalEmailController::class, 'store'])->name('leave.approval.emails.store');
Route::delete('/leave-approval-emails/{id}', [LeaveApprovalEmailController::class, 'destroy'])->name('leave.approval.emails.destroy');

Route::get('/leave-approval-whatsapp', [LeaveApprovalWhatsappController::class, 'index'])->name('leave.approval.whatsapp.index');
Route::post('/leave-approval-whatsapp', [LeaveApprovalWhatsappController::class, 'store'])->name('leave.approval.whatsapp.store');
Route::delete('/leave-approval-whatsapp/{id}', [LeaveApprovalWhatsappController::class, 'destroy'])->name('leave.approval.whatsapp.destroy');

/*
|--------------------------------------------------------------------------
| Settings & Announcements
|--------------------------------------------------------------------------
*/
Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
Route::post('/settings/daily-numbers', [SettingsController::class, 'storeDailyNumber'])->name('settings.daily-numbers.store');
Route::post('/settings/daily-numbers/{id}/toggle', [SettingsController::class, 'toggleDailyNumber'])->name('settings.daily-numbers.toggle');
Route::delete('/settings/daily-numbers/{id}', [SettingsController::class, 'destroyDailyNumber'])->name('settings.daily-numbers.destroy');
Route::post('/settings/test-email', [SettingsController::class, 'sendTestEmail'])->name('settings.test.email');
Route::post('/settings/daily-schedule', [SettingsController::class, 'saveDailySchedule'])->name('settings.daily-schedule.save');
Route::post('/settings/attendance-rules', [SettingsController::class, 'saveAttendanceRules'])->name('settings.attendance-rules.save');
Route::post('/settings/daily-report/send-now', [SettingsController::class, 'sendDailyReportNow'])->name('settings.daily-report.send');

Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
Route::post('/announcements/send', [AnnouncementController::class, 'send'])->name('announcements.send');

    // Loan Management moved to separate role group below


});

/*
|--------------------------------------------------------------------------
| Salary Management
|--------------------------------------------------------------------------
| Open to admins, plus any user granted the salary permission on their
| staff record. Route names stay under admin.* so existing links work.
*/
Route::middleware(['auth', 'salary'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Salary Management (Admin) (UNCHANGED)
    |--------------------------------------------------------------------------
    */
    Route::get('/salary', [SalaryController::class,'index'])->name('salary.index');

    // Salary sheet (grid entry) + bank sheet.
    // Kept off the /salary/{id} prefix so they can't be swallowed by it.
    Route::get('/salary-sheet', [SalaryController::class,'sheet'])->name('salary.sheet');
    Route::post('/salary-sheet', [SalaryController::class,'sheetStore'])->name('salary.sheet.store');
    Route::post('/salary-sheet/copy-previous', [SalaryController::class,'sheetCopyPrevious'])->name('salary.sheet.copy');
    Route::post('/salary-sheet/post', [SalaryController::class,'sheetPost'])->name('salary.sheet.post');
    Route::post('/salary-sheet/pull-tax', [SalaryController::class,'sheetPullTax'])->name('salary.sheet.pull.tax');
    Route::post('/salary-sheet/pull-without-pay', [SalaryController::class,'sheetPullWithoutPay'])->name('salary.sheet.pull.wop');
    Route::get('/medical-insurance', [SalaryController::class,'medicalInsurance'])->name('salary.medical');
    Route::post('/medical-insurance', [SalaryController::class,'medicalInsuranceStore'])->name('salary.medical.store');
    Route::post('/medical-insurance/copy-previous', [SalaryController::class,'medicalInsuranceCopyPrevious'])->name('salary.medical.copy');

    Route::get('/tax-sheet', [SalaryController::class,'taxSheet'])->name('salary.tax.sheet');
    Route::post('/tax-sheet', [SalaryController::class,'taxSheetStore'])->name('salary.tax.sheet.store');
    Route::post('/tax-sheet/apply', [SalaryController::class,'taxSheetApply'])->name('salary.tax.sheet.apply');
    Route::post('/tax-sheet/resync', [SalaryController::class,'taxSheetResync'])->name('salary.tax.sheet.resync');
    Route::get('/tax-sheet/monthly/{year}/{month}', [SalaryController::class,'taxSheetMonthlyDeduction'])
        ->name('salary.tax.sheet.monthly')
        ->where(['year' => '[0-9]{4}', 'month' => '([1-9]|1[0-2])']);
    Route::get('/tax-sheet/monthly/{year}/{month}/pdf', [SalaryController::class,'taxSheetMonthlyDeductionPdf'])
        ->name('salary.tax.sheet.monthly.pdf')
        ->where(['year' => '[0-9]{4}', 'month' => '([1-9]|1[0-2])']);

    Route::get('/bank-sheet', [SalaryController::class,'bankSheet'])->name('salary.bank.sheet');
    Route::get('/bank-sheet/export', [SalaryController::class,'bankSheetExport'])->name('salary.bank.sheet.export');

    Route::get('/bank-letter', [SalaryController::class,'bankLetter'])->name('salary.bank.letter');
    Route::post('/bank-letter/settings', [SalaryController::class,'bankLetterSettings'])->name('salary.bank.letter.settings');

    // Salary sheet settings: custom columns + tax rules
    Route::get('/salary-columns', [SalarySettingController::class,'columns'])->name('salary.columns');
    Route::post('/salary-columns', [SalarySettingController::class,'storeColumn'])->name('salary.columns.store');
    Route::put('/salary-columns/{id}', [SalarySettingController::class,'updateColumn'])->name('salary.columns.update');
    Route::delete('/salary-columns/{id}', [SalarySettingController::class,'destroyColumn'])->name('salary.columns.destroy');
    Route::post('/salary-sheet-header', [SalarySettingController::class,'updateHeader'])->name('salary.header.update');

    Route::get('/tax-calculate', [SalarySettingController::class,'tax'])->name('salary.tax');
    Route::post('/tax-calculate', [SalarySettingController::class,'storeTaxSlab'])->name('salary.tax.store');
    Route::put('/tax-calculate/{id}', [SalarySettingController::class,'updateTaxSlab'])->name('salary.tax.update');
    Route::delete('/tax-calculate/{id}', [SalarySettingController::class,'destroyTaxSlab'])->name('salary.tax.destroy');
    Route::post('/tax-calculate/load-fbr', [SalarySettingController::class,'loadTaxPreset'])->name('salary.tax.preset');
    Route::post('/tax-calculate/basis', [SalarySettingController::class,'updateTaxBasis'])->name('salary.tax.basis');
    Route::post('/tax-calculate/medical', [SalarySettingController::class,'updateMedicalDivisor'])->name('salary.tax.medical');

    Route::get('/salary/create', [SalaryController::class,'create'])->name('salary.create');
    Route::post('/salary/store', [SalaryController::class,'store'])->name('salary.store');
    Route::get('/salary/export', [SalaryController::class,'export'])->name('salary.export');
    Route::get('/salary/import-form', [SalaryController::class,'importForm'])->name('salary.import.form');
    Route::post('/salary/import', [SalaryController::class,'import'])->name('salary.import');
    Route::get('/salary/sample', [SalaryController::class,'downloadSample'])->name('salary.sample');
    Route::post('/salary/bulk-post', [SalaryController::class,'bulkPost'])->name('salary.bulk.post');
    Route::post('/salary/bulk-unpost', [SalaryController::class,'bulkUnpost'])->name('salary.bulk.unpost');
    Route::post('/salary/bulk-delete', [SalaryController::class,'bulkDelete'])->name('salary.bulk.delete');
    Route::post('/salary/post-all-drafts', [SalaryController::class,'postAllDrafts'])->name('salary.post.all');
    Route::post('/salary/post/{id}', [SalaryController::class,'post'])->name('salary.post');
    Route::post('/salary/unpost/{id}', [SalaryController::class,'unpost'])->name('salary.unpost');
    Route::get('/salary/{id}/edit', [SalaryController::class,'edit'])->name('salary.edit');
    Route::put('/salary/{id}', [SalaryController::class,'update'])->name('salary.update');
    Route::delete('/salary/{id}', [SalaryController::class,'destroy'])->name('salary.delete');
    Route::get('/salary/{id}', [SalaryController::class,'show'])->name('salary.show');
    Route::post('/salary/import-confirm', [SalaryController::class,'confirmImport'])->name('salary.import.confirm');
});


/*
|--------------------------------------------------------------------------
| Loan Management (Admin & Manager Accounts)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'loan'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/loans', [LoanController::class, 'index'])->name('loan.index');

        /* Loan applications employees submitted, and who is told about them */
        Route::get('/loan-applications', [LoanController::class, 'applications'])->name('loan.applications');
        Route::get('/loan-applications/export', [LoanController::class, 'exportApplications'])->name('loan.applications.export');
        Route::post('/loan-applications/{id}/resend-whatsapp', [LoanController::class, 'resendWhatsApp'])->name('loan.applications.resend');

        Route::get('/loan-approvers', [LoanApproverController::class, 'index'])->name('loan.approvers.index');
        Route::post('/loan-approvers', [LoanApproverController::class, 'store'])->name('loan.approvers.store');
        Route::post('/loan-approvers/{id}/toggle', [LoanApproverController::class, 'toggle'])->name('loan.approvers.toggle');
        Route::post('/loan-approvers/{id}/test', [LoanApproverController::class, 'test'])->name('loan.approvers.test');
        Route::delete('/loan-approvers/{id}', [LoanApproverController::class, 'destroy'])->name('loan.approvers.destroy');

        Route::get('/loans/create', [LoanController::class, 'create'])->name('loan.create');
        Route::post('/loans/store', [LoanController::class, 'store'])->name('loan.store');
        Route::post('/loans/approve/{id}', [LoanController::class, 'approve'])->name('loan.approve');
        Route::post('/loans/reject/{id}', [LoanController::class, 'reject'])->name('loan.reject');
        Route::get('/loans/{id}/edit', [LoanController::class, 'edit'])->name('loan.edit');
        Route::put('/loans/{id}', [LoanController::class, 'update'])->name('loan.update');
        Route::delete('/loans/{id}', [LoanController::class, 'destroy'])->name('loan.delete');
        Route::get('/loans/export', [LoanController::class,'export'])->name('loan.export');
        Route::get('/loans/import-form', [LoanController::class,'importForm'])->name('loan.import.form');
        Route::post('/loans/import', [LoanController::class,'import'])->name('loan.import');
        Route::get('/loans/{id}/ledger',[LoanController::class,'ledger'])->name('loan.ledger');
        Route::post('/loans/{id}/ledger-entry', [LoanController::class, 'storeLedgerEntry'])->name('loan.ledger-entry.store');
        Route::get('/loans/ledger-entry/{id}/edit', [LoanController::class, 'editLedgerEntry'])->name('loan.ledger-entry.edit');
        Route::put('/loans/ledger-entry/{id}', [LoanController::class, 'updateLedgerEntry'])->name('loan.ledger-entry.update');
        Route::delete('/loans/ledger-entry/{id}', [LoanController::class, 'destroyLedgerEntry'])->name('loan.ledger-entry.delete');
    });
