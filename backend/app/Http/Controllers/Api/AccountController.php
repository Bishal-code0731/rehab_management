<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountCharge;
use App\Models\AccountPayment;
use App\Models\Patient;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Patient Financial Management, as in the original system: search a patient, record treatment charges
 * and installment payments, and see the payment statement with the balance after every entry.
 * Entries are permanent. A payment can never exceed the remaining balance.
 */
class AccountController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $rows = Patient::query()
            ->select(['id', 'patient_code', 'full_name', 'phone', 'email', 'status', 'photo_path'])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('patient_code', 'like', self::like($q))->orWhere('full_name', 'like', self::like($q))->orWhere('phone', 'like', self::like($q))->orWhere('email', 'like', self::like($q))))
            ->selectSub(AccountCharge::query()->withoutGlobalScopes()->selectRaw('COALESCE(SUM(amount),0)')->whereColumn('patient_id', 'patients.id'), 'charged')
            ->selectSub(AccountPayment::query()->withoutGlobalScopes()->selectRaw('COALESCE(SUM(amount),0)')->whereColumn('patient_id', 'patients.id'), 'paid')
            ->orderByDesc('id')->limit($q === '' ? 15 : 30)->get()
            ->map(fn ($p) => [
                'id' => $p->id, 'patient_code' => $p->patient_code, 'full_name' => $p->full_name, 'phone' => $p->phone,
                'email' => $p->email, 'status' => $p->status,
                'photo_url' => $p->photo_path ? ('/api/patients/'.$p->id.'/photo') : null,
                'balance' => round((float) $p->charged - (float) $p->paid, 2),
            ]);

        return $this->ok($rows);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $patient = Patient::query()->with('currentAdmission:id,monthly_fee,category,program,admission_date')->findOrFail($id);
        $charges = $patient->charges()->with('creator:id,name')->get();
        $payments = $patient->payments()->with('receiver:id,name')->get();

        $rows = collect();
        foreach ($charges as $c) {
            $rows->push(['type' => 'charge', 'id' => $c->id, 'at' => $c->created_at, 'category' => $c->category,
                'label' => AccountCharge::CATEGORIES[$c->category] ?? $c->category,
                'period' => $c->billing_month?->format('Y-m'), 'description' => $c->description,
                'charge' => (float) $c->amount, 'payment' => 0.0, 'by' => $c->creator?->name]);
        }
        foreach ($payments as $p) {
            $rows->push(['type' => 'payment', 'id' => $p->id, 'at' => $p->received_at, 'category' => null,
                'label' => 'Payment ('.$p->method.')', 'period' => null,
                'description' => trim(($p->reference ? 'Ref: '.$p->reference.'. ' : '').($p->notes ?? '')),
                'charge' => 0.0, 'payment' => (float) $p->amount, 'by' => $p->receiver?->name]);
        }
        // Oldest first to compute the running balance (charges before payments at the same moment).
        $rows = $rows->sort(fn ($a, $b) => [$a['at'], $a['type'] === 'charge' ? 0 : 1, $a['id']] <=> [$b['at'], $b['type'] === 'charge' ? 0 : 1, $b['id']])->values();
        $balance = 0.0;
        $rows = $rows->map(function ($r) use (&$balance) {
            $balance = round($balance + $r['charge'] - $r['payment'], 2);

            return $r + ['balance' => $balance, 'at' => $r['at']?->toIso8601String()];
        });

        $charged = round($charges->sum(fn ($c) => (float) $c->amount), 2);
        $paid = round($payments->sum(fn ($p) => (float) $p->amount), 2);

        return $this->ok([
            'patient' => [
                'id' => $patient->id, 'patient_code' => $patient->patient_code, 'full_name' => $patient->full_name,
                'phone' => $patient->phone, 'email' => $patient->email, 'status' => $patient->status,
                'photo_url' => $patient->photo_path ? ('/api/patients/'.$patient->id.'/photo') : null,
                'monthly_fee' => $patient->currentAdmission?->monthly_fee !== null ? (float) $patient->currentAdmission->monthly_fee : null,
                'category' => $patient->currentAdmission?->category,
            ],
            'totals' => ['charged' => $charged, 'paid' => $paid, 'balance' => round($charged - $paid, 2)],
            'charged_months' => $charges->where('category', 'monthly_fee')->map(fn ($c) => $c->billing_month?->format('Y-m'))->filter()->values(),
            'transactions' => $rows->reverse()->values(), // newest first for display
            'categories' => AccountCharge::CATEGORIES,
            'methods' => AccountPayment::METHODS,
        ]);
    }

    public function storeCharge(Request $request, int $id): JsonResponse
    {
        $patient = Patient::query()->findOrFail($id);
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(AccountCharge::CATEGORIES))],
            'billing_month' => ['required_if:category,monthly_fee', 'nullable', 'date_format:Y-m'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'regex:/^\d+(\.\d{1,2})?$/'],
        ], [
            'billing_month.required_if' => 'Choose the month covered by this monthly fee.',
            'amount.regex' => 'Enter a positive amount with up to two decimal places.',
            'amount.gt' => 'Enter a positive amount with up to two decimal places.',
        ]);
        $key = $this->idempotencyKey($request);
        if ($key && ($existing = AccountCharge::query()->where('idempotency_key', $key)->first())) {
            return $this->ok($existing, 'Charge already recorded.');
        }
        $month = $data['category'] === 'monthly_fee' ? $data['billing_month'].'-01' : null;
        if ($month && $patient->charges()->where('category', 'monthly_fee')->whereDate('billing_month', $month)->exists()) {
            throw ValidationException::withMessages(['billing_month' => 'A monthly fee has already been recorded for that patient and month.']);
        }
        try {
            $charge = $patient->charges()->create([
                'category' => $data['category'], 'billing_month' => $month, 'description' => $data['description'],
                'amount' => $data['amount'], 'idempotency_key' => $key, 'created_by' => $request->user()->id,
            ]);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                // The same request sent twice at the same moment: give back the one that was saved.
                if ($key && ($existing = AccountCharge::query()->where('idempotency_key', $key)->first())) {
                    return $this->ok($existing, 'Charge already recorded.');
                }
                throw ValidationException::withMessages(['billing_month' => 'A monthly fee has already been recorded for that patient and month.']);
            }
            throw $e;
        }
        $this->audit->log('account_charge_added', 'Charge Rs. '.number_format((float) $data['amount'], 2).' ('.$data['category'].') for '.$patient->patient_code, $patient);

        return $this->created($charge, 'Charge recorded.');
    }

    public function storePayment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999', 'regex:/^\d+(\.\d{1,2})?$/'],
            'method' => ['required', Rule::in(AccountPayment::METHODS)],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'amount.regex' => 'Enter a positive payment amount with up to two decimal places.',
            'amount.gt' => 'Enter a positive payment amount with up to two decimal places.',
            'method.in' => 'Select a valid payment method.',
        ]);
        $key = $this->idempotencyKey($request);
        if ($key && ($existing = AccountPayment::query()->where('idempotency_key', $key)->first())) {
            return $this->ok($existing, 'Payment already recorded.');
        }
        $payment = DB::transaction(function () use ($id, $data, $key, $request) {
            $patient = Patient::query()->lockForUpdate()->findOrFail($id); // serialises payments for this patient
            if ($key && ($existing = AccountPayment::query()->where('idempotency_key', $key)->first())) {
                return $existing; // the same request arrived twice at once; the first one is saved by now
            }
            $balance = round((float) $patient->charges()->sum('amount') - (float) $patient->payments()->sum('amount'), 2);
            if (round((float) $data['amount'], 2) > $balance) {
                throw ValidationException::withMessages(['amount' => $balance > 0
                    ? 'Payment exceeds the remaining patient balance (Rs. '.number_format($balance, 2).').'
                    : 'This patient has no balance due. Record a charge first.']);
            }

            return $patient->payments()->create([
                'amount' => $data['amount'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null, 'idempotency_key' => $key, 'received_by' => $request->user()->id,
                'received_at' => now(),
            ]);
        });
        if (! $payment->wasRecentlyCreated) {
            return $this->ok($payment, 'Payment already recorded.');
        }
        $this->audit->log('account_payment_added', 'Payment Rs. '.number_format((float) $data['amount'], 2).' ('.$data['method'].') from patient #'.$id, $payment->patient);

        return $this->created($payment, 'Payment recorded.');
    }

    private function idempotencyKey(Request $request): ?string
    {
        $key = (string) $request->header('Idempotency-Key', '');

        return preg_match('/^[A-Za-z0-9-]{16,64}$/', $key) ? $key : null;
    }
}
