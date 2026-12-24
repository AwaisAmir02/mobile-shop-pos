<?php

namespace App\Models;

use App\Enums\ConnectionStatus;
use App\Enums\FiscalEnvironment;
use App\Enums\TaxAuthority;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * A shop's own connection with one tax authority. The credentials are the
 * shop's, issued to it by the authority (or, for FBR, by PRAL through the
 * shop's licensed integrator), and kept encrypted; nothing here is ours.
 */
class TaxAuthorityConnection extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'authority', 'credentials', 'settings', 'status', 'last_error', 'verified_at', 'connected_by'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'authority' => TaxAuthority::class,
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'status' => ConnectionStatus::class,
            'verified_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === ConnectionStatus::Connected || $this->status === ConnectionStatus::Error;
    }

    public function credential(string $key, ?string $default = null): ?string
    {
        $value = $this->credentials[$key] ?? null;

        return $value === null || $value === '' ? $default : (string) $value;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    public function environment(): FiscalEnvironment
    {
        return FiscalEnvironment::tryFrom((string) $this->setting('environment')) ?? FiscalEnvironment::Sandbox;
    }
}
