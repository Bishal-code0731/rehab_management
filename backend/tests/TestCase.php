<?php

namespace Tests;

use App\Models\Patient;
use App\Models\Rehab;
use App\Models\Role;
use App\Models\User;
use App\Services\RehabProvisioner;
use App\Support\CurrentRehab;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Hash;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected const PASSWORD = 'Start#Pass2026';

    protected User $owner;

    protected Rehab $rehabA;

    protected Rehab $rehabB;

    protected User $adminA;

    protected User $adminB;

    protected function beforeRefreshingDatabase(): void
    {
        // Safety: tests erase their database, so never let them near the real one.
        if (! str_ends_with((string) config('database.connections.mysql.database'), '_test')) {
            throw new \RuntimeException('Tests must run on a database whose name ends in "_test".');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost', 'Accept' => 'application/json']);

        $this->owner = User::query()->create(['name' => 'Owner', 'email' => 'owner@test.local', 'password' => self::PASSWORD, 'is_platform_admin' => true, 'is_active' => true]);
        $this->secure($this->owner);
        [$this->rehabA, $this->adminA] = $this->makeRehab('AAA', 'admin@a.test');
        [$this->rehabB, $this->adminB] = $this->makeRehab('BBB', 'admin@b.test');
    }

    /** @return array{0: Rehab, 1: User} */
    protected function makeRehab(string $code, string $email): array
    {
        $r = app(RehabProvisioner::class)->create(['name' => "Rehab $code", 'code' => $code], ['name' => "Admin $code", 'email' => $email, 'password' => self::PASSWORD], $this->owner);
        $admin = $r['admin']->fresh();
        $this->secure($admin);

        return [$r['rehab']->fresh(), $admin->fresh()];
    }

    /** Past the forced password change, with a permanent 2FA code of 604827. */
    protected function secure(User $u): void
    {
        $u->forceFill(['must_change_password' => false, 'fixed_otp_hash' => Hash::make('604827')])->save();
    }

    protected function staff(Rehab $rehab, array $permissions, string $email, ?string $roleName = null): User
    {
        return app(CurrentRehab::class)->runAs($rehab, function () use ($rehab, $permissions, $email, $roleName) {
            $role = Role::create(['name' => $roleName ?? 'Role '.$email, 'guard_name' => 'web']);
            $role->syncPermissions($permissions);
            $u = User::query()->create(['rehab_id' => $rehab->id, 'staff_code' => 'X-'.substr(md5($email), 0, 8), 'name' => 'Staff '.$email, 'email' => $email,
                'phone' => '9800000000', 'designation' => 'Staff', 'joining_date' => '2026-01-01', 'password' => self::PASSWORD, 'must_change_password' => false, 'is_active' => true]);
            $u->assignRole($role);

            return $u->fresh();
        });
    }

    protected function as(User $u): static
    {
        $this->flushSession(); // a new person: do not reuse the previous one's session
        $this->app['auth']->forgetGuards();
        $this->actingAs($u->fresh(), 'web');

        return $this;
    }

    protected function patientData(array $over = []): array
    {
        return $over + [
            'full_name' => 'Test Patient', 'phone' => '9800000001', 'age' => 30, 'gender' => 'male',
            'responsible_name' => 'Guardian One', 'responsible_relationship' => 'Brother', 'responsible_phone' => '9800000002',
            'admission_date' => now()->subDays(20)->toDateString(), 'program' => 'four_months', 'category' => 'in_house',
        ];
    }

    protected function patient(User $by, array $over = []): Patient
    {
        $id = $this->as($by)->postJson('/api/patients', $this->patientData($over))->assertCreated()->json('data.id');

        return Patient::query()->withoutGlobalScopes()->findOrFail($id);
    }
}
