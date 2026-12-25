<?php

namespace App\Services;

use App\Models\User;
use App\Support\CurrentRehab;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Login with account lockout (5 wrong passwords => locked 15 minutes), per-IP throttling,
 * suspended-rehab blocking and a second step for users with two-factor enabled.
 */
class AuthService
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    /** After the password, the code must follow within this time. */
    public const CODE_MINUTES = 10;

    private static ?string $dummyHash = null;

    private const GENERIC = 'These credentials do not match our records.';

    public function __construct(private AuditLogger $audit, private TwoFactorService $twoFactor, private CurrentRehab $current) {}

    /** @return array{two_factor: bool} */
    public function attempt(string $email, string $password, bool $remember): array
    {
        $request = request();
        $ipKey = 'login-ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, 30)) {
            throw ValidationException::withMessages(['email' => 'Too many login attempts from this network. Try again in '.ceil(RateLimiter::availableIn($ipKey) / 60).' minute(s).']);
        }
        RateLimiter::hit($ipKey, 600);

        $user = User::query()->with('rehab')->where('email', strtolower(trim($email)))->first();
        if (! $user) {
            Hash::check($password, self::$dummyHash ??= Hash::make('timing-equaliser')); // equalise timing
            throw ValidationException::withMessages(['email' => self::GENERIC]);
        }
        if ($user->isLocked()) {
            throw ValidationException::withMessages(['email' => 'This account is locked after too many wrong passwords. Try again in '.max(1, now()->diffInMinutes($user->locked_until, false) + 1).' minute(s) or ask your administrator.']);
        }
        if (! Hash::check($password, $user->password)) {
            $this->registerFailure($user);
            throw ValidationException::withMessages(['email' => self::GENERIC]);
        }
        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => 'This account has been deactivated. Contact your administrator.']);
        }
        if (! $user->is_platform_admin && (! $user->rehab || ! $user->rehab->isActive())) {
            throw ValidationException::withMessages(['email' => $user->rehab?->blockedMessage() ?? 'Access for this rehab is currently suspended. Contact the platform administrator.']);
        }

        // With 2FA the failure counter is cleared only after the code is right too; otherwise somebody who knows the
        // password could sign in again and again to get endless guesses at a permanent 6-digit code.
        if ($user->hasTwoFactorEnabled()) {
            session()->regenerate();
            session()->put('2fa.login', ['user' => $user->id, 'remember' => $remember, 'at' => now()->timestamp, 'password' => hash('sha256', $user->password)]);

            return ['two_factor' => true];
        }

        $this->completeLogin($user, $remember);

        return ['two_factor' => false];
    }

    public function attemptTwoFactor(string $code): User
    {
        $step = session('2fa.login');
        $user = is_array($step) ? User::query()->with('rehab')->find($step['user']) : null;
        // The password step does not last for ever, and it ends when the password is changed meanwhile.
        if (! $user || now()->timestamp - $step['at'] > self::CODE_MINUTES * 60 || ! hash_equals($step['password'], hash('sha256', $user->password))) {
            session()->forget('2fa.login');
            throw ValidationException::withMessages(['code' => 'Your login session expired. Please sign in again.']);
        }
        if (! $user->is_active || (! $user->is_platform_admin && ! $user->rehab?->isActive())) {
            session()->forget('2fa.login');
            throw ValidationException::withMessages(['code' => 'This account cannot sign in right now. Please sign in again to see why.']);
        }
        // Counted before checking, so many guesses sent at the same moment cannot slip through.
        $guessKey = '2fa-user:'.$user->id;
        $tooMany = RateLimiter::hit($guessKey, self::LOCK_MINUTES * 60) > self::MAX_ATTEMPTS * 2;
        if ($tooMany || $user->isLocked()) {
            session()->forget('2fa.login');
            throw ValidationException::withMessages(['code' => 'Too many wrong codes. Wait '.self::LOCK_MINUTES.' minutes, then sign in again.']);
        }
        $recoveryBefore = count($user->two_factor_recovery_codes ?? []);
        if (! $this->twoFactor->verify($user, $code)) {
            $this->registerFailure($user, 'code');
            if ($user->isLocked()) {
                session()->forget('2fa.login');
                throw ValidationException::withMessages(['code' => 'Too many wrong codes. The account is locked for '.self::LOCK_MINUTES.' minutes; after that, sign in again.']);
            }
            throw ValidationException::withMessages(['code' => 'That code is not right. Check it and try again.']);
        }
        session()->forget('2fa.login');
        RateLimiter::clear($guessKey);
        $left = count($user->two_factor_recovery_codes ?? []);
        if ($left < $recoveryBefore) {
            $this->asUser($user, fn () => $this->audit->log('recovery_code_used', "Used a recovery code to sign in ($left left)", $user, [], $user->id));
        }
        $this->completeLogin($user, (bool) $step['remember']);

        return $user;
    }

    private function completeLogin(User $user, bool $remember): void
    {
        Auth::guard('web')->login($user, $remember);
        session()->regenerate();
        $user->forceFill(['failed_login_attempts' => 0, 'locked_until' => null, 'last_login_at' => now(), 'last_login_ip' => request()->ip()])->save();
        $this->asUser($user, fn () => $this->audit->log('login', 'Signed in', $user, [], $user->id));
    }

    private function registerFailure(User $user, string $what = 'password'): void
    {
        User::query()->whereKey($user->id)->increment('failed_login_attempts'); // atomic: parallel tries all count
        $attempts = (int) User::query()->whereKey($user->id)->value('failed_login_attempts');
        $data = ['failed_login_attempts' => $attempts];
        if ($attempts >= self::MAX_ATTEMPTS) {
            $data = ['failed_login_attempts' => 0, 'locked_until' => now()->addMinutes(self::LOCK_MINUTES)];
        }
        $user->forceFill($data)->save();
        $this->asUser($user, fn () => $this->audit->log(
            isset($data['locked_until']) ? 'account_locked' : 'login_failed',
            isset($data['locked_until']) ? 'Account locked after repeated wrong '.$what.'s' : 'Wrong '.$what.' entered',
            $user, [], $user->id
        ));
    }

    /** Writes audit rows into the user's own rehab log (or the platform log for platform admins). */
    private function asUser(User $user, callable $fn): void
    {
        if ($user->rehab) {
            $this->current->runAs($user->rehab, $fn);
        } else {
            $fn();
        }
    }
}
