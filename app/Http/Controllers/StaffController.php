<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\StaffSampleExport;
use App\Exports\StaffExport;
use Carbon\Carbon;
use App\Models\OfficeLocation;
use App\Services\EmployeeCredentialsWhatsAppNotifier;

class StaffController extends Controller
{

    /*
    |--------------------------------------------------------------------------
    | Staff List
    |--------------------------------------------------------------------------
    */
    public function index(Request $request)
    {
        $query = Staff::with('user');

        if ($request->search) {
    $query->whereHas('user', function ($q) use ($request) {
        $q->where('name', 'like', '%' . $request->search . '%')
          ->orWhere('employee_code', 'like', '%' . $request->search . '%');
    });
}

        if ($request->department) {
            $query->where('department', $request->department);
        }

        // Sortable columns. Name lives on the user, the rest on the staff row.
        $sort = in_array($request->sort, ['code', 'name', 'department', 'designation', 'salary', 'status'])
            ? $request->sort
            : 'name';

        $dir = $request->dir === 'desc' ? 'desc' : 'asc';

        if ($sort === 'name') {
            $query->leftJoin('users', 'users.id', '=', 'staff.user_id')
                ->select('staff.*')
                ->orderBy('users.name', $dir);
        } else {
            $column = $sort === 'code' ? 'employee_id' : $sort;
            $query->orderBy($column, $dir);
        }

        $staff = $query->get();

        return view('staff.index', compact('staff', 'sort', 'dir'));
    }

    /*
    |--------------------------------------------------------------------------
    | Create Staff
    |--------------------------------------------------------------------------
    */
    public function create()
    {
        return view('staff.create');
    }

    /*
    |--------------------------------------------------------------------------
    | Store Staff
    |--------------------------------------------------------------------------
    */
    public function store(Request $request)
{
    $request->validate([
    'name' => 'required',
    'email' => 'required|email|unique:users,email',
    'mobile' => 'nullable|string|max:20',
    'cnic' => 'nullable|string|max:20',
    'employee_code' => 'required|unique:staff,employee_id',
    'department' => 'required',
    'designation' => 'required',
    'salary' => 'required|numeric',
    'joining_date' => 'required|date',
    'role' => 'required|in:employee,manager,admin',
    'tracks_attendance' => 'nullable|in:0,1',
]);

    // AUTO GENERATE EMPLOYEE CODE
   $employeeCode = strtoupper(trim($request->employee_code));

    $password = \Str::random(8);

    $user = User::create([
        'name' => $request->name,
        'email' => $request->email,
        'mobile' => $request->mobile,
        'cnic' => $this->normalizeCnic($request->cnic),
        'employee_code' => $employeeCode,
        'password' => \Hash::make($password),
        'force_password_change' => true,
        'tracks_attendance' => $request->input('tracks_attendance', '1') === '0' ? false : true,
    ]);

    $user->role = $request->role;
    $user->save();

    Staff::create([
    'user_id' => $user->id,
    'employee_id' => $employeeCode,
    'department' => $request->department,
    'designation' => $request->designation,
    'salary' => $request->salary,
    'joining_date' => $request->joining_date
]);
    
    // Send Welcome Email
        Mail::raw(
            "Welcome to HR System\n\nLogin URL: " . url('/login') .
            "\nEmployee Code: " . $request->employee_code .
            "\nEmail: " . $request->email .
            "\nPassword: " . $password,
            function ($message) use ($request) {
                $message->to($request->email)
                        ->subject('Welcome to HR System');
            }
        );

        $waResult = app(EmployeeCredentialsWhatsAppNotifier::class)
            ->sendWelcome($user, $password);

        $message = 'Staff Added Successfully (Code: '.$employeeCode.').';
        if ($waResult['ok']) {
            $message .= ' '.$waResult['message'];
        } elseif (filled($request->mobile)) {
            $message .= ' WhatsApp: '.$waResult['message'];
        }

        return redirect()->route('admin.staff.index')
            ->with('success', $message);
    }

    /*
    |--------------------------------------------------------------------------
    | Download Sample File
    |--------------------------------------------------------------------------
    */
    public function downloadSample()
    {
        return Excel::download(new StaffSampleExport, 'staff_sample.xlsx');
    }

