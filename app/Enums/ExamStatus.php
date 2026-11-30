<?php

namespace App\Enums;

/** An exam's marks are entered while Draft; Published shows results to parents and sends them. */
enum ExamStatus: string
{
    case Draft = 'draft';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Marks being entered',
            self::Published => 'Published',
        };
    }
}
