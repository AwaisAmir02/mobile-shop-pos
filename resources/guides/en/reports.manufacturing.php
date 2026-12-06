<?php

// Guide: Production Costs. Labels match the screen exactly.

return [
    'title' => 'Production Costs',
    'summary' => 'What each product cost to make in the period, and the materials it used.',
    'sections' => [
        [
            'id' => 'cost-sheet',
            'heading' => 'Cost sheet',
            'items' => [
                [
                    'label' => 'Yield',
                    'text' => 'Good units out of units started. Rejected units don\'t come into stock, so the good ones carry the whole cost.',
                ],
                [
                    'label' => 'Labour & overhead',
                    'text' => 'The conversion cost per unit set with each product\'s bill of materials, times the units started.',
                ],
                [
                    'label' => 'Unit cost',
                    'text' => 'Materials plus labour and overhead, divided by the good units: what each one went into stock at.',
                ],
            ],
        ],
    ],
];
