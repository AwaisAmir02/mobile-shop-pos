<?php

// Guide: Menu. Labels match the screen exactly.

return [
    'title' => 'Menu',
    'summary' => 'What you sell: items with sizes and add-ons, deals, and what each takes from stock.',
    'sections' => [
        [
            'id' => 'items',
            'heading' => 'Items',
            'items' => [
                [
                    'label' => 'Add Item',
                    'text' => 'Name, price, category and kitchen station. A recipe is optional and gives you food cost.',
                ],
                [
                    'label' => 'Available',
                    'text' => 'Tap to mark it finished for today, and again when it\'s back.',
                ],
                [
                    'label' => 'On website',
                    'text' => 'Every item is on your own website until you tap Shown to hide it. An item finished for today shows there as unavailable.',
                    'feature' => 'online_store',
                ],
                [
                    'label' => 'Allergen note (optional)',
                    'text' => 'Your own words, shown as your note. Nobody checks or certifies it.',
                ],
            ],
        ],
        [
            'id' => 'recipes',
            'heading' => 'Recipes',
            'intro' => 'What one item takes from stock, like 0.15 kg chicken. It is taken when the bill is made. If stock is short the bill still goes through and the shortfall shows on Food Reports.',
        ],
        [
            'id' => 'addons',
            'heading' => 'Add-ons and deals',
            'items' => [
                [
                    'label' => 'Add Add-on Group',
                    'text' => 'Size (pick 1) or Extras (up to 3), each choice with its price.',
                ],
                [
                    'label' => 'This is a deal made of other items',
                    'text' => 'A deal takes the recipes of the items in it.',
                ],
            ],
        ],
    ],
];
