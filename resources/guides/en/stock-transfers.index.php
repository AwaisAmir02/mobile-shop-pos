<?php

// Guide: Stock Transfers. Labels match the screen exactly.

return [
    'title' => 'Stock Transfers',
    'summary' => 'Stock sent from one branch to another. Each branch sells only its own stock, so a transfer is how stock moves to where it is needed.',
    'sections' => [
        [
            'id' => 'how',
            'heading' => 'How a transfer works',
            'steps' => [
                'Make a New Transfer: pick the branch it leaves and the branch it goes to, and add the products and quantities. Only what the sending branch has can be added.',
                'Send it. The stock leaves the sending branch at once, from its oldest stock first, the same way a sale takes it. While it is on its way it can\'t be sold at either branch.',
                'Print the Delivery note and send it with the goods, so the other branch can check them.',
                'The receiving branch opens the transfer and presses Receive. The stock joins their stock with its original stock date and expiry, so it sells in the same order it would have.',
            ],
        ],
        [
            'id' => 'list',
            'heading' => 'The list',
            'intro' => 'It shows transfers out of and into the branch you are working in, or every branch on All branches.',
            'items' => [
                ['label' => 'New Transfer', 'text' => 'Start a transfer. You can send it straight away or save it as a draft.'],
                ['label' => 'Draft', 'text' => 'Saved but not sent: nothing has moved, and it can still be changed.'],
                ['label' => 'On its way', 'text' => 'Sent and not yet received.'],
                ['label' => 'Received', 'text' => 'Arrived. A received transfer can\'t be cancelled: to move stock back, send it back on a new transfer.'],
            ],
        ],
        [
            'id' => 'money',
            'heading' => 'Value and the accounts',
            'intro' => 'A transfer doesn\'t change what the shop\'s stock is worth, only where it is. Each item moves at the cost of the stock it came from. While it is on its way the accounts hold it as Stock in transit; anything short on arrival is written off.',
        ],
    ],
];
