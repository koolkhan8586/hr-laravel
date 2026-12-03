<?php

namespace Tests\Feature;

use App\Models\Loan;
use App\Models\LoanLedger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A manual repayment on the loan ledger has to land on the loan record that
 * owes the money, whichever record the page was opened from.
 */
class LoanLedgerRepaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function employee(): User
    {
        return User::factory()->create(['role' => 'employee', 'name' => 'Khalid Aftab Bhutta']);
    }

    private function record(User $user, array $attrs = []): Loan
    {
        return Loan::create($attrs + [
            'user_id' => $user->id, 'amount' => 0, 'opening_balance' => 0,
            'remaining_balance' => 0, 'status' => 'approved',
        ]);
    }

    private function entry(Loan $loan, string $type, float $amount, string $date): void
    {
        $row = LoanLedger::create(['loan_id' => $loan->id, 'type' => $type, 'amount' => $amount, 'remarks' => 'x']);
        $row->timestamps = false;
        $row->created_at = $date.' 00:00:00';
        $row->save();
    }

    private function repay(Loan $openedFrom, string $type, float $amount): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin)->post(
            route('admin.loan.ledger-entry.store', $openedFrom->id),
            ['amount' => $amount, 'type' => $type, 'remarks' => 'against teacher payment', 'created_at' => '2026-12-03']
        );
    }

    /** Khalid: an empty closed record, and the real loan with 52,864 issued and 7,864 repaid. */
    private function khalid(): array
    {
        $user = $this->employee();

        $empty = $this->record($user, ['status' => 'closed', 'installments' => 5, 'monthly_deduction' => 5000]);

        $real = $this->record($user, ['loan_date' => '2026-07-26']);
        $this->entry($real, 'loan', 27864, '2026-07-26');
        $this->entry($real, 'loan', 25000, '2026-10-19');
        $this->entry($real, 'deduction', 7864, '2026-11-04');

        return [$user, $empty, $real];
    }

    public function test_a_repayment_made_from_an_empty_record_clears_the_real_loan(): void
    {
        [$user, $empty, $real] = $this->khalid();

        // The page was opened from the empty record, so that is where the
        // entry used to be saved - and thrown away against a balance of zero.
        $this->repay($empty, 'adjustment', 45000)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertEquals(0, $real->fresh()->remaining_balance);
        $this->assertSame('closed', $real->fresh()->status);

        // It landed on the loan that owes the money, not the empty one.
        $this->assertSame(0, LoanLedger::where('loan_id', $empty->id)->count());
        $this->assertSame(1, LoanLedger::where('loan_id', $real->id)->where('type', 'adjustment')->count());

        $this->assertEquals(0, Loan::where('user_id', $user->id)->sum('remaining_balance'));
    }

    public function test_the_ledger_page_then_reads_zero_remaining(): void
    {
        [$user, $empty, $real] = $this->khalid();

        $this->repay($empty, 'adjustment', 45000);

        $page = $this->actingAs($this->admin)
            ->get(route('admin.loan.ledger', $empty->id))
            ->assertOk();

        $this->assertEquals(0, $page->viewData('loan')->remaining_balance);
    }

    public function test_paying_more_than_is_owed_is_refused_not_lost(): void
    {
        [$user, $empty, $real] = $this->khalid();

        $this->repay($empty, 'adjustment', 46000)->assertSessionHasErrors('amount');

        $this->assertSame(0, LoanLedger::where('type', 'adjustment')->count());
        $this->assertEquals(45000, $real->fresh()->remaining_balance);
    }

    public function test_a_repayment_is_split_across_records_oldest_first(): void
    {
        $user = $this->employee();

        $first = $this->record($user, ['loan_date' => '2026-01-10']);
        $this->entry($first, 'loan', 10000, '2026-01-10');
        $this->entry($first, 'deduction', 7000, '2026-02-10');

        $second = $this->record($user, ['loan_date' => '2026-05-10']);
        $this->entry($second, 'loan', 5000, '2026-05-10');

        // 3,000 still owed on the first, 5,000 on the second.
        $this->repay($second, 'deduction', 4000)->assertSessionHas('success');

        $this->assertEquals(0, $first->fresh()->remaining_balance);
        $this->assertEquals(4000, $second->fresh()->remaining_balance);

        $this->assertSame(
            'Ledger entry added, split across 2 loan records.',
            session('success')
        );
    }

    public function test_new_money_still_goes_to_the_record_it_was_opened_from(): void
    {
        [$user, $empty, $real] = $this->khalid();

        $this->repay($real, 'loan', 10000)->assertSessionHasNoErrors();

        $this->assertEquals(55000, $real->fresh()->remaining_balance);
        $this->assertSame(0, LoanLedger::where('loan_id', $empty->id)->count());
    }

    public function test_with_nothing_owed_there_is_nothing_to_repay(): void
    {
        $user = $this->employee();
        $loan = $this->record($user, ['status' => 'closed']);

        $this->repay($loan, 'deduction', 500)->assertSessionHasErrors('amount');

        $this->assertSame(0, LoanLedger::count());
    }

    public function test_opening_a_ledger_leaves_a_pending_application_alone(): void
    {
        $user = $this->employee();

        $real = $this->record($user, ['loan_date' => '2026-07-26']);
        $this->entry($real, 'loan', 1000, '2026-07-26');

        // An application nobody has decided: no money issued, so no ledger.
        $pending = $this->record($user, [
            'status' => 'pending', 'requested_at' => now(), 'amount' => 25000,
        ]);

        $this->actingAs($this->admin)->get(route('admin.loan.ledger', $real->id))->assertOk();

        // It used to be closed here, and vanished from the pending list.
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertEquals(25000, $pending->fresh()->amount);
    }

    public function test_a_closed_record_is_not_labelled_pending(): void
    {
        [$user, $empty, $real] = $this->khalid();

        $html = $this->actingAs($this->admin)
            ->get(route('admin.loan.ledger', $real->id))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Closed', $html);
        $this->assertStringNotContainsString('bg-yellow-100 text-yellow-700', $html);
    }
}
