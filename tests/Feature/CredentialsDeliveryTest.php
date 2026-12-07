<?php

namespace Tests\Feature;

use App\Models\Staff;
use App\Models\User;
use App\Services\WahaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Resetting an employee's password sends it by WhatsApp. When WhatsApp refuses,
 * the admin is told why, and the new password still reaches the person.
 */
class CredentialsDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['mail.default' => 'array']);

        config([
            'services.waha.enabled' => true,
            'services.waha.base_url' => 'http://waha.test',
            'services.waha.session' => 'default',
        ]);
    }

    private function staff(?string $mobile = '03004244115'): array
    {
        $user = User::factory()->create([
            'role' => 'employee', 'mobile' => $mobile, 'email' => 'ali@example.test',
            'employee_code' => 'EMP053', 'password' => Hash::make('Old-Password-1'),
        ]);

        $staff = Staff::create([
            'user_id' => $user->id, 'employee_id' => 'E'.$user->id, 'department' => 'IT',
            'designation' => 'Officer', 'salary' => 1, 'joining_date' => '2024-01-01', 'status' => 'active',
        ]);

        return [$user, $staff];
    }

    private function reset(Staff $staff): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->post(route('admin.staff.reset.password', $staff->id));
    }

    private function mails(): array
    {
        return collect(app('mailer')->getSymfonyTransport()->messages())
            ->map(fn ($m) => ['to' => collect($m->getOriginalMessage()->getTo() ?? [])->map(fn ($a) => $a->getAddress())->values()->all(),
                'body' => $m->getOriginalMessage()->getTextBody() ?: $m->getOriginalMessage()->getBody()->bodyToString()])
            ->all();
    }

    public function test_whatsapp_refusing_the_number_says_so_not_that_the_session_is_fine(): void
    {
        Http::fake([
            '*/api/sendText' => Http::response(['statusCode' => 422, 'message' => 'The number is not registered on WhatsApp'], 422),
            '*/api/sessions/*' => Http::response(['status' => 'WORKING', 'me' => ['id' => '92300@c.us']], 200),
        ]);

        [$user, $staff] = $this->staff();

        $this->reset($staff);

        $message = session('warning').session('error');

        $this->assertStringContainsString('WhatsApp refused the message (HTTP 422', $message);
        $this->assertStringContainsString('not registered on WhatsApp', $message);
        $this->assertStringContainsString('not on WhatsApp or is not written correctly', $message);

        // And not the unhelpful line that hid all of that.
        $this->assertStringNotContainsString('Session is working', $message);
    }

    public function test_the_new_password_is_emailed_when_whatsapp_fails(): void
    {
        Http::fake(['*/api/sendText' => Http::response(['message' => 'nope'], 422)]);

        [$user, $staff] = $this->staff();

        $this->reset($staff)->assertSessionHas('warning');

        $this->assertStringContainsString('emailed to ali@example.test', session('warning'));

        $mails = $this->mails();

        $this->assertCount(1, $mails);
        $this->assertSame(['ali@example.test'], $mails[0]['to']);

        // The password in the email is the one that now works.
        preg_match('/Password: (\S+)/', $mails[0]['body'], $m);

        $this->assertTrue(Hash::check($m[1], $user->fresh()->password));
        $this->assertFalse(Hash::check('Old-Password-1', $user->fresh()->password));
        $this->assertTrue($user->fresh()->force_password_change);
    }

    public function test_if_email_fails_too_the_admin_is_shown_the_password_once(): void
    {
        Http::fake(['*/api/sendText' => Http::response(['message' => 'nope'], 422)]);

        Mail::shouldReceive('raw')->andThrow(new \RuntimeException('SMTP down'));

        [$user, $staff] = $this->staff();

        $this->reset($staff)->assertSessionHas('error');

        preg_match('/not shown again: (\S+)/', session('error'), $m);

        $this->assertNotEmpty($m[1] ?? null);
        $this->assertTrue(Hash::check($m[1], $user->fresh()->password));
    }

    public function test_when_whatsapp_works_nothing_else_is_sent(): void
    {
        Http::fake(['*/api/sendText' => Http::response(['id' => 'x'], 201)]);

        [$user, $staff] = $this->staff();

        $this->reset($staff)->assertSessionHas('success');

        $this->assertSame([], $this->mails());
    }

    public function test_a_number_that_is_not_a_number_is_named(): void
    {
        Http::fake();

        [$user, $staff] = $this->staff('0300');

        $this->reset($staff);

        $message = session('warning').session('error');

        $this->assertStringContainsString("The mobile number '0300' is not a valid number", $message);
        $this->assertStringContainsString('at least 10 digits', $message);
    }

    public function test_an_unreachable_whatsapp_service_is_named_and_the_connection_is_mentioned(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 7: Failed to connect'));

        [$user, $staff] = $this->staff();

        $this->reset($staff);

        $message = session('warning').session('error');

        $this->assertStringContainsString('Could not reach WhatsApp', $message);
    }

    public function test_a_refused_key_is_called_out(): void
    {
        Http::fake(['*/api/sendText' => Http::response(['message' => 'Unauthorized'], 401)]);

        [$user, $staff] = $this->staff();

        $this->reset($staff);

        $this->assertStringContainsString('Check WAHA_API_KEY', session('warning').session('error'));
    }

    public function test_the_service_remembers_the_last_failure_and_forgets_it_after_a_success(): void
    {
        Http::fakeSequence('*/api/sendText')
            ->push(['message' => 'nope'], 422)
            ->push(['id' => 'x'], 201);

        $waha = app(WahaService::class);

        $this->assertFalse($waha->sendToMobile('03004244115', 'hi'));
        $this->assertNotNull($waha->lastError());

        $this->assertTrue($waha->sendToMobile('03004244115', 'hi'));
        $this->assertNull($waha->lastError());
    }

    public function test_the_staff_page_shows_a_warning(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->withSession(['warning' => 'Something to look at'])
            ->get(route('admin.staff.index'))
            ->assertOk()
            ->assertSee('Something to look at');
    }
}
