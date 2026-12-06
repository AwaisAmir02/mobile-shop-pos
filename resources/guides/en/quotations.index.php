<?php

// Guide: Quotations. Labels match the screen exactly.

return [
    'title' => 'Quotations',
    'summary' => 'Price products and work for a customer, print it, and bill it when they agree.',
    'sections' => [
        [
            'id' => 'quote',
            'heading' => 'Making a quotation',
            'items' => [
                [
                    'label' => 'New Quotation',
                    'text' => 'Pick a product from stock, or leave the product empty and describe the line (a service, transport). Choose Proforma invoice to send one ahead of payment.',
                ],
                [
                    'label' => 'PDF',
                    'text' => 'Prints it with your NTN and STRN and the customer\'s, and your sales tax at today\'s rates.',
                ],
            ],
        ],
        [
            'id' => 'decide',
            'heading' => 'When the customer decides',
            'items' => [
                [
                    'label' => 'Accept',
                    'text' => 'Makes it a sale at the quoted prices with your sales tax, a sales order to deliver later, or a project billed by milestone, whichever your business uses.',
                ],
                [
                    'label' => 'Declined',
                    'text' => 'The customer said no. It stays in the list for your records.',
                ],
            ],
        ],
    ],
];
