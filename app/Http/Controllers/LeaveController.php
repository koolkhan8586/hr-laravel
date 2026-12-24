<?php

namespace App\Http\Controllers;

use App\Models\Leave;
use App\Models\User;
use App\Models\LeaveTransaction;
use App\Models\LeaveBalance;
use App\Models\LeaveApprovalEmail;
use App\Mail\LeaveApplicationSubmitted;
use App\Services\LeaveWhatsAppNotifier;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\LeaveTransactionsExport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Log;

class LeaveController extends Controller
{

/*
|--------------------------------------------------------------------------
| EMPLOYEE SECTION
|--------------------------------------------------------------------------
*/

    public function index()
    {
        $leaves = Leave::where('user_id', auth()->id())
            ->latest()
            ->get();

        $balance = LeaveBalance::firstOrCreate(
            ['user_id' => auth()->id()],
            [
                'opening_balance' => 0,
                'used_leaves' => 0,
                'remaining_leaves' => 0
            ]
        );

        return view('leave.index', compact('leaves','balance'));
    }

    public function create()
    {
        if(auth()->user()->role === 'admin'){
            $employees = User::where('role', 'employee')
                ->orderBy('name', 'asc')
                ->get();
        } else {
            $employees = collect([auth()->user()]);
        }

        // What each of them has left, so the form can say up front that a
        // request bigger than the balance will be taken without pay.
        $balances = $employees->mapWithKeys(fn ($employee) => [
            $employee->id => \App\Support\LeaveEntitlement::remainingFor($employee->id),
        ]);

        return view('leave.create', compact('employees', 'balances'));
    }

