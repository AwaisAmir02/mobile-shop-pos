<?php

// Guide (Roman Urdu): Inspection Plans. Labels match the screen exactly.

return [
    'title' => 'Inspection Plans',
    'summary' => 'Har product kin checks par parkha jata hai. Jin products ke checks nahi woh hamesha ki tarah stock mein jate hain.',
    'sections' => [
        [
            'id' => 'plan',
            'heading' => 'Plan',
            'items' => [
                [
                    'label' => 'Checked',
                    'text' => 'On arrival: maal inspection tak stock se bahar rehta hai. When made: batch stock mein jate waqt checks ke jawab diye jate hain, Production aur work order par.',
                ],
                [
                    'label' => 'Pass or fail',
                    'text' => 'Aisa check jis ka jawab pass ya fail hai.',
                ],
                [
                    'label' => 'Measured, within limits',
                    'text' => 'Naap, sab se kam aur sab se zyada had ke saath. Had se bahar ho to fail.',
                ],
                [
                    'label' => 'Save plan',
                    'text' => 'Checks isi tarteeb se save karta hai. Pehle ki inspections apne purane checks rakhti hain.',
                ],
            ],
        ],
    ],
];
