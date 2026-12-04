<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Attendance;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\User;
use App\Models\WeeklySchedule;
use App\Support\DutyRoster;
use App\Support\TimeShortfall;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * How late one employee may arrive before it counts, set by an admin on their
 * staff record. Blank is the grace on their shift; it replaces that grace.
 */
class LateArrivalAllowanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['mail.default' => 'array']);

        AppSetting::put(TimeShortfall::RULES_FROM, '2020-01-01');

        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00', 'Asia/Karachi')); // a Tuesday
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A 9-to-5 shift with 15 minutes' grace. */
    private function employee(?int $allowance = null): User
    {
        $user = User::factory()->create([
            'role' => 'employee', 'tracks_attendance' => true,
            'late_arrival_allowance_minutes' => $allowance,
        ]);

        $shift = Shift::firstOrCreate(
            ['name' => '9 to 5'],
            ['start_time' => '09:00:00', 'end_time' => '17:00:00', 'grace_minutes' => 15]
        );

        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $day) {
            WeeklySchedule::setFor($user->id, $day, $shift->id);
        }

        return $user;
    }

    private function arriveAt(User $user, string $time): Attendance
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 '.$time.':00', 'Asia/Karachi'));

        $this->actingAs($user)->postJson(route('attendance.clockin'), [
            'latitude' => 31.5, 'longitude' => 74.3,
        ])->assertOk();

        return Attendance::where('user_id', $user->id)->firstOrFail();
    }

    public function test_with_no_figure_the_shifts_own_grace_applies(): void
    {
        $this->assertSame('present', $this->arriveAt($this->employee(), '09:14')->status);
        $this->assertSame('late', $this->arriveAt($this->employee(), '09:16')->status);
    }

    public function test_an_allowance_lets_them_arrive_later_without_it_counting(): void
    {
        $user = $this->employee(45);

        // Thirty-five minutes after the start: late on the shift, fine for them.
        $mark = $this->arriveAt($user, '09:35');

        $this->assertSame('present', $mark->status);

        $this->assertSame(0, TimeShortfall::forDay($user, Carbon::parse('2026-12-01'), $mark)['late']);
    }

    public function test_past_the_allowance_the_whole_lateness_counts(): void
    {
        $user = $this->employee(45);

        $mark = $this->arriveAt($user, '09:50');

        $this->assertSame('late', $mark->status);

        // Measured from the start of the shift, not from the end of the allowance.
        $this->assertSame(50, TimeShortfall::forDay($user, Carbon::parse('2026-12-01'), $mark)['late']);
    }

    public function test_zero_means_no_grace_at_all_and_is_not_the_same_as_blank(): void
    {
        $strict = $this->employee(0);

        $this->assertSame('late', $this->arriveAt($strict, '09:01')->status);

        // Blank on the same shift still gets its 15 minutes.
        $this->assertSame('present', $this->arriveAt($this->employee(), '09:10')->status);
    }

    public function test_it_is_the_one_place_lateness_is_decided(): void
    {
        $user = $this->employee(30);

        $this->assertSame('09:30', DutyRoster::lateAfter($user, Carbon::parse('2026-12-01'))->format('H:i'));

        $this->assertSame('09:15', DutyRoster::lateAfter($this->employee(), Carbon::parse('2026-12-01'))->format('H:i'));
    }

    public function test_an_admin_editing_a_time_gets_the_same_answer(): void
    {
        $user = $this->employee(45);
        $this->arriveAt($user, '09:00');

        $mark = Attendance::where('user_id', $user->id)->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->put(route('admin.attendance.update', $mark->id), [
                'clock_in' => '2026-12-01 09:40:00', 'clock_out' => '2026-12-01 17:00:00', 'status' => 'auto',
            ])->assertSessionHasNoErrors();

        // 09:40 is late on the shift's grace and fine on theirs.
        $this->assertSame('present', $mark->fresh()->status);
    }

    public function test_an_admin_sets_and_clears_it_on_the_staff_record(): void
    {
        $user = $this->employee();

        $staff = Staff::create([
            'user_id' => $user->id, 'employee_id' => 'E'.$user->id, 'department' => 'IT',
            'designation' => 'Officer', 'salary' => 60000, 'joining_date' => '2024-01-01', 'status' => 'active',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('admin.staff.edit', $staff->id))
            ->assertOk()
            ->assertSee('Late Arrival Is Ignored Up To');

        $fields = [
            'name' => $user->name, 'email' => $user->email, 'employee_code' => 'E'.$user->id,
            'department' => 'IT', 'designation' => 'Officer', 'salary' => 60000,
            'role' => 'employee', 'joining_date' => '2024-01-01',
        ];

        $this->actingAs($admin)
            ->put(route('admin.staff.update', $staff->id), $fields + ['late_arrival_allowance_minutes' => 40])
            ->assertSessionHasNoErrors();

        $this->assertSame(40, (int) $user->fresh()->late_arrival_allowance_minutes);

        // Zero is kept as zero.
        $this->actingAs($admin)
            ->put(route('admin.staff.update', $staff->id), $fields + ['late_arrival_allowance_minutes' => 0]);

        $this->assertSame(0, $user->fresh()->late_arrival_allowance_minutes);

        // Blank puts them back on their shift's grace.
        $this->actingAs($admin)->put(route('admin.staff.update', $staff->id), $fields);

        $this->assertNull($user->fresh()->late_arrival_allowance_minutes);

        // Nonsense is refused.
        foreach ([-5, 999, 'abc'] as $bad) {
            $this->actingAs($admin)
                ->put(route('admin.staff.update', $staff->id), $fields + ['late_arrival_allowance_minutes' => $bad])
                ->assertSessionHasErrors('late_arrival_allowance_minutes');
        }
    }

    public function test_only_an_admin_can_set_it(): void
    {
        $user = $this->employee();
        $staff = Staff::create([
            'user_id' => $user->id, 'employee_id' => 'E'.$user->id, 'department' => 'IT',
            'designation' => 'Officer', 'salary' => 60000, 'joining_date' => '2024-01-01', 'status' => 'active',
        ]);

        // An employee cannot give themselves one, by the staff screen or by profile.
        $this->actingAs($user)
            ->put(route('admin.staff.update', $staff->id), ['late_arrival_allowance_minutes' => 480])
            ->assertForbidden();

        $this->actingAs($user)
            ->patch('/profile', [
                'name' => $user->name, 'email' => $user->email, 'late_arrival_allowance_minutes' => 480,
            ]);

        $this->assertNull($user->fresh()->late_arrival_allowance_minutes);
    }
}
