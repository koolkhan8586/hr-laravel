<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class Attendance extends Model
{

    protected $fillable = [
        'user_id',
        'date',
        'clock_in',
        'clock_out',
        'clock_in_latitude',
        'clock_in_longitude',
        'clock_out_latitude',
        'clock_out_longitude',
        // inside | override | anywhere: why the location check let this mark
        // through. It was never listed here, so create() quietly threw it
        // away and every first clock-in was saved without it.
        'location_status',
        'status',
        'total_hours',
        // Set by Allow Overtime: the day ends later than the shift says, so
        // nothing is late or missing until this has passed.
        'overtime_allowed_until',

        // What marked it. Location alone cannot catch somebody who connects
        // to an office computer from home: the machine is in the office, so
        // its position and its address are both right. The machine is what
        // gives it away.
        'device_id',
        'device_kind',
        'device_ip',
        'device_agent',

        // Who put it on the day: the employee themselves, or an admin by hand.
        'marked_via',
        'marked_by',
        'edited_by',
        'edited_at',

        // A photo taken at clock-in, where the employee is required to give one.
        'selfie_path',
        'selfie_deleted_at',
    ];

    /**
     * The row that says where this employee stands today.
     *
     * One definition, used by every screen that decides between Clock In and
     * Clock Out. There can be two kinds of row for a day: a real one, with a
     * clock-in on it, and the placeholder the 11:45 job writes for somebody who
     * has not come in yet - status "absent", no clock-in, no clock-out. A
     * screen that treated any row as "clocked in" showed a late employee a
     * Clock Out button, and tapping it told them they had never clocked in.
     * A real row always wins over a placeholder.
     */
    public static function todayFor(int $userId): ?self
    {
        $today = Carbon::now('Asia/Karachi')->toDateString();

        return static::where('user_id', $userId)
            ->where(function ($q) use ($today) {
                $q->whereDate('date', $today)
                  // Rows written before the date column was filled in.
                  ->orWhere(fn ($q) => $q->whereNull('date')->whereDate('created_at', $today));
            })
            ->orderByRaw('clock_in IS NULL')
            ->orderByDesc('id')
            ->first();
    }

    /** Has this employee actually clocked in? A placeholder row does not count. */
    public function hasClockedIn(): bool
    {
        return filled($this->clock_in);
    }

    protected function casts(): array
    {
        return [
            // Read as dates, so the screens can format them.
            'edited_at'         => 'datetime',
            'selfie_deleted_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | User Relationship
    |--------------------------------------------------------------------------
    */

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Boot Method (PROTECTED + TRACKING)
    |--------------------------------------------------------------------------
    */

    protected static function boot()
    {
        parent::boot();

        /*
        |--------------------------------------------------------------------------
        | On CREATE
        |--------------------------------------------------------------------------
        */

        static::creating(function ($attendance) {

            if (!$attendance->date && $attendance->clock_in) {
                $attendance->date = Carbon::parse($attendance->clock_in)->toDateString();
            }

        });

        /*
        |--------------------------------------------------------------------------
        | On UPDATE (CRITICAL FIX)
        |--------------------------------------------------------------------------
        */

        static::updating(function ($attendance) {

            // 🔍 LOG WHO IS UPDATING (DEBUG)
            Log::info('ATTENDANCE UPDATE DETECTED', [
                'user_id' => $attendance->user_id,
                'old_clock_in' => $attendance->getOriginal('clock_in'),
                'new_clock_in' => $attendance->clock_in,
                'old_clock_out' => $attendance->getOriginal('clock_out'),
                'new_clock_out' => $attendance->clock_out,
                'updated_at' => now(),
                'trigger' => app()->runningInConsole() ? 'CLI / Scheduler' : request()->fullUrl(),
            ]);

            // 🔒 PREVENT clock_in CHANGE AFTER FIRST SAVE (unless updated by admin or console/seeder)
            // Filling in a clock-in that was empty is not a change: the 11:45
            // job leaves an absent placeholder with none, and a late employee
            // clocking in has to be able to set it. Reverting that quietly
            // saved "late" with no clock-in, so the app said it had worked
            // and then offered Clock In again.
            if ($attendance->isDirty('clock_in') && filled($attendance->getOriginal('clock_in'))) {
                $isConsole = app()->runningInConsole();
                $isAdmin = auth()->check() && auth()->user()->isAdmin();
                if (!$isConsole && !$isAdmin) {
                    // restore original value
                    $attendance->clock_in = $attendance->getOriginal('clock_in');
                }
            }

        });
    }

}
