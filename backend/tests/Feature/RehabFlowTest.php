<?php

namespace Tests\Feature;

use App\Models\Admission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RehabFlowTest extends TestCase
{
    public function test_register_discharge_edit_and_return(): void
    {
        $p = $this->patient($this->adminA);
        $this->assertSame('AAA-100001', $p->patient_code);
        $adm = $p->current_admission_id;
        $d = ['discharge_date' => now()->toDateString(), 'discharge_type' => 'completed', 'discharge_reason' => 'Finished'];
        $this->as($this->adminA)->postJson("/api/patients/{$p->id}/discharge", ['discharge_date' => now()->subDays(40)->toDateString()] + $d)->assertStatus(422);
        $this->postJson("/api/patients/{$p->id}/discharge", ['discharge_date' => now()->addDay()->toDateString()] + $d)->assertStatus(422);
        $this->postJson("/api/patients/{$p->id}/discharge", ['follow_up_date' => now()->subDay()->toDateString()] + $d)->assertStatus(422);
        $this->postJson("/api/patients/{$p->id}/discharge", $d + ['handed_over_to' => 'Guardian One'])->assertOk();
        $this->postJson("/api/patients/{$p->id}/discharge", $d)->assertStatus(422);
        $this->putJson("/api/patients/{$p->id}/admissions/$adm/discharge", ['discharge_type' => 'completed', 'discharge_reason' => 'Finished well'])->assertOk();
        $back = ['admission_date' => now()->toDateString(), 'program' => 'custom', 'custom_days' => 10, 'category' => 'in_house'];
        $this->postJson("/api/patients/{$p->id}/readmit", ['admission_date' => now()->subDays(5)->toDateString()] + $back)->assertStatus(422);
        $this->postJson("/api/patients/{$p->id}/readmit", $back)->assertOk();
        $this->postJson("/api/patients/{$p->id}/readmit", $back)->assertStatus(422);
        $this->assertSame([1, 2], Admission::query()->withoutGlobalScopes()->where('patient_id', $p->id)->orderBy('id')->pluck('treatment_number')->all());
        // Editing a returning treatment must not move it before the previous discharge.
        $this->putJson("/api/patients/{$p->id}", $this->patientData(['admission_date' => now()->subDays(10)->toDateString()]))->assertStatus(422);
    }

    public function test_the_database_itself_refuses_a_duplicate_treatment_number(): void
    {
        $p = $this->patient($this->adminA);
        $row = (array) DB::table('admissions')->where('patient_id', $p->id)->first();
        unset($row['id']);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('admissions')->insert($row);
    }

    public function test_loosely_written_dates_are_refused(): void
    {
        foreach (['tomorrow', '2026-1-5', '01/02/2026'] as $bad) {
            $this->as($this->adminA)->postJson('/api/patients', $this->patientData(['admission_date' => $bad]))->assertStatus(422);
        }
        $this->postJson('/api/patients', $this->patientData(['phone' => 'not a phone']))->assertStatus(422);
        $this->postJson('/api/patients', $this->patientData(['phone' => '+977 98-0000 0001']))->assertCreated();
    }

    public function test_category_only_moves_forward_and_upgrades_by_itself(): void
    {
        $p = $this->patient($this->adminA, ['program' => 'custom', 'custom_days' => 5]);
        $this->as($this->adminA)->getJson("/api/patients/{$p->id}")->assertOk()->assertJsonPath('data.current_admission.category', 'out_house');
        $this->postJson("/api/patients/{$p->id}/category", ['category' => 'in_house'])->assertStatus(422);
        $this->postJson("/api/patients/{$p->id}/category", ['category' => 'volunteer_staff'])->assertOk();
    }

    public function test_repeated_submit_creates_one_patient(): void
    {
        $body = $this->patientData(['idempotency_key' => 'same-key-0001-0001']);
        $a = $this->as($this->adminA)->postJson('/api/patients', $body)->json('data.id');
        $b = $this->postJson('/api/patients', $body)->json('data.id');
        $this->assertSame($a, $b);
        $this->assertSame(1, DB::table('patients')->count());
    }

    public function test_ledger_rules(): void
    {
        $p = $this->patient($this->adminA);
        $c = "/api/accounts/patients/{$p->id}/charges";
        $pay = "/api/accounts/patients/{$p->id}/payments";
        $this->as($this->adminA)->postJson($pay, ['amount' => 1, 'method' => 'Cash'])->assertStatus(422);
        $fee = ['category' => 'monthly_fee', 'billing_month' => now()->format('Y-m'), 'description' => 'Fee', 'amount' => '15000.50'];
        $this->postJson($c, $fee)->assertCreated();
        $this->postJson($c, $fee)->assertStatus(422);
        foreach (['-5', '0', '1.234', 'abc', '1e5'] as $bad) {
            $this->postJson($c, ['category' => 'other_charge', 'description' => 'x', 'amount' => $bad])->assertStatus(422)->assertJsonStructure(['errors' => ['amount']]);
        }
        $this->postJson($pay, ['amount' => '15000.51', 'method' => 'Cash'])->assertStatus(422);
        $h = ['Idempotency-Key' => 'pay-key-0123456789'];
        $this->postJson($pay, ['amount' => '5000', 'method' => 'Cash'], $h)->assertCreated();
        $this->postJson($pay, ['amount' => '5000', 'method' => 'Cash'], $h)->assertOk();
        $this->getJson("/api/accounts/patients/{$p->id}")->assertJsonPath('data.totals.balance', 10000.5);
        $this->deleteJson("/api/patients/{$p->id}")->assertStatus(422);
    }

    public function test_expenses_and_export(): void
    {
        $cat = $this->as($this->adminA)->getJson('/api/expenses')->assertOk()->json('data.categories.0.id');
        $this->postJson('/api/expenses', ['category_id' => $cat, 'description' => '=1+1', 'amount' => 250])->assertCreated();
        $csv = $this->get('/api/expenses/export')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=1+1", $csv);
        $other = $this->as($this->adminB)->getJson('/api/expenses')->json('data.categories.0.id');
        $this->as($this->adminA)->postJson('/api/expenses', ['category_id' => $other, 'description' => 'x', 'amount' => 5])->assertStatus(422);
        $this->postJson('/api/expenses/categories', ['name' => 'Garden'])->assertCreated();
        $this->postJson('/api/expenses/categories', ['name' => ' garden '])->assertStatus(422);
    }

    public function test_files_are_checked_and_private(): void
    {
        Storage::fake('local');
        $p = $this->patient($this->adminA);
        $up = fn ($cat, $files) => $this->as($this->adminA)->postJson("/api/patients/{$p->id}/documents", ['category' => $cat, 'files' => $files]);
        $up('admission_form', [UploadedFile::fake()->create('a.pdf', 100, 'application/pdf')])->assertCreated();
        // Real files, so the content is inspected and not only the name.
        $real = function (string $name, string $content) {
            $path = tempnam(sys_get_temp_dir(), 'rms');
            file_put_contents($path, $content);

            return new UploadedFile($path, $name, null, null, true);
        };
        $up('admission_form', [$real('evil.php', '<?php echo 1;')])->assertStatus(422);
        $up('admission_form', [$real('evil.pdf', '<html><script>1</script></html>')])->assertStatus(422);
        $up('patient_gallery', [UploadedFile::fake()->create('a.pdf', 100, 'application/pdf')])->assertStatus(422);
        $up('admission_form', array_map(fn ($i) => UploadedFile::fake()->image("$i.png"), range(1, 11)))->assertStatus(422);
        $up('unknown', [UploadedFile::fake()->image('a.png')])->assertStatus(422);
    }

    public function test_staff_life_cycle(): void
    {
        $role = $this->as($this->adminA)->postJson('/api/roles', ['name' => 'Nurse', 'permissions' => ['patients.view']])->json('data.id');
        $body = ['name' => 'New Nurse', 'email' => 'nurse@a.test', 'phone' => '9811111111', 'designation' => 'Nurse', 'joining_date' => '2026-01-01', 'role' => 'Nurse', 'password' => 'Temp#Nurse2026', 'password_confirmation' => 'Temp#Nurse2026'];
        $id = $this->postJson('/api/staff', $body)->assertCreated()->json('data.id');
        $this->postJson('/api/staff', $body)->assertStatus(422);
        $this->postJson('/api/staff', ['email' => 'weak@a.test', 'password' => 'weak', 'password_confirmation' => 'weak'] + $body)->assertStatus(422);
        $this->deleteJson("/api/roles/$role")->assertStatus(422);
        unset($body['password'], $body['password_confirmation']);
        $this->putJson("/api/staff/$id", ['is_active' => false] + $body)->assertOk();
    }

    public function test_dashboard_hides_money_without_permission(): void
    {
        $u = $this->staff($this->rehabA, ['patients.view'], 'v@a.test');
        $this->as($u)->getJson('/api/dashboard')->assertOk()->assertJsonPath('data.cards.total_fee_collection', null)->assertJsonPath('data.monthly.expenses', null);
        $this->as($this->adminA)->getJson('/api/dashboard')->assertOk()->assertJsonPath('data.cards.total_expenses', 0);
    }

    public function test_support_ticket_conversation(): void
    {
        $s = $this->staff($this->rehabA, [], 's@a.test');
        $body = ['subject' => 'Printer problem', 'category' => 'technical', 'priority' => 'high', 'body' => 'The form does not print.', 'idempotency_key' => 'ticket-key-1'];
        $id = $this->as($s)->postJson('/api/support', $body)->assertCreated()->json('data.id');
        $this->assertSame($id, $this->postJson('/api/support', $body)->json('data.id'));
        $this->as($this->adminB)->getJson("/api/support/$id")->assertNotFound();
        $this->as($this->owner)->postJson("/api/platform/support/$id/reply", ['body' => 'Try again please'])->assertOk();
        $this->assertSame(1, $this->as($s)->getJson('/api/support/unread')->json('data.count'));
        $this->getJson("/api/support/$id")->assertOk()->assertJsonCount(2, 'data.messages');
        $this->postJson("/api/support/$id/close")->assertOk();
        $this->postJson("/api/support/$id/reply", ['body' => 'Hello again'])->assertStatus(422);
    }
}
