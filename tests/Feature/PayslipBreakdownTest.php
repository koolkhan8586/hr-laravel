<?php

namespace Tests\Feature;

use App\Models\Salary;
use App\Models\SalaryColumn;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The slip lists every figure that is inside the gross and the deductions, so
 * what is printed adds up to the totals printed under it.
 */
class PayslipBreakdownTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function salary(array $extra = []): Salary
    {
        $user = User::factory()->create(['role' => 'employee', 'name' => 'Muhammad Farooq']);

        Staff::create([
            'user_id' => $user->id, 'employee_id' => 'E'.$user->id, 'department' => 'Faculty',
            'designation' => 'Lecturer', 'salary' => 1, 'joining_date' => '2020-01-20', 'status' => 'active',
        ]);

        return Salary::create($extra + [
            'user_id' => $user->id, 'month' => 11, 'year' => 2026, 'status' => 'posted',
            'basic_salary' => 162000, 'extra_load' => 20000, 'invigilation' => 6000,
            'other_earnings' => 500,
            'income_tax' => 4000, 'extra_leaves' => 1000,
        ]);
    }

    /** The amounts printed in one half of the slip. */
    private function amounts(string $html, string $heading, ?string $until): float
    {
        $from = strpos($html, $heading);
        $to   = $until ? strpos($html, $until) : strlen($html);

        $block = substr($html, $from, $to - $from);

        preg_match_all('/class="amount">([\d,]+\.\d{2})</', $block, $m);

        return array_sum(array_map(fn ($v) => (float) str_replace(',', '', $v), $m[1]));
    }

    private function slip(Salary $salary): string
    {
        return view('salary.payslip-pdf', ['salary' => $salary->fresh()->load('user.staff')])->render();
    }

    public function test_extra_load_is_printed_with_its_own_figure(): void
    {
        $html = $this->slip($this->salary());

        $this->assertMatchesRegularExpression('#Extra Load</td><td class="amount">20,000\.00<#', $html);
    }

    public function test_other_earnings_is_printed_under_its_own_name(): void
    {
        $html = $this->slip($this->salary());

        // It used to be printed as "Extra Load", and Extra Load itself never was.
        $this->assertMatchesRegularExpression('#Other Earnings</td><td class="amount">500\.00<#', $html);
    }

    public function test_what_is_printed_adds_up_to_the_gross_and_the_deductions(): void
    {
        $salary = $this->salary();
        $html   = $this->slip($salary);

        $this->assertEquals(
            $salary->fresh()->gross_total,
            $this->amounts($html, 'EARNINGS DETAIL', 'DEDUCTIONS DETAIL')
        );

        $this->assertEquals(
            $salary->fresh()->total_deductions,
            $this->amounts($html, 'DEDUCTIONS DETAIL', 'Gross Total')
        );
    }

    public function test_columns_added_under_salary_columns_are_listed_and_counted(): void
    {
        $allowance = SalaryColumn::create(['name' => 'Medical Allowance', 'type' => 'earning', 'applies_to' => 'both', 'sort_order' => 1, 'is_active' => true]);
        $fine      = SalaryColumn::create(['name' => 'Library Fine', 'type' => 'deduction', 'applies_to' => 'both', 'sort_order' => 2, 'is_active' => true]);

        $salary = $this->salary(['custom_values' => [$allowance->id => 1500, $fine->id => 300]]);

        $html = $this->slip($salary);

        $this->assertStringContainsString('Medical Allowance', $html);
        $this->assertStringContainsString('Library Fine', $html);

        $this->assertEquals($salary->fresh()->gross_total, $this->amounts($html, 'EARNINGS DETAIL', 'DEDUCTIONS DETAIL'));
        $this->assertEquals($salary->fresh()->total_deductions, $this->amounts($html, 'DEDUCTIONS DETAIL', 'Gross Total'));

    }

    public function test_a_column_with_nothing_in_it_is_not_listed(): void
    {
        $unused = SalaryColumn::create(['name' => 'Never Used', 'type' => 'earning', 'applies_to' => 'both', 'sort_order' => 1, 'is_active' => true]);

        $html = $this->slip($this->salary(['custom_values' => [$unused->id => 0]]));

        $this->assertStringNotContainsString('Never Used', $html);
    }

    public function test_a_column_switched_off_since_still_prints_because_it_is_still_in_the_total(): void
    {
        $old = SalaryColumn::create(['name' => 'Old Allowance', 'type' => 'earning', 'applies_to' => 'both', 'sort_order' => 1, 'is_active' => false]);

        $salary = $this->salary(['custom_values' => [$old->id => 800]]);

        $html = $this->slip($salary);

        $this->assertStringContainsString('Old Allowance', $html);
        $this->assertEquals($salary->fresh()->gross_total, $this->amounts($html, 'EARNINGS DETAIL', 'DEDUCTIONS DETAIL'));
    }

    public function test_the_admin_salary_page_lists_them_too(): void
    {
        $allowance = SalaryColumn::create(['name' => 'Medical Allowance', 'type' => 'earning', 'applies_to' => 'both', 'sort_order' => 1, 'is_active' => true]);

        $salary = $this->salary(['custom_values' => [$allowance->id => 1500]]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('admin.salary.show', $salary->id))
            ->assertOk()
            ->assertSee('Extra Load: Rs 20,000.00', false)
            ->assertSee('Medical Allowance: Rs 1,500.00', false);
    }

    public function test_the_real_download_still_works(): void
    {
        $salary = $this->salary();

        $this->actingAs($salary->user)
            ->get(route('salary.download', $salary->id))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }
}
