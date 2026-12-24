<?php

// Guide (Roman Urdu): Production. Labels match the screen exactly.

return [
    'title' => 'Production',
    'summary' => 'Jo aap khud banate hain, recipe se, stock mein apni expiry ke saath.',
    'sections' => [
        [
            'id' => 'recipes',
            'heading' => 'Recipes',
            'intro' => 'Product ki recipe ek adad ke liye hai: ek cake stock se kya leta hai.',
        ],
        [
            'id' => 'record',
            'heading' => 'Batch record karna',
            'items' => [
                [
                    'label' => 'Record',
                    'text' => 'Ingredients stock se nikaal kar jo bana use alag batch ki tarah daalta hai, ingredients ki qeemat se. Kami Food Reports par nazar aati hai.',
                ],
                [
                    'label' => 'Add a by-product',
                    'text' => 'Run se aur kya bana, jaise scrap ya katran: har ek us qeemat par stock mein jata hai jis par woh bikta hai, aur woh main product ki cost se kam hoti hai.',
                    'tool' => 'manufacturing',
                ],
                [
                    'label' => 'Checks when made',
                    'text' => 'Quality inspection ke saath, product ke banane wale checks, batch ke saath jawab diye jate hain. Fail check kuch nahi rokta; fail units rejects mein likhein.',
                    'needs' => 'quality',
                ],
                [
                    'label' => 'Expires on',
                    'text' => 'Jaldi expire hone wala pehle bikta hai, aur is tareekh ke baad nahin bik sakta.',
                ],
                [
                    'label' => 'Undo',
                    'text' => 'Sirf jab tak batch mein se kuch bika na ho. Ingredients wapas aa jate hain.',
                ],
            ],
        ],
    ],
];
