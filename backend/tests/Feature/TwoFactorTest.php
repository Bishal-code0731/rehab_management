<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuthService;
use App\Services\TwoFactorService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Every way through (and around) the second sign-in step. */
class TwoFactorTest extends TestCase
{
    private function fresh(): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function password(string $email, string $password = self::PASSWORD)
    {
        return $this->fresh()->postJson('/api/auth/login', compact('email', 'password'));
    }

    private function code(string $code)
    {
        return $this->postJson('/api/auth/two-factor', compact('code'));
    }

    private function otp(string $secret, int $step = 0): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv(time(), 30) + $step);
    }

    /** Signs in as the user and connects an authenticator app. @return array{0: string, 1: array} secret and recovery codes */
    private function connect(User $u, bool $withPassword = true): array
    {
        $this->as($u);
        $secret = $this->postJson('/api/profile/two-factor', $withPassword ? ['password' => self::PASSWORD] : [])->assertOk()->json('data.secret');
        $codes = $this->postJson('/api/profile/two-factor/confirm', ['code' => $this->otp($secret)])->assertOk()->json('data.recovery_codes');
        Cache::flush(); // forget "already used" codes, so tests need not wait 30 seconds

        return [$secret, $codes];
    }

    public function test_new_admin_is_led_through_password_then_two_factor(): void
    {
        $this->adminA->forceFill(['must_change_password' => true, 'fixed_otp_hash' => null])->save();
        $this->password('admin@a.test')->assertOk()->assertJsonPath('data.two_factor', false)->assertJsonPath('data.user.security.two_factor_required', true);
        $this->as($this->adminA)->getJson('/api/patients')->assertStatus(403)->assertJsonPath('code', 'password_change_required');
        $this->putJson('/api/profile/password', ['current_password' => self::PASSWORD, 'password' => 'Fresh#Pass2026', 'password_confirmation' => 'Fresh#Pass2026'])->assertOk();
        $this->as($this->adminA)->getJson('/api/patients')->assertStatus(403)->assertJsonPath('code', 'two_factor_setup_required');
        $this->connect($this->adminA, false);
        $this->as($this->adminA)->getJson('/api/patients')->assertOk();
    }

    public function test_platform_owner_is_also_forced_to_set_it_up(): void
    {
        $this->owner->forceFill(['fixed_otp_hash' => null])->save();
        $this->as($this->owner)->getJson('/api/platform/rehabs')->assertStatus(403)->assertJsonPath('code', 'two_factor_setup_required');
        [$secret] = $this->connect($this->owner, false);
        $this->password('owner@test.local')->assertJsonPath('data.two_factor', true);
        $this->code($this->otp($secret))->assertOk()->assertJsonPath('data.user.type', 'platform');
    }

    public function test_app_code_works_once_and_old_codes_do_not(): void
    {
        [$secret] = $this->connect($this->adminA);
        $now = $this->otp($secret);
        $this->password('admin@a.test');
        $this->code($this->otp($secret, -5))->assertStatus(422);
        $this->code($now)->assertOk();
        $this->password('admin@a.test');
        $this->code($now)->assertStatus(422); // somebody who saw the code cannot use it again
        $this->code('604827')->assertOk();    // the permanent code still works next to the app
    }

    public function test_the_code_used_for_setup_cannot_be_used_to_sign_in(): void
    {
        $this->as($this->adminA);
        $secret = $this->postJson('/api/profile/two-factor', ['password' => self::PASSWORD])->json('data.secret');
        $code = $this->otp($secret);
        $this->postJson('/api/profile/two-factor/confirm', ['code' => $code])->assertOk();
        $this->password('admin@a.test');
        $this->code($code)->assertStatus(422);
    }

    public function test_recovery_codes_work_once_in_any_writing(): void
    {
        [, $codes] = $this->connect($this->adminA);
        $this->assertCount(8, $codes);
        $this->password('admin@a.test');
        $this->code('AAAAA-BBBBB')->assertStatus(422);
        $this->code(strtolower($codes[0]))->assertOk()->assertJsonPath('data.user.security.recovery_codes_left', 7);
        $this->password('admin@a.test');
        $this->code($codes[0])->assertStatus(422);
        $this->code(str_replace('-', ' ', $codes[1]))->assertOk();
        $this->assertSame(2, AuditLog::query()->withoutGlobalScopes()->where('action', 'recovery_code_used')->count());
        $this->assertStringNotContainsString($codes[2], (string) DB::table('users')->where('id', $this->adminA->id)->value('two_factor_recovery_codes'));
    }

    public function test_new_recovery_codes_replace_the_old(): void
    {
        [, $old] = $this->connect($this->adminA);
        $this->postJson('/api/profile/two-factor/recovery-codes', ['password' => 'wrong'])->assertStatus(422);
        $new = $this->postJson('/api/profile/two-factor/recovery-codes', ['password' => self::PASSWORD])->assertOk()->json('data.recovery_codes');
        $this->password('admin@a.test');
        $this->code($old[0])->assertStatus(422);
        $this->code($new[0])->assertOk();
        $this->as($this->adminB)->postJson('/api/profile/two-factor/recovery-codes', ['password' => self::PASSWORD])->assertStatus(422); // no app yet
    }

    public function test_moving_to_a_new_phone_needs_the_password_and_never_leaves_a_gap(): void
    {
        [$old] = $this->connect($this->adminA);
        $this->adminA->fresh()->forceFill(['fixed_otp_hash' => null])->save();
        $this->as($this->adminA)->postJson('/api/profile/two-factor')->assertStatus(422);
        $this->postJson('/api/profile/two-factor', ['password' => 'wrong'])->assertStatus(422);
        $new = $this->postJson('/api/profile/two-factor', ['password' => self::PASSWORD])->assertOk()->json('data.secret');

        // Started but not finished: the old phone still works and the second step is still asked.
        $this->password('admin@a.test')->assertJsonPath('data.two_factor', true);
        $this->code($this->otp($new))->assertStatus(422);
        $this->code($this->otp($old))->assertOk();

        [$new] = $this->connect($this->adminA);
        $this->password('admin@a.test');
        $this->code($this->otp($old))->assertStatus(422);
        $this->code($this->otp($new))->assertOk();
    }

    public function test_setup_needs_a_right_code_from_the_same_person_in_time(): void
    {
        $this->as($this->adminA)->postJson('/api/profile/two-factor/confirm', ['code' => '123456'])->assertStatus(422);
        $secret = $this->postJson('/api/profile/two-factor', ['password' => self::PASSWORD])->json('data.secret');
        $this->postJson('/api/profile/two-factor/confirm', ['code' => '000000'])->assertStatus(422);
        $this->travel(TwoFactorService::MAX_SETUP_MINUTES + 1)->minutes();
        $this->postJson('/api/profile/two-factor/confirm', ['code' => $this->otp($secret)])->assertStatus(422);
        $this->assertNull($this->adminA->fresh()->two_factor_secret);
    }

    public function test_the_code_step_expires_and_ends_when_the_password_changes(): void
    {
        $this->fresh()->code('604827')->assertStatus(422); // no password step at all
        $this->password('admin@a.test')->assertOk();
        $this->travel(AuthService::CODE_MINUTES + 1)->minutes();
        $this->code('604827')->assertStatus(422);
        $this->travelBack();

        $this->password('admin@a.test')->assertOk();
        $this->adminA->fresh()->forceFill(['password' => 'Fresh#Pass2026'])->save();
        $this->code('604827')->assertStatus(422);
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_lock_lasts_fifteen_minutes_then_opens(): void
    {
        $this->password('admin@a.test');
        foreach (range(1, AuthService::MAX_ATTEMPTS) as $i) {
            $r = $this->code('00000'.$i)->assertStatus(422);
        }
        $this->assertStringContainsString('locked', $r->json('message'));
        $this->code('604827')->assertStatus(422);
        $this->password('admin@a.test')->assertStatus(422);
        $this->travel(AuthService::LOCK_MINUTES + 1)->minutes();
        $this->password('admin@a.test')->assertOk();
        $this->code('604827')->assertOk();
    }

    public function test_someone_blocked_between_the_two_steps_stays_out(): void
    {
        $this->password('admin@a.test')->assertOk();
        $this->rehabA->forceFill(['status' => 'suspended'])->save();
        $this->code('604827')->assertStatus(422);
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_easy_permanent_codes_are_refused(): void
    {
        foreach (['111111', '123456', '234567', '567890', '987654', '654321', '121212', '123123', '112233', '012345'] as $c) {
            $this->assertTrue(TwoFactorService::isEasyCode($c), $c);
        }
        foreach (['604827', '836015', '739154', '110293'] as $c) {
            $this->assertFalse(TwoFactorService::isEasyCode($c), $c);
        }
    }

    public function test_staff_may_use_an_app_and_a_reset_lets_them_back_in(): void
    {
        $u = $this->staff($this->rehabA, ['patients.view'], 's@a.test');
        $this->as($u)->putJson('/api/profile/two-factor/fixed-code', ['code' => '739154', 'code_confirmation' => '739154', 'password' => self::PASSWORD])->assertStatus(422);
        $this->as($this->owner)->putJson("/api/platform/rehabs/{$this->rehabA->id}/admins/{$u->id}/fixed-otp", ['code' => '739154'])->assertNotFound();

        $this->connect($u, false);
        $this->password('s@a.test')->assertJsonPath('data.two_factor', true);
        $this->as($this->adminA)->putJson("/api/staff/{$u->id}/password", ['password' => 'Other#Pass2026', 'password_confirmation' => 'Other#Pass2026'])->assertOk();
        $this->password('s@a.test', 'Other#Pass2026')->assertOk()->assertJsonPath('data.two_factor', false);

        $u->fresh()->forceFill(['password' => self::PASSWORD, 'must_change_password' => false])->save();
        $this->connect($u, false);
        $this->deleteJson('/api/profile/two-factor', ['password' => 'wrong'])->assertStatus(422);
        $this->deleteJson('/api/profile/two-factor', ['password' => self::PASSWORD])->assertOk();
        $this->password('s@a.test')->assertJsonPath('data.two_factor', false);
    }

    public function test_admins_cannot_turn_it_off_or_clear_each_other(): void
    {
        $this->as($this->adminA)->deleteJson('/api/profile/two-factor', ['password' => self::PASSWORD])->assertStatus(422);
        $this->putJson("/api/staff/{$this->adminA->id}/password", ['password' => 'Other#Pass2026', 'password_confirmation' => 'Other#Pass2026'])->assertStatus(422); // own account
        $this->as($this->owner)->putJson("/api/platform/rehabs/{$this->rehabB->id}/admins/{$this->adminA->id}/fixed-otp", ['code' => '739154'])->assertNotFound();
        $this->assertTrue($this->adminA->fresh()->hasTwoFactorEnabled());
    }

    public function test_owner_sets_and_removes_an_admins_permanent_code(): void
    {
        $url = "/api/platform/rehabs/{$this->rehabA->id}/admins/{$this->adminA->id}/fixed-otp";
        $this->as($this->owner)->putJson($url, ['code' => '739154'])->assertOk();
        $this->getJson("/api/platform/rehabs/{$this->rehabA->id}")->assertJsonPath('data.admins.0.fixed_code_set', true)->assertDontSee('fixed_otp_hash');
        $this->password('admin@a.test');
        $this->code('604827')->assertStatus(422);
        $this->code('739154')->assertOk();
        $this->as($this->owner)->putJson($url, ['code' => null])->assertOk();
        $this->as($this->adminA)->getJson('/api/patients')->assertStatus(403)->assertJsonPath('code', 'two_factor_setup_required');
    }

    public function test_the_development_code_is_dead_outside_local(): void
    {
        $this->assertNull(TwoFactorService::devFixedCode()); // tests run as "testing", like production
        $this->connect($this->adminA);
        $this->password('admin@a.test');
        $this->code('111111')->assertStatus(422);
    }

    public function test_locked_out_platform_owner_can_be_let_back_in_from_the_server(): void
    {
        putenv('RMS_ADMIN_PASSWORD=Server#Reset2026');
        try {
            $this->artisan('platform:reset-admin', ['--email' => 'admin@a.test'])->assertFailed(); // only platform owners
            $this->artisan('platform:reset-admin', ['--email' => 'owner@test.local'])->assertSuccessful();
        } finally {
            putenv('RMS_ADMIN_PASSWORD');
        }
        $u = $this->owner->fresh();
        $this->assertTrue($u->must_change_password && ! $u->hasTwoFactorEnabled() && Hash::check('Server#Reset2026', $u->password));
    }
}
