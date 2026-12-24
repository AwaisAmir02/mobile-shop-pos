<?php

// Guide: Sales Tax Register. Labels match the screen exactly.

return [
    'title' => 'Sales Tax Register',
    'summary' => 'Every sales tax invoice, line by line, to file your return from.',
    'sections' => [
        [
            'id' => 'register',
            'heading' => 'The register',
            'items' => [
                [
                    'label' => 'Tax invoice',
                    'text' => 'Each taxed bill gets the next number (STI-) in its own unbroken series. A cancelled one keeps its number and is marked, not counted.',
                ],
                [
                    'label' => 'Value excl. tax',
                    'text' => 'Each line\'s share of the bill after the discount, without the tax. The lines add up to the bill.',
                ],
                [
                    'label' => 'Export',
                    'text' => 'Excel has the buyer\'s NTN or CNIC, STRN, province and the HS code for each line. Add HS codes on products and province on business customers.',
                ],
            ],
        ],
    ],
];
