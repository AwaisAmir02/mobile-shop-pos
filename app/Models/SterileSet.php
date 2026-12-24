<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One physical instrument set the sterile supply department processes, by its tag code. */
class SterileSet extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'code', 'name', 'contents', 'shelf_days', 'is_active'];

    protected function casts(): array
    {
        return ['shelf_days' => 'integer', 'is_active' => 'boolean'];
    }

    public function packs(): HasMany
    {
        return $this->hasMany(SterilePack::class);
    }
}
