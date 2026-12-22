<?php

// Guide (Roman Urdu): Stock Count. Labels match the screen exactly.

return [
    'title' => 'Stock Count',
    'summary' => 'Count sheet: line ba line kya mila, aur post karne se kya badlega.',
    'sections' => [
        [
            'id' => 'count',
            'heading' => 'Ginti',
            'items' => [
                [
                    'label' => 'Counted',
                    'text' => 'Us line par kya mila. Abhi na gina ho to khali chhorein. Saath saath Save counts karein.',
                ],
                [
                    'label' => 'Records say',
                    'text' => 'Count shuru hone par records kya keh rahe the. Blind count mein post hone tak nahi dikhta.',
                ],
            ],
        ],
        [
            'id' => 'post',
            'heading' => 'Post karna',
            'items' => [
                [
                    'label' => 'Posting changes',
                    'text' => 'Har gini hui product abhi ke stock ke muqable mein. Jis product ka kuch na gina ho woh waisi rehti hai; product ki sab lines ginein ya koi nahi.',
                ],
                [
                    'label' => 'Post count',
                    'text' => 'Har product ko gini hui miqdaar par set karta hai: kam ho to count correction ka write-off, zyada ho to pichli cost par andar. Bins mein jo mila woh set hota hai. Adjust stock ki ijazat chahiye.',
                ],
            ],
        ],
    ],
];
