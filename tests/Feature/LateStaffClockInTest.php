<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Shift;
use App\Models\Staff;
use App\Models\User;
use App\Models\WeeklySchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Staff who arrive after the 11:45 job has marked them absent must still be
 * able to clock in. The dashboard used to show them a Clock Out button.
 */
class LateStaffClockInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['mail.default' => 'array']);

        // Tuesday 1 December 2026, 12:30: the 11:45 job has run.
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:30:00', 'Asia/Karachi'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(): User
    {
        $user = User::factory()->create(['role' => 'employee', 'tracks_attendance' => true]);

        Staff::create([
            'user_id' => $user->id, 'employee_id' => 'E'.$user->id, 'department' => 'IT',
            'designation' => 'Officer', 'salary' => 1, 'joining_date' => '2024-01-01', 'status' => 'active',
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

    /** The state a late employee finds: the nightly job has written its placeholder. */
    private function markedAbsent(User $user): Attendance
    {
        $this->artisan('attendance:mark-absent')->assertSuccessful();

        return Attendance::where('user_id', $user->id)->firstOrFail();
    }

    private function clockIn(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson(route('attendance.clockin'), [
            'latitude' => 31.5, 'longitude' => 74.3,
        ]);
    }

    public function test_the_job_leaves_a_placeholder_with_no_clock_in(): void
    {
        $user = $this->employee();

        $row = $this->markedAbsent($user);

        $this->assertSame('absent', $row->status);
        $this->assertNull($row->clock_in);
    }

    public function test_the_dashboard_offers_clock_in_not_clock_out(): void
    {
        $user = $this->employee();
        $this->markedAbsent($user);

        $page = $this->actingAs($user)->get('/dashboard')->assertOk();

        // The Clock Out button is what late staff were shown, and it said
        // they had never clocked in.
        $page->assertSee(route('attendance.clockin'), false);
        $page->assertDontSee("attendanceAction('".route('attendance.clockout')."'", false);
        $page->assertSee('Status: Not Clocked In');
    }

    public function test_the_attendance_page_offers_clock_in_too(): void
    {
        $user = $this->employee();
        $this->markedAbsent($user);

        $page = $this->actingAs($user)->get(route('attendance.index'))->assertOk();

        $page->assertSee("attendanceAction('".route('attendance.clockin')."'", false);
        $this->assertNull($page->viewData('active'));
    }

    public function test_they_can_clock_in_and_the_day_becomes_late(): void
    {
        $user = $this->employee();
        $row  = $this->markedAbsent($user);

        $this->clockIn($user)->assertOk()->assertJson(['success' => true]);

        $row->refresh();

        // The same row is converted, not a second one written.
        $this->assertSame(1, Attendance::where('user_id', $user->id)->count());
        $this->assertSame('late', $row->status);
        $this->assertNotNull($row->clock_in);
    }

    public function test_after_clocking_in_the_dashboard_offers_clock_out(): void
    {
        $user = $this->employee();
        $this->markedAbsent($user);
        $this->clockIn($user)->assertOk();

        $page = $this->actingAs($user)->get('/dashboard')->assertOk();

        $page->assertSee("attendanceAction('".route('attendance.clockout')."'", false);
        $page->assertSee('Status: Present');
    }

    public function test_and_they_can_then_clock_out(): void
    {
        $user = $this->employee();
        $this->markedAbsent($user);
        $this->clockIn($user)->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-12-01 17:05:00', 'Asia/Karachi'));

        $this->actingAs($user)->postJson(route('attendance.clockout'), [
            'latitude' => 31.5, 'longitude' => 74.3,
        ])->assertOk();

        $this->actingAs($user)->get('/dashboard')->assertSee('Status: Completed');
    }

    public function test_a_clock_out_with_no_clock_in_says_what_to_do_instead(): void
    {
        $user = $this->employee();
        $this->markedAbsent($user);

        $response = $this->actingAs($user)->postJson(route('attendance.clockout'), [
            'latitude' => 31.5, 'longitude' => 74.3,
        ])->assertStatus(400);

        $this->assertStringContainsString('please clock in first', strtolower($response->json('message')));
    }

    public function test_somebody_who_came_in_on_time_is_unaffected(): void
    {
        $user = $this->employee();

        Attendance::create([
            'user_id' => $user->id, 'date' => '2026-12-01',
            'clock_in' => '2026-12-01 09:00:00', 'status' => 'present',
        ]);

        $page = $this->actingAs($user)->get('/dashboard')->assertOk();

        $page->assertSee("attendanceAction('".route('attendance.clockout')."'", false);
    }

    public function test_nothing_at_all_still_offers_clock_in(): void
    {
        $user = $this->employee();

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertSee("attendanceAction('".route('attendance.clockin')."'", false);
    }

    public function test_an_old_day_left_open_does_not_show_as_todays_clock_in(): void
    {
        $user = $this->employee();

        // Yesterday: clocked in, never clocked out.
        Attendance::create([
            'user_id' => $user->id, 'date' => '2026-11-30',
            'clock_in' => '2026-11-30 09:00:00', 'status' => 'present',
        ]);

        $page = $this->actingAs($user)->get(route('attendance.index'))->assertOk();

        $this->assertNull($page->viewData('active'));
        $page->assertSee("attendanceAction('".route('attendance.clockin')."'", false);
    }

    public function test_a_row_with_another_status_and_no_clock_in_is_filled_not_duplicated(): void
    {
        $user = $this->employee();

        Attendance::create(['user_id' => $user->id, 'date' => '2026-12-01', 'status' => 'half_day']);

        $this->clockIn($user)->assertOk()->assertJson(['success' => true]);

        $this->assertSame(1, Attendance::where('user_id', $user->id)->count());
        $this->assertNotNull(Attendance::where('user_id', $user->id)->first()->clock_in);
    }
}
