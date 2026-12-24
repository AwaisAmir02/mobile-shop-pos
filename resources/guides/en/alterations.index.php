<?php

// Guide: Alterations. Labels match the screen exactly.

return [
    'title' => 'Alterations',
    'summary' => 'Garments in for altering: what needs doing, the charge and the day it is promised. '
        .'When it is done, tell the customer on WhatsApp; when they collect it, the charge is billed like any sale.',
    'sections' => [
        [
            'id' => 'take-in',
            'heading' => 'Taking one in',
            'steps' => [
                'Tap Take in an Alteration.',
                'Choose the customer, or type a new one\'s name and mobile (the mobile is for the ready message).',
                'Write what needs altering, the charge, and the pickup date if you promise one.',
                'Tap Take in. It shows under In the workshop & ready, the soonest pickup first.',
            ],
        ],
        [
            'id' => 'ready',
            'heading' => 'When it is done',
            'items' => [
                ['label' => 'Ready', 'text' => 'Marks it ready for pickup.'],
                ['label' => 'WhatsApp', 'text' => 'Opens WhatsApp on your phone with a message saying it is ready and what it costs.'],
                ['label' => 'Late', 'text' => 'Shown in red when the pickup date has passed and it is still not ready.'],
            ],
        ],
        [
            'id' => 'collect',
            'heading' => 'Collecting',
            'steps' => [
                'Tap Collect and choose how it is paid: cash, a card or wallet account, or On their account.',
                'Tap Collect & bill. A sale is made with the charge on one line; On their account leaves it in their dues.',
                'Cancelling that sale later makes the alteration ready again, to collect afresh.',
            ],
        ],
    ],
];