    /*
    |--------------------------------------------------------------------------
    | Import Staff
    |--------------------------------------------------------------------------
    */
    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,csv|max:5120'
        ]);

        Excel::import(new \App\Imports\StaffImport, $request->file('file'));

        return back()->with('success', 'Staff Imported Successfully');
    }

    /*
    |--------------------------------------------------------------------------
    | Edit Staff
    |--------------------------------------------------------------------------
    */
    public function edit($id)
{
    $staff = Staff::with('user')->findOrFail($id);

    // 🔥 ADD THIS LINE
    $locations = \App\Models\OfficeLocation::all();

    // Possible bank payees: any other employee, ordered for the dropdown
    $payees = User::where('role', 'employee')
        ->where('id', '!=', $staff->user_id)
        ->orderBy('name')
        ->get(['id', 'name', 'employee_code']);

    return view('staff.edit', compact('staff','locations','payees'));
}

    /*
    |--------------------------------------------------------------------------
    | Update Staff
    |--------------------------------------------------------------------------
    */
    public function update(Request $request, $id)
{
    $staff = Staff::with('user')->findOrFail($id);

    $request->validate([
        'name'          => 'required',
        'email'         => 'required|email|unique:users,email,' . $staff->user->id,
        'mobile'        => 'nullable|string|max:20',
        'cnic'          => 'nullable|string|max:20',
        'employee_code' => 'required|unique:users,employee_code,' . $staff->user->id,
        'department'    => 'required',
        'designation'   => 'required',
        'salary'          => 'required|numeric',
        'role'            => 'required|in:employee,manager,admin',
        'joining_date'    => 'required|date',
        'employment_status' => 'nullable|in:active,inactive',
        'salary_category' => 'nullable|in:teacher,staff,none',
        'bank_account_no' => 'nullable|string|max:50',
        'bank_payee_id'   => 'nullable|exists:users,id',
        'tracks_attendance' => 'nullable|in:0,1',
        'office_location_ids'   => 'nullable|array',
        'office_location_ids.*' => 'integer|exists:office_locations,id',
        'early_leave_allowance_minutes' => 'nullable|integer|min:1|max:480',
        'late_arrival_allowance_minutes' => 'nullable|integer|min:0|max:480',
        'attendance_device_exempt' => 'nullable|boolean',
        'selfie_required' => 'nullable|boolean',
    ]);

    /*
    |--------------------------------------------------------------------------
    | Update User Table
    |--------------------------------------------------------------------------
    */
    $staff->user->update([
        'name'          => $request->name,
        'email'         => $request->email,
        'mobile'        => $request->mobile,
        'cnic'          => $this->normalizeCnic($request->cnic),
        'employee_code' => strtoupper($request->employee_code),

        // Payroll / salary sheet details
        'salary_category' => $request->salary_category ?? 'staff',
        'bank_account_no' => $request->bank_account_no,

        // Never let an employee point at themselves as their own payee
        'bank_payee_id'   => $request->bank_payee_id == $staff->user_id
            ? null
            : $request->bank_payee_id,

        'can_manage_salary' => $request->boolean('can_manage_salary'),
        'can_manage_loan'   => $request->boolean('can_manage_loan'),

        // Payroll-only employees stay out of the attendance reports
        'tracks_attendance' => $request->input('tracks_attendance', '1') === '0' ? false : true,

        // 🔓 Allow Anywhere Attendance
        'allow_anywhere_attendance' => $request->has('allow_anywhere_attendance'),

        // ⏱ Temporary Override
        'attendance_override_until' => $request->attendance_override_until
            ? Carbon::parse($request->attendance_override_until)
            : null,

        // How early this one may leave before half a day is charged.
        // Blank puts them back on the company rule.
        'early_leave_allowance_minutes' => $request->filled('early_leave_allowance_minutes')
            ? (int) $request->early_leave_allowance_minutes
            : null,

        // How late this one may arrive before it counts. Blank puts them back
        // on their shift's own grace; 0 means no grace at all.
        'late_arrival_allowance_minutes' => $request->filled('late_arrival_allowance_minutes')
            ? (int) $request->late_arrival_allowance_minutes
            : null,

        // Let this one past the device rules - a shared gate computer, or
        // somebody with no phone of their own.
        'attendance_device_exempt' => $request->boolean('attendance_device_exempt'),

        // Must take a live photo to clock in. Switched on one person at a time.
        'selfie_required' => $request->boolean('selfie_required'),
    ]);

    $staff->user->role = $request->role;
    $staff->user->save();

    // Where this employee may mark attendance. None ticked means anywhere.
    $staff->user->syncOfficeLocations($request->input('office_location_ids', []));

    /*
    |--------------------------------------------------------------------------
    | Update Staff Table
    |--------------------------------------------------------------------------
    */
    $staff->update([
    'employee_id'  => strtoupper($request->employee_code),
    'department'   => $request->department,
    'designation'  => $request->designation,
    'salary'       => $request->salary,
    'joining_date' => $request->joining_date,
    'status'       => $request->input('employment_status', $staff->status),
]);

    return redirect()->route('admin.staff.index')
        ->with('success', 'Staff Updated Successfully');
}

    /*
    |--------------------------------------------------------------------------
    | Export Staff
    |--------------------------------------------------------------------------
    */
    public function export()
    {
        return Excel::download(new StaffExport, 'staff_list.xlsx');
    }

    /*
    |--------------------------------------------------------------------------
    | Delete Staff
    |--------------------------------------------------------------------------
    */
    public function destroy($id)
    {
        $staff = Staff::findOrFail($id);

        $staff->user()->delete();
        $staff->delete();

        return back()->with('success', 'Staff Deleted Successfully');
    }

    /*
    |--------------------------------------------------------------------------
    | Toggle Status
    |--------------------------------------------------------------------------
    */
    public function toggleStatus($id)
    {
        $staff = Staff::findOrFail($id);

        $wasActive = $staff->status === 'active';

        $staff->update([
            'status' => $wasActive ? 'inactive' : 'active',
        ]);

        return back()->with(
            'success',
            $wasActive
                ? $staff->user->name.' marked as left / resigned. They are hidden from daily attendance reports.'
                : $staff->user->name.' reinstated. They will appear in daily attendance again.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Bulk Attendance Tracking
    |--------------------------------------------------------------------------
    | Turns the selected staff into payroll-only records (or back again) in one
    | go, for the usual case where a whole group never marks attendance.
    */
    public function bulkTracking(Request $request)
    {
        if (!$request->staff_ids) {
            return back()->with('error', 'No staff selected.');
        }

        $tracks = $request->input('tracks') === '1';

        $userIds = Staff::whereIn('id', $request->staff_ids)->pluck('user_id');

        User::whereIn('id', $userIds)->update(['tracks_attendance' => $tracks]);

        return back()->with('success', $userIds->count().' employee(s) set to '.
            ($tracks ? 'attendance tracking.' : 'payroll only.'));
    }

    /*
    |--------------------------------------------------------------------------
    | Reset Password + WhatsApp
    |--------------------------------------------------------------------------
    */
    public function resetPassword($id)
    {
        $staff = Staff::with('user')->findOrFail($id);
        $user  = $staff->user;

        if (! $user) {
            return back()->with('error', 'Employee user record not found.');
        }

        if (! filled($user->mobile)) {
            return back()->with('error', 'Add a mobile number on the employee profile before sending credentials via WhatsApp.');
        }

        $password = Str::random(8);

        $user->update([
            'password' => Hash::make($password),
            'force_password_change' => true,
        ]);

        $waResult = app(EmployeeCredentialsWhatsAppNotifier::class)
            ->sendPasswordReset($user, $password);

        if ($waResult['ok']) {
            return back()->with('success', 'Password reset and sent to '.$user->name.' via WhatsApp.');
        }

        /*
        | WhatsApp did not get it there, and the new password exists nowhere
        | else - the old one is already gone. So it goes by email instead, and
        | only if that fails too is it shown to the admin, once, to hand over.
        */
        $failed = 'Password was reset but WhatsApp failed: '.$waResult['message'];

        if (filled($user->email)) {

            try {
                Mail::raw(
                    "Your HR portal password has been reset.\n\nLogin URL: ".url('/login')
                    ."\nEmployee Code: ".($user->employee_code ?: '-')
                    ."\nEmail: ".$user->email
                    ."\nPassword: ".$password
                    ."\n\nPlease log in and choose a new password.",
                    fn ($message) => $message->to($user->email)->subject('Your HR portal password was reset')
                );

                return back()->with('warning', $failed.' The new password was emailed to '.$user->email.' instead.');

            } catch (\Throwable $e) {
                Log::error('Password reset email failed', ['user_id' => $user->id, 'message' => $e->getMessage()]);
            }
        }

        return back()->with('error', $failed.' Email did not work either, so here is the new password to give '
            .$user->name.' yourself - it is not shown again: '.$password);
    }

    /*
    |--------------------------------------------------------------------------
    | Bulk Delete
    |--------------------------------------------------------------------------
    */
    public function bulkDelete(Request $request)
    {
        if (!$request->staff_ids) {
            return back()->with('error', 'No staff selected.');
        }

        foreach ($request->staff_ids as $id) {
            $staff = Staff::find($id);
            if ($staff) {
                $staff->user()->delete();
                $staff->delete();
            }
        }

        return back()->with('success', 'Selected staff deleted.');
    }

    /**
     * Keep digits and optional dashes; blank becomes null.
     */
    private function normalizeCnic(?string $cnic): ?string
    {
        if (! filled($cnic)) {
            return null;
        }

        $value = trim($cnic);
        $value = preg_replace('/[^\d\-]/', '', $value);

        return $value !== '' ? $value : null;
    }
}
