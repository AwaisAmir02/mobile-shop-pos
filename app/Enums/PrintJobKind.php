<?php

namespace App\Enums;

enum PrintJobKind: string
{
    case Kot = 'kot';
    case Receipt = 'receipt';
    case Test = 'test';
}