    public function history()
    {
        $leaves = Leave::where('user_id', auth()->id())
            ->latest()
            ->get();

        $transactions = LeaveTransaction::where('user_id', auth()->id())
            ->latest()
            ->get();

        return view('leave.history', compact('leaves','transactions'));
    }

/*
|--------------------------------------------------------------------------
| STORE LEAVE (ADMIN + EMPLOYEE)
|--------------------------------------------------------------------------
*/

public function store(Request $request)
{
    $request->validate([
        'employee_id' => auth()->user()->role === 'admin'
            ? 'required|exists:users,id'
            : 'nullable',
        'type'          => 'required|in:annual,without_pay',
        'start_date'    => 'required|date',
        'end_date'      => 'required|date|after_or_equal:start_date',
        'duration_type' => 'required|in:full_day,half_day',
        'half_day_type' => 'nullable|required_if:duration_type,half_day|in:morning,afternoon',
        'reason'        => 'nullable|string'
    ], [
        'half_day_type.required_if' => 'Please select whether the half day is morning or afternoon.',
    ]);

    $userId = auth()->user()->role === 'admin'
        ? $request->employee_id
        : auth()->id();

    $start = Carbon::parse($request->start_date);
    $end   = Carbon::parse($request->end_date);

    /*
    |--------------------------------------------------------------------------
    | PREVENT DUPLICATE / OVERLAPPING LEAVES  ✅ NEW
    |--------------------------------------------------------------------------
    */

    $exists = Leave::where('user_id', $userId)
        ->where(function($q) use ($request) {

            $q->whereBetween('start_date', [$request->start_date, $request->end_date])
              ->orWhereBetween('end_date', [$request->start_date, $request->end_date])
              ->orWhere(function($q2) use ($request){
                  $q2->where('start_date','<=',$request->start_date)
                     ->where('end_date','>=',$request->end_date);
              });

        })
        ->whereIn('status', ['pending','approved']) // only active leaves
        ->exists();

    if($exists){
        return back()->with('error','Leave already applied for selected dates');
    }

    /*
    |--------------------------------------------------------------------------
    | CALCULATE DAYS (UNCHANGED)
    |--------------------------------------------------------------------------
    */

    $days = $request->duration_type === 'half_day'
        ? 0.5
        : $start->diffInDays($end) + 1;

    /*
    | Annual leave is paid out of a balance. Asking for more than is left
    | used to be accepted and then stall - the application sat pending and
    | the approver was told "Insufficient leave balance" with nothing they
    | could do about it. It is decided here instead: not enough balance
    | means the leave is without pay, and the employee is told so now.
    */
    $entitlement = \App\Support\LeaveEntitlement::resolve($userId, $request->type, $days);

    $leave = Leave::create([
        'user_id'        => $userId,
        'type'           => $entitlement['type'],
        'start_date'     => $request->start_date,
        'end_date'       => $request->end_date,
        'duration_type'  => $request->duration_type,
        'half_day_type'  => $request->duration_type === 'half_day'
            ? $request->half_day_type
            : null,
        'days'           => $days,
        'calculated_days'=> $days,
        'reason'         => $request->reason,
        'status'         => auth()->user()->role === 'admin' ? 'approved' : 'pending',
        'decided_via'    => auth()->user()->role === 'admin' ? 'dashboard' : null,
        'decided_by_email' => auth()->user()->role === 'admin' ? auth()->user()->email : null,
        'decided_at'     => auth()->user()->role === 'admin' ? now() : null,
    ]);

    /*
    |--------------------------------------------------------------------------
    | EMAIL LOGIC (UNCHANGED)
    |--------------------------------------------------------------------------
    */

    if(auth()->user()->role === 'employee'){
        $adminEmails = User::where('role','admin')->pluck('email');
        $approvalEmails = LeaveApprovalEmail::pluck('email');

        $recipients = $adminEmails->merge($approvalEmails)
            ->filter()
            ->unique()
            ->values();

        /*
        | Told after the page has been sent. One email and one WhatsApp per
        | approver, each waiting on a server that may be slow or down, used to
        | run before the answer - long enough to hit the web server's limit and
        | return a 504 for a leave that had in fact been saved. The WhatsApp
        | outcome is still kept on the leave, so Leave Management shows it and
        | offers Resend.
        */
        \App\Support\AfterResponse::run(function () use ($leave, $recipients) {

            foreach ($recipients as $recipientEmail) {
                try {
                    Mail::to($recipientEmail)->send(new LeaveApplicationSubmitted($leave, $recipientEmail));
                } catch (\Throwable $e) {
                    Log::error('Leave approval email failed', [
                        'leave_id' => $leave->id,
                        'email' => $recipientEmail,
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            // WhatsApp must run even if email SMTP fails
            try {
                app(LeaveWhatsAppNotifier::class)->notifyApprovers($leave);
            } catch (\Throwable $e) {
                Log::error('Leave approval WhatsApp failed', [
                    'leave_id' => $leave->id,
                    'message' => $e->getMessage(),
                ]);
            }

        }, 'leave application notifications');

        $redirect = back()->with('success', 'Leave Created Successfully. The approvers are being notified.');

        if ($entitlement['converted']) {
            $redirect->with('warning', \App\Support\LeaveEntitlement::notice($entitlement, $days));
        }

        return $redirect;
    }

    if(auth()->user()->role === 'admin'){
        // Never refused for want of balance now: it is taken without pay
        // instead, decided above before the leave was written.
        $this->processApproval($leave);

        // Entered by an admin means it is already approved, so the employee
        // gets the same notice they would have had from an approval - which
        // for leave without pay says what it will cost them.
        $this->notifyLeaveOwner($leave, 'approved');
    }

    $message = 'Leave Created Successfully';

    if ($entitlement['converted']) {
        return back()
            ->with('success', $message)
            ->with('warning', \App\Support\LeaveEntitlement::notice($entitlement, $days));
    }

    return back()->with('success', $message);
}

/*
|--------------------------------------------------------------------------
| ADMIN INDEX
|--------------------------------------------------------------------------
*/

    public function adminIndex(Request $request)
    {
        $query = Leave::with('user')->latest();

        if ($request->employee) {
            $query->where('user_id', $request->employee);
        }

        if ($request->status) {
            $query->where('status', $request->status);
        }

        if ($request->month) {
            $month = Carbon::parse($request->month);
            $query->whereMonth('start_date',$month->month)
                  ->whereYear('start_date',$month->year);
        }

        $leaves = $query->paginate(50)->withQueryString();
        $employees = User::where('role','employee')->orderBy('name')->get(['id', 'name']);

        return view('leave.admin', compact('leaves','employees'));
    }

/*
|--------------------------------------------------------------------------
| APPROVE
|--------------------------------------------------------------------------
*/

    public function approve($id)
    {
        $leave = Leave::findOrFail($id);

        $wasAnnual = $leave->type === 'annual';

        if ($leave->status === 'approved') {
            return redirect()
                ->route('admin.leave.index')
                ->with('error', 'Already Approved');
        }

        // Short of balance now means the leave is taken without pay, not
        // that the approval is refused.
        $this->processApproval($leave);

        $leave->refresh();

        $leave->update([
            'status' => 'approved',
            'decided_via' => 'dashboard',
            'decided_by_email' => auth()->user()->email,
            'decided_at' => now(),
        ]);

        $this->notifyLeaveOwner($leave, 'approved');

        return redirect()
            ->route('admin.leave.index')
            ->with('success', $leave->type === 'without_pay' && $wasAnnual
                ? 'Leave approved. There was not enough annual balance left, so it was approved as Without Pay.'
                : 'Leave Approved');
    }

/*
|--------------------------------------------------------------------------
| APPROVE / REJECT VIA EMAIL / WHATSAPP LINK (CONFIRMATION REQUIRED)
|--------------------------------------------------------------------------
| GET only shows a confirmation page. WhatsApp/email link-preview bots
| fetch GET URLs and must NOT be able to approve/reject leave.
| Actual decision happens on POST (emailDecisionSubmit).
*/

    public function emailDecision(Request $request, $id, $decision)
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 404);

        $leave = Leave::with('user')->findOrFail($id);
        $approverEmail = $request->query('email');
        $via = $request->query('via') === 'whatsapp' ? 'whatsapp' : 'email';

        $confirmUrl = URL::temporarySignedRoute(
            'leave.email.decision.submit',
            now()->addHours(72),
            [
                'id' => $leave->id,
                'decision' => $decision,
                'email' => $approverEmail,
                'via' => $via,
            ]
        );

        return view('leave.email-decision-confirm', [
            'leave' => $leave,
            'decision' => $decision,
            'confirmUrl' => $confirmUrl,
        ]);
    }

    public function emailDecisionSubmit(Request $request, $id, $decision)
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 404);

        $leave = Leave::with('user')->findOrFail($id);
        $approverEmail = $request->query('email');
        $decidedVia = $request->query('via') === 'whatsapp' ? 'whatsapp' : 'email';

        if ($leave->status !== 'pending') {
            return view('leave.email-decision-result', [
                'status' => 'already',
                'leave' => $leave,
            ]);
        }

        if ($decision === 'approve') {

            // Not enough balance turns the leave into one without pay; it
            // never leaves the approver stuck on a page that only says no.
            $this->processApproval($leave);

            $leave->refresh();

            $leave->update([
                'status' => 'approved',
                'decided_via' => $decidedVia,
                'decided_by_email' => $approverEmail,
                'decided_at' => now(),
            ]);

            $this->notifyLeaveOwner($leave, 'approved');

            return view('leave.email-decision-result', [
                'status' => 'approved',
                'leave' => $leave,
            ]);
        }

        $leave->update([
            'status' => 'rejected',
            'decided_via' => $decidedVia,
            'decided_by_email' => $approverEmail,
            'decided_at' => now(),
        ]);

        $this->notifyLeaveOwner($leave, 'rejected');

        return view('leave.email-decision-result', [
            'status' => 'rejected',
            'leave' => $leave,
        ]);
    }

/*
|--------------------------------------------------------------------------
| NOTIFY LEAVE OWNER OF DECISION
|--------------------------------------------------------------------------
*/

