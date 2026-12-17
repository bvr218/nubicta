<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Membresía de un usuario en una empresa: lo que es «por empresa» en el usuario. */
class CompanyUser extends Model
{
    protected $table = 'company_user';

    protected $fillable = ['company_id', 'user_id', 'active', 'is_seller', 'siigo_id', 'last_used_at'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'is_seller' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
