<?php

// Guide (Roman Urdu): Production Costs. Labels match the screen exactly.

return [
    'title' => 'Production Costs',
    'summary' => 'Is muddat mein har product banane par kitna laga, aur kitna maal istemal hua.',
    'sections' => [
        [
            'id' => 'cost-sheet',
            'heading' => 'Cost sheet',
            'items' => [
                [
                    'label' => 'Yield',
                    'text' => 'Shuru kiye gaye units mein se theek units. Reject units stock mein nahin aate, is liye theek units poori laagat uthate hain.',
                ],
                [
                    'label' => 'Labour & overhead',
                    'text' => 'Har product ke bill of materials ke saath rakhi gayi fi unit conversion cost, shuru kiye gaye units se zarb.',
                ],
                [
                    'label' => 'Unit cost',
                    'text' => 'Maal plus labour aur overhead, theek units par taqseem: har unit isi qeemat par stock mein aaya.',
                ],
            ],
        ],
    ],
];
