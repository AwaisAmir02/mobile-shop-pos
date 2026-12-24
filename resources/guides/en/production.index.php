<?php

// Guide: Production. Labels match the screen exactly.

return [
    'title' => 'Production',
    'summary' => 'What you make in-house, from its recipe, into stock with its own expiry date.',
    'sections' => [
        [
            'id' => 'recipes',
            'heading' => 'Recipes',
            'intro' => 'A product\'s recipe is for one of it: what one cake takes from stock.',
        ],
        [
            'id' => 'record',
            'heading' => 'Recording a batch',
            'items' => [
                [
                    'label' => 'Record',
                    'text' => 'Takes the ingredients from stock and adds what you made as its own batch, costed from the ingredients. Anything short shows on Food Reports.',
                ],
                [
                    'label' => 'Add a by-product',
                    'text' => 'What else the run made, like scrap or offcuts: each goes into stock at what one sells for, and that comes off the main product\'s cost.',
                    'tool' => 'manufacturing',
                ],
                [
                    'label' => 'Checks when made',
                    'text' => 'With quality inspection, the product\'s checks when made, answered with the batch. A failed check stops nothing; enter the failed units as rejects.',
                    'needs' => 'quality',
                ],
                [
                    'label' => 'Expires on',
                    'text' => 'It sells soonest-expiry first and can\'t be sold after this date.',
                ],
                [
                    'label' => 'Undo',
                    'text' => 'Only while none of the batch has been sold. The ingredients go back.',
                ],
            ],
        ],
    ],
];
