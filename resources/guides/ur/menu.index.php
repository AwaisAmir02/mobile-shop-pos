<?php

// Guide (Roman Urdu): Menu. Labels match the screen exactly.

return [
    'title' => 'Menu',
    'summary' => 'Jo aap bechte hain: size aur add-ons wale items, deals, aur har ek stock se kya leta hai.',
    'sections' => [
        [
            'id' => 'items',
            'heading' => 'Items',
            'items' => [
                [
                    'label' => 'Add Item',
                    'text' => 'Naam, qeemat, category aur kitchen station. Recipe zaroori nahin, lekin food cost ke liye kaam aati hai.',
                ],
                [
                    'label' => 'Available',
                    'text' => 'Aaj khatam ho jaye to dabayein, wapas aaye to phir dabayein.',
                ],
                [
                    'label' => 'On website',
                    'text' => 'Har item aap ki apni website par hota hai jab tak aap Shown daba kar chupa na dein. Aaj khatam item wahan unavailable dikhta hai.',
                    'feature' => 'online_store',
                ],
                [
                    'label' => 'Allergen note (optional)',
                    'text' => 'Aap ke apne alfaaz, aap ke note ke taur par dikhte hain. Koi check ya certify nahin karta.',
                ],
            ],
        ],
        [
            'id' => 'recipes',
            'heading' => 'Recipes',
            'intro' => 'Ek item stock se kya leta hai, jaise 0.15 kg chicken. Bill bante waqt nikalta hai. Stock kam ho to bhi bill ban jata hai aur kami Food Reports par nazar aati hai.',
        ],
        [
            'id' => 'addons',
            'heading' => 'Add-ons aur deals',
            'items' => [
                [
                    'label' => 'Add Add-on Group',
                    'text' => 'Size (1 chunein) ya Extras (3 tak), har choice ki apni qeemat.',
                ],
                [
                    'label' => 'This is a deal made of other items',
                    'text' => 'Deal apne andar ke items ki recipes leti hai.',
                ],
            ],
        ],
    ],
];
