<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthTest extends TestCase
{
    private function login(string $email, string $password = self::PASSWORD, bool $remember = false)
    {
        return $this->postJson('/api/auth/login', compact('email', 'password', 'remember'));
    }

    public function test_admin_needs_password_and_code(): void
    {
        $this->login('admin@a.test')->assertOk()->assertJsonPath('data.two_factor', true);
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->postJson('/api/auth/two-factor', ['code' => '000001'])->assertStatus(422);
        $this->postJson('/api/auth/two-factor', ['code' => '604827'])->assertOk()->assertJsonPath('data.user.email', 'admin@a.test');
        $this->getJson('/api/patients')->assertOk();
    }

    public function test_staff_sign_in_without_code_and_sign_out(): void
    {
        $this->staff($this->rehabA, ['patients.view'], 's@a.test');
        $this->login('S@a.test')->assertOk()->assertJsonPath('data.two_factor', false);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/patients')->assertUnauthorized();
    }

    public function test_five_wrong_passwords_lock_the_account(): void
    {
        $this->staff($this->rehabA, [], 's@a.test');
        foreach (range(1, AuthService::MAX_ATTEMPTS) as $i) {
            $this->login('s@a.test', 'Wrong#Pass'.$i)->assertStatus(422);
        }
        $this->login('s@a.test')->assertStatus(422)->assertJsonFragment(['success' => false]);
        $this->assertTrue(User::query()->where('email', 's@a.test')->first()->isLocked());
    }

    /** Knowing the password must not allow endless guesses of a permanent 6-digit code. */
    public function test_wrong_codes_lock_the_account_even_when_signing_in_again_each_time(): void
    {
        $guesses = 0;
        for ($round = 0; $round < 6; $round++) {
            if ($this->login('admin@a.test')->status() !== 200) {
                break;
            }
            for ($i = 0; $i < 5; $i++, $guesses++) {
                $this->postJson('/api/auth/two-factor', ['code' => sprintf('%06d', $guesses)]);
            }
        }
        $this->assertTrue($this->adminA->fresh()->isLocked(), "Still not locked after $guesses wrong codes");
        $this->assertLessThanOrEqual(10, $guesses);
    }

    public function test_changing_or_resetting_a_password_kills_remembered_devices(): void
    {
        $u = $this->staff($this->rehabA, [], 's@a.test');
        $u->forceFill(['remember_token' => 'old-token'])->save();
        $this->as($u)->putJson('/api/profile/password', ['current_password' => self::PASSWORD, 'password' => 'Fresh#Pass2026', 'password_confirmation' => 'Fresh#Pass2026'])->assertOk();
        $this->assertNotSame('old-token', $u->fresh()->remember_token);

        $u->forceFill(['remember_token' => 'old-token'])->save();
        $this->as($this->adminA)->putJson("/api/staff/{$u->id}/password", ['password' => 'Other#Pass2026', 'password_confirmation' => 'Other#Pass2026'])->assertOk();
        $this->assertNotSame('old-token', $u->fresh()->remember_token);
        $this->assertTrue($u->fresh()->must_change_password);

        $this->adminA->forceFill(['remember_token' => 'old-token'])->save();
        $this->as($this->owner)->putJson("/api/platform/rehabs/{$this->rehabA->id}/admins/{$this->adminA->id}/reset", ['password' => 'Other#Pass2026', 'password_confirmation' => 'Other#Pass2026'])->assertOk();
        $fresh = $this->adminA->fresh();
        $this->assertNotSame('old-token', $fresh->remember_token);
        $this->assertFalse($fresh->hasTwoFactorEnabled(), 'Reset sign-in must clear the permanent code too');
    }

    public function test_temporary_password_must_be_changed_first(): void
    {
        $u = $this->staff($this->rehabA, ['patients.view'], 's@a.test');
        $u->forceFill(['must_change_password' => true])->save();
        $this->as($u)->getJson('/api/patients')->assertStatus(403)->assertJsonPath('code', 'password_change_required');
    }

    public function test_reset_link_works_once_and_expires(): void
    {
        $u = $this->staff($this->rehabA, [], 's@a.test');
        $token = Str::random(64);
        $put = fn ($at) => DB::table('password_reset_tokens')->updateOrInsert(['email' => $u->email], ['token' => Hash::make($token), 'created_at' => $at]);
        $body = ['email' => $u->email, 'token' => $token, 'password' => 'Fresh#Pass2026', 'password_confirmation' => 'Fresh#Pass2026'];
        $put(now()->subMinutes(61));
        $this->postJson('/api/auth/reset-password', $body)->assertStatus(422);
        $put(now());
        $this->postJson('/api/auth/reset-password', $body)->assertOk();
        $this->postJson('/api/auth/reset-password', $body)->assertStatus(422);
        $this->postJson('/api/auth/forgot-password', ['email' => 'nobody@x.test'])->assertOk();
    }

    public function test_admin_changes_own_permanent_code(): void
    {
        $send = fn ($code, $pw = self::PASSWORD) => $this->as($this->adminA)->putJson('/api/profile/two-factor/fixed-code', ['code' => $code, 'code_confirmation' => $code, 'password' => $pw]);
        $send('111111')->assertStatus(422);
        $send('739154', 'wrong')->assertStatus(422);
        $send('739154')->assertOk();
        $this->assertTrue(Hash::check('739154', $this->adminA->fresh()->fixed_otp_hash));
        // An admin with only a permanent code can still add the (stronger) authenticator app.
        $this->as($this->adminA)->postJson('/api/profile/two-factor', ['password' => self::PASSWORD])->assertOk()->assertJsonStructure(['data' => ['secret', 'qr_svg']]);
    }

    public function test_suspended_rehab_and_inactive_staff_are_shut_out(): void
    {
        $u = $this->staff($this->rehabA, ['patients.view'], 's@a.test');
        $this->as($this->owner)->putJson("/api/platform/rehabs/{$this->rehabA->id}/status", ['status' => 'suspended', 'type' => 'payment'])->assertOk();
        $this->login('s@a.test')->assertStatus(422);
        $this->as($this->owner)->putJson("/api/platform/rehabs/{$this->rehabA->id}/status", ['status' => 'active'])->assertOk();
        $u->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();
        $this->login('s@a.test')->assertStatus(422);
    }

    public function test_sign_in_is_rate_limited(): void
    {
        $last = 200;
        for ($i = 0; $i < 21; $i++) {
            $last = $this->login("nobody$i@x.test")->status();
        }
        $this->assertSame(429, $last);
    }
}
