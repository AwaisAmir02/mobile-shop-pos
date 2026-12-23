<?php

// Guide (Roman Urdu): Lab. Labels match the screen exactly.

return [
    'title' => 'Lab',
    'summary' => 'Order kiye gaye tests ki list, aur walk-in tests.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'Worklist',
            'items' => [
                ['label' => 'Status', 'text' => 'Ordered, in progress, done ya cancelled.'],
                ['label' => 'Walk-in test', 'text' => 'Baghair visit ka test, us mareez ke liye jo sirf test ke liye aaya.'],
                ['label' => 'Bill', 'text' => 'Walk-in test ka bill. Visit par order kiye test visit ke bill par jaate hain.'],
            ],
        ],
    ],
];
