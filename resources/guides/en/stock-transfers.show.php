<?php

// Guide: one Stock Transfer. Labels match the screen exactly.

return [
    'title' => 'Stock Transfer',
    'summary' => 'One transfer: what is on it, which batches it came from, and what to do next.',
    'sections' => [
        [
            'id' => 'actions',
            'heading' => 'What you can do',
            'items' => [
                ['label' => 'Send', 'text' => 'A draft only. Takes the stock out of the sending branch, oldest first. From then on it can\'t be sold at either branch until it is received.'],
                ['label' => 'Change', 'text' => 'A draft only: change the branches, products or quantities.'],
                ['label' => 'Receive', 'text' => 'For the receiving branch. Enter what actually arrived. It joins their stock with its original stock date and expiry. If anything is short, say what happened: the shortage is written off.'],
                ['label' => 'Delivery note', 'text' => 'The note to send with the goods, with what came from which batch, and space to sign at both ends.'],
                ['label' => 'Cancel transfer', 'text' => 'Before it is received. A sent transfer\'s stock goes back into the very batches it left. Once received it can\'t be cancelled: send the stock back on a new transfer.'],
            ],
        ],
    ],
];
