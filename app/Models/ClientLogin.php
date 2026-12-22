<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;

/** Someone at an agency's client who can open its client portal (guard "client"). Never a User: no staff screen accepts it. */
class ClientLogin extends Authenticatable
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'name', 'login', 'password', 'is_active', 'last_login_at'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'boolean', 'last_login_at' => 'datetime'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScopes();
    }

    /** No "remember me": there is no column for it, and none is offered. */
    public function getRememberTokenName(): string
    {
        return '';
    }
}
