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
