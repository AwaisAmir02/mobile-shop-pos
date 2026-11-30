<?php

// Guide: Riders. Labels match the screen exactly.

return [
    'title' => 'Riders',
    'summary' => 'Delivery bills, which rider has each, and the cash they bring back.',
    'sections' => [
        [
            'id' => 'riders',
            'heading' => 'Deliveries',
            'items' => [
                [
                    'label' => 'Send',
                    'text' => 'Gives the bill to a rider. While they have it, the cash is owed by the rider, not the customer.',
                ],
                [
                    'label' => 'Delivered',
                    'text' => 'The rider delivered it and has the cash.',
                ],
                [
                    'label' => 'Came back',
                    'text' => 'Not delivered. The bill stays: deliver it again or cancel it from Sales.',
                ],
                [
                    'label' => 'Hand in ticked',
                    'text' => 'The rider hands in the cash for the ticked deliveries. It goes into cash today.',
                ],
            ],
        ],
    ],
];
