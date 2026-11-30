<?php

namespace App\Actions;

use App\Enums\RecipeOwner;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Support\MenuEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Add-on groups (Food group P1): "Size" (pick 1, required), "Extras" (up to
 * 3). Each choice has a price added to the item and may take stock of its
 * own (an "Extra cheese" recipe). A choice already chosen on an order keeps
 * its name and price there, since the order stores what was chosen.
 */
class ModifierGroups
{
    /**
     * @param  list<array{id?: mixed, name: ?string, price: mixed, recipe?: list<array{product_id: mixed, quantity: mixed}>}>  $options
     */
    public static function save(int $shopId, string $name, int $min, int $max, array $options, ?ModifierGroup $group = null): ModifierGroup
    {
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['groupName' => 'Give the group a name, like Size or Extras.']);
        }

        if ($min < 0 || $max < 1 || $max > 20 || $min > $max) {
            throw ValidationException::withMessages(['groupMax' => 'Pick between 0 and 20, with the least no more than the most.']);
        }

        $rows = array_values(array_filter($options, fn ($row) => filled($row['name'] ?? null)));

        if ($rows === []) {
            throw ValidationException::withMessages(['groupOptions' => 'Add the choices, like Small, Medium, Large.']);
        }

        if ($min > count($rows)) {
            throw ValidationException::withMessages(['groupMin' => 'There are fewer choices than must be picked.']);
        }

        foreach ($rows as $i => $row) {
            if (! is_numeric($row['price'] ?? 0) || (float) ($row['price'] ?? 0) < 0) {
                throw ValidationException::withMessages(["groupOptions.{$i}.price" => 'Enter what '.trim($row['name']).' adds, or 0.']);
            }
        }

        return DB::transaction(function () use ($shopId, $name, $min, $max, $rows, $group) {
            $attributes = ['shop_id' => $shopId, 'name' => mb_substr($name, 0, 60), 'min_choices' => $min, 'max_choices' => $max];
            $group = $group ? tap($group)->update($attributes) : ModifierGroup::create($attributes);
            $kept = [];

            foreach ($rows as $i => $row) {
                $option = filled($row['id'] ?? null) ? ModifierOption::withoutGlobalScopes()->where('modifier_group_id', $group->id)->find((int) $row['id']) : null;
                $values = ['shop_id' => $shopId, 'modifier_group_id' => $group->id, 'name' => mb_substr(trim($row['name']), 0, 60), 'price' => round((float) ($row['price'] ?? 0), 2), 'sort_order' => $i];
                $option = $option ? tap($option)->update($values) : ModifierOption::create($values);
                Recipes::save($shopId, RecipeOwner::ModifierOption, $option->id, $row['recipe'] ?? []);
                $kept[] = $option->id;
            }

            foreach (ModifierOption::withoutGlobalScopes()->where('modifier_group_id', $group->id)->whereNotIn('id', $kept)->get() as $gone) {
                Recipes::save($shopId, RecipeOwner::ModifierOption, $gone->id, []);
                $gone->delete();
            }

            MenuEvents::menuChanged($shopId);

            return $group->fresh('options');
        });
    }

    public static function remove(ModifierGroup $group): void
    {
        DB::transaction(function () use ($group) {
            foreach ($group->options as $option) {
                Recipes::save($group->shop_id, RecipeOwner::ModifierOption, $option->id, []);
            }

            $group->delete();
            MenuEvents::menuChanged($group->shop_id);
        });
    }
}
