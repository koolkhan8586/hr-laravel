<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Attendance;
use App\Models\User;
use Carbon\Carbon;

/**
 * Time owed, counted in minutes rather than punished in half days.
 *
 * The old rule charged half a day - four hours of somebody's leave - for
 * clocking out twenty-five minutes early. Twenty-five minutes is not four
 * hours, and taking four for twenty-five is taking more than is owed.
 *
 * So nothing is charged by the day any more. What is counted is the time
 * actually missed:
 *
 *  - arriving past the shift's grace counts the whole lateness from the
 *    start of the shift;
 *  - leaving more than the early grace before the shift ends counts the
 *    whole of that;
 *  - a day with no clock-out at all counts half the shift, because nobody
 *    knows when they left.
 *
 * Those minutes sit on the day and add up over the month. Only at the end of
 * the month is the total turned into days - four hours to half a day, eight
 * to a full one - and taken off the leave balance, or, with no balance left,
 * off the pay. An employee who is five minutes late twice loses ten minutes,
 * which rounds to nothing at all.
 *
 * Nothing here charges anything. It works out what the day was; charging is
 * MonthlyShortfall's job, once a month, when the whole month can be seen.
 */
class TimeShortfall
{
    public const TIMEZONE = AttendanceRules::TIMEZONE;

    /** Which rule is in force: half days per offence, or time owed. */
    public const MODE = 'attendance_charge_mode';

    public const MODE_HALF_DAY = 'half_day';
    public const MODE_TIME     = 'time';

    /** Leaving less than this many minutes early is not counted at all. */
    public const EARLY_GRACE = 'attendance_early_grace_minutes';

    /** The first day time is counted. The rules never reach backwards. */
    public const RULES_FROM = 'attendance_time_rules_from';

    /** Why minutes went against a day. */
    public const LATE    = 'late';
    public const EARLY   = 'early';
    public const MISSING = 'missing';

    /*
    |--------------------------------------------------------------------------
    | The settings
    |--------------------------------------------------------------------------
    */

    public static function mode(): string
    {
        return AppSetting::get(self::MODE) === self::MODE_TIME
            ? self::MODE_TIME
            : self::MODE_HALF_DAY;
    }

    /** Is time being counted instead of half days charged? */
    public static function enabled(): bool
    {
        return self::mode() === self::MODE_TIME;
    }

    /**
     * How early somebody may leave before any of it is counted.
     *
     * The mirror of the shift's own grace at the other end of the day.
     */
    public static function earlyGraceMinutes(): int
    {
        return max(0, (int) AppSetting::get(self::EARLY_GRACE, 15));
    }

    /**
     * The same, for one employee.
     *
     * Anybody with a standing arrangement to leave earlier is held to their
     * own figure - the one already on their staff record - rather than to
     * the company's.
     */
    public static function earlyGraceFor(?User $user): int
    {
        $own = $user?->early_leave_allowance_minutes;

        return $own > 0 ? (int) $own : self::earlyGraceMinutes();
    }

    /** Setting: the steps, stored as "3.5:0.5,7:1,11:1.5,14:2". */
    public const TIERS = 'attendance_shortfall_tiers';

    /** Hours of time short => days charged, until Settings says otherwise. */
    public const DEFAULT_TIERS = [[3.5, 0.5], [7, 1], [11, 1.5], [14, 2]];

    /**
     * The steps a month's time short is turned into days by.
     *
     * Each step says "from this many hours short, this many days". Two hours
     * in a month is under the first step and costs nothing; three and a half
     * hours is half a day; seven is a day; and so on.
     *
     * @return array<int, array{0: float, 1: float}>  ascending by hours
     */
    public static function tiers(): array
    {
        $stored = AppSetting::get(self::TIERS);

        $tiers = [];

        foreach (array_filter(array_map('trim', explode(',', (string) $stored))) as $pair) {

            [$hours, $days] = array_pad(explode(':', $pair, 2), 2, null);

            if (is_numeric($hours) && is_numeric($days) && (float) $hours > 0 && (float) $days > 0) {
                $tiers[] = [(float) $hours, (float) $days];
            }
        }

        usort($tiers, fn ($a, $b) => $a[0] <=> $b[0]);

        return $tiers ?: self::DEFAULT_TIERS;
    }

