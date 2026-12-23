<?php

namespace App\Models;

use App\Enums\ShopScreen;
use App\Support\PhoneNumber;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'shop_id',
        'role_id',
        'branch_id',
        'branch_ids',
        'is_super_admin',
        'is_owner',
        'is_rider',
        'is_active',
        'avatar_path',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * A removed account takes its profile photo with it.
     */
    protected static function booted(): void
    {
        static::deleted(function (User $user) {
            if ($user->avatar_path) {
                Storage::disk('public')->delete($user->avatar_path);
            }
        });
    }

    /** The profile photo's URL, or null for the initial-letter avatar. */
    public function avatarUrl(): ?string
    {
        return $this->avatar_path ? Storage::disk('public')->url($this->avatar_path) : null;
    }

    /** The letter shown when there's no photo. */
    public function initial(): string
    {
        return Str::upper(Str::substr((string) $this->name, 0, 1)) ?: '?';
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** The branch this staff member works at first; which ones they may see is allowedBranchIds(). Ignored for the owner. */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * The branches this person may see and work in: null for all of them (the
     * owner always, staff when it was given to them on the Team screen), an
     * empty list for none yet. The first is where they start.
     *
     * @return list<int>|null
     */
    public function allowedBranchIds(): ?array
    {
        if ($this->is_owner || ($this->branch_id === null && $this->branch_ids === null)) {
            return null;
        }

        return array_values(array_unique(array_map('intval', array_filter([$this->branch_id, ...($this->branch_ids ?? [])]))));
    }

    /** Has to be given a branch before they can use anything (EnsureShopUser). */
    public function hasNoBranch(): bool
    {
        return $this->allowedBranchIds() === [];
    }

    /** @param  list<int>|null  $ids  as allowedBranchIds() */
    public static function branchAttributes(?array $ids): array
    {
        return ['branch_id' => $ids[0] ?? null, 'branch_ids' => $ids === null || count($ids) === 1 ? null : array_values($ids)];
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(UserSocialAccount::class);
    }

    public function loginLabel(): string
    {
        return $this->email ?? ($this->phone ? PhoneNumber::display($this->phone) : '—');
    }

    public function hasPassword(): bool
    {
        return filled($this->getAuthPassword());
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'is_owner' => 'boolean',
            'is_rider' => 'boolean',
            'is_active' => 'boolean',
            'branch_ids' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function hasAccessTo(ShopScreen|string $screen): bool
    {
        // A courier's rider has one screen, their own parcels (rider.home), and no shop screens at all.
        if ($this->is_rider) {
            return false;
        }

        if ($this->shop && ($this->shop->isScreenDisabled($screen) || $this->shop->isScreenHidden($screen))) {
            return false;
        }

        // Clinical records are need-to-know, even for the owner of a hospital (Shop::ownerSeesClinical).
        if ($this->is_owner) {
            return $this->shop === null || ! $this->shop->isHealth() || $this->shop->ownerSeesClinical() || ! self::isClinical($screen);
        }

        return $this->role?->hasAccess($screen) ?? false;
    }

    protected static function isClinical(ShopScreen|string $screen): bool
    {
        return ($screen instanceof ShopScreen ? $screen : ShopScreen::tryFrom($screen)) === ShopScreen::HealthClinical;
    }

    /**
     * Products Excel import is gated by two independent things: the shop
     * must have it turned on by Super Admin (shops.import_enabled — opt-in,
     * off by default, and nothing in this app lets a shop turn it on for
     * itself), AND the user must already have ordinary Products access.
     * There is no separate Role permission for this — see
     * ProductImportAccessTest for why holding 'products' is enough.
     */
    public function canImportProducts(): bool
    {
        return (bool) ($this->shop?->import_enabled) && $this->hasAccessTo(ShopScreen::Products);
    }

    /**
     * Barcode support is a shop-wide capability switch (shops.barcode_enabled,
     * on by default, flipped only by Super Admin), deliberately not a
     * ShopScreen: a screen entry would appear as a per-Role checkbox, and
     * existing cashiers hold no such permission yet, so scanning would
     * silently stop working for them the day this ships.
     */
    public function canUseBarcodes(): bool
    {
        return (bool) ($this->shop?->barcode_enabled);
    }
}
