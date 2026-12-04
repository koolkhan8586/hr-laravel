<?php

namespace Tests\Feature;

use App\Imports\StaffImport;
use App\Models\Salary;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * The first batch of fixes from the security audit.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['mail.default' => 'array']);
    }

    private function given(string $password = 'Given-Pass-1'): User
    {
        return User::factory()->create([
            'role' => 'employee',
            'password' => Hash::make($password),
            'force_password_change' => true,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Choosing your own password first
    |--------------------------------------------------------------------------
    */

    public function test_a_new_account_is_held_at_the_change_password_page(): void
    {
        $user = $this->given();

        foreach (['/dashboard', '/leave', '/attendance', '/profile', '/salary'] as $url) {
            $this->actingAs($user)->get($url)->assertRedirect(route('password.force'));
        }

        $this->actingAs($user)->get(route('password.force'))->assertOk()->assertSee('Choose your own password');
    }

    public function test_the_buttons_that_use_fetch_get_a_message_not_a_page(): void
    {
        $this->actingAs($this->given())
            ->postJson(route('attendance.clockin'), ['latitude' => 31.5, 'longitude' => 74.3])
            ->assertStatus(423)
            ->assertJson(['success' => false]);
    }

    public function test_they_can_still_log_out(): void
    {
        $this->actingAs($this->given())->post('/logout')->assertRedirect('/');

        $this->assertGuest();
    }

    public function test_choosing_a_password_lets_them_in_and_it_is_the_new_one(): void
    {
        $user = $this->given('Given-Pass-1');

        $this->actingAs($user)->post(route('password.force.update'), [
            'current_password' => 'Given-Pass-1',
            'password' => 'My-Own-Pass-2',
            'password_confirmation' => 'My-Own-Pass-2',
        ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $user->refresh();

        $this->assertFalse($user->force_password_change);
        $this->assertTrue(Hash::check('My-Own-Pass-2', $user->password));
        $this->assertFalse(Hash::check('Given-Pass-1', $user->password));

        $this->actingAs($user)->get('/leave')->assertOk();
    }

    public function test_a_weak_or_unchanged_password_is_refused_and_they_stay_held(): void
    {
        $user = $this->given('Given-Pass-1');

        $bad = [
            'the same one'            => 'Given-Pass-1',
            'too short'               => 'ab1',
            'no number'               => 'onlyletters',
            'the old shared password' => 'Welcome@123',
        ];

        foreach ($bad as $why => $password) {
            $this->actingAs($user)->post(route('password.force.update'), [
                'current_password' => 'Given-Pass-1',
                'password' => $password,
                'password_confirmation' => $password,
            ])->assertSessionHasErrors('password');
        }

        $this->actingAs($user)->post(route('password.force.update'), [
            'current_password' => 'wrong',
            'password' => 'My-Own-Pass-2',
            'password_confirmation' => 'My-Own-Pass-2',
        ])->assertSessionHasErrors('current_password');

        $this->assertTrue($user->fresh()->force_password_change);
    }

    public function test_everybody_else_is_not_affected(): void
    {
        $user = User::factory()->create(['role' => 'employee']);

        $this->actingAs($user)->get('/leave')->assertOk();

        // And with nothing to change there is no reason to be on that page.
        $this->actingAs($user)->get(route('password.force'))->assertRedirect(route('dashboard'));
    }

    public function test_the_page_needs_a_login(): void
    {
        $this->get(route('password.force'))->assertRedirect(route('login'));
    }

    public function test_choosing_a_password_through_the_reset_email_also_clears_it(): void
    {
        $user = $this->given();

        $token = Password::createToken($user);

        $this->post('/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => 'Reset-Pass-3', 'password_confirmation' => 'Reset-Pass-3',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($user->fresh()->force_password_change);
    }

    public function test_accounts_still_on_the_shared_import_password_are_flagged(): void
    {
        $shared = User::factory()->create(['password' => Hash::make('Welcome@123'), 'force_password_change' => false]);
        $own    = User::factory()->create(['password' => Hash::make('Something-Else-9'), 'force_password_change' => false]);

        (require base_path('database/migrations/2026_12_05_090000_add_force_password_change_to_users_table.php'))->up();

        $this->assertTrue($shared->fresh()->force_password_change);
        $this->assertFalse($own->fresh()->force_password_change);
    }

    public function test_imported_staff_no_longer_share_one_password(): void
    {
        $import = new StaffImport();

        $a = $import->model(['name' => 'Import A', 'email' => 'a@example.test', 'employee_id' => 'I1', 'department' => 'IT', 'designation' => 'Officer']);
        $b = $import->model(['name' => 'Import B', 'email' => 'b@example.test', 'employee_id' => 'I2', 'department' => 'IT', 'designation' => 'Officer']);

        foreach ([$a, $b] as $user) {
            $this->assertFalse(Hash::check('Welcome@123', $user->password));
            $this->assertTrue($user->fresh()->force_password_change);
        }

        // And not each other's either.
        $body = collect(app('mailer')->getSymfonyTransport()->messages())
            ->map(fn ($m) => $m->getOriginalMessage()->getTextBody() ?: $m->getOriginalMessage()->getBody()->bodyToString());

        preg_match('/Password: (\S+)/', $body[0], $first);
        preg_match('/Password: (\S+)/', $body[1], $second);

        $this->assertNotSame($first[1], $second[1]);
        $this->assertTrue(Hash::check($first[1], $a->password));
        $this->assertFalse(Hash::check($first[1], $b->password));
    }

    /*
    |--------------------------------------------------------------------------
    | Nobody deletes their own account
    |--------------------------------------------------------------------------
    */

    public function test_deleting_an_account_does_not_exist_for_an_employee_any_more(): void
    {
        $user = User::factory()->create(['role' => 'employee']);

        $this->actingAs($user)->delete('/profile', ['password' => 'password'])->assertStatus(405);

        $this->assertNotNull($user->fresh());
    }

    /*
    |--------------------------------------------------------------------------
    | A payslip is a payslip once it is posted
    |--------------------------------------------------------------------------
    */

    private function payslip(User $user, string $status): Salary
    {
        return Salary::create([
            'user_id' => $user->id, 'month' => 11, 'year' => 2026,
            'basic_salary' => 50000, 'status' => $status,
        ]);
    }

    public function test_an_employee_cannot_download_a_payslip_that_is_still_a_draft(): void
    {
        $user = User::factory()->create(['role' => 'employee']);

        $draft = $this->payslip($user, 'draft');

        $this->actingAs($user)->get(route('salary.download', $draft->id))->assertNotFound();
    }

    public function test_they_can_download_it_once_it_is_posted(): void
    {
        $user = User::factory()->create(['role' => 'employee']);

        $posted = $this->payslip($user, 'posted');

        $this->actingAs($user)->get(route('salary.download', $posted->id))->assertOk();
    }

    public function test_the_people_who_run_payroll_still_see_drafts(): void
    {
        $user = User::factory()->create(['role' => 'employee']);
        $draft = $this->payslip($user, 'draft');

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('salary.download', $draft->id))->assertOk();
    }

    public function test_nobody_downloads_somebody_elses_payslip(): void
    {
        $owner = User::factory()->create(['role' => 'employee']);
        $other = User::factory()->create(['role' => 'employee']);

        $posted = $this->payslip($owner, 'posted');

        $this->actingAs($other)->get(route('salary.download', $posted->id))->assertForbidden();
    }

    /*
    |--------------------------------------------------------------------------
    | The employee search
    |--------------------------------------------------------------------------
    */

    public function test_the_search_finds_people_by_name_code_and_staff_details(): void
    {
        $me = User::factory()->create(['role' => 'employee', 'name' => 'Searcher']);

        $found = User::factory()->create(['role' => 'employee', 'name' => 'Needle Person', 'employee_code' => 'EMP777']);

        $teacher = User::factory()->create(['role' => 'employee', 'name' => 'Someone Else']);
        Staff::create([
            'user_id' => $teacher->id, 'employee_id' => 'S9', 'department' => 'Mathematics',
            'designation' => 'Lecturer', 'salary' => 1, 'joining_date' => '2024-01-01', 'status' => 'active',
        ]);

        $names = fn ($q) => $this->actingAs($me)->get('/employees?search='.$q)->assertOk()
            ->viewData('employees')->pluck('name')->all();

        $this->assertSame(['Needle Person'], $names('Needle'));
        $this->assertSame(['Needle Person'], $names('EMP777'));
        $this->assertSame(['Someone Else'], $names('Lecturer'));
        $this->assertSame(['Someone Else'], $names('Mathematics'));
    }

    public function test_the_search_never_returns_somebody_who_is_not_an_employee(): void
    {
        $me = User::factory()->create(['role' => 'employee']);

        User::factory()->create(['role' => 'admin', 'name' => 'Needle Admin', 'employee_code' => 'ADM1']);

        $names = $this->actingAs($me)->get('/employees?search=Needle')->assertOk()
            ->viewData('employees')->pluck('name')->all();

        $this->assertSame([], $names);
    }

    /*
    |--------------------------------------------------------------------------
    | Uploads
    |--------------------------------------------------------------------------
    */

    public function test_an_oversized_spreadsheet_is_refused_on_every_import(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $tooBig = UploadedFile::fake()->create('big.csv', 6000, 'text/csv');

        foreach (['admin.staff.import', 'admin.salary.import', 'admin.loan.import'] as $route) {
            $this->actingAs($admin)->post(route($route), ['file' => $tooBig])->assertSessionHasErrors('file');
        }
    }
}
