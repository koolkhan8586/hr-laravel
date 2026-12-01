<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Attendance;
use App\Models\Leave;
use App\Models\OfficeLocation;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\User;
use App\Models\WeeklySchedule;
use App\Support\AttendanceRules;
use App\Support\MonthlyAttendanceSheet;
use App\Support\TimeShortfall;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Clocking out is held to the same place as clocking in, and a shift nobody
 * clocked out of becomes a half day once the shift and the relaxation time
 * after it have passed.
 */
class ClockOutRulesTest extends TestCase
{
    use RefreshDatabase;

    private const CAMPUS = [31.5204, 74.3587];
    private const FAR    = [31.9000, 74.9000];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['mail.default' => 'array']);

        // Tuesday 24 November 2026, at five o'clock: the shift is just over.
        Carbon::setTestNow(Carbon::parse('2026-11-24 17:00:00', 'Asia/Karachi'));

        AppSetting::put(AttendanceRules::RULES_FROM, '2020-01-01');
        AppSetting::put(TimeShortfall::RULES_FROM, '2020-01-01');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $name = 'Employee'): User
    {
        $user = User::factory()->create([
            'name' => $name, 'role' => 'employee', 'tracks_attendance' => true, 'mobile' => '03001234567',
        ]);

        Staff::create([
            'user_id' => $user->id, 'employee_id' => 'E'.$user->id, 'department' => 'IT',
            'designation' => 'Officer', 'salary' => 60000, 'joining_date' => '2024-01-01', 'status' => 'active',
        ]);

        $shift = Shift::firstOrCreate(
            ['name' => '9 to 5'],
            ['start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 15]
        );

        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
            WeeklySchedule::setFor($user->id, $day, $shift->id);
        }

        foreach (['Saturday', 'Sunday'] as $day) {
            WeeklySchedule::setFor($user->id, $day, null);
        }

        return $user;
    }

    private function heldToCampus(User $user): User
    {
        $office = OfficeLocation::firstOrCreate(
            ['name' => 'Main Campus'],
            ['latitude' => self::CAMPUS[0], 'longitude' => self::CAMPUS[1], 'radius' => 100]
        );

        $user->officeLocations()->attach($office->id);

        return $user->fresh();
    }

    private function clockedIn(User $user, string $in = '09:00', string $status = 'present'): Attendance
    {
        return Attendance::create([
            'user_id' => $user->id, 'date' => '2026-11-24',
            'clock_in' => '2026-11-24 '.$in.':00', 'status' => $status,
        ]);
    }

    private function clockOut(User $user, array $at): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson(route('attendance.clockout'), [
            'latitude' => $at[0], 'longitude' => $at[1],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Clocking out is held to the place
    |--------------------------------------------------------------------------
    */

    public function test_somebody_held_to_the_campus_cannot_clock_out_from_elsewhere(): void
    {
        $user = $this->heldToCampus($this->employee());
        $mark = $this->clockedIn($user);

        $response = $this->clockOut($user, self::FAR)->assertStatus(403);

        $this->assertStringContainsString('Main Campus', $response->json('message'));

        // Refused means the day is still open.
        $this->assertNull($mark->fresh()->clock_out);
    }

    public function test_they_can_clock_out_on_the_campus(): void
    {
        $user = $this->heldToCampus($this->employee());
        $mark = $this->clockedIn($user);

        $this->clockOut($user, self::CAMPUS)->assertOk();

        $this->assertNotNull($mark->fresh()->clock_out);
    }

    public function test_somebody_with_no_office_is_unrestricted_as_before(): void
    {
        $user = $this->employee();
        $mark = $this->clockedIn($user);

        $this->clockOut($user, self::FAR)->assertOk();

        $this->assertNotNull($mark->fresh()->clock_out);
    }

    public function test_an_override_lets_them_clock_out_anywhere(): void
    {
        $user = $this->heldToCampus($this->employee());
        $user->forceFill(['allow_anywhere_attendance' => true])->save();

        $mark = $this->clockedIn($user);

        $this->clockOut($user->fresh(), self::FAR)->assertOk();

        $this->assertNotNull($mark->fresh()->clock_out);
    }

    public function test_no_position_is_still_refused(): void
    {
        $user = $this->heldToCampus($this->employee());
        $this->clockedIn($user);

        $this->actingAs($user)->postJson(route('attendance.clockout'), [])->assertStatus(400);
    }

    /*
    |--------------------------------------------------------------------------
    | No clock-out after the shift and the relaxation: a half day
    |--------------------------------------------------------------------------
    */

    private function timeRule(): void
    {
        AppSetting::put(TimeShortfall::MODE, TimeShortfall::MODE_TIME);
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-24 '.$time.':00', 'Asia/Karachi'));
    }

    public function test_after_the_shift_and_the_relaxation_the_day_is_a_half_day(): void
    {
        $this->timeRule();

        $user = $this->employee();
        $mark = $this->clockedIn($user);

        // Shift ends 17:00, relaxation is 30 minutes.
        $this->at('17:31');

        $this->artisan('attendance:charge-missing-clockout')
            ->expectsOutputToContain('1 day(s) marked as a half day')
            ->assertSuccessful();

        $this->assertSame('half_day', $mark->fresh()->status);

        // Marked, not charged: nothing came off anybody's leave.
        $this->assertSame(0, Leave::where('user_id', $user->id)->count());
    }

    public function test_inside_the_relaxation_it_is_not_marked(): void
    {
        $this->timeRule();

        $mark = $this->clockedIn($this->employee());

        $this->at('17:29');

        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();

        $this->assertSame('present', $mark->fresh()->status);
    }

    public function test_the_relaxation_is_the_setting(): void
    {
        $this->timeRule();
        AppSetting::put(AttendanceRules::MISSING_MINUTES, 60);

        $mark = $this->clockedIn($this->employee());

        $this->at('17:45');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();
        $this->assertSame('present', $mark->fresh()->status);

        $this->at('18:01');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();
        $this->assertSame('half_day', $mark->fresh()->status);
    }

    public function test_the_employee_is_told_once(): void
    {
        $this->timeRule();

        $this->clockedIn($this->employee('Ali Khawaja'));

        $this->at('17:31');

        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();

        $messages = collect(app('mailer')->getSymfonyTransport()->messages());

        $this->assertCount(1, $messages);

        $body = $messages->first()->getOriginalMessage()->getTextBody()
            ?: $messages->first()->getOriginalMessage()->getBody()->bodyToString();

        $this->assertStringContainsString('That day now counts as a half day', $body);
        $this->assertStringContainsString('mark your clock-out now', $body);
    }

    public function test_clocking_out_afterwards_puts_the_day_right(): void
    {
        $this->timeRule();

        $user = $this->employee();
        $mark = $this->clockedIn($user);

        $this->at('17:31');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();
        $this->assertSame('half_day', $mark->fresh()->status);

        $this->clockOut($user, self::CAMPUS)->assertOk();

        $this->assertSame('present', $mark->fresh()->status);
    }

    public function test_a_late_arrival_is_not_turned_into_a_present_one(): void
    {
        $this->timeRule();

        $user = $this->employee();
        $mark = $this->clockedIn($user, '09:40', 'late');

        $this->at('17:31');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();
        $this->assertSame('half_day', $mark->fresh()->status);

        $this->clockOut($user, self::CAMPUS)->assertOk();

        $this->assertSame('late', $mark->fresh()->status);
    }

    public function test_overtime_an_admin_allowed_moves_the_deadline(): void
    {
        $this->timeRule();

        $mark = $this->clockedIn($this->employee());
        $mark->forceFill(['overtime_allowed_until' => '2026-11-24 19:00:00'])->save();

        $this->at('17:31');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();

        $this->assertSame('present', $mark->fresh()->status);
    }

    public function test_a_day_covered_by_leave_is_not_marked(): void
    {
        $this->timeRule();

        $user = $this->employee();
        $mark = $this->clockedIn($user);

        Leave::create([
            'user_id' => $user->id, 'type' => 'annual',
            'start_date' => '2026-11-24', 'end_date' => '2026-11-24', 'duration_type' => 'half_day',
            'half_day_type' => 'afternoon', 'days' => 0.5, 'calculated_days' => 0.5,
            'status' => 'approved', 'reason' => 'x',
        ]);

        $this->at('17:31');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();

        $this->assertSame('present', $mark->fresh()->status);
    }

    public function test_days_before_the_time_rule_started_are_left_alone(): void
    {
        $this->timeRule();
        AppSetting::put(TimeShortfall::RULES_FROM, '2026-12-01');

        $mark = $this->clockedIn($this->employee());

        $this->at('17:31');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();

        $this->assertSame('present', $mark->fresh()->status);
    }

    public function test_the_half_day_shows_on_the_monthly_report(): void
    {
        $this->timeRule();

        $user = $this->employee();
        $this->clockedIn($user);

        $this->at('17:31');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();

        $sheet = MonthlyAttendanceSheet::build($user, Carbon::parse('2026-11-01'));

        $this->assertSame(1, $sheet['totals']['half_day'] ?? 0);
    }

    public function test_under_the_old_rule_it_still_charges_leave_as_before(): void
    {
        // Mode left on the old half-day rule.
        $user = $this->employee();
        \App\Models\LeaveBalance::create([
            'user_id' => $user->id, 'opening_balance' => 5, 'used_leaves' => 0, 'remaining_leaves' => 5,
        ]);

        $this->clockedIn($user);

        $this->at('17:31');
        $this->artisan('attendance:charge-missing-clockout')->assertSuccessful();

        $this->assertSame(1, Leave::where('user_id', $user->id)->whereNotNull('auto_reason')->count());
        $this->assertEquals(4.5, \App\Models\LeaveBalance::where('user_id', $user->id)->value('remaining_leaves'));
    }
}
