<?php

// Guide: Work Order. Labels match the screen exactly.

return [
    'title' => 'Work Order',
    'summary' => 'Issue the materials, return what was not used, and complete the order as the goods are made.',
    'sections' => [
        [
            'id' => 'materials',
            'heading' => 'Materials',
            'items' => [
                [
                    'label' => 'Issue',
                    'text' => 'Takes the bill of materials for that many units out of stock. It is refused if any material is short. They are held by the order as work in progress (or are with the job worker).',
                ],
                [
                    'label' => 'Issue extra',
                    'text' => 'One material on top of the bill, such as a spoilt sheet replaced.',
                ],
                [
                    'label' => 'Back to stock',
                    'text' => 'Returns material the order did not use, while it is open.',
                ],
            ],
        ],
        [
            'id' => 'schedule',
            'heading' => 'Schedule and parts',
            'items' => [
                [
                    'label' => 'Schedule',
                    'text' => 'Start, finish and due dates, the priority, and the customer\'s order it is for. Late orders are marked here and on the list.',
                ],
                [
                    'label' => 'Still needs',
                    'text' => 'With capacity scheduling, the hours each step of its routing still needs. Earliest dates finds the first days it fits around the other orders and puts them in the schedule form for you to save.',
                ],
                [
                    'label' => 'Pick list',
                    'text' => 'With warehouse management: where to take the materials still to issue from, stock in no bin first, then bins by code. The bins update by themselves when they are issued.',
                ],
                [
                    'label' => 'Plan its parts',
                    'text' => 'Shows when something in the bill of materials is itself made here. Works out what is short and plans an order for each part.',
                ],
                [
                    'label' => 'Use the new one',
                    'text' => 'An order keeps the bill of materials it was planned with. If the bill changed since, this takes the new one, until any material is issued.',
                ],
            ],
        ],
        [
            'id' => 'complete',
            'heading' => 'Complete',
            'items' => [
                [
                    'label' => 'Into stock',
                    'text' => 'The good units (made less rejected) come into stock carrying the materials they used, plus the conversion cost in-house or the job worker\'s charge. Rejects are scrapped; their cost stays on the good units.',
                ],
                [
                    'label' => 'Why rejected',
                    'text' => 'Optional reasons, adding up to the rejects. They show on Production costs.',
                ],
                [
                    'label' => 'Add a by-product',
                    'text' => 'What else came out, like scrap: into stock at what one sells for, taken off the cost of the goods made.',
                ],
                [
                    'label' => 'Checks when made',
                    'text' => 'With quality inspection, the product\'s checks when made, answered as it goes into stock. A failed check stops nothing; enter the failed units as rejects.',
                    'needs' => 'quality',
                ],
                [
                    'label' => 'This finishes the order',
                    'text' => 'Closes it and puts every material it still holds into these goods. Leave it unticked for a part delivery.',
                ],
                [
                    'label' => 'Undo',
                    'text' => 'Undoes a completion while none of it has been sold and the job worker has not been paid for it. Its materials are held by the order again.',
                ],
                [
                    'label' => 'Cancel order',
                    'text' => 'Puts every material it holds back in stock. Undo its completions first.',
                ],
            ],
        ],
    ],
];
