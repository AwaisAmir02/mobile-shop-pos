<?php

// Guide: Bin. Labels match the screen exactly.

return [
    'title' => 'Bin',
    'summary' => 'What is in one bin, putting stock away into it, and moving it out.',
    'sections' => [
        [
            'id' => 'bin',
            'heading' => 'The bin',
            'items' => [
                [
                    'label' => 'Put away',
                    'text' => 'Puts some of what is in no bin here into this bin. Only what the branch holds and no bin has yet.',
                ],
                [
                    'label' => 'Move',
                    'text' => 'Moves it to another bin at the same branch, or back to No bin. Between branches it is a stock transfer.',
                ],
            ],
        ],
    ],
];