    /**
     * Tell the employee what was decided.
     *
     * Leave without pay costs them money, so an approved one says how much
     * and which month's salary it comes off - worked out the same way the
     * attendance calendar and the salary sheet work it out, so all three
     * agree. It goes by email and, where there is a number on file, WhatsApp.
     *
     * Neither is allowed to break the decision itself: the leave has already
     * been approved by the time this runs.
     */
    private function notifyLeaveOwner($leave, string $status)
    {
        // After the page has been sent: an email and a WhatsApp to the
        // employee must not hold up, or fail, the approver's click.
        \App\Support\AfterResponse::run(
            fn () => $this->sendLeaveOwnerNotice($leave, $status),
            'leave decision notification'
        );
    }

    private function sendLeaveOwnerNotice($leave, string $status)
    {
        $leave->loadMissing('user');

        $approved = $status === 'approved';

        $withoutPay = $approved
            ? \App\Support\WithoutPayLeave::noticeLines($leave)
            : null;

        $subject = $approved
            ? ($withoutPay ? 'Leave Approved (Without Pay)' : 'Leave Approved')
            : 'Leave Rejected';

        $lines = $approved
            ? [
                'Your Leave Has Been Approved',
                '',
                'From: '.\Carbon\Carbon::parse($leave->start_date)->format('d M Y'),
                'To: '.\Carbon\Carbon::parse($leave->end_date)->format('d M Y'),
                'Days: '.$leave->calculated_days,
            ]
            : [
                'Your Leave Has Been Rejected',
                '',
                'From: '.\Carbon\Carbon::parse($leave->start_date)->format('d M Y'),
                'To: '.\Carbon\Carbon::parse($leave->end_date)->format('d M Y'),
            ];

        if ($withoutPay) {
            $lines[] = '';
            $lines = array_merge($lines, $withoutPay);
        }

        $body = implode("\n", $lines);

        try {
            Mail::raw($body, function ($message) use ($leave, $subject) {
                $message->to($leave->user->email)
                    ->subject($subject);
            });
        } catch (\Throwable $e) {
            Log::error('Leave decision email failed', [
                'leave_id' => $leave->id,
                'message' => $e->getMessage(),
            ]);
        }

        $this->whatsappLeaveOwner($leave, $subject, $lines);
    }

