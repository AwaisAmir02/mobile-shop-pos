<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One follow-up on an enquiry: what was said, and the next date set with it. Never edited. */
class EnquiryFollowUp extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'enquiry_id', 'note', 'next_follow_up_on', 'user_id'];

    protected function casts(): array
    {
        return ['next_follow_up_on' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
