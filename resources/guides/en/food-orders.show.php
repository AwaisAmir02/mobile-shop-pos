<?php

// Guide: Food Order. Labels match the screen exactly.

return [
    'title' => 'Food Order',
    'summary' => 'Add from the menu, send to the kitchen, and bill: split into shares if the table pays separately.',
    'sections' => [
        [
            'id' => 'adding',
            'heading' => 'Adding items',
            'intro' => 'Tap an item. If it has sizes or add-ons, pick them, add a note for the kitchen and say how many.',
            'items' => [
                [
                    'label' => 'Sell from stock (drinks, packed items)',
                    'text' => 'A product you sell as it is. It doesn\'t go to the kitchen.',
                ],
            ],
        ],
        [
            'id' => 'kitchen',
            'heading' => 'The kitchen',
            'items' => [
                [
                    'label' => 'Send to Kitchen',
                    'text' => 'Sends everything not yet sent, on one ticket number. The kitchen display shows it at once.',
                ],
                [
                    'label' => 'Ticket',
                    'text' => 'Opens the ticket to print from the browser, one block per kitchen station.',
                ],
                [
                    'label' => 'Void',
                    'text' => 'Takes off something the kitchen already has, with a reason. It shows on the voids report.',
                ],
            ],
        ],
        [
            'id' => 'billing',
            'heading' => 'Billing',
            'intro' => 'Nothing leaves stock until the bill is made. Each share is its own bill, with its own way of paying.',
            'items' => [
                [
                    'label' => 'Bill',
                    'text' => 'Shows the total with any service charge and sales tax at your own rates, then makes the bill.',
                ],
                [
                    'label' => 'Split: add a share',
                    'text' => 'Adds a share. Move items to it one at a time with +.',
                ],
                [
                    'label' => 'Split equally',
                    'text' => 'Divides the bill into equal parts, each with its own way of paying: one bill with a payment per person. Any paisa left over goes on the last part.',
                ],
                [
                    'label' => 'Paid by',
                    'text' => 'Cash or one of your accounts (card, wallet). Your card rate of tax applies to accounts. Not paid now: a rider collects it, or it goes on the customer\'s account.',
                ],
                [
                    'label' => 'Tip (Rs)',
                    'text' => 'Goes to whoever took the order, on their payslip.',
                ],
            ],
        ],
    ],
];
