<?php

namespace Tests\Feature;

use Tests\TestCase;

class PlatformAndSafetyTest extends TestCase
{
    public function test_owner_creates_rehab_and_manages_subscription(): void
    {
        $id = $this->as($this->owner)->postJson('/api/platform/rehabs', ['name' => 'New Rehab', 'code' => 'nrw', 'admin_name' => 'Boss', 'admin_email' => 'boss@n.test', 'admin_password' => 'Boss#Pass2026', 'admin_password_confirmation' => 'Boss#Pass2026'])->assertCreated()->json('data.rehab.id');
        $u = "/api/platform/rehabs/$id";
        $sub = ['subscription_plan' => 'Yearly', 'subscription_fee' => 12000, 'subscription_starts_at' => now()->subDay()->toDateString(), 'subscription_expires_at' => now()->addYear()->toDateString()];
        $this->putJson("$u/subscription", ['subscription_expires_at' => now()->subYear()->toDateString()] + $sub)->assertStatus(422);
        $this->putJson("$u/subscription", $sub)->assertOk()->assertJsonPath('data.subscription.state', 'active');
        $this->putJson("$u/status", ['status' => 'suspended', 'type' => 'payment'])->assertOk()->assertJsonPath('data.subscription.state', 'on_hold');
        $this->putJson("$u/subscription", $sub + ['resume' => true])->assertOk()->assertJsonPath('data.subscription.state', 'active');
        foreach (['dashboard', 'rehabs', "rehabs/$id", 'staff', 'patients', 'audit', 'support', 'support/summary'] as $page) {
            $this->getJson("/api/platform/$page")->assertOk();
        }
    }

    public function test_owner_patient_view_has_no_medical_notes_or_money(): void
    {
        $p = $this->patient($this->adminA, ['medical_history' => 'SECRETNOTE', 'substance_history' => 'SECRETNOTE', 'intake_notes' => 'SECRETNOTE', 'monthly_fee' => 98765]);
        $body = $this->as($this->owner)->getJson("/api/platform/patients/{$p->id}")->assertOk()->getContent();
        $this->assertStringNotContainsString('SECRETNOTE', $body);
        $this->assertStringNotContainsString('98765', $body);
    }

    public function test_permanent_code_endpoint_handles_empty_and_easy_codes(): void
    {
        $u = "/api/platform/rehabs/{$this->rehabA->id}/admins/{$this->adminA->id}/fixed-otp";
        $this->as($this->owner)->putJson($u, ['code' => '111111'])->assertStatus(422);
        $this->putJson($u, ['code' => '740218'])->assertOk();
        $this->putJson($u, [])->assertOk();
        $this->assertNull($this->adminA->fresh()->fixed_otp_hash);
    }

