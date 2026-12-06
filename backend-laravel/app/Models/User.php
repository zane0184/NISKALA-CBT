<?php

namespace App\Models;

use App\Contexts\TenantContext;
use App\Models\Tenant;
use App\Services\UserAvatarService;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasUuids;

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            // Only an explicitly assigned reserved system identity may bypass
            // the local installation tenant context.
            $requestedTenantId = (string) ($model->getAttribute('tenant_id') ?? '');

            if ($requestedTenantId === Tenant::SYSTEM_TENANT_ID) {
                $model->tenant_id = Tenant::SYSTEM_TENANT_ID;
            } else {
                $tenantId = app(TenantContext::class)->getTenantId();

                if (!$tenantId) {
                    throw new \RuntimeException('Attempted to create a User model without a valid local tenant context.');
                }

                // Ignore arbitrary caller/auth attributes; TenantContext is the
                // single source of truth for every non-system user.
                $model->tenant_id = $tenantId;
            }

            // Explicit usernames keep their requested identity. Only generated
            // usernames may receive a bounded suffix retry on global collisions.
            $username = strtolower(trim((string) ($model->username ?? '')));
            $generated = $username === '';

            if ($generated) {
                $emailLocal = strstr((string) ($model->email ?? ''), '@', true);
                $username = preg_replace('/[^a-z0-9._-]+/', '-', strtolower((string) $emailLocal)) ?: '';
                $username = trim(substr($username, 0, 60), '._-');
                if ($username === '') $username = 'user';
            }

            $model->username = $username;
            if (!$generated) {
                return;
            }

            $baseUsername = $username;
            $attempt = 0;
            while (static::withoutGlobalScopes()->where('username', $username)->exists()) {
                $attempt++;
                if ($attempt > 10) {
                    throw new \RuntimeException('Unable to allocate unique username.');
                }
                $username = substr($baseUsername, 0, 48).'_'.strtolower(\Illuminate\Support\Str::random(8));
            }

            $model->username = $username;
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'avatar_path',
        'bio_status',
    ];

    public function getAvatarUrlAttribute(): ?string
    {
        return app(UserAvatarService::class)->publicUrl($this->avatar_path);
    }

    public function setBioStatusAttribute(?string $value): void
    {
        $clean = $value === null ? null : trim(strip_tags($value));
        $clean = $clean === '' ? null : $clean;
        $this->attributes['bio_status'] = $clean === null
            ? null
            : mb_substr(preg_replace('/\s+/u', ' ', $clean) ?? $clean, 0, 160);
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    public function passkeys(): HasMany
    {
        return $this->hasMany(UserPasskey::class)->latest();
    }

    public function hasRole(string $role): bool
    {
        return $this->roles->contains('name', $role);
    }

    /**
     * Security-boundary role check. Always reads the current pivot rows and
     * requires exactly one assigned role, so stale loaded relations or a
     * second legacy role cannot expand portal permissions.
     */
    public function hasExactRole(string $role): bool
    {
        return $this->hasExactlyOneOfRoles([$role]);
    }

    public function hasExactlyOneOfRoles(array $allowedRoles): bool
    {
        $allowedRoles = array_values(array_unique(array_filter($allowedRoles, 'is_string')));
        if ($allowedRoles === []) {
            return false;
        }

        $assignedRoles = $this->roles()->pluck('roles.name');

        return $assignedRoles->count() === 1
            && in_array($assignedRoles->first(), $allowedRoles, true);
    }

    public function hasPermission(string $permission): bool
    {
        return $this->roles()
            ->whereHas('permissions', fn ($query) => $query->where('permissions.name', $permission))
            ->exists();
    }

    public function teacherProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(TeacherProfile::class);
    }

    public function studentProfile(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(StudentProfile::class);
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}
