<?php

namespace App\Models;

use App\Enums\ShopScreen;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'name',
        'permissions',
        'own_classes_only',
        // An agency's role that sees only the projects its users are on the team of (App\Support\ProjectScope).
        'own_projects_only',
        // A clinic or hospital role that sees only the patients its doctor treats (App\Support\PatientScope).
        'own_patients_only',
    ];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'own_classes_only' => 'boolean',
            'own_projects_only' => 'boolean',
            'own_patients_only' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function hasAccess(ShopScreen|string $screen): bool
    {
        $value = $screen instanceof ShopScreen ? $screen->value : $screen;

        return in_array($value, $this->permissions ?? [], true);
    }
}
