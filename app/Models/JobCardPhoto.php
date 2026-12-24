<?php

namespace App\Models;

use App\Enums\JobPhotoStage;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A photo kept with a job card (App\Actions\JobCardPhotos), on the deliverables disk. */
class JobCardPhoto extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'job_card_id', 'stage', 'path', 'file_name', 'file_size', 'caption', 'user_id'];

    protected function casts(): array
    {
        return ['stage' => JobPhotoStage::class, 'file_size' => 'integer'];
    }

    public function url(): string
    {
        return route('job-cards.photo', $this);
    }
}
