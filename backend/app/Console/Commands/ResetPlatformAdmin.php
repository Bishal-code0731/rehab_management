<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PasswordPolicy;
use App\Services\TwoFactorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Way back in for a platform owner who lost the password, phone and recovery codes. Needs access to the server itself. */
class ResetPlatformAdmin extends Command
{
    protected $signature = 'platform:reset-admin {--email=}';

    protected $description = 'Set a temporary password and clear two-factor for a platform administrator';

    public function handle(TwoFactorService $twoFactor, AuditLogger $audit): int
    {
        $email = strtolower($this->option('email') ?: $this->ask('Email'));
        $user = User::query()->where('email', $email)->where('is_platform_admin', true)->first();
        if (! $user) {
            $this->error('No platform administrator uses that email.');

            return self::FAILURE;
        }
        $password = getenv('RMS_ADMIN_PASSWORD') ?: $this->secret('Temporary password (9+ chars, upper, lower, number, symbol)');
        $v = Validator::make(compact('password'), ['password' => ['required', PasswordPolicy::rule()]]);
        if ($v->fails()) {
            foreach ($v->errors()->all() as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }
        $twoFactor->disable($user);
        $user->forceFill(['password' => $password, 'must_change_password' => true, 'failed_login_attempts' => 0, 'locked_until' => null, 'is_active' => true, 'remember_token' => Str::random(60)])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $audit->log('platform_admin_reset', 'Reset sign-in from the server for '.$user->email, $user, [], $user->id);
        $this->info("Done. {$email} must change the password and set up two-factor again at next sign-in.");

        return self::SUCCESS;
    }
}