    /**
     * The same notice on WhatsApp, when the employee has a number on file.
     *
     * @param  array<int, string>  $lines
     */
    private function whatsappLeaveOwner($leave, string $subject, array $lines): void
    {
        $mobile = $leave->user->mobile ?? null;

        if (!filled($mobile)) {
            return;
        }

        // The first line repeats the subject, so swap it for the heading.
        $lines[0] = $subject;
        $lines[] = '';
        $lines[] = '- LSAF HR';

        try {
            app(\App\Services\WahaService::class)
                ->sendToMobile($mobile, implode("\n", $lines));
        } catch (\Throwable $e) {
            Log::error('Leave decision WhatsApp failed', [
                'leave_id' => $leave->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

/*
|--------------------------------------------------------------------------
| PROCESS APPROVAL (FIXED SAFE VERSION)
|--------------------------------------------------------------------------
*/

    private function processApproval($leave)
    {
        if ($leave->type !== 'annual') return true;

        $balance = LeaveBalance::firstOrCreate(
            ['user_id' => $leave->user_id],
            [
                'opening_balance' => 0,
                'used_leaves' => 0,
                'remaining_leaves' => 0
            ]
        );

        /*
        | The balance can have gone since the day they applied - another
        | leave approved first, or the allocation changed. Rather than
        | refusing the approval and leaving the application stuck, it
        | becomes leave without pay, the same as if it had been applied for
        | today. The employee is told which it was when they are notified.
        */
        if (\App\Support\LeaveEntitlement::remainingFor($leave->user_id, $leave->id) < $leave->calculated_days) {

            $leave->update(['type' => 'without_pay']);

            return true;
        }

        $before = $balance->remaining_leaves;
        $after  = $before - $leave->calculated_days;

        $balance->update([
            'used_leaves' => $balance->used_leaves + $leave->calculated_days,
            'remaining_leaves' => $after
        ]);

        LeaveTransaction::create([
            'user_id'        => $leave->user_id,
            'leave_id'       => $leave->id,
            'days'           => $leave->calculated_days,
            'balance_before' => $before,
            'balance_after'  => $after,
            'action'         => 'approved',
            'processed_by'   => auth()->id(),
        ]);

        return true;
    }

/*
|--------------------------------------------------------------------------
| RESEND WHATSAPP (when WAHA was disconnected at apply time)
|--------------------------------------------------------------------------
*/

    public function resendWhatsApp($id)
    {
        $leave = Leave::with('user')->findOrFail($id);

        if ($leave->status !== 'pending') {
            return back()->with('error', 'WhatsApp can only be resent for pending leave applications.');
        }

        $result = app(LeaveWhatsAppNotifier::class)->notifyApprovers($leave);

        if ($result['ok']) {
            return back()->with('success', $result['message']);
        }

        return back()->with('error', $result['message']);
    }

/*
|--------------------------------------------------------------------------
| REJECT
|--------------------------------------------------------------------------
*/

    public function reject($id)
    {
        $leave = Leave::findOrFail($id);

        if ($leave->status === 'rejected') {
            return redirect()
                ->route('admin.leave.index')
                ->with('error', 'Already Rejected');
        }

        if ($leave->status === 'approved') {
            return redirect()
                ->route('admin.leave.index')
                ->with('error', 'Approved leave cannot be rejected. Revert it first.');
        }

        $leave->update([
            'status' => 'rejected',
            'decided_via' => 'dashboard',
            'decided_by_email' => auth()->user()->email,
            'decided_at' => now(),
        ]);

        $this->notifyLeaveOwner($leave, 'rejected');

        return redirect()
            ->route('admin.leave.index')
            ->with('success', 'Leave Rejected');
    }

/*
|--------------------------------------------------------------------------
| REVERT
|--------------------------------------------------------------------------
*/

    public function revert($id)
    {
        $leave = Leave::findOrFail($id);

        if($leave->status === 'approved' && $leave->type === 'annual'){

            $balance = LeaveBalance::where('user_id',$leave->user_id)->first();

            if($balance){
                $balance->update([
                    'used_leaves' => $balance->used_leaves - $leave->calculated_days,
                    'remaining_leaves' => $balance->remaining_leaves + $leave->calculated_days
                ]);
            }
        }

        $leave->update([
            'status' => 'pending',
            'decided_via' => null,
            'decided_by_email' => null,
            'decided_at' => null,
        ]);

        return back()->with('success','Leave Reverted');
    }

/*
|--------------------------------------------------------------------------
| DELETE
|--------------------------------------------------------------------------
*/
public function destroy($id)
{
    $leave = Leave::findOrFail($id);

    if ($leave->status === 'approved' && $leave->type === 'annual') {

        $balance = LeaveBalance::where('user_id', $leave->user_id)->first();

        if ($balance) {

            // 🔥 Always recalculate from source of truth - without the leave
            // being deleted, which is still in the table at this point and was
            // being counted, so the "restored" balance never went back up.
            $approved = Leave::where('user_id', $leave->user_id)
                ->where('id', '!=', $leave->id)
                ->where('type', 'annual')
                ->where('status', 'approved')
                ->sum('calculated_days');

            // Days spent on a month's time short are used too.
            $approved += \App\Support\LeaveEntitlement::shortfallDays($leave->user_id);

            $balance->used_leaves = $approved;
            $balance->remaining_leaves = $balance->opening_balance - $approved;
            $balance->save();
        }

        LeaveTransaction::where('leave_id', $leave->id)->delete();
    }

    $leave->delete();

    return back()->with('success', 'Leave deleted and balance restored successfully.');
}
/*
|--------------------------------------------------------------------------
| LEAVE ALLOCATION
|--------------------------------------------------------------------------
*/

    public function allocationIndex()
    {
        $employees = User::where('role','employee')
                ->orderBy('name', 'asc')
                ->get();
        return view('leave.balance-index', compact('employees'));
    }


    public function updateAllocation(Request $request, $id)
    {
        $request->validate([
            'annual_leave_balance' => 'required|numeric|min:0'
        ]);

        $balance = LeaveBalance::firstOrCreate(
            ['user_id' => $id],
            [
                'opening_balance' => 0,
                'used_leaves' => 0,
                'remaining_leaves' => 0
            ]
        );

        $newOpening = $request->annual_leave_balance;

        $balance->update([
            'opening_balance' => $newOpening,
            'remaining_leaves' => $newOpening - $balance->used_leaves
        ]);

        return back()->with('success','Leave allocation updated successfully.');
    }


    public function calendar()
    {
        $leaves = Leave::with('user')
            ->where('status','approved')
            ->get();

        $events = [];

        foreach ($leaves as $leave) {
            $events[] = [
                'title' => $leave->user->name.' ('.$leave->calculated_days.' day)',
                'start' => $leave->start_date,
                'end'   => Carbon::parse($leave->end_date)->addDay()->format('Y-m-d'),
                'color' => '#16a34a'
            ];
        }

        return view('leave.calendar', compact('events'));
    }

/*
|--------------------------------------------------------------------------
| RECALCULATE + RESET
|--------------------------------------------------------------------------
*/

    public function recalculateBalances()
    {
        $employees = User::where('role','employee')->orderBy('name')->get();

        foreach ($employees as $employee) {
            $this->recalculateUserLeaveBalance($employee->id);
        }

        return back()->with('success','All Leave Balances Recalculated Successfully');
    }

    public function bulkAllocate(Request $request)
{
    $request->validate([
        'bulk_balance' => 'required|numeric|min:0'
    ]);

    $employees = User::where('role','employee')->orderBy('name')->get();

    foreach ($employees as $employee) {

        $balance = LeaveBalance::firstOrCreate(
            ['user_id' => $employee->id],
            [
                'opening_balance'  => 0,
                'used_leaves'      => 0,
                'remaining_leaves' => 0
            ]
        );

        $balance->update([
            'opening_balance'  => $request->bulk_balance,
            'remaining_leaves' => $request->bulk_balance - $balance->used_leaves
        ]);
    }

    return back()->with('success','Bulk Leave Allocation Applied Successfully');
}
    public function resetYearlyBalance()
    {
        $balances = LeaveBalance::all();

        foreach ($balances as $balance) {
            $balance->update([
                'used_leaves'=>0,
                'remaining_leaves'=>$balance->opening_balance
            ]);
        }

        return back()->with('success','Yearly Leave Reset Successfully');
    }

/*
|--------------------------------------------------------------------------
| TRANSACTIONS
|--------------------------------------------------------------------------
*/

    public function adminTransactions(Request $request)
    {
        $transactions = LeaveTransactionsExport::filtered($request->only(['user_id', 'month', 'year']))
            ->with('user', 'leave', 'processor')
            ->get();

        $employees = \App\Models\User::orderBy('name')->get(['id', 'name']);

        $summary = $request->filled('user_id') ? LeaveTransactionsExport::summary($transactions) : null;

        return view('leave.admin_transactions', compact('transactions', 'employees', 'summary'));
    }

    /**
     * The signed-in employee's own leave transactions. The employee is always
     * taken from the session, never from the request, so nobody can read
     * another person's report by changing a parameter.
     */
    private function ownTransactionFilters(Request $request): array
    {
        return ['user_id' => auth()->id()] + $request->only(['month', 'year']);
    }

    public function myTransactions(Request $request)
    {
        $filters = $this->ownTransactionFilters($request);

        $transactions = LeaveTransactionsExport::filtered($filters)
            ->with('leave', 'processor')
            ->get();

        $summary = LeaveTransactionsExport::summary($transactions);

        return view('leave.my_transactions', compact('transactions', 'summary'));
    }

    public function printMyTransactions(Request $request)
    {
        $filters = $this->ownTransactionFilters($request);

        $transactions = LeaveTransactionsExport::filtered($filters)
            ->with('user', 'leave', 'processor')
            ->get();

        $employee = auth()->user();
        $period = collect([
            filled($filters['month'] ?? null) ? \Carbon\Carbon::create()->month((int) $filters['month'])->format('F') : null,
            $filters['year'] ?? null,
        ])->filter()->implode(' ');
        $summary = LeaveTransactionsExport::summary($transactions);

        return view('leave.transactions_print', compact('transactions', 'employee', 'period', 'summary'));
    }

    public function printTransactions(Request $request)
    {
        $filters = $request->only(['user_id', 'month', 'year']);

        $transactions = LeaveTransactionsExport::filtered($filters)
            ->with('user', 'leave', 'processor')
            ->get();

        $employee = filled($filters['user_id'] ?? null)
            ? \App\Models\User::find($filters['user_id'])
            : null;

        $period = collect([
            filled($filters['month'] ?? null) ? \Carbon\Carbon::create()->month((int) $filters['month'])->format('F') : null,
            $filters['year'] ?? null,
        ])->filter()->implode(' ');

        $summary = $employee ? LeaveTransactionsExport::summary($transactions) : null;

        return view('leave.transactions_print', compact('transactions', 'employee', 'period', 'summary'));
    }

    public function exportTransactions(Request $request)
    {
        return Excel::download(
            new LeaveTransactionsExport($request->only(['user_id', 'month', 'year'])),
            'leave_transactions.xlsx'
        );
    }

/*
|--------------------------------------------------------------------------
| PAYROLL
|--------------------------------------------------------------------------
*/

    public function payrollSummary(Request $request)
    {
        $year = $request->year ?? now()->year;

        $annualUsed = Leave::where('type','annual')
            ->where('status','approved')
            ->whereYear('start_date',$year)
            ->sum('calculated_days');

        $withoutPay = Leave::where('type','without_pay')
            ->where('status','approved')
            ->whereYear('start_date',$year)
            ->sum('calculated_days');

        return view('leave.payroll-summary', compact(
            'annualUsed',
            'withoutPay',
            'year'
        ));
    }


/*
|--------------------------------------------------------------------------
| ADMIN EDIT + UPDATE (NEW - DO NOT REMOVE ANYTHING)
|--------------------------------------------------------------------------
*/

public function adminEdit($id)
{
    $leave = Leave::with('user')->findOrFail($id);

    $employees = User::where('role', 'employee')
        ->orderBy('name', 'asc')
        ->get();

    return view('leave.admin-edit', compact('leave', 'employees'));
}

public function adminUpdate(Request $request, $id)
{
    $request->validate([
        'type'          => 'required|in:annual,without_pay',
        'start_date'    => 'required|date',
        'end_date'      => 'required|date|after_or_equal:start_date',
        'duration_type' => 'required|in:full_day,half_day',
        'half_day_type' => 'nullable|required_if:duration_type,half_day|in:morning,afternoon',
        'reason'        => 'nullable|string'
    ], [
        'half_day_type.required_if' => 'Please select whether the half day is morning or afternoon.',
    ]);

    $leave = Leave::findOrFail($id);

    $start = Carbon::parse($request->start_date);
    $end   = Carbon::parse($request->end_date);

    $days = $request->duration_type === 'half_day'
        ? 0.5
        : $start->diffInDays($end) + 1;

    // The same rule as applying: annual only while the balance covers it.
    // The leave's own days are left out of the sum, since they are its to
    // spend again.
    $entitlement = \App\Support\LeaveEntitlement::resolve(
        $leave->user_id,
        $request->type,
        $days,
        $leave->id
    );

    $leave->update([
        'type'            => $entitlement['type'],
        'start_date'      => $request->start_date,
        'end_date'        => $request->end_date,
        'duration_type'   => $request->duration_type,
        'half_day_type'   => $request->duration_type === 'half_day'
            ? $request->half_day_type
            : null,
        'days'            => $days,
        'calculated_days' => $days,
        'reason'          => $request->reason,
    ]);

    // Recalculate Leave Balance for this specific user
    $this->recalculateUserLeaveBalance($leave->user_id);

    $redirect = redirect()->back()->with('success', 'Leave updated successfully');

    if ($entitlement['converted']) {
        $redirect->with('warning', \App\Support\LeaveEntitlement::notice($entitlement, $days));
    }

    return $redirect;
  }

  /*
  |--------------------------------------------------------------------------
  | Helper to recalculate a user's leave balance
  |--------------------------------------------------------------------------
  */
  private function recalculateUserLeaveBalance($userId)
  {
      $approved = Leave::where('user_id', $userId)
          ->where('type', 'annual')
          ->where('status', 'approved')
          ->sum('calculated_days');

      // Days spent on a month's time short are used too.
      $approved += \App\Support\LeaveEntitlement::shortfallDays($userId);

      $balance = LeaveBalance::firstOrCreate(
          ['user_id' => $userId],
          ['opening_balance' => 0, 'used_leaves' => 0, 'remaining_leaves' => 0]
      );

      $balance->update([
          'used_leaves' => $approved,
          'remaining_leaves' => $balance->opening_balance - $approved
      ]);
  }
}
