<?php

namespace Tests\Feature;

use App\Support\CurrentRehab;
use App\Support\Permissions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Who may see and do what: rehab separation, permissions, and no way to raise your own access. */
class AccessTest extends TestCase
{
    public function test_every_api_route_except_sign_in_needs_a_session(): void
    {
        $open = ['api/auth/login', 'api/auth/two-factor', 'api/auth/forgot-password', 'api/auth/reset-password'];
        $n = 0;
        foreach (Route::getRoutes() as $r) {
            if (! str_starts_with($r->uri(), 'api/') || in_array($r->uri(), $open, true)) {
                continue;
            }
            $uri = preg_replace('/\{kind\}/', 'logo', $r->uri());
            $uri = preg_replace('/\{[^}]+\}/', '1', $uri);
            $this->json(array_values(array_diff($r->methods(), ['HEAD']))[0], '/'.$uri)->assertUnauthorized();
            $n++;
        }
        $this->assertGreaterThan(70, $n);
    }

    public function test_rehab_and_platform_areas_are_separate(): void
    {
        $this->as($this->adminA)->getJson('/api/platform/rehabs')->assertForbidden();
        $this->as($this->adminA)->getJson("/api/platform/rehabs/{$this->rehabB->id}")->assertForbidden();
        $this->as($this->adminA)->putJson("/api/platform/rehabs/{$this->rehabA->id}/subscription", [])->assertForbidden();
        $this->as($this->owner)->getJson('/api/patients')->assertForbidden();
    }

    public function test_one_rehab_can_never_reach_another(): void
    {
        Storage::fake('local');
        $p = $this->patient($this->adminA);
        $doc = $this->as($this->adminA)->postJson("/api/patients/{$p->id}/documents", ['category' => 'medical_report', 'files' => [UploadedFile::fake()->image('a.png')]])->assertCreated()->json('data.0.id');
        $s = $this->staff($this->rehabA, [], 's@a.test');
        $adm = $p->current_admission_id;

        foreach ([['GET', "patients/{$p->id}"], ['PUT', "patients/{$p->id}"], ['DELETE', "patients/{$p->id}"], ['POST', "patients/{$p->id}/discharge"],
            ['PUT', "patients/{$p->id}/admissions/$adm/discharge"], ['POST', "patients/{$p->id}/readmit"], ['POST', "patients/{$p->id}/category"], ['GET', "patients/{$p->id}/documents"],
            ['GET', "documents/$doc"], ['DELETE', "documents/$doc"], ['GET', "accounts/patients/{$p->id}"], ['GET', "staff/{$s->id}"], ['PUT', "staff/{$s->id}/password"]] as [$m, $u]) {
            $this->as($this->adminB)->json($m, '/api/'.$u)->assertNotFound();
        }
        $this->as($this->adminB)->postJson("/api/accounts/patients/{$p->id}/payments", ['amount' => 1, 'method' => 'Cash'])->assertNotFound();
        $this->assertSame(0, $this->as($this->adminB)->getJson('/api/patients')->json('meta.total'));
        $this->as($this->adminB)->postJson('/api/patients', $this->patientData(['assigned_staff_id' => $s->id]))->assertStatus(422);
        $this->as($this->owner)->putJson("/api/platform/rehabs/{$this->rehabB->id}/admins/{$this->adminA->id}/fixed-otp", ['code' => '583920'])->assertNotFound();
    }

