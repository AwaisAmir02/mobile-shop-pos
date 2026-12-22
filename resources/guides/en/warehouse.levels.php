<?php

// Guide: Branch Levels. Labels match the screen exactly.

return [
    'title' => 'Branch Levels',
    'summary' => 'For a shop that keeps stock per branch: when a branch runs low on a product, and how much to send it.',
    'sections' => [
        [
            'id' => 'levels',
            'heading' => 'Levels',
            'items' => [
                [
                    'label' => 'Level',
                    'text' => 'The branch is listed under Due a top-up when it holds this much or less.',
                ],
                [
                    'label' => 'Top up to',
                    'text' => 'What the top-up brings it back to. Blank is twice the level.',
                ],
                [
                    'label' => 'Due a top-up',
                    'text' => 'What each branch should be sent, and what Main has. Send it with a stock transfer; nothing moves from the list.',
                ],
            ],
        ],
    ],
];
