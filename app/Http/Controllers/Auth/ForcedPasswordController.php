<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Choose your own password, before anything else.
 */
class ForcedPasswordController extends Controller
{
    /** The password every imported account used to be given. Never acceptable. */
    private const SHARED_IMPORT_PASSWORD = 'Welcome@123';

    public function show(Request $request): View|RedirectResponse
    {
        if (! $request->user()->force_password_change) {
            return redirect()->route('dashboard');
        }

        return view('auth.force-password');
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => [
                'required',
                'confirmed',
                Password::min(8)->letters()->numbers(),
                'different:current_password',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (strcasecmp((string) $value, self::SHARED_IMPORT_PASSWORD) === 0) {
                        $fail('That is the password everybody was given at the start. Choose one of your own.');
                    }
                },
            ],
        ], [
            'password.different' => 'Your new password has to be different from the one you were given.',
        ]);

        $request->user()->forceFill([
            'password' => Hash::make($request->password),
            'force_password_change' => false,
        ])->save();

        return redirect()->route('dashboard')->with('status', 'Password changed. Welcome.');
    }
}
