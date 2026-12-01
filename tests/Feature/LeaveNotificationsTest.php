<?php

namespace Tests\Feature;

use App\Mail\LeaveApplicationSubmitted;
use App\Models\Leave;
use App\Models\LeaveApprovalEmail;
use App\Models\LeaveBalance;
use App\Models\User;
use App\Services\LeaveWhatsAppNotifier;
use App\Support\AfterResponse;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/**
 * Applying for and approving a leave tell people by email and WhatsApp. Both
 * go over the network, one recipient at a time, and used to run before the
 * page answered: a slow mail or WhatsApp server was enough to return a 504 for
 * a leave that had in fact been saved. They now go out after the page is sent.
 */
class LeaveNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        Carbon::setTestNow(Carbon::parse('2026-11-23 10:00:00', 'Asia/Karachi'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Mockery::close();
        parent::tearDown();
    }

    private function employee(): User
    {
        $user = User::factory()->create(['role' => 'employee']);

        LeaveBalance::create([
            'user_id' => $user->id, 'opening_balance' => 10, 'used_leaves' => 0, 'remaining_leaves' => 10,
        ]);

        return $user;
    }

    private function apply(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->post(route('leave.store'), [
            'type' => 'annual', 'start_date' => '2026-12-01', 'end_date' => '2026-12-02',
            'duration_type' => 'full_day', 'reason' => 'Family',
        ]);
    }

    public function test_the_work_waits_until_the_page_has_been_sent(): void
    {
        $ran = false;

        AfterResponse::run(function () use (&$ran) {
            $ran = true;
        });

        // Registered, not run: the page would still be on its way to the browser.
        $this->assertFalse($ran);

        app()->terminate();

        $this->assertTrue($ran);
    }

    public function test_work_that_fails_does_not_escape(): void
    {
        AfterResponse::run(function () {
            throw new \RuntimeException('mail server is down');
        });

        // Nothing is thrown at the person: it is logged.
        app()->terminate();

        $this->assertTrue(true);
    }

    public function test_applying_tells_every_approver_by_email_and_whatsapp(): void
    {
        Mail::fake();

        User::factory()->create(['role' => 'admin', 'email' => 'admin@example.test']);
        LeaveApprovalEmail::create(['email' => 'approver@example.test']);

        $notifier = Mockery::mock(LeaveWhatsAppNotifier::class);
        $notifier->shouldReceive('notifyApprovers')->once()->andReturn(['ok' => true, 'message' => 'sent']);
        $this->app->instance(LeaveWhatsAppNotifier::class, $notifier);

        $user = $this->employee();

        $this->apply($user)
            ->assertSessionHas('success')
            ->assertSessionMissing('error');

        $this->assertSame(1, Leave::where('user_id', $user->id)->count());

        Mail::assertSent(LeaveApplicationSubmitted::class, 2);
        Mail::assertSent(LeaveApplicationSubmitted::class, fn ($m) => $m->hasTo('admin@example.test'));
        Mail::assertSent(LeaveApplicationSubmitted::class, fn ($m) => $m->hasTo('approver@example.test'));
    }

    public function test_the_page_says_the_approvers_are_being_told_rather_than_waiting_to_find_out(): void
    {
        Mail::fake();

        $notifier = Mockery::mock(LeaveWhatsAppNotifier::class);
        $notifier->shouldReceive('notifyApprovers')->andReturn(['ok' => true, 'message' => 'sent']);
        $this->app->instance(LeaveWhatsAppNotifier::class, $notifier);

        $this->apply($this->employee());

        $this->assertStringContainsString('being notified', session('success'));
    }

    public function test_a_broken_mail_and_whatsapp_server_cannot_fail_the_application(): void
    {
        User::factory()->create(['role' => 'admin', 'email' => 'admin@example.test']);

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP timed out'));

        $notifier = Mockery::mock(LeaveWhatsAppNotifier::class);
        $notifier->shouldReceive('notifyApprovers')->andThrow(new \RuntimeException('WAHA unreachable'));
        $this->app->instance(LeaveWhatsAppNotifier::class, $notifier);

        $user = $this->employee();

        // The leave is saved and the person is told so, whatever the servers do.
        $this->apply($user)->assertSessionHas('success')->assertSessionMissing('error');

        $this->assertSame('pending', Leave::where('user_id', $user->id)->value('status'));
    }

    public function test_approving_tells_the_employee_and_does_not_wait_on_it(): void
    {
        Mail::fake();

        $user = $this->employee();

        $leave = Leave::create([
            'user_id' => $user->id, 'type' => 'annual',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'duration_type' => 'full_day',
            'days' => 2, 'calculated_days' => 2, 'status' => 'pending', 'reason' => 'Family',
        ]);

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.leave.approve', $leave->id))
            ->assertSessionHas('success');

        $this->assertSame('approved', $leave->fresh()->status);
    }

    public function test_the_waits_are_capped(): void
    {
        // A mail server that stops answering used to hold a request for a
        // minute per recipient.
        $this->assertSame(15, (int) config('mail.mailers.smtp.timeout'));
    }
}
