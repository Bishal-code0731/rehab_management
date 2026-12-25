<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\PlatformAuditLog;
use App\Models\Rehab;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PasswordPolicy;
use App\Services\RehabProvisioner;
use App\Services\TwoFactorService;
use App\Support\CurrentRehab;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Platform owner area. Platform admins manage rehabs (create, edit, suspend, subscription) and each rehab's
 * admin login. Staff and patient directories live in DirectoryController (read-only, no clinical notes or money).
 */
class RehabController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function dashboard(): JsonResponse
    {
        $rehabs = Rehab::query()->orderBy('name')->get();
        $states = $rehabs->map(fn (Rehab $r) => $r->subscriptionState())->countBy();

        return $this->ok([
            'rehabs_total' => $rehabs->count(),
            'rehabs_active' => $rehabs->where('status', 'active')->count(),
            'rehabs_suspended' => $rehabs->where('status', 'suspended')->count(),
            'staff_total' => User::query()->whereNotNull('rehab_id')->where('is_platform_admin', false)->where('is_active', true)->count(),
            'patients_total' => Patient::query()->withoutGlobalScope('rehab')->count(),
            'subscriptions' => [
                'active' => (int) ($states['active'] ?? 0),
                'expiring_soon' => (int) ($states['expiring_soon'] ?? 0),
                'payment_due' => (int) ($states['payment_due'] ?? 0),
                'expired' => (int) ($states['expired'] ?? 0),
                'on_hold' => (int) ($states['on_hold'] ?? 0),
                'suspended' => (int) ($states['suspended'] ?? 0),
                'not_set' => (int) ($states['not_set'] ?? 0),
                'expiring_soon_days' => Rehab::EXPIRING_SOON_DAYS,
            ],
            // Every rehab's subscription, the ones needing attention first.
            'subscription_list' => $rehabs
                ->map(fn (Rehab $r) => ['id' => $r->id, 'name' => $r->name, 'code' => $r->code, 'status' => $r->status, 'subscription' => $r->subscriptionSummary()])
                ->sortBy(fn ($r) => [array_search($r['subscription']['state'], ['expired', 'payment_due', 'on_hold', 'suspended', 'expiring_soon', 'not_set', 'active'], true), $r['subscription']['expires_at'] ?? '9999'])
                ->values(),
            'recent_rehabs' => Rehab::query()->latest()->limit(5)->get(['id', 'name', 'code', 'status', 'created_at']),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $rehabs = Rehab::query()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('name', 'like', self::like($q))->orWhere('code', 'like', self::like($q))->orWhere('email', 'like', self::like($q))))
            ->when(in_array($request->query('status'), ['active', 'suspended'], true), fn ($query) => $query->where('status', $request->query('status')))
            ->withCount(['users as staff_count' => fn ($w) => $w->where('is_active', true)])
            ->orderBy('name')
            ->paginate($this->perPage());

        $patientCounts = Patient::query()->withoutGlobalScope('rehab')
            ->selectRaw('rehab_id, COUNT(*) as total, SUM(status = "in_treatment") as active')
            ->whereIn('rehab_id', collect($rehabs->items())->pluck('id'))->groupBy('rehab_id')->get()->keyBy('rehab_id');

        return $this->paginated($rehabs, fn (Rehab $r) => $r->toArray() + [
            'subscription' => $r->subscriptionSummary(),
            'patients_total' => (int) ($patientCounts[$r->id]->total ?? 0),
            'patients_in_treatment' => (int) ($patientCounts[$r->id]->active ?? 0),
        ]);
    }

    public function store(Request $request, RehabProvisioner $provisioner): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'name_ne' => ['nullable', 'string', 'max:160'],
            'code' => ['required', 'string', 'regex:/^[A-Za-z]{2,6}$/', Rule::unique('rehabs', 'code')],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'pan_vat_number' => ['nullable', 'string', 'max:30'],
            'admin_name' => ['required', 'string', 'min:2', 'max:150'],
            'admin_email' => ['required', 'email', 'max:160', Rule::unique('users', 'email')],
            'admin_phone' => ['nullable', 'string', 'max:40'],
            'admin_password' => ['required', 'confirmed', PasswordPolicy::rule()],
        ], [
            'code.regex' => 'Rehab code must be 2–6 letters (e.g. ATR).',
            'code.unique' => 'That rehab code is already used by another rehab.',
            'admin_email.unique' => 'That email is already used by another account on the platform.',
        ]);
        $data['code'] = strtoupper($data['code']);

        $result = $provisioner->create(
            collect($data)->only(['name', 'name_ne', 'code', 'email', 'phone', 'address', 'pan_vat_number'])->all(),
            ['name' => $data['admin_name'], 'email' => $data['admin_email'], 'phone' => $data['admin_phone'] ?? null, 'password' => $data['admin_password']],
            $request->user(),
        );
        $this->audit->log('rehab_created', 'Created rehab '.$result['rehab']->name.' with admin '.$result['admin']->email, $result['rehab'], ['rehab_id' => $result['rehab']->id]);

        return $this->created(['rehab' => $result['rehab'], 'admin' => $result['admin']->only(['id', 'name', 'email', 'staff_code'])], 'Rehab created. The admin must change the temporary password and set up two-factor authentication at first sign-in.');
    }

    public function show(Rehab $rehab): JsonResponse
    {
        // The spatie `roles` relation is filtered by the current team, which the platform area has none of,
        // so match the rehab's admin role through the pivot table directly.
        $adminRoleId = DB::table('roles')->where('rehab_id', $rehab->id)->where('name', Permissions::REHAB_ADMIN_ROLE)->value('id');
        $adminIds = DB::table('model_has_roles')->where('role_id', $adminRoleId)->where('rehab_id', $rehab->id)
            ->where('model_type', User::class)->pluck('model_id');
        $admins = User::query()->where('rehab_id', $rehab->id)->whereIn('id', $adminIds)
            ->get(['id', 'name', 'email', 'staff_code', 'is_active', 'last_login_at', 'two_factor_confirmed_at', 'fixed_otp_hash', 'locked_until'])
            ->map(fn (User $a) => $a->only(['id', 'name', 'email', 'staff_code', 'is_active', 'last_login_at', 'two_factor_confirmed_at', 'locked_until']) + ['fixed_code_set' => $a->fixed_otp_hash !== null]);

        return $this->ok($rehab->toArray() + [
            'subscription' => $rehab->subscriptionSummary(),
            'admins' => $admins,
            'staff_count' => User::query()->where('rehab_id', $rehab->id)->where('is_active', true)->count(),
            'patients_total' => Patient::query()->withoutGlobalScope('rehab')->where('rehab_id', $rehab->id)->count(),
            'patients_in_treatment' => Patient::query()->withoutGlobalScope('rehab')->where('rehab_id', $rehab->id)->where('status', 'in_treatment')->count(),
        ]);
    }

    public function update(Request $request, Rehab $rehab): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'name_ne' => ['nullable', 'string', 'max:160'],
            'email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'pan_vat_number' => ['nullable', 'string', 'max:30'],
        ]);
        $rehab->fill($data)->save();
        $this->audit->log('rehab_updated', 'Updated rehab '.$rehab->name, $rehab, ['rehab_id' => $rehab->id, 'changes' => $this->audit->changes($rehab)]);

        return $this->ok($rehab, 'Rehab details saved.');
    }

    /** Records the rehab's software subscription (plan, fee, start, next payment due, expiry). */
    public function updateSubscription(Request $request, Rehab $rehab): JsonResponse
    {
        $data = $request->validate([
            'subscription_plan' => ['required', 'string', 'min:2', 'max:60'],
            'subscription_fee' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'subscription_starts_at' => ['required', 'date'],
            'subscription_expires_at' => ['required', 'date', 'after:subscription_starts_at'],
            'subscription_due_at' => ['nullable', 'date', 'after_or_equal:subscription_starts_at', 'before_or_equal:subscription_expires_at'],
            'subscription_notes' => ['nullable', 'string', 'max:255'],
            'resume' => ['sometimes', 'boolean'],
        ], [
            'subscription_expires_at.after' => 'Expiry must be after the start date.',
            'subscription_due_at.after_or_equal' => 'Payment due date cannot be before the start date.',
            'subscription_due_at.before_or_equal' => 'Payment due date cannot be after the expiry date.',
        ]);
        $resume = (bool) ($data['resume'] ?? false);
        unset($data['resume']);
        $rehab->fill($data)->save();
        $resumed = false;
        if ($resume && $rehab->isOnPaymentHold() && $rehab->subscription_expires_at?->isFuture()) {
            $this->resume($rehab, 'Resumed after subscription renewal');
            $resumed = true;
        }
        $this->audit->log('rehab_subscription_updated', 'Updated subscription of '.$rehab->name.' (expires '.$rehab->subscription_expires_at?->format('Y-m-d H:i').')', $rehab, ['rehab_id' => $rehab->id, 'changes' => $this->audit->changes($rehab)]);

        return $this->ok($this->withSubscription($rehab), $resumed ? 'Subscription saved and access resumed.' : 'Subscription saved.');
    }

    /**
     * Switch a rehab off or back on. type "payment" is a temporary hold until the subscription is paid; "other" is a
     * normal suspension with a reason. Either way staff are signed out and cannot sign in; no data is touched.
     */
    public function setStatus(Request $request, Rehab $rehab): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:active,suspended'],
            'type' => ['required_if:status,suspended', 'nullable', Rule::in(Rehab::SUSPENSION_TYPES)],
            'reason' => ['required_if:type,other', 'nullable', 'string', 'max:255'],
        ], ['reason.required_if' => 'Give a reason for the suspension.']);

        if ($data['status'] === 'suspended') {
            $type = $data['type'];
            $reason = $type === 'payment' ? (trim((string) ($data['reason'] ?? '')) ?: 'Subscription payment pending') : $data['reason'];
            $rehab->forceFill(['status' => 'suspended', 'suspension_type' => $type, 'suspended_reason' => $reason, 'suspended_at' => now()])->save();
            DB::table('sessions')->whereIn('user_id', User::query()->where('rehab_id', $rehab->id)->pluck('id'))->delete();
            $this->audit->log($type === 'payment' ? 'rehab_on_hold' : 'rehab_suspended',
                ($type === 'payment' ? 'Put on hold until paid: ' : 'Suspended: ').$rehab->name.' — '.$reason, $rehab, ['rehab_id' => $rehab->id]);

            return $this->ok($this->withSubscription($rehab), $type === 'payment'
                ? 'Rehab put on hold until the subscription is paid. Its staff have been signed out.'
                : 'Rehab suspended. Its staff have been signed out.');
        }

        $this->resume($rehab, 'Resumed');

        return $this->ok($this->withSubscription($rehab), 'Access resumed. Staff can sign in again.');
    }

    private function resume(Rehab $rehab, string $why): void
    {
        $wasHold = $rehab->isOnPaymentHold();
        $rehab->forceFill(['status' => 'active', 'suspension_type' => null, 'suspended_reason' => null, 'suspended_at' => null])->save();
        $this->audit->log('rehab_active', $why.': '.$rehab->name.($wasHold ? ' (payment hold lifted)' : ''), $rehab, ['rehab_id' => $rehab->id]);
    }

    private function withSubscription(Rehab $rehab): array
    {
        return $rehab->toArray() + ['subscription' => $rehab->subscriptionSummary()];
    }

    /** Set (or remove with code = null) a permanent 6-digit sign-in code for a rehab admin. */
    public function setFixedOtp(Request $request, Rehab $rehab, User $user): JsonResponse
    {
        abort_unless($user->rehab_id === $rehab->id && app(CurrentRehab::class)->runAs($rehab, fn () => $user->isRehabAdmin()), 404);
        $data = $request->validate(['code' => ['nullable', 'digits:6', fn ($a, $v, $fail) => TwoFactorService::isEasyCode((string) $v) && $fail('Choose a code that is harder to guess.')]],
            ['code.digits' => 'The code must be exactly 6 digits.']) + ['code' => null];
        $user->forceFill(['fixed_otp_hash' => $data['code'] ? Hash::make($data['code']) : null])->save();
        $this->audit->log($data['code'] ? 'admin_fixed_otp_set' : 'admin_fixed_otp_removed', ($data['code'] ? 'Set' : 'Removed').' permanent 2FA code for '.$user->email, $user, ['rehab_id' => $rehab->id]);

        return $this->ok(null, $data['code'] ? 'Permanent 2FA code saved for '.$user->name.'.' : 'Permanent 2FA code removed.');
    }

    /** Helps a rehab whose admin is locked out: sets a temporary password (must be changed) and clears 2FA/lock. */
    public function resetAdmin(Request $request, Rehab $rehab, User $user): JsonResponse
    {
        abort_unless($user->rehab_id === $rehab->id && app(CurrentRehab::class)->runAs($rehab, fn () => $user->isRehabAdmin()), 404);
        $data = $request->validate(['password' => ['required', 'confirmed', PasswordPolicy::rule()]]);
        $user->forceFill([
            'password' => $data['password'], 'must_change_password' => true, 'failed_login_attempts' => 0, 'locked_until' => null,
            'two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'fixed_otp_hash' => null, 'is_active' => true,
            'remember_token' => Str::random(60),
        ])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        $this->audit->log('rehab_admin_reset', 'Reset sign-in for '.$user->email.' ('.$rehab->name.')', $user, ['rehab_id' => $rehab->id]);

        return $this->ok(null, 'Temporary password set. They must change it and set up two-factor again at next sign-in.');
    }

    public function audit(Request $request): JsonResponse
    {
        $logs = PlatformAuditLog::query()->with(['user:id,name,email', 'rehab:id,name,code'])
            ->whereHas('user', fn ($q) => $q->where('is_platform_admin', true))
            ->latest('id')->paginate($this->perPage());

        return $this->paginated($logs);
    }
}