    public function test_each_permission_opens_only_its_own_area(): void
    {
        $p = $this->patient($this->adminA);
        $areas = [
            'patients.view' => ['patients', "patients/{$p->id}", 'admissions'], 'accounts.view' => ['accounts/patients', "accounts/patients/{$p->id}"],
            'expenses.view' => ['expenses'], 'staff.manage' => ['staff'], 'settings.manage' => ['settings'], 'audit.view' => ['audit-logs'],
        ];
        foreach ($areas as $perm => $allowed) {
            $u = $this->staff($this->rehabA, [$perm], str_replace('.', '', $perm).'@a.test');
            foreach ($areas as $urls) {
                foreach ($urls as $url) {
                    $expected = in_array($url, $allowed, true) ? 200 : 403;
                    $this->assertSame($expected, $this->as($u)->getJson('/api/'.$url)->status(), "$perm -> $url");
                }
            }
        }
        $viewer = $this->staff($this->rehabA, ['patients.view', 'accounts.view', 'expenses.view'], 'viewer@a.test');
        $this->as($viewer)->postJson('/api/patients', $this->patientData())->assertForbidden();
        $this->as($viewer)->postJson("/api/accounts/patients/{$p->id}/charges", [])->assertForbidden();
        $this->as($viewer)->postJson('/api/expenses', [])->assertForbidden();
        $this->as($viewer)->deleteJson("/api/patients/{$p->id}")->assertForbidden();
        $this->as($viewer)->getJson("/api/patients/{$p->id}")->assertOk();
    }

    public function test_role_manager_cannot_raise_own_access(): void
    {
        $u = $this->staff($this->rehabA, ['roles.manage'], 'roles@a.test', 'Role Keeper');
        $roleId = app(CurrentRehab::class)->runAs($this->rehabA, fn () => $u->roles()->first()->id);
        $this->as($u)->putJson("/api/roles/$roleId", ['name' => 'Role Keeper', 'permissions' => Permissions::all()])->assertStatus(422);
        $this->as($u)->postJson('/api/roles', ['name' => 'Super', 'permissions' => ['accounts.manage']])->assertStatus(422);
        $this->as($u)->getJson('/api/accounts/patients')->assertForbidden();
        $this->as($this->adminA)->postJson('/api/roles', ['name' => 'Cashier', 'permissions' => ['accounts.view', 'accounts.manage']])->assertCreated();
    }

    public function test_staff_manager_cannot_take_over_someone_with_more_access(): void
    {
        $hr = $this->staff($this->rehabA, ['staff.manage'], 'hr@a.test', 'HR');
        $cashier = $this->staff($this->rehabA, ['accounts.manage'], 'cash@a.test', 'Cashier');
        $second = $this->staff($this->rehabA, [], 'two@a.test');
        app(CurrentRehab::class)->runAs($this->rehabA, fn () => $second->syncRoles([Permissions::REHAB_ADMIN_ROLE]));
        $pw = ['password' => 'Stolen#Pass2026', 'password_confirmation' => 'Stolen#Pass2026'];
        $edit = fn ($email) => ['name' => 'Changed', 'email' => $email, 'phone' => '9800000000', 'designation' => 'x', 'joining_date' => '2026-01-01', 'role' => 'HR', 'is_active' => true];

        $this->as($hr)->putJson("/api/staff/{$this->adminA->id}/password", $pw)->assertForbidden();
        $this->as($hr)->putJson("/api/staff/{$cashier->id}/password", $pw)->assertForbidden();
        $this->as($hr)->putJson("/api/staff/{$this->adminA->id}", $edit('evil@a.test'))->assertForbidden();
        $this->as($hr)->putJson("/api/staff/{$cashier->id}", $edit('evil2@a.test'))->assertForbidden();
        $this->assertSame('admin@a.test', $this->adminA->fresh()->email);
        $peer = $this->staff($this->rehabA, [], 'peer@a.test');
        $this->as($hr)->putJson("/api/staff/{$peer->id}/password", $pw)->assertOk();
    }

    public function test_the_last_admin_cannot_be_removed(): void
    {
        $this->staff($this->rehabA, [], 'x@a.test', 'Helper');
        $this->as($this->adminA)->putJson("/api/staff/{$this->adminA->id}", ['name' => 'Admin', 'email' => 'admin@a.test', 'phone' => '9800000000', 'designation' => 'x', 'joining_date' => '2026-01-01', 'role' => 'Helper', 'is_active' => true])->assertStatus(422);
    }
}
