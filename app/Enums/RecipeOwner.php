<?php

namespace App\Enums;

/**
 * What a recipe line belongs to (recipe_lines.recipeable_type): a menu item,
 * an add-on that takes stock of its own ("extra cheese"), or one unit of a
 * finished product a bakery makes (ProductionRuns), or a service off the
 * menu that uses up stock (hair colour, wax, AC gas) each time it is done.
 */
enum RecipeOwner: string
{
    case MenuItem = 'menu_item';
    case ModifierOption = 'modifier_option';
    case Product = 'product';
    case ServiceItem = 'service_item';
}