    /** Odd input must give a clear answer, never a server error. */
    public function test_strange_input_never_breaks_the_server(): void
    {
        $p = $this->patient($this->adminA);
        $pages = ['patients', 'admissions', 'accounts/patients', 'expenses', 'expenses/export', 'staff', 'audit-logs', 'support', 'dashboard'];
        foreach ($pages as $page) {
            foreach (['q[]=x', 'program[]=x', 'category[]=x', 'status[]=x', 'referral[]=x', 'view[]=x', 'month[]=x', 'action[]=x', 'per_page=-5&page=-1', 'page=999999', 'per_page=abc', 'q=%25_%27%22%3B--', 'q='.str_repeat('a', 3000), 'q=%FF%FE', 'from=notadate&to=x', 'user_id[]=1'] as $qs) {
                $s = $this->as($this->adminA)->get("/api/$page?$qs")->getStatusCode();
                $this->assertLessThan(500, $s, "$page?".substr($qs, 0, 40));
            }
        }
        foreach (['rehabs', 'staff', 'patients', 'audit', 'support'] as $page) {
            foreach (['q[]=x', 'status[]=x', 'rehab_id[]=1', 'rehab_id=abc', 'priority[]=x', 'page=-1'] as $qs) {
                $this->assertLessThan(500, $this->as($this->owner)->get("/api/platform/$page?$qs")->getStatusCode(), "platform/$page?$qs");
            }
        }
        foreach ([['POST', 'patients'], ['PUT', "patients/{$p->id}"], ['POST', "patients/{$p->id}/discharge"], ['POST', "patients/{$p->id}/category"], ['POST', "accounts/patients/{$p->id}/charges"], ['POST', "accounts/patients/{$p->id}/payments"],
            ['POST', 'expenses'], ['POST', 'expenses/categories'], ['POST', 'staff'], ['POST', 'roles'], ['PUT', 'settings/general'], ['PUT', 'settings/branding'], ['POST', 'support'], ['PUT', 'profile'], ['PUT', 'profile/password']] as [$m, $url]) {
            $keys = ['full_name', 'phone', 'age', 'gender', 'dob_bs', 'local_level_code', 'admission_date', 'program', 'category', 'amount', 'method', 'description', 'billing_month', 'name', 'email', 'password', 'permissions', 'role', 'subject', 'body', 'files', 'discharge_date', 'discharge_type', 'smtp_password', 'referral_sources', 'idempotency_key', 'category_id', 'current_password', 'locale'];
            foreach ([[], array_fill_keys($keys, ['x' => ['y']]), array_fill_keys($keys, str_repeat('९', 9000)), array_fill_keys($keys, -1), array_fill_keys($keys, null)] as $body) {
                $this->assertLessThan(500, $this->as($this->adminA)->json($m, "/api/$url", $body)->status(), "$m $url");
            }
        }
    }

    public function test_responses_carry_security_headers(): void
    {
        $r = $this->as($this->adminA)->getJson('/api/auth/me');
        $r->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-RateLimit-Limit');
        $this->assertNotNull($r->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('max-age', (string) $this->getJson('https://localhost/api/auth/me')->headers->get('Strict-Transport-Security'));
    }

    public function test_mail_server_cannot_point_inside_our_network(): void
    {
        $base = ['staff_id_prefix' => 'ST', 'staff_id_start' => 1, 'patient_code_start' => 100001, 'smtp_enabled' => true, 'smtp_encryption' => 'tls', 'smtp_port' => 587, 'smtp_from_email' => 'a@b.test'];
        foreach (['127.0.0.1', 'localhost', '10.0.0.5', '169.254.169.254', '192.168.1.1', 'http://x'] as $host) {
            $this->as($this->adminA)->putJson('/api/settings/general', $base + ['smtp_host' => $host])->assertStatus(422);
        }
        $this->putJson('/api/settings/general', ['smtp_port' => 3306] + $base + ['smtp_host' => '8.8.8.8'])->assertStatus(422);
        $this->putJson('/api/settings/general', $base + ['smtp_host' => '8.8.8.8'])->assertOk();
    }

    public function test_each_limited_action_has_its_own_counter(): void
    {
        $p = $this->patient($this->adminA);
        for ($i = 0; $i < 12; $i++) {
            $this->postJson("/api/accounts/patients/{$p->id}/charges", []);
        }
        $ticket = ['subject' => 'Printer problem', 'category' => 'technical', 'priority' => 'high', 'body' => 'The form does not print.'];
        $this->postJson('/api/support', $ticket)->assertCreated();
        foreach (range(1, 9) as $i) {
            $this->postJson('/api/support', $ticket);
        }
        $this->postJson('/api/support', $ticket)->assertStatus(429)->assertJsonPath('message', 'Too many tries in a short time. Please wait a minute and try again.');
    }

    public function test_settings_never_reveal_the_mail_password(): void
    {
        $this->as($this->adminA)->putJson('/api/settings/general', ['staff_id_prefix' => 'ST', 'staff_id_start' => 1, 'patient_code_start' => 100001, 'smtp_enabled' => false, 'smtp_encryption' => 'tls', 'smtp_password' => 'abcd efgh ijkl mnop'])->assertOk();
        $body = $this->getJson('/api/settings')->assertOk()->getContent();
        $this->assertStringNotContainsString('abcdefgh', $body);
        $this->assertDatabaseMissing('rehab_settings', ['value' => 'abcdefghijklmnop']);
    }
}