    /** @param  array<int, array{0: float|string, 1: float|string}>  $tiers */
    public static function saveTiers(array $tiers): void
    {
        AppSetting::put(self::TIERS, collect($tiers)
            ->map(fn ($t) => (float) $t[0].':'.(float) $t[1])
            ->implode(','));
    }

    /** "3.5 hours = half a day, 7 hours = 1 day...", for the screens. */
    public static function tiersSentence(): string
    {
        return collect(self::tiers())->map(function ($t) {
            return LeaveEntitlement::days($t[0]).' hours = '.self::daysWords($t[1]);
        })->implode(', ');
    }

    /** "half a day", "1 day", "1.5 days". */
    public static function daysWords(float $days): string
    {
        if ($days == 0.5) {
            return 'half a day';
        }

        $text = LeaveEntitlement::days($days);

        return $text.($days == 1.0 ? ' day' : ' days');
    }

    /**
     * The first day time is counted.
     *
     * Defaults to today, like every other rule here, so switching it on never
     * reaches back and bills somebody for a month they were never told about.
     */
    public static function rulesFrom(): Carbon
    {
        $from = AppSetting::get(self::RULES_FROM);

        return $from
            ? Carbon::parse($from, self::TIMEZONE)->startOfDay()
            : Carbon::now(self::TIMEZONE)->startOfDay();
    }

    public static function appliesOn($date): bool
    {
        return Carbon::parse($date)->startOfDay()->gte(self::rulesFrom());
    }

    /*
    |--------------------------------------------------------------------------
    | What one day cost
    |--------------------------------------------------------------------------
    */

