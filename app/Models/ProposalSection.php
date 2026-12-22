<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One section of a proposal's scope: a heading and its text. A priced one
 * becomes a milestone when the proposal becomes a project; one without a
 * price (assumptions, what is not included) is only read.
 */
class ProposalSection extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'proposal_id', 'position', 'title', 'body', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }
}
