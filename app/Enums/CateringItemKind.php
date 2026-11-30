<?php

namespace App\Enums;

/** A line of a catering quote option: a dish served per head, or an extra at a fixed price (tent, crockery, staff). */
enum CateringItemKind: string
{
    case Dish = 'dish';
    case Extra = 'extra';
}
