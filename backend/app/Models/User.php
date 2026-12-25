<?php

namespace App\Models;

use App\Support\CurrentRehab;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Traits\HasRoles;

/**
 * Users live in one table: platform admins (is_platform_admin, rehab_id null) and staff (rehab_id set).
 * Email is unique across the whole platform, so the email alone tells login which rehab a person belongs to.
 * Staff queries in rehab screens always go through User::staff(), which filters by the current rehab.
 */
class User extends Authenticatable
{
    use HasRoles, Notifiable, SoftDeletes;

    protected string $guard_name = 'web';

    protected $fillable = [
        'rehab_id', 'is_platform_admin', 'staff_code', 'name', 'email', 'phone', 'designation', 'joining_date',
        'province', 'district', 'local_level_code', 'ward_number', 'tole', 'photo_path', 'is_active',
        'password', 'must_change_password', 'locale', 'notify_new_patient', 'created_by',
    ];

    protected $hidden = ['fixed_otp_hash',
        'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'notify_new_patient' => 'boolean',
            'joining_date' => 'date:Y-m-d',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function rehab(): BelongsTo
    {
        return $this->belongsTo(Rehab::class);
    }

    public function documents(): MorphMany
    {
        return $this->morphMany(Document::class, 'documentable');
    }

    /** Staff of the current rehab only. */
    public static function staff()
    {
        $rehabId = app(CurrentRehab::class)->id();

        return static::query()->where('is_platform_admin', false)
            ->when($rehabId === null, fn ($q) => $q->whereRaw('1 = 0'), fn ($q) => $q->where('rehab_id', $rehabId));
    }

    public function isRehabAdmin(): bool
    {
        // Asked directly in the database: hasRole() only sees roles while a rehab is "current", which is not the case
        // on profile and platform pages, and a wrong "no" there would switch off the two-factor rule for admins.
        return ! $this->is_platform_admin && $this->rehab_id !== null && DB::table('model_has_roles as m')
            ->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.model_type', self::class)->where('m.model_id', $this->id)->where('m.rehab_id', $this->rehab_id)
            ->where('r.rehab_id', $this->rehab_id)->where('r.name', Permissions::REHAB_ADMIN_ROLE)->exists();
    }

    /** Admins must use two-factor authentication. */
    public function requiresTwoFactor(): bool
    {
        return $this->is_platform_admin || $this->isRehabAdmin();
    }

    public function hasTwoFactorEnabled(): bool
    {
        return ($this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null) || $this->fixed_otp_hash !== null;
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
