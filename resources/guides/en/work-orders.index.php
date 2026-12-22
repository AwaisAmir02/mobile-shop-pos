<?php

// Guide: Work Orders. Labels match the screen exactly.

return [
    'title' => 'Work Orders',
    'summary' => 'Goods made over several days, in-house or by a job worker, with their materials held as work in progress until they are done.',
    'sections' => [
        [
            'id' => 'orders',
            'heading' => 'Work orders',
            'items' => [
                [
                    'label' => 'New Work Order',
                    'text' => 'Plans a quantity of a product that has a bill of materials. Nothing leaves stock until you issue its materials on the order.',
                ],
                [
                    'label' => 'Made by',
                    'text' => 'In-house, or a job worker from your vendors (stitching, dyeing and the like). A job worker\'s charge is owed to them like a purchase and paid on Vendors.',
                ],
                [
                    'label' => 'Show',
                    'text' => 'Open orders are planned or in progress; the rest are completed or cancelled.',
                ],
                [
                    'label' => 'Plan Production',
                    'text' => 'Works out every part and material a quantity takes, down every level, and plans the orders. Shows when your plan has parts planning and the schedule.',
                ],
                [
                    'label' => 'Calendar',
                    'text' => 'The month\'s open orders on the days they are planned for, or the day they are due. Red ones are late. You set the dates; nothing is scheduled by itself.',
                ],
                [
                    'label' => 'Materials',
                    'text' => 'Ready when everything the order still needs is in stock. Stock is counted for the most urgent and soonest orders first, so two orders that need the same material aren\'t both marked ready.',
                ],
            ],
        ],
    ],
];
