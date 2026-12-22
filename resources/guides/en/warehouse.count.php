<?php

// Guide: Stock Count. Labels match the screen exactly.

return [
    'title' => 'Stock Count',
    'summary' => 'A count sheet: what was found, line by line, and what posting it changes.',
    'sections' => [
        [
            'id' => 'count',
            'heading' => 'Counting',
            'items' => [
                [
                    'label' => 'Counted',
                    'text' => 'What was found on that line. Leave it blank if not counted yet. Save counts as you go.',
                ],
                [
                    'label' => 'Records say',
                    'text' => 'What the records said when the count started. Not shown on a blind count until it is posted.',
                ],
            ],
        ],
        [
            'id' => 'post',
            'heading' => 'Posting',
            'items' => [
                [
                    'label' => 'Posting changes',
                    'text' => 'Each counted product against its stock right now. Products with nothing counted stay as they are; count every line of a product or none.',
                ],
                [
                    'label' => 'Post count',
                    'text' => 'Sets each product to what was counted: less is written off as a count correction, more comes in at the last cost. Bins are set to what was found in them. Needs Adjust stock.',
                ],
            ],
        ],
    ],
];
