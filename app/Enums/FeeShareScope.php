<?php

namespace App\Enums;

/** Which fee lines earn teachers a share (App\Support\FeeShares), set per school. */
enum FeeShareScope: string
{
    /** Only batch fees: the batch's teacher. */
    case Batches = 'batches';
    /** Batch fees, and tuition (heads marked for teacher share) for each subject teacher of the child's section. */
    case BatchesAndTuition = 'batches_and_tuition';

    public function label(): string
    {
        return match ($this) {
            self::Batches => 'Batch fees only',
            self::BatchesAndTuition => 'Batch fees and class tuition',
        };
    }
}
