<?php

namespace App\Console\Commands;

use App\Models\Attendance;
use App\Support\AttendanceRules;
use App\Support\DutyRoster;
use App\Support\HalfDayCharge;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Half a day for a shift nobody clocked out of.
 *
 * The system no longer closes an open shift on the employee's behalf. Once a
 * shift has been over for long enough - half an hour by default - and no
 * clock-out has been marked, half a day is charged instead: off the annual
 * balance, or without pay when there is none left.
 *
 * The clock-out is still not stamped. The day stays open, which is the
 * record of what happened; if the employee clocks out later the charge is
 * taken back by itself.
 */
class ChargeMissingClockOut extends Command
{
    protected $signature = 'attendance:charge-missing-clockout';

    protected $description = 'Charge half a day where a shift ended long ago and no clock-out was marked';

    public function handle(): int
    {
        // Under the time rule nothing is charged here: a missing clock-out is
        // worth half the shift in minutes, counted with the rest of the month
        // and settled at the end of it. What this does instead is make the day
        // read as a half day, so the calendar and the reports say so.
        if (\App\Support\TimeShortfall::enabled()) {
            return $this->markHalfDays();
        }

        $now = Carbon::now(AttendanceRules::TIMEZONE);

        $after = AttendanceRules::missingMinutes();

        // Yesterday as well as today, for shifts that run past midnight and
        // for the first run after a quiet night - but never before the day
        // the rules were switched on, or the first run would charge for
        // every open shift still sitting in the table from before.
        $from = $now->copy()->subDay()->startOfDay()->max(AttendanceRules::rulesFrom());

        $open = Attendance::with('user')
            ->whereNotNull('clock_in')
            ->whereNull('clock_out')
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $now->toDateString())
            ->get();

        $charged = 0;

        foreach ($open as $attendance) {

            if (!$attendance->user) {
                continue;
            }

            $date = HalfDayCharge::dateOf($attendance);

            if (!$date) {
                continue;
            }

            $endsAt = DutyRoster::endsAt($attendance->user, $date);

            if (!$endsAt || $now->lt($endsAt->copy()->addMinutes($after))) {
                continue;
            }

            // An admin who allowed overtime moved the end of the day, so the
            // clock-out is not late until that has passed too.
            if ($attendance->overtime_allowed_until) {

                $allowedUntil = Carbon::parse($attendance->overtime_allowed_until, AttendanceRules::TIMEZONE);

                if ($now->lt($allowedUntil->copy()->addMinutes($after))) {
                    continue;
                }
            }

            if (HalfDayCharge::existing($attendance->user_id, $date)) {
                continue;
            }

            if (HalfDayCharge::charge($attendance, AttendanceRules::MISSING_CLOCK_OUT)) {
                $charged++;
                $this->info('Half day charged: '.$attendance->user->name.' on '.$date->toDateString());
            }
        }

        $this->info('Missing clock-out check completed. '.$charged.' half day(s) charged.');

        return self::SUCCESS;
    }

    /**
     * Time rule: a shift nobody clocked out of is a half day once the shift
     * and the relaxation time after it have passed.
     *
     * The day is marked, not charged - the minutes are already counted toward
     * the month - and marking a clock-out later the same day puts it right
     * again. The employee is told once, when the day is marked.
     */
    protected function markHalfDays(): int
    {
        $now   = Carbon::now(AttendanceRules::TIMEZONE);
        $after = AttendanceRules::missingMinutes();

        // Yesterday as well as today, but never before the day the time rule
        // started, or the first run would mark every old open shift.
        $from = $now->copy()->subDay()->startOfDay()->max(\App\Support\TimeShortfall::rulesFrom());

        $open = Attendance::with('user')
            ->whereNotNull('clock_in')
            ->whereNull('clock_out')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'half_day'))
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $now->toDateString())
            ->get();

        $marked = 0;

        foreach ($open as $attendance) {

            $user = $attendance->user;

            if (!$user || !$user->isEmployed()) {
                continue;
            }

            $date = HalfDayCharge::dateOf($attendance);

            if (!$date) {
                continue;
            }

            $endsAt = DutyRoster::endsAt($user, $date);

            if (!$endsAt) {
                continue;
            }

            // An admin who allowed overtime moved the end of the day.
            if ($attendance->overtime_allowed_until) {
                $endsAt = Carbon::parse($attendance->overtime_allowed_until, AttendanceRules::TIMEZONE);
            }

            // The shift, and the relaxation after it.
            if ($now->lt($endsAt->copy()->addMinutes($after))) {
                continue;
            }

            // Leave or a holiday covering the day: nothing to be short of.
            if (!HalfDayCharge::chargeable($user, $date)) {
                continue;
            }

            $attendance->forceFill(['status' => 'half_day'])->save();

            $marked++;

            $this->notify($attendance, $endsAt);

            $this->info('Half day marked: '.$user->name.' on '.$date->toDateString());
        }

        $this->info('Missing clock-out check completed. '.$marked.' day(s) marked as a half day.');

        return self::SUCCESS;
    }

    /** Email, and WhatsApp where there is a number. Neither may stop the run. */
    protected function notify(Attendance $attendance, Carbon $endsAt): void
    {
        $user = $attendance->user;
        $date = HalfDayCharge::dateOf($attendance);

        $body = implode("\n", [
            'Hi '.$user->name.',',
            '',
            'No clock-out was marked on '.$date->format('d M Y').' - your shift ended at '
                .$endsAt->format('h:i A').'.',
            'That day now counts as a half day. It is counted as time short - half your shift -'
                .' and added up with the rest of the month.',
            '',
            'If you are still at work, mark your clock-out now and the day goes back to normal.',
            'Speak to HR if you think this is wrong.',
        ]);

        try {
            if (filled($user->email)) {
                \Illuminate\Support\Facades\Mail::raw($body, fn ($m) => $m->to($user->email)->subject('Your day counts as a half day'));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Half day notice email failed', ['user_id' => $user->id, 'message' => $e->getMessage()]);
        }

        if (!filled($user->mobile)) {
            return;
        }

        try {
            $waha = app(\App\Services\WahaService::class);

            if ($waha->enabled() && !$waha->sendToMobile($user->mobile, $body."\n\n- LSAF HR")) {
                \Illuminate\Support\Facades\Log::warning('Half day notice WhatsApp was not delivered', ['user_id' => $user->id]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Half day notice WhatsApp failed', ['user_id' => $user->id, 'message' => $e->getMessage()]);
        }
    }
}
