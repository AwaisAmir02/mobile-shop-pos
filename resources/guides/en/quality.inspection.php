<?php

// Guide: Inspection. Labels match the screen exactly.

return [
    'title' => 'Inspection',
    'summary' => 'Checking goods that arrived, and what happens to what passed and what failed.',
    'sections' => [
        [
            'id' => 'inspect',
            'heading' => 'Inspect',
            'items' => [
                [
                    'label' => 'Passed',
                    'text' => 'How much passed. It goes into stock as you post, as the batch it arrived as, owed to the supplier like any purchase. The rest failed.',
                ],
                [
                    'label' => 'Why the rest failed',
                    'text' => 'Needed when anything failed. It shows on Defect Rates.',
                ],
                [
                    'label' => 'Post inspection',
                    'text' => 'Saves the answers to each check and puts what passed into stock. A failed check stops nothing: you decide how much passed.',
                ],
                [
                    'label' => 'They never arrived',
                    'text' => 'Only for goods held from Stock In. Goods on a goods receipt are dropped by cancelling the receipt.',
                ],
            ],
        ],
        [
            'id' => 'after',
            'heading' => 'After the inspection',
            'items' => [
                [
                    'label' => 'Send back to the supplier',
                    'text' => 'What failed was never in stock and never owed, so recording it as sent back moves no money. A vendor invoice that bills for it shows as a difference to dispute.',
                ],
                [
                    'label' => 'Files',
                    'text' => 'Certificates, photos and test reports kept with the inspection, up to 25 MB each.',
                ],
                [
                    'label' => 'Log a problem from this inspection',
                    'text' => 'Opens the problem log with the product and supplier filled in.',
                ],
            ],
        ],
    ],
];
