<?php

namespace App\Enums;

/** Courses and marks are entered while Open; Published freezes the grades and counts them in CGPA and transcripts. */
enum SemesterStatus: string
{
    case Open = 'open';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Published => 'Results published',
        };
    }

    public function variant(): string
    {
        return match ($this) {
            self::Open => 'neutral',
            self::Published => 'success',
        };
    }
}
