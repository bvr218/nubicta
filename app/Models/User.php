<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasCompanyRoles;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;

#[Hidden(['password', 'remember_token', 'is_superadmin'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Auditable, HasCompanyRoles, HasFactory, Notifiable;

    protected $fillable = [
        'company_id', 'name', 'identification', 'email', 'phone', 'is_seller', 'active', 'password', 'siigo_id',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_seller' => 'boolean',
            'active' => 'boolean',
            'is_superadmin' => 'boolean',
        ];
    }

    public function isSuperadmin(): bool
    {
        return (bool) $this->is_superadmin;
    }

    /**
     * Quien se crea en una empresa queda con membresía en ella (como hace la migración con los usuarios de antes);
     * sin membresía no podría entrar, porque la empresa activa exige membresía activa.
     */
    protected static function booted(): void
    {
        static::created(function (User $user) {
            if ($user->company_id && Schema::hasTable('company_user')) {
                CompanyUser::firstOrCreate(
                    ['company_id' => $user->company_id, 'user_id' => $user->id],
                    ['active' => $user->active ?? true, 'is_seller' => (bool) $user->is_seller, 'siigo_id' => $user->siigo_id],
                );
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** Empresas de las que es miembro (activo o no; ver pivot.active). */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class)
            ->withPivot('active', 'is_seller', 'siigo_id', 'last_used_at')
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(CompanyUser::class);
    }

    /** @return array<int> */
    public function activeCompanyIds(): array
    {
        return $this->memberships()->where('active', true)->orderBy('company_id')
            ->pluck('company_id')->map(fn ($id) => (int) $id)->all();
    }

    public function membershipIn(int $companyId): ?CompanyUser
    {
        return $this->memberships()->where('company_id', $companyId)->first();
    }

    public function belongsToCompany(int $companyId): bool
    {
        return $this->memberships()->where('company_id', $companyId)->where('active', true)->exists();
    }

    /** Miembros de la empresa (por defecto solo con membresía activa). No mira `users.company_id`. */
    public function scopeInCompany(Builder $query, int $companyId, bool $onlyActive = true): Builder
    {
        return $query->whereHas('memberships', fn (Builder $m) => $m->where('company_id', $companyId)
            ->when($onlyActive, fn (Builder $w) => $w->where('active', true)));
    }

    /** Vendedores de la empresa: membresía activa marcada como vendedor en esa empresa. */
    public function scopeSellersIn(Builder $query, int $companyId): Builder
    {
        return $query->whereHas('memberships', fn (Builder $m) => $m->where('company_id', $companyId)
            ->where('active', true)->where('is_seller', true));
    }

    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name)) ?: [];
        $first = mb_substr($parts[0] ?? '', 0, 1);
        $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
