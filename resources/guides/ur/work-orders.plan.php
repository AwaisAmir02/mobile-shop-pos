<?php

// Guide (Roman Urdu): Plan Production. Labels match the screen exactly.

return [
    'title' => 'Plan Production',
    'summary' => 'Ek miqdaar banane mein har level tak kya lagta hai: yahan banne wale hisse, un ka material, aur kya khareedna hai. Yeh sirf plan hai; stock nahin hilta.',
    'sections' => [
        [
            'id' => 'plan',
            'heading' => 'Plan',
            'items' => [
                [
                    'label' => 'Make',
                    'text' => 'Bill of materials wali product. Jis hisse ka apna bill ho woh bhi nikalta hai, 10 levels tak.',
                ],
                [
                    'label' => 'Coming',
                    'text' => 'Jo purchase orders par aana baqi hai aur open work orders par banna baqi hai.',
                ],
                [
                    'label' => 'For other orders',
                    'text' => 'Jo booked orders aur doosre work orders ko pehle se chahiye. Is plan ke liye khali nahin.',
                ],
                [
                    'label' => 'To do',
                    'text' => 'Make ya Buy, aur stock aur aane wale maal ke baad kitna kam hai.',
                ],
                [
                    'label' => 'Plan work orders',
                    'text' => 'Order aur har kam hisse ka ek order plan karta hai, jo asal order shuru hone par due hote hain. Har ek ko aam tareeqe se issue aur complete karein, hisse pehle. Khareedne wali cheezein phir Purchase Suggestions par dikhti hain.',
                ],
            ],
        ],
    ],
];