    /**
     * The minutes owed for a single day.
     *
     * Whether the day should be counted at all - rostered, not a holiday, not
     * on leave - is decided by the caller, which can see the whole month at
     * once. This answers only the arithmetic.
     *
     * @return array{
     *   late: int, early: int, missing: int, minutes: int,
     *   shift_minutes: int, reasons: array<int, string>,
     *   clock_in: ?Carbon, clock_out: ?Carbon,
     *   starts_at: ?Carbon, ends_at: ?Carbon
     * }
     */
    public static function forDay(
        User $user,
        Carbon $date,
        ?Attendance $attendance,
        ?Carbon $now = null
    ): array {

        $now  = $now ?? Carbon::now(self::TIMEZONE);
        $date = $date->copy()->startOfDay();

        $empty = [
            'late' => 0, 'early' => 0, 'missing' => 0, 'minutes' => 0,
            'shift_minutes' => 0, 'reasons' => [],
            'clock_in' => null, 'clock_out' => null,
            'starts_at' => null, 'ends_at' => null,
        ];

        $shift = DutyRoster::shiftFor($user, $date);

        // Not rostered, or a shift with no times on it: there is no figure to
        // be late against and nothing to measure.
        if (! $shift || ! $shift->start_time || ! $shift->end_time) {
            return $empty;
        }

        $startsAt = self::at($date, $shift->start_time);
        $endsAt   = DutyRoster::endsAt($user, $date);

        if (! $startsAt || ! $endsAt) {
            return $empty;
        }

        $shiftMinutes = max(0, (int) round($startsAt->diffInMinutes($endsAt)));

        $clockIn = $attendance?->clock_in
            ? Carbon::parse($attendance->clock_in, self::TIMEZONE)
            : null;

        $clockOut = $attendance?->clock_out
            ? Carbon::parse($attendance->clock_out, self::TIMEZONE)
            : null;

        // Nobody came in. That is an absence, and absences are a whole day
        // charged by their own rule - counting hours here as well would be
        // billing the same day twice.
        if (! $clockIn) {
            return array_merge($empty, [
                'shift_minutes' => $shiftMinutes,
                'starts_at'     => $startsAt,
                'ends_at'       => $endsAt,
            ]);
        }

        $reasons = [];

        /*
        | Late. The shift's own grace decides whether it counts at all; once
        | it does, the whole lateness counts, measured from the start of the
        | shift rather than from the end of the grace.
        */
        $late = 0;

        $lateAfter = DutyRoster::lateAfter($user, $date);

        if ($lateAfter && $clockIn->gt($lateAfter)) {
            $late = max(0, (int) round($startsAt->diffInMinutes($clockIn)));
            $reasons[] = self::LATE;
        }

        /*
        | Left early, or never marked a clock-out at all.
        */
        $early   = 0;
        $missing = 0;

        if ($clockOut) {

            if ($clockOut->lt($endsAt)) {

                $earlyBy = (int) round($clockOut->diffInMinutes($endsAt));

                if ($earlyBy > self::earlyGraceFor($user)) {
                    $early = $earlyBy;
                    $reasons[] = self::EARLY;
                }
            }

        } elseif ($now->gt($endsAt->copy()->addMinutes(AttendanceRules::missingMinutes()))) {

            // Nobody knows when they left, so half the shift is counted -
            // the same weight the old rule gave it, now in minutes so it
            // joins the month's total instead of costing half a day outright.
            $missing = (int) round($shiftMinutes / 2);
            $reasons[] = self::MISSING;
        }

        // However the day went wrong, it cannot cost more than the shift it
        // was: somebody three hours late who then left two hours early owes
        // the hours they were away, not more hours than the day held.
        $minutes = min($late + $early + $missing, $shiftMinutes);

        return [
            'late'          => $late,
            'early'         => $early,
            'missing'       => $missing,
            'minutes'       => $minutes,
            'shift_minutes' => $shiftMinutes,
            'reasons'       => $reasons,
            'clock_in'      => $clockIn,
            'clock_out'     => $clockOut,
            'starts_at'     => $startsAt,
            'ends_at'       => $endsAt,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Turning minutes into days, once a month
    |--------------------------------------------------------------------------
    */

    /**
     * The days a month's minutes come to, by the steps in Settings.
     *
     * With the default steps, under 3.5 hours is nothing, 3.5 hours is half a
     * day, 7 is a day, 11 a day and a half, 14 two days. Past the last step
     * the table starts again, so 17.5 hours is two and a half days and 28 is
     * four: each further stretch as long as the last step costs the same days.
     */
    public static function daysFor(int $minutes): float
    {
        if ($minutes <= 0) {
            return 0.0;
        }

        $tiers = self::tiers();
        $hours = $minutes / 60;

        [$cycleHours, $cycleDays] = end($tiers);

        // A hair of slack so exactly 3.5 hours counts as 3.5 hours.
        $cycles    = (int) floor($hours / $cycleHours + 1e-9);
        $remaining = $hours - $cycles * $cycleHours;

        $days = $cycles * $cycleDays;

        foreach ($tiers as [$from, $worth]) {
            if ($remaining + 1e-9 >= $from) {
                $step = $worth;
            }
        }

        return round($days + ($step ?? 0.0), 2);
    }

    /** "2 h 35 m", "45 m", "3 h". */
    public static function label(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0 m';
        }

        $hours = intdiv($minutes, 60);
        $rest  = $minutes % 60;

        if ($hours === 0) {
            return $rest.' m';
        }

        return $rest === 0 ? $hours.' h' : $hours.' h '.$rest.' m';
    }

    /** "Late", "Left early", "No clock-out marked". */
    public static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            self::LATE    => 'Came late',
            self::EARLY   => 'Left early',
            self::MISSING => 'No clock-out marked',
            default       => 'Time owed',
        };
    }

    /** A date and a shift time, as one moment. */
    protected static function at(Carbon $date, $time): ?Carbon
    {
        if (! $time) {
            return null;
        }

        $parsed = Carbon::parse($time, self::TIMEZONE);

        return $date->copy()->setTime(
            (int) $parsed->format('H'),
            (int) $parsed->format('i'),
            (int) $parsed->format('s')
        );
    }
}
