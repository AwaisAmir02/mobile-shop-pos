<?php

namespace App\Models;

use App\Enums\DeliverableStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Something an agency hands over on a project, or on one of its milestones
 * (App\Actions\Deliverables): a file or a link, in versions.
 * Its status is what the client said about the latest version.
 */
class Deliverable extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'project_id', 'project_milestone_id', 'title', 'status', 'user_id'];

    protected $attributes = ['status' => 'waiting'];

    protected function casts(): array
    {
        return ['status' => DeliverableStatus::class];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function milestone(): BelongsTo
    {
        return $this->belongsTo(ProjectMilestone::class, 'project_milestone_id');
    }

    /** Newest first. */
    public function versions(): HasMany
    {
        return $this->hasMany(DeliverableVersion::class)->orderByDesc('number');
    }

    public function latestVersion(): HasOne
    {
        return $this->hasOne(DeliverableVersion::class)->ofMany('number', 'max');
    }

    public function isApproved(): bool
    {
        return $this->status === DeliverableStatus::Approved;
    }
}
