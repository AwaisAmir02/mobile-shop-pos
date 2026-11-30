<?php

// Guide: Kitchen. Labels match the screen exactly.

return [
    'title' => 'Kitchen',
    'summary' => 'What to cook now, ticket by ticket, oldest first. It refreshes by itself.',
    'sections' => [
        [
            'id' => 'screen',
            'heading' => 'Using it in the kitchen',
            'intro' => 'Open this screen on a tablet or a TV browser in the kitchen and pick the station.',
            'items' => [
                [
                    'label' => 'Ready',
                    'text' => 'This item is ready. The waiter sees it on the order.',
                ],
                [
                    'label' => 'All ready',
                    'text' => 'The whole ticket is ready.',
                ],
            ],
        ],
    ],
];
