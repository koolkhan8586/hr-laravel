<?php

namespace Tests\Feature;

use App\Models\Salary;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "None" for an employee's salary sheet: somebody who has left, or is paid
 * some other way, and so is on no monthly sheet.
 */
class SalarySheetNoneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function employee(string $name, string $code, string $category = 'staff'): User
    {
        $user = User::factory()->create([
            'role' => 'employee', 'name' => $name, 'employee_code' => $code,
            'salary_category' => $category,
        ]);

        Staff::create([
            'user_id' => $user->id, 'employee_id' => $code, 'department' => 'Admin',
            'designation' => 'Officer', 'salary' => 50000, 'joining_date' => '2024-01-01', 'status' => 'active',
        ]);

        return $user;
    }

    private function row(User $user, int $month, string $status = 'draft'): Salary
    {
        return Salary::create([
            'user_id' => $user->id, 'month' => $month, 'year' => 2026,
            'basic_salary' => 50000, 'status' => $status,
        ]);
    }

    private function sheet(array $query = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.salary.sheet', $query + ['month' => 11, 'year' => 2026, 'category' => 'all']));
    }

    public function test_somebody_set_to_none_is_on_no_sheet(): void
    {
        $here  = $this->employee('Still Here', 'EMP001');
        $none  = $this->employee('Set To None', 'EMP002', 'none');
        $staff = $this->employee('A Teacher', 'EMP003', 'teacher');

        $response = $this->sheet()->assertOk();

        $shown = $response->viewData('users')->pluck('id');

        $this->assertTrue($shown->contains($here->id));
        $this->assertTrue($shown->contains($staff->id));
        $this->assertFalse($shown->contains($none->id), 'None should be on no sheet.');

        // And their absence is explained rather than silently done.
        $response->assertSee('Set To None');
        $response->assertSee('set to None - not on any sheet');
    }

    public function test_they_are_not_on_the_staff_or_teachers_sheet_either(): void
    {
        $none = $this->employee('Set To None', 'EMP002', 'none');

        foreach (['staff', 'teacher'] as $category) {
            $this->assertFalse(
                $this->sheet(['category' => $category])->viewData('users')->pluck('id')->contains($none->id)
            );
        }
    }

    public function test_a_row_already_entered_for_the_month_is_not_hidden(): void
    {
        // Their final salary is mid-entry.
        $none = $this->employee('Final Salary', 'EMP004', 'none');
        $this->row($none, 11);

        $this->assertTrue($this->sheet()->viewData('users')->pluck('id')->contains($none->id));
    }

    public function test_they_can_be_brought_back_on_purpose(): void
    {
        $none = $this->employee('Set To None', 'EMP005', 'none');

        $this->assertTrue(
            $this->sheet(['include_left' => 1])->viewData('users')->pluck('id')->contains($none->id)
        );
    }

    public function test_copying_last_months_sheet_leaves_them_out(): void
    {
        $staff = $this->employee('Still Here', 'EMP006');
        $none  = $this->employee('Set To None', 'EMP007', 'none');

        $this->row($staff, 10);
        $this->row($none, 10);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.salary.sheet.copy'), ['month' => 11, 'year' => 2026, 'category' => 'all'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Salary::where('user_id', $staff->id)->where('month', 11)->count());
        $this->assertSame(0, Salary::where('user_id', $none->id)->where('month', 11)->count());
    }

    public function test_the_staff_screen_offers_none_and_saves_it(): void
    {
        $user = $this->employee('Leaving Soon', 'EMP008');
        $staff = Staff::where('user_id', $user->id)->firstOrFail();

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->get(route('admin.staff.edit', $staff->id))
            ->assertOk()
            ->assertSee('None - not on any salary sheet');

        $fields = [
            'name' => $user->name, 'email' => $user->email, 'employee_code' => 'EMP008',
            'department' => 'Admin', 'designation' => 'Officer', 'salary' => 50000,
            'role' => 'employee', 'joining_date' => '2024-01-01',
        ];

        $this->actingAs($admin)
            ->put(route('admin.staff.update', $staff->id), $fields + ['salary_category' => 'none'])
            ->assertSessionHasNoErrors();

        $this->assertSame('none', $user->fresh()->salary_category);

        // Anything else is still refused.
        $this->actingAs($admin)
            ->put(route('admin.staff.update', $staff->id), $fields + ['salary_category' => 'bogus'])
            ->assertSessionHasErrors('salary_category');

        $this->assertSame('none', $user->fresh()->salary_category);
    }
}
