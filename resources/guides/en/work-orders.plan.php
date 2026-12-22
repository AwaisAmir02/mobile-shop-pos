<?php

// Guide: Plan Production. Labels match the screen exactly.

return [
    'title' => 'Plan Production',
    'summary' => 'What making a quantity takes, down every level: the parts made here, what those take, and what to buy. It is a plan; no stock moves.',
    'sections' => [
        [
            'id' => 'plan',
            'heading' => 'The plan',
            'items' => [
                [
                    'label' => 'Make',
                    'text' => 'A product with a bill of materials. A part with a bill of its own is worked out too, up to 10 levels down.',
                ],
                [
                    'label' => 'Coming',
                    'text' => 'What is still to come on purchase orders and still to be made on open work orders.',
                ],
                [
                    'label' => 'For other orders',
                    'text' => 'What booked orders and other work orders already need. It isn\'t free for this plan.',
                ],
                [
                    'label' => 'To do',
                    'text' => 'Make or Buy, and how much is short after stock and what is coming.',
                ],
                [
                    'label' => 'Plan work orders',
                    'text' => 'Plans the order and one for each part that is short, due when the main order starts. Issue and complete each as usual, the parts first. What to buy then shows on Purchase Suggestions.',
                ],
            ],
        ],
    ],
];
