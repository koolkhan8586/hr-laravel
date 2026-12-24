<?php

namespace Tests\Feature;

use App\Models\LeaveTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveTransactionFilterTest extends TestCase
{
    use RefreshDatabase;

    private function tx(User $u, string $when, float $days = 1): LeaveTransaction
    {
        $t = LeaveTransaction::create([
            'user_id' => $u->id, 'days' => $days,
            'balance_before' => 5, 'balance_after' => 4, 'action' => 'approved',
        ]);
        $t->forceFill(['created_at' => $when])->save();

        return $t;
    }

    public function test_the_report_can_be_filtered_by_employee_month_and_year(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'admin']);
        $a = User::factory()->create(['name' => 'Alpha Person']);
        $b = User::factory()->create(['name' => 'Bravo Person']);

        $this->tx($a, '2026-12-10');
        $this->tx($a, '2026-11-10');
        $this->tx($b, '2026-12-11');

        $url = route('admin.leave.transactions');

        $all = $this->actingAs($admin)->get($url)->assertOk();
        $this->assertCount(3, $all->viewData('transactions'));
        $all->assertSee('All employees');

        $one = $this->actingAs($admin)->get($url.'?user_id='.$a->id)->assertOk();
        $this->assertCount(2, $one->viewData('transactions'));
        $this->assertTrue($one->viewData('transactions')->every(fn ($t) => $t->user_id === $a->id));

        $narrow = $this->actingAs($admin)->get($url.'?user_id='.$a->id.'&month=12&year=2026')->assertOk();
        $this->assertCount(1, $narrow->viewData('transactions'));
    }

    public function test_the_export_uses_the_same_filter(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->tx($a, '2026-12-10');
        $this->tx($b, '2026-12-11');

        $rows = (new \App\Exports\LeaveTransactionsExport(['user_id' => $b->id]))->collection();

        $this->assertCount(1, $rows);
        $this->assertSame($b->id, $rows->first()->user_id);
    }

    public function test_the_print_page_shows_only_the_filtered_employee(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $a = User::factory()->create(['name' => 'Alpha Person']);
        $b = User::factory()->create(['name' => 'Bravo Person']);
        $this->tx($a, '2026-12-10');
        $this->tx($b, '2026-12-11');

        $this->actingAs($admin)->get(route('admin.leave.transactions.print', ['user_id' => $a->id]))
            ->assertOk()
            ->assertSee('Employee: Alpha Person')
            ->assertSee('Alpha Person')
            ->assertDontSee('Bravo Person');
    }

    public function test_choosing_an_employee_shows_opening_availed_and_remaining(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'admin']);
        $a = User::factory()->create();

        LeaveTransaction::create(['user_id' => $a->id, 'days' => 1, 'balance_before' => 10, 'balance_after' => 9, 'action' => 'approved'])
            ->forceFill(['created_at' => '2026-10-01'])->save();
        LeaveTransaction::create(['user_id' => $a->id, 'days' => 2, 'balance_before' => 9, 'balance_after' => 7, 'action' => 'approved'])
            ->forceFill(['created_at' => '2026-11-01'])->save();

        $r = $this->actingAs($admin)->get(route('admin.leave.transactions', ['user_id' => $a->id]))->assertOk();

        $this->assertSame(['opening' => 10.0, 'availed' => 3.0, 'remaining' => 7.0], $r->viewData('summary'));
        $r->assertSee('Opening Balance')->assertSee('Remaining Balance');

        $this->assertNull($this->actingAs($admin)->get(route('admin.leave.transactions'))->viewData('summary'));
    }

    public function test_an_employee_sees_only_their_own_transactions(): void
    {
        $this->withoutVite();
        $me = User::factory()->create(['role' => 'employee', 'name' => 'Mine Person']);
        $other = User::factory()->create(['role' => 'employee', 'name' => 'Other Person']);
        $this->tx($me, '2026-12-10');
        $this->tx($other, '2026-12-11', 3);

        // Asking for somebody else's id changes nothing.
        $r = $this->actingAs($me)->get(route('leave.my.transactions', ['user_id' => $other->id]))->assertOk();
        $this->assertCount(1, $r->viewData('transactions'));
        $this->assertSame($me->id, $r->viewData('transactions')->first()->user_id);

        $this->actingAs($me)->get(route('leave.my.transactions.print', ['user_id' => $other->id]))
            ->assertOk()->assertSee('Mine Person')->assertDontSee('Other Person');
    }
}
