<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\PasswordPolicy;
use App\Services\TwoFactorService;
use App\Support\CurrentRehab;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The signed-in person's own account: profile, password and two-factor setup. */
class ProfileController extends Controller
{
    public function __construct(private AuditLogger $audit, private CurrentRehab $current) {}

    private function withContext(Request $request, callable $fn): mixed
    {
        $rehab = $request->user()->rehab;

        return $rehab ? $this->current->runAs($rehab, $fn) : $fn();
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'phone' => ['nullable', 'string', 'max:40'],
            'locale' => ['required', 'in:en,ne'],
            'notify_new_patient' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $user->fill($data)->save();
        $this->withContext($request, fn () => $this->audit->log('profile_updated', 'Updated own profile', $user, $this->audit->changes($user)));

        return $this->ok(AuthController::profile($user->fresh()), 'Profile saved.');
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordPolicy::rule(), 'different:current_password'],
        ]);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Your current password is not correct.']);
        }
        $user->forceFill(['password' => $data['password'], 'must_change_password' => false, 'remember_token' => Str::random(60)])->save();
        DB::table('sessions')->where('user_id', $user->id)->where('id', '!=', $request->session()->getId())->delete();
        $this->withContext($request, fn () => $this->audit->log('password_changed', 'Changed own password', $user));

        return $this->ok(AuthController::profile($user->fresh()), 'Password changed. Other devices have been signed out.');
    }

    public function twoFactorBegin(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $user = $request->user();
        // First setup needs nothing more. Once a second step exists, adding or replacing a phone needs the password,
        // so somebody at an unlocked computer cannot move the codes to their own phone.
        if ($user->hasTwoFactorEnabled()) {
            $this->confirmPassword($request);
        }

        return $this->ok($twoFactor->begin($user), 'Scan the QR code with your authenticator app.');
    }

    public function twoFactorConfirm(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $user = $request->user();
        $replacing = $user->two_factor_confirmed_at !== null;
        $codes = $twoFactor->confirm($user, $data['code']);
        if ($codes === null) {
            throw ValidationException::withMessages(['code' => 'That code did not match. Check that your phone time is correct, or start the setup again.']);
        }
        $this->withContext($request, fn () => $this->audit->log($replacing ? '2fa_replaced' : '2fa_enabled', $replacing ? 'Moved two-factor authentication to a new phone' : 'Turned on two-factor authentication', $user));

        return $this->ok(['recovery_codes' => $codes, 'user' => AuthController::profile($user->fresh())], 'Two-factor authentication is on. Save your recovery codes.');
    }

    /** New recovery codes (the old ones stop working). */
    public function recoveryCodes(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $this->confirmPassword($request);
        $user = $request->user();
        if ($user->two_factor_secret === null || $user->two_factor_confirmed_at === null) {
            throw ValidationException::withMessages(['password' => 'Set up the authenticator app first.']);
        }
        $codes = $twoFactor->newRecoveryCodes($user);
        $this->withContext($request, fn () => $this->audit->log('recovery_codes_created', 'Created new recovery codes', $user));

        return $this->ok(['recovery_codes' => $codes, 'user' => AuthController::profile($user->fresh())], 'New recovery codes created. The old ones no longer work.');
    }

    private function confirmPassword(Request $request): void
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:128']], ['password.required' => 'Enter your current password.']);
        if (! Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'Your password is not correct.']);
        }
    }

    /** Set or change your own permanent 6-digit sign-in code (needs your current password). */
    public function fixedOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['required', 'digits:6', 'confirmed'],
        ], ['code.digits' => 'The code must be exactly 6 digits.', 'code.confirmed' => 'The two codes do not match.']);
        $user = $request->user();
        if (! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Your password is not correct.']);
        }
        if (! $user->requiresTwoFactor()) {
            throw ValidationException::withMessages(['code' => 'Permanent codes are only for administrators.']);
        }
        if (TwoFactorService::isEasyCode($data['code'])) {
            throw ValidationException::withMessages(['code' => 'Choose a code that is harder to guess.']);
        }
        $user->forceFill(['fixed_otp_hash' => Hash::make($data['code'])])->save();
        $this->withContext($request, fn () => $this->audit->log('own_fixed_otp_set', 'Set own permanent 2FA code', $user));

        return $this->ok(null, 'Your permanent 2FA code is saved. Use it whenever sign-in asks for a code.');
    }

    public function twoFactorDisable(Request $request, TwoFactorService $twoFactor): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        $user = $request->user();
        if (! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Your password is not correct.']);
        }
        if ($user->requiresTwoFactor()) {
            throw ValidationException::withMessages(['password' => 'Administrators cannot turn off two-factor authentication.']);
        }
        $twoFactor->disable($user);
        $this->withContext($request, fn () => $this->audit->log('2fa_disabled', 'Turned off two-factor authentication', $user));

        return $this->ok(AuthController::profile($user->fresh()), 'Two-factor authentication is off.');
    }
}
