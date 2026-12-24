<?php

namespace App\Enums;

/** A course a student registered for: still taking it, or withdrawn (shown as W, left out of GPA). */
enum CourseStatus: string
{
    case Registered = 'registered';
    case Withdrawn = 'withdrawn';
}
